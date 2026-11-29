<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

/**
 * Comptes des PDV toutes têtes de pont confondues.
 * Supporte soit une période (?from=YYYY-MM-DD&to=YYYY-MM-DD, 62 jours max),
 * soit tout l'historique (?all=1) pour ne jamais masquer d'anciennes dettes.
 * Dette = UV reçues − envois annulés (doublons) − payé en espèces − payé en UV.
 */
function handle_pdv_accounts(): never
{
    $user = require_auth();
    $scopedTdp = user_scoped_tdp_id($user);

    $allHistory = isset($_GET['all']) && ($_GET['all'] === '1' || $_GET['all'] === 'true');
    $from = valid_iso_date($_GET['from'] ?? null);
    $to = valid_iso_date($_GET['to'] ?? null);
    $diffDays = 0;

    if (!$allHistory) {
        if ($from === null || $to === null) {
            json_error('Les dates « Du » et « Au » sont requises (YYYY-MM-DD).', 400);
        }

        $dtFrom = new DateTimeImmutable($from);
        $dtTo = new DateTimeImmutable($to);
        if ($dtFrom > $dtTo) {
            json_error('La date de début doit être antérieure ou égale à la date de fin.', 400);
        }

        $diffDays = (int) $dtFrom->diff($dtTo)->days + 1;
        if ($diffDays > 62) {
            json_error('La période ne peut pas dépasser 62 jours (utilisez « Tout l’historique » au-delà).', 400, 'PERIOD_TOO_LONG');
        }
    }

    $pdo = db();
    $dateWhere = $allHistory ? '' : 'AND o.journee BETWEEN :dfrom AND :dto';
    $params = $allHistory ? [] : [':dfrom' => $from, ':dto' => $to];
    if ($scopedTdp !== null) {
        $dateWhere .= ' AND o.tete_de_pont_id = :scoped_tdp';
        $params[':scoped_tdp'] = $scopedTdp;
    }

    $sql = "
        SELECT
            o.pdv_numero AS pdv,
            COALESCE(p.responsable, '') AS responsable,
            COALESCE(p.telephone, '') AS telephone,
            COALESCE(SUM(CASE WHEN o.type_op = 'achat_uv' THEN o.montant ELSE 0 END), 0) AS uv_recues,
            COALESCE(SUM(CASE WHEN o.type_op = 'achat_uv' AND o.reglement = 'credit' THEN o.montant ELSE 0 END), 0) AS credit_recu,
            COALESCE(SUM(CASE
                WHEN (o.type_op = 'achat_uv' AND o.reglement = 'especes')
                  OR o.type_op = 'reglement_especes'
                THEN o.montant ELSE 0 END), 0) AS paye_especes,
            COALESCE(SUM(CASE
                WHEN o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette'
                THEN o.montant ELSE 0 END), 0) AS paye_uv,
            COALESCE(SUM(CASE
                WHEN o.type_op = 'reglement_especes'
                  OR (o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette')
                THEN o.montant ELSE 0 END), 0) AS rembourse_dette,
            COALESCE(SUM(CASE WHEN o.type_op = 'annulation_uv' THEN o.montant ELSE 0 END), 0) AS annule,
            MAX(CASE WHEN o.type_op = 'achat_uv' AND o.reglement = 'credit' THEN o.journee ELSE NULL END) AS last_credit_date,
            MAX(CASE WHEN o.type_op = 'achat_uv' THEN o.journee ELSE NULL END) AS last_achat_date,
            MAX(CASE
                WHEN o.type_op = 'reglement_especes'
                  OR (o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette')
                THEN o.journee ELSE NULL END) AS last_retour_date
        FROM operations o
        LEFT JOIN pdvs p ON p.numero = o.pdv_numero
        WHERE o.deleted_at IS NULL
          AND COALESCE(o.statut, 'validee') = 'validee'
          AND o.pdv_numero IS NOT NULL
          AND o.pdv_numero <> ''
          {$dateWhere}
        GROUP BY o.pdv_numero, p.responsable, p.telephone
    ";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    // Associe les têtes de pont impliquées par PDV (compatible PostgreSQL et SQLite)
    $tdpSql = "
        SELECT DISTINCT
            o.pdv_numero AS pdv,
            COALESCE(t.nom, o.tete_de_pont_id) AS tdp_nom
        FROM operations o
        LEFT JOIN tetes_de_pont t ON t.id = o.tete_de_pont_id
        WHERE o.deleted_at IS NULL
          AND COALESCE(o.statut, 'validee') = 'validee'
          AND o.pdv_numero IS NOT NULL
          AND o.pdv_numero <> ''
          {$dateWhere}
    ";
    $stmtTdp = $pdo->prepare($tdpSql);
    $stmtTdp->execute($params);
    $tdpsByPdv = [];
    foreach ($stmtTdp->fetchAll() as $tr) {
        $pnum = (string) $tr['pdv'];
        $tnom = (string) $tr['tdp_nom'];
        if ($tnom !== '') {
            $tdpsByPdv[$pnum][] = $tnom;
        }
    }

    $today = new DateTimeImmutable(date('Y-m-d'));
    $result = [];
    $totals = [
        'uv_recues'         => 0,
        'paye_especes'      => 0,
        'paye_uv'           => 0,
        'annule'            => 0,
        'reste_du'          => 0,
        'debtors_count'     => 0,
        'total_debt'        => 0,
        'unreturned_count'  => 0,
        'unreturned_amount' => 0,
        'overdue_count'     => 0,
    ];

    foreach ($rows as $r) {
        $uv = (int) $r['uv_recues'];
        $esp = (int) $r['paye_especes'];
        $puv = (int) $r['paye_uv'];
        $ann = (int) $r['annule'];
        $remb = (int) $r['rembourse_dette'];
        $reste = $uv - $ann - $esp - $puv;

        $lastCredit = $r['last_credit_date'] ? substr((string) $r['last_credit_date'], 0, 10) : null;
        $lastAchat = $r['last_achat_date'] ? substr((string) $r['last_achat_date'], 0, 10) : null;
        $lastRetour = $r['last_retour_date'] ? substr((string) $r['last_retour_date'], 0, 10) : null;
        $refCreditDate = $lastCredit ?? $lastAchat;

        $neverReturned = false;
        $daysOverdue = 0;
        if ($reste > 0) {
            $neverReturned = ($remb === 0) || ($refCreditDate !== null && ($lastRetour === null || $lastRetour < $refCreditDate));
            $agingRef = $refCreditDate;
            if ($lastRetour !== null && ($agingRef === null || $lastRetour >= $agingRef)) {
                $agingRef = $lastRetour;
            }
            if ($agingRef !== null) {
                try {
                    $dtRef = new DateTimeImmutable($agingRef);
                    $daysOverdue = max(0, (int) $dtRef->diff($today)->format('%r%a'));
                } catch (Throwable) {
                    $daysOverdue = 0;
                }
            }
        }

        $pnum = (string) $r['pdv'];
        $tdpNames = isset($tdpsByPdv[$pnum]) ? implode(', ', array_unique($tdpsByPdv[$pnum])) : '';

        $result[] = [
            'pdv'              => $pnum,
            'responsable'      => (string) $r['responsable'],
            'telephone'        => (string) $r['telephone'],
            'tdp_names'        => $tdpNames,
            'uv_recues'        => $uv,
            'paye_especes'     => $esp,
            'paye_uv'          => $puv,
            'annule'           => $ann,
            'reste_du'         => $reste,
            'last_credit_date' => $refCreditDate,
            'last_retour_date' => $lastRetour,
            'never_returned'   => $neverReturned,
            'days_overdue'     => $daysOverdue,
        ];

        $totals['uv_recues'] += $uv;
        $totals['paye_especes'] += $esp;
        $totals['paye_uv'] += $puv;
        $totals['annule'] += $ann;
        $totals['reste_du'] += $reste;
        if ($reste > 0) {
            $totals['debtors_count']++;
            $totals['total_debt'] += $reste;
            if ($neverReturned) {
                $totals['unreturned_count']++;
                $totals['unreturned_amount'] += $reste;
            }
            if ($daysOverdue >= 3) {
                $totals['overdue_count']++;
            }
        }
    }

    usort($result, static function (array $a, array $b): int {
        if ($b['reste_du'] !== $a['reste_du']) {
            return $b['reste_du'] <=> $a['reste_du'];
        }
        if ($b['days_overdue'] !== $a['days_overdue']) {
            return $b['days_overdue'] <=> $a['days_overdue'];
        }
        return strcmp($a['pdv'], $b['pdv']);
    });

    json_response([
        'ok'          => true,
        'all_history' => $allHistory,
        'from'        => $allHistory ? null : $from,
        'to'          => $allHistory ? null : $to,
        'days'        => $diffDays,
        'rows'        => $result,
        'totals'      => $totals,
    ]);
}
