<?php

namespace App\Services;

use App\Models\Operation;
use App\Support\Caisse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ReportService
{
    /**
     * Comptes des PDV : Dette = UV reçues − doublons annulés − payé en espèces − payé en UV.
     * Seules les opérations validées comptent. $tdpId null = toutes les têtes de pont.
     */
    public function pdvAccounts(?int $tdpId, ?string $from, ?string $to): array
    {
        $where = "o.deleted_at IS NULL AND o.statut = 'validee' AND o.pdv_numero IS NOT NULL AND o.pdv_numero <> ''";
        $bind = [];
        if ($from !== null && $to !== null) {
            $where .= ' AND o.journee BETWEEN ? AND ?';
            $bind[] = $from;
            $bind[] = $to;
        }
        if ($tdpId !== null) {
            $where .= ' AND o.tete_de_pont_id = ?';
            $bind[] = $tdpId;
        }

        $rows = DB::select("
            SELECT o.pdv_numero AS pdv,
                COALESCE(p.responsable, '') AS responsable,
                COALESCE(p.telephone, '') AS telephone,
                COALESCE(SUM(CASE WHEN o.type_op = 'achat_uv' THEN o.montant ELSE 0 END), 0) AS uv_recues,
                COALESCE(SUM(CASE WHEN (o.type_op = 'achat_uv' AND o.reglement = 'especes') OR o.type_op = 'reglement_especes' THEN o.montant ELSE 0 END), 0) AS paye_especes,
                COALESCE(SUM(CASE WHEN o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette' THEN o.montant ELSE 0 END), 0) AS paye_uv,
                COALESCE(SUM(CASE WHEN o.type_op = 'reglement_especes' OR (o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette') THEN o.montant ELSE 0 END), 0) AS rembourse_dette,
                COALESCE(SUM(CASE WHEN o.type_op = 'annulation_uv' THEN o.montant ELSE 0 END), 0) AS annule,
                MAX(CASE WHEN o.type_op = 'achat_uv' AND o.reglement = 'credit' THEN o.journee ELSE NULL END) AS last_credit_date,
                MAX(CASE WHEN o.type_op = 'achat_uv' THEN o.journee ELSE NULL END) AS last_achat_date,
                MAX(CASE WHEN o.type_op = 'reglement_especes' OR (o.type_op = 'retour_uv' AND o.reglement = 'reglement_dette') THEN o.journee ELSE NULL END) AS last_retour_date
            FROM operations o
            LEFT JOIN pdvs p ON p.numero = o.pdv_numero
            WHERE {$where}
            GROUP BY o.pdv_numero, p.responsable, p.telephone
        ", $bind);

        $tdpRows = DB::select("
            SELECT DISTINCT o.pdv_numero AS pdv, t.nom AS tdp_nom
            FROM operations o
            JOIN tetes_de_pont t ON t.id = o.tete_de_pont_id
            WHERE {$where}
        ", $bind);
        $tdpsByPdv = [];
        foreach ($tdpRows as $tr) {
            $tdpsByPdv[(string) $tr->pdv][] = (string) $tr->tdp_nom;
        }

        $today = Carbon::parse(CaisseService::today());
        $result = [];
        $totals = ['uv_recues' => 0, 'paye_especes' => 0, 'paye_uv' => 0, 'annule' => 0, 'reste_du' => 0,
            'debtors_count' => 0, 'total_debt' => 0, 'unreturned_count' => 0, 'unreturned_amount' => 0, 'overdue_count' => 0];

        foreach ($rows as $r) {
            $uv = (int) $r->uv_recues;
            $esp = (int) $r->paye_especes;
            $puv = (int) $r->paye_uv;
            $ann = (int) $r->annule;
            $remb = (int) $r->rembourse_dette;
            $reste = $uv - $ann - $esp - $puv;

            $lastCredit = $r->last_credit_date ? substr((string) $r->last_credit_date, 0, 10) : null;
            $lastAchat = $r->last_achat_date ? substr((string) $r->last_achat_date, 0, 10) : null;
            $lastRetour = $r->last_retour_date ? substr((string) $r->last_retour_date, 0, 10) : null;
            $refCredit = $lastCredit ?? $lastAchat;

            $neverReturned = false;
            $daysOverdue = 0;
            if ($reste > 0) {
                $neverReturned = $remb === 0 || ($refCredit !== null && ($lastRetour === null || $lastRetour < $refCredit));
                $aging = $refCredit;
                if ($lastRetour !== null && ($aging === null || $lastRetour >= $aging)) {
                    $aging = $lastRetour;
                }
                if ($aging !== null) {
                    $daysOverdue = max(0, (int) Carbon::parse($aging)->diffInDays($today, false));
                }
            }

            $pnum = (string) $r->pdv;
            $item = [
                'pdv' => $pnum, 'responsable' => (string) $r->responsable, 'telephone' => (string) $r->telephone,
                'tdp_names' => implode(', ', array_unique($tdpsByPdv[$pnum] ?? [])),
                'uv_recues' => $uv, 'paye_especes' => $esp, 'paye_uv' => $puv, 'annule' => $ann, 'reste_du' => $reste,
                'last_credit_date' => $refCredit, 'last_retour_date' => $lastRetour,
                'never_returned' => $neverReturned, 'days_overdue' => $daysOverdue,
            ];
            $result[] = $item;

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

        usort($result, static fn ($a, $b) => [$b['reste_du'], $b['days_overdue'], $a['pdv']] <=> [$a['reste_du'], $a['days_overdue'], $b['pdv']]);

        return ['rows' => $result, 'totals' => $totals];
    }

    /** Index des dettes (tout l'historique) par n° PDV, pour les alertes de saisie. */
    public function debtIndex(?int $tdpId): array
    {
        $idx = [];
        foreach ($this->pdvAccounts($tdpId, null, null)['rows'] as $r) {
            if ($r['reste_du'] > 0) {
                $idx[$r['pdv']] = [
                    'reste_du' => $r['reste_du'], 'responsable' => $r['responsable'],
                    'never_returned' => $r['never_returned'], 'days_overdue' => $r['days_overdue'],
                    'last_retour_date' => $r['last_retour_date'],
                ];
            }
        }
        return $idx;
    }

    /**
     * Relevé d'un PDV : opérations validées avec solde cumulé de la dette.
     */
    public function pdvStatement(string $pdv, ?int $tdpId, ?string $from, ?string $to): array
    {
        $q = Operation::with('teteDePont')->where('pdv_numero', $pdv)->where('statut', 'validee')
            ->orderBy('journee')->orderBy('heure')->orderBy('id');
        if ($tdpId !== null) {
            $q->where('tete_de_pont_id', $tdpId);
        }
        $opening = 0;
        if ($from !== null) {
            // Dette reportée avant la période
            $before = (clone $q)->whereDate('journee', '<', $from)->get();
            foreach ($before as $op) {
                $opening += $this->debtDelta($op);
            }
            $q->whereDate('journee', '>=', $from);
        }
        if ($to !== null) {
            $q->whereDate('journee', '<=', $to);
        }
        $lines = [];
        $solde = $opening;
        foreach ($q->get() as $op) {
            $delta = $this->debtDelta($op);
            $solde += $delta;
            $lines[] = ['op' => $op, 'delta' => $delta, 'solde' => $solde];
        }
        return ['opening' => $opening, 'lines' => $lines, 'closing' => $solde];
    }

    /** Effet d'une opération sur la dette du PDV (achat à crédit +, paiements et doublons −). */
    private function debtDelta(Operation $op): int
    {
        $m = (int) $op->montant;
        return match (true) {
            $op->type_op === 'achat_uv' && $op->reglement === 'credit' => $m,
            $op->type_op === 'reglement_especes' => -$m,
            $op->type_op === 'retour_uv' && $op->reglement === 'reglement_dette' => -$m,
            $op->type_op === 'annulation_uv' => -$m,
            default => 0,
        };
    }

    /**
     * Bilan Crédit / Débit (caisse, UV ou global ; synthèse ou détail).
     *
     * @param Collection<int, Operation> $ops
     */
    public function bilan(Collection $ops, string $scope, string $mode, int $openingCash, int $openingUv, bool $includeOpening, bool $multiDay): array
    {
        $valid = $ops->filter(fn (Operation $o) => $o->statut === 'validee')->values();
        $openCash = $includeOpening ? max(0, $openingCash) : 0;
        $openUv = $includeOpening ? max(0, $openingUv) : 0;

        $cashIn = $cashOut = $uvIn = $uvOut = $credit = 0;
        foreach ($valid as $op) {
            [$dc, $du, $cr] = $op->deltas();
            $cashIn += max(0, $dc);
            $cashOut += max(0, -$dc);
            $uvIn += max(0, $du);
            $uvOut += max(0, -$du);
            $credit += $cr;
        }

        $rows = [];
        if ($includeOpening) {
            if (in_array($scope, ['caisse', 'global'], true) && $openCash > 0) {
                $rows[] = ['libelle' => "Solde d'ouverture — Espèces (fond de caisse)", 'sub' => 'Report espèces', 'credit' => $openCash, 'debit' => 0, 'opening' => true];
            }
            if (in_array($scope, ['uv', 'global'], true) && $openUv > 0) {
                $rows[] = ['libelle' => "Solde d'ouverture — Stock UV", 'sub' => 'Report UV', 'credit' => $openUv, 'debit' => 0, 'opening' => true];
            }
        }

        if ($mode === 'detail') {
            $sorted = $valid->sortBy(fn ($o) => [$o->journeeIso(), $o->heure ?: '99:99', $o->id])->values();
            foreach ($sorted as $op) {
                [$dc, $du] = $op->deltas();
                $target = $op->pdv_numero
                    ? 'PDV ' . Caisse::formatPdv($op->pdv_numero) . ($op->pdv?->responsable ? ' · ' . $op->pdv->responsable : '')
                    : ($op->compte_libelle ?: '');
                $label = trim($op->fullLabel() . ($target !== '' ? " — {$target}" : ''));
                $time = $multiDay ? trim($op->journeeIso() . ' ' . $op->heure) : $op->heure;
                $sub = implode(' · ', array_filter([$time, $op->commentaire ?: $op->reference_op]));
                if (in_array($scope, ['caisse', 'global'], true) && $dc !== 0) {
                    $rows[] = ['libelle' => ($scope === 'global' ? '[Espèces] ' : '') . $label, 'sub' => $sub, 'credit' => max(0, $dc), 'debit' => max(0, -$dc), 'opening' => false];
                }
                if (in_array($scope, ['uv', 'global'], true) && $du !== 0) {
                    $rows[] = ['libelle' => ($scope === 'global' ? '[UV] ' : '') . $label, 'sub' => $sub, 'credit' => max(0, $du), 'debit' => max(0, -$du), 'opening' => false];
                }
            }
        } else {
            $buckets = [];
            $add = function (string $key, string $libelle, string $side, int $amount) use (&$buckets) {
                if ($amount <= 0) {
                    return;
                }
                $buckets[$key] ??= ['libelle' => $libelle, 'credit' => 0, 'debit' => 0, 'count' => 0];
                $buckets[$key][$side] += $amount;
                $buckets[$key]['count']++;
            };
            foreach ($valid as $op) {
                [$dc, $du] = $op->deltas();
                $t = $op->type_op;
                $r = $op->reglement;
                if (in_array($scope, ['caisse', 'global'], true)) {
                    $p = $scope === 'global' ? 'Espèces — ' : '';
                    if ($dc > 0) {
                        match ($t) {
                            'achat_uv' => $add('c_achat', "{$p}Achats d'UV payés en espèces", 'credit', $dc),
                            'reglement_especes' => $add('c_dette', "{$p}Dettes PDV encaissées", 'credit', $dc),
                            'apport_caisse' => $add('c_apport', "{$p}Entrées de caisse (apports / retraits banque)", 'credit', $dc),
                            default => $add('c_autre_in', "{$p}Autres entrées espèces", 'credit', $dc),
                        };
                    } elseif ($dc < 0) {
                        match ($t) {
                            'retour_uv' => $add('c_retour', "{$p}Retours d'UV remboursés en espèces", 'debit', -$dc),
                            'appro_uv' => $add('c_banque', "{$p}Achats d'UV à la banque (espèces)", 'debit', -$dc),
                            'depot_caisse' => $add('c_depot', "{$p}Sorties de caisse (versements / frais)", 'debit', -$dc),
                            default => $add('c_autre_out', "{$p}Autres sorties espèces", 'debit', -$dc),
                        };
                    }
                }
                if (in_array($scope, ['uv', 'global'], true)) {
                    $p = $scope === 'global' ? 'UV — ' : '';
                    if ($du > 0) {
                        match (true) {
                            $t === 'appro_uv' => $add('u_appro', "{$p}Réceptions d'UV (approvisionnements)", 'credit', $du),
                            $t === 'retour_uv' && $r === 'especes' => $add('u_ret_esp', "{$p}Retours d'UV (remboursés en espèces)", 'credit', $du),
                            $t === 'retour_uv' => $add('u_ret_dette', "{$p}Retours d'UV (paiements en UV)", 'credit', $du),
                            $t === 'annulation_uv' => $add('u_annul', "{$p}Retours doublons / annulations d'UV", 'credit', $du),
                            default => $add('u_autre_in', "{$p}Autres entrées d'UV", 'credit', $du),
                        };
                    } elseif ($du < 0) {
                        match (true) {
                            $t === 'achat_uv' && $r === 'especes' => $add('u_achat_esp', "{$p}Achats d'UV (payés en espèces)", 'debit', -$du),
                            $t === 'achat_uv' => $add('u_achat_cred', "{$p}Achats d'UV (à crédit)", 'debit', -$du),
                            $t === 'envoi_uv' => $add('u_envoi', "{$p}Envois d'UV (transferts sortants)", 'debit', -$du),
                            default => $add('u_autre_out', "{$p}Autres sorties d'UV", 'debit', -$du),
                        };
                    }
                }
            }
            $ordered = array_values($buckets);
            usort($ordered, fn ($a, $b) => [($a['credit'] > 0 ? 0 : 1), -($a['credit'] ?: $a['debit'])] <=> [($b['credit'] > 0 ? 0 : 1), -($b['credit'] ?: $b['debit'])]);
            foreach ($ordered as $b) {
                $rows[] = ['libelle' => $b['libelle'], 'sub' => $b['count'] . ' opération' . ($b['count'] > 1 ? 's' : ''), 'credit' => $b['credit'], 'debit' => $b['debit'], 'opening' => false];
            }
        }

        $totalCredit = array_sum(array_column($rows, 'credit'));
        $totalDebit = array_sum(array_column($rows, 'debit'));

        return [
            'rows' => $rows,
            'total_credit' => $totalCredit,
            'total_debit' => $totalDebit,
            'solde' => $totalCredit - $totalDebit,
            'ops_count' => $valid->count(),
            'cash' => ['opening' => $openCash, 'entrees' => $cashIn, 'sorties' => $cashOut, 'solde' => $openCash + $cashIn - $cashOut],
            'uv' => ['opening' => $openUv, 'entrees' => $uvIn, 'sorties' => $uvOut, 'solde' => $openUv + $uvIn - $uvOut],
            'credit_accorde' => $credit,
        ];
    }
}
