<?php

namespace App\Services;

use App\Exceptions\CaisseException;
use App\Models\AuditLog;
use App\Models\Operation;
use App\Models\Pdv;
use App\Models\SessionCaisse;
use App\Models\TeteDePont;
use App\Models\User;
use App\Support\Caisse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Règles de gestion de la caisse, appliquées côté serveur :
 * - une seule session par jour et par tête de pont ;
 * - écart de report calculé à l'ouverture (motif obligatoire) ;
 * - soldes espèces / UV jamais négatifs ;
 * - une session fermée est verrouillée ;
 * - clôture impossible tant que des opérations sont en attente ;
 * - théorique et écarts de clôture calculés par le serveur.
 */
class CaisseService
{
    public static function today(): string
    {
        return now()->toDateString();
    }

    /* ==================== Lectures ==================== */

    public function openSession(int $tdpId): ?SessionCaisse
    {
        return SessionCaisse::where('tete_de_pont_id', $tdpId)
            ->where('statut', 'ouverte')
            ->orderByDesc('journee')
            ->first();
    }

    public function sessionForDay(int $tdpId, string $journee): ?SessionCaisse
    {
        return SessionCaisse::where('tete_de_pont_id', $tdpId)->whereDate('journee', $journee)->first();
    }

    /**
     * Journée à présenter par défaut (Bilan, Journal).
     * Aujourd'hui sans session, alors que celle d'un jour précédent est encore ouverte : les opérations
     * en cours portent la date de cette session, c'est donc elle qu'il faut afficher.
     *
     * @return array{0: string, 1: ?SessionCaisse, 2: bool} [journée, session, reportée ?]
     */
    public function effectiveJournee(?int $tdpId, string $journee): array
    {
        if (!$tdpId) {
            return [$journee, null, false];
        }
        $session = $this->sessionForDay($tdpId, $journee);
        if (!$session && $journee === self::today()) {
            $open = $this->openSession($tdpId);
            if ($open && $open->journeeIso() < $journee) {
                return [$open->journeeIso(), $open, true];
            }
        }
        return [$journee, $session, false];
    }

    public function previousClosedSession(int $tdpId, string $beforeJournee): ?SessionCaisse
    {
        return SessionCaisse::where('tete_de_pont_id', $tdpId)
            ->where('statut', 'fermee')
            ->whereDate('journee', '<', $beforeJournee)
            ->orderByDesc('journee')
            ->orderByDesc('closed_at')
            ->first();
    }

    /**
     * Résumé comptable d'une session (opérations validées uniquement).
     */
    public function summary(SessionCaisse $s, ?Collection $ops = null): array
    {
        $ops ??= $s->operations()->where('statut', 'validee')->get();
        $r = [
            'fond' => (int) $s->solde_ouv_especes, 'uv_debut' => (int) $s->solde_ouv_uv,
            'entrees_esp' => 0, 'sorties_esp' => 0, 'entrees_uv' => 0, 'sorties_uv' => 0,
            'credit' => 0, 'ops_count' => 0,
        ];
        foreach ($ops as $op) {
            if ($op->statut !== 'validee') {
                continue;
            }
            [$dc, $du, $cr] = $op->deltas();
            $r['entrees_esp'] += max(0, $dc);
            $r['sorties_esp'] += max(0, -$dc);
            $r['entrees_uv'] += max(0, $du);
            $r['sorties_uv'] += max(0, -$du);
            $r['credit'] += $cr;
            $r['ops_count']++;
        }
        $r['theorique_esp'] = $r['fond'] + $r['entrees_esp'] - $r['sorties_esp'];
        $r['theorique_uv'] = $r['uv_debut'] + $r['entrees_uv'] - $r['sorties_uv'];
        $r['ecart_esp'] = $s->solde_ferm_especes !== null ? (int) $s->solde_ferm_especes - $r['theorique_esp'] : null;
        $r['ecart_uv'] = $s->solde_ferm_uv !== null ? (int) $s->solde_ferm_uv - $r['theorique_uv'] : null;
        return $r;
    }

    /**
     * Soldes disponibles d'une session.
     * $includePending : compte aussi les opérations en attente (réservation côté agent).
     *
     * @return array{especes:int, uv:int}
     */
    public function available(SessionCaisse $s, bool $includePending = false, ?int $excludeOpId = null): array
    {
        $statuts = $includePending ? ['validee', 'en_attente'] : ['validee'];
        $q = Operation::where('session_caisse_id', $s->id)->whereIn('statut', $statuts);
        if ($excludeOpId !== null) {
            $q->where('id', '<>', $excludeOpId);
        }
        $esp = (int) $s->solde_ouv_especes;
        $uv = (int) $s->solde_ouv_uv;
        foreach ($q->get(['type_op', 'reglement', 'montant']) as $op) {
            [$dc, $du] = Caisse::deltas($op->type_op, $op->reglement, (int) $op->montant);
            $esp += $dc;
            $uv += $du;
        }
        return ['especes' => $esp, 'uv' => $uv];
    }

    private function assertFunds(SessionCaisse $s, string $type, string $reglement, int $montant, bool $includePending, ?int $excludeOpId): void
    {
        $avail = $this->available($s, $includePending, $excludeOpId);
        [$dc, $du] = Caisse::deltas($type, $reglement, $montant);
        if ($du < 0 && $avail['uv'] + $du < 0) {
            throw new CaisseException("Stock d'UV insuffisant : disponible " . Caisse::formatF($avail['uv']) . ', demandé ' . Caisse::formatF(-$du) . '.');
        }
        if ($dc < 0 && $avail['especes'] + $dc < 0) {
            throw new CaisseException('Solde espèces insuffisant : disponible ' . Caisse::formatF($avail['especes']) . ', demandé ' . Caisse::formatF(-$dc) . '.');
        }
    }

    /** Après retrait d'une opération, les soldes ne doivent pas devenir négatifs. */
    private function assertRemovalKeepsPositive(SessionCaisse $s, Operation $op): void
    {
        $avail = $this->available($s, false, $op->id);
        if ($avail['especes'] < 0 || $avail['uv'] < 0) {
            throw new CaisseException(
                'Impossible : sans cette opération, le solde deviendrait négatif (espèces ' . Caisse::formatF($avail['especes'])
                . ', UV ' . Caisse::formatF($avail['uv']) . '). Corrigez d\'abord les opérations qui en dépendent.'
            );
        }
    }

    private function lockSession(int $sessionId): SessionCaisse
    {
        $s = SessionCaisse::whereKey($sessionId)->lockForUpdate()->first();
        if (!$s) {
            throw new CaisseException('Session introuvable.');
        }
        return $s;
    }

    private function assertTdpAccess(User $user, int $tdpId): void
    {
        if (!$user->canAccessTdp($tdpId)) {
            throw new CaisseException('Accès refusé : vous ne pouvez agir que sur votre propre tête de pont.');
        }
        if ($user->isConsulter()) {
            throw new CaisseException('Profil Consultation (lecture seule) : modification non autorisée.');
        }
    }

    private function assertSessionEditable(?SessionCaisse $s): void
    {
        if (!$s || !$s->isOpen()) {
            $j = $s ? $s->journeeIso() : '';
            throw new CaisseException("Opération verrouillée : la session du {$j} est clôturée. Saisissez une opération de correction dans la session ouverte.");
        }
    }

    /* ==================== Sessions ==================== */

    public function openSessionFor(User $user, int $tdpId, int $ouvEsp, int $ouvUv, ?string $motif): SessionCaisse
    {
        if (!$user->canManage()) {
            throw new CaisseException('Seule la tête de pont peut ouvrir la session du jour.');
        }
        $this->assertTdpAccess($user, $tdpId);
        if ($ouvEsp < 0 || $ouvUv < 0) {
            throw new CaisseException("Les soldes d'ouverture doivent être positifs ou nuls.");
        }
        $today = self::today();

        return DB::transaction(function () use ($user, $tdpId, $ouvEsp, $ouvUv, $motif, $today) {
            TeteDePont::whereKey($tdpId)->lockForUpdate()->firstOrFail();

            $stillOpen = $this->openSession($tdpId);
            if ($stillOpen) {
                if ($stillOpen->journeeIso() === $today) {
                    throw new CaisseException('La session du jour est déjà ouverte.');
                }
                throw new CaisseException("La session du {$stillOpen->journeeIso()} n'a pas été clôturée. Clôturez-la avant d'ouvrir la journée.");
            }
            if ($this->sessionForDay($tdpId, $today)) {
                throw new CaisseException("Une seule session par jour : la journée du {$today} est déjà clôturée.");
            }

            $prev = $this->previousClosedSession($tdpId, $today);
            $refEsp = $prev?->solde_ferm_especes;
            $refUv = $prev?->solde_ferm_uv;
            $gapEsp = $refEsp !== null ? $ouvEsp - (int) $refEsp : null;
            $gapUv = $refUv !== null ? $ouvUv - (int) $refUv : null;
            $hasGap = ($gapEsp !== null && $gapEsp !== 0) || ($gapUv !== null && $gapUv !== 0);
            $motif = trim((string) $motif);
            if ($hasGap && mb_strlen($motif) < 3) {
                throw new CaisseException(
                    "Le solde d'ouverture ne correspond pas à la clôture précédente (espèces "
                    . Caisse::formatF((int) $gapEsp, true) . ', UV ' . Caisse::formatF((int) $gapUv, true)
                    . "). Indiquez le motif de l'écart de report."
                );
            }

            $s = SessionCaisse::create([
                'tete_de_pont_id'      => $tdpId,
                'journee'              => $today,
                'statut'               => 'ouverte',
                'opened_at'            => now(),
                'opened_by'            => $user->id,
                'solde_ouv_especes'    => $ouvEsp,
                'solde_ouv_uv'         => $ouvUv,
                'previous_session_id'  => $prev?->id,
                'report_ref_especes'   => $refEsp,
                'report_ref_uv'        => $refUv,
                'ecart_report_especes' => $gapEsp,
                'ecart_report_uv'      => $gapUv,
                'motif_report'         => $hasGap ? $motif : null,
            ]);

            $sum = "Ouverture du {$today} · Esp " . Caisse::formatF($ouvEsp) . ' / UV ' . Caisse::formatF($ouvUv);
            if ($hasGap) {
                $sum .= ' · ÉCART DE REPORT Esp ' . Caisse::formatF((int) $gapEsp, true) . ' / UV ' . Caisse::formatF((int) $gapUv, true) . " — Motif : {$motif}";
            }
            AuditLog::record($user, 'session.open', 'session', $s->id, $sum, [
                'ouv_esp' => $ouvEsp, 'ouv_uv' => $ouvUv, 'ecart_report_esp' => $gapEsp, 'ecart_report_uv' => $gapUv, 'motif' => $motif,
            ], $tdpId);

            return $s;
        });
    }

    public function closeSession(User $user, SessionCaisse $session, int $fermEsp, int $fermUv, ?string $note): SessionCaisse
    {
        if (!$user->canManage()) {
            throw new CaisseException('Seule la tête de pont peut clôturer la journée.');
        }
        $this->assertTdpAccess($user, (int) $session->tete_de_pont_id);
        if ($fermEsp < 0 || $fermUv < 0) {
            throw new CaisseException('Les soldes de fermeture doivent être positifs ou nuls.');
        }

        return DB::transaction(function () use ($user, $session, $fermEsp, $fermUv, $note) {
            $s = $this->lockSession($session->id);
            if (!$s->isOpen()) {
                throw new CaisseException('Cette session est déjà clôturée.');
            }
            $pending = Operation::where('session_caisse_id', $s->id)->where('statut', 'en_attente')->count();
            if ($pending > 0) {
                throw new CaisseException("Clôture impossible : {$pending} opération(s) en attente. Validez-les ou annulez-les d'abord.");
            }

            $sum = $this->summary($s);
            $ecartEsp = $fermEsp - $sum['theorique_esp'];
            $ecartUv = $fermUv - $sum['theorique_uv'];
            $note = trim((string) $note);
            if (($ecartEsp !== 0 || $ecartUv !== 0) && mb_strlen($note) < 3) {
                throw new CaisseException(
                    'Écart constaté (espèces ' . Caisse::formatF($ecartEsp, true) . ', UV ' . Caisse::formatF($ecartUv, true)
                    . ") : expliquez l'écart dans l'observation avant de clôturer."
                );
            }

            $s->update([
                'statut'             => 'fermee',
                'closed_at'          => now(),
                'closed_by'          => $user->id,
                'solde_ferm_especes' => $fermEsp,
                'solde_ferm_uv'      => $fermUv,
                'theorique_especes'  => $sum['theorique_esp'],
                'theorique_uv'       => $sum['theorique_uv'],
                'ecart_especes'      => $ecartEsp,
                'ecart_uv'           => $ecartUv,
                'note'               => $note !== '' ? $note : null,
            ]);

            AuditLog::record($user, 'session.close', 'session', $s->id,
                "Clôture du {$s->journeeIso()} · Compté Esp " . Caisse::formatF($fermEsp) . ' / UV ' . Caisse::formatF($fermUv)
                . ' · Écarts Esp ' . Caisse::formatF($ecartEsp, true) . ' / UV ' . Caisse::formatF($ecartUv, true)
                . ($note !== '' ? " — {$note}" : ''),
                ['ferm_esp' => $fermEsp, 'ferm_uv' => $fermUv, 'theo_esp' => $sum['theorique_esp'], 'theo_uv' => $sum['theorique_uv'], 'ecart_esp' => $ecartEsp, 'ecart_uv' => $ecartUv],
                (int) $s->tete_de_pont_id
            );

            return $s->fresh();
        });
    }

    /* ==================== Opérations ==================== */

    /**
     * @param array{type_op:string, reglement:string, montant:int, pdv_numero?:?string, compte_libelle?:?string,
     *              heure?:?string, reference_op?:?string, commentaire?:?string, mirror_tdp_id?:?int} $data
     * @return array{operation: Operation, mirror: ?Operation, mirror_message: ?string}
     */
    public function createOperation(User $user, int $tdpId, array $data): array
    {
        $this->assertTdpAccess($user, $tdpId);
        $clean = $this->cleanOperationData($data);

        return DB::transaction(function () use ($user, $tdpId, $clean, $data) {
            $open = $this->openSession($tdpId);
            if (!$open) {
                throw new CaisseException($user->isAgent()
                    ? "Aucune session ouverte sur votre tête de pont : attendez l'ouverture de la journée."
                    : "Aucune session ouverte : ouvrez la session du jour avant de saisir.");
            }
            $s = $this->lockSession($open->id);

            $statut = $user->isAgent() ? 'en_attente' : 'validee';
            $this->assertFunds($s, $clean['type_op'], $clean['reglement'], $clean['montant'], $user->isAgent(), null);

            if ($clean['pdv_numero']) {
                Pdv::firstOrCreate(['numero' => $clean['pdv_numero']], ['responsable' => '', 'telephone' => '', 'actif' => true]);
            }

            $op = Operation::create(array_merge($clean, [
                'tete_de_pont_id'   => $tdpId,
                'session_caisse_id' => $s->id,
                'journee'           => $s->journeeIso(),
                'heure'             => $clean['heure'] ?: now()->format('H:i'),
                'statut'            => $statut,
                'created_by'        => $user->id,
                'validated_by'      => $statut === 'validee' ? $user->id : null,
                'validated_at'      => $statut === 'validee' ? now() : null,
            ]));

            AuditLog::record($user, $statut === 'validee' ? 'operation.validate' : 'operation.create', 'operation', $op->id,
                $this->opSummary($op), ['statut' => $statut, 'montant' => $op->montant], $tdpId);

            // Envoi d'UV vers une autre tête de pont : réception créée chez le destinataire si sa session est ouverte.
            $mirror = null;
            $mirrorMessage = null;
            $mirrorTdpId = (int) ($data['mirror_tdp_id'] ?? 0);
            if ($clean['type_op'] === 'envoi_uv' && $mirrorTdpId > 0 && $mirrorTdpId !== $tdpId && $user->canManage()) {
                $target = TeteDePont::find($mirrorTdpId);
                $targetOpen = $target ? $this->openSession($mirrorTdpId) : null;
                $source = TeteDePont::find($tdpId);
                if ($target && $targetOpen) {
                    $ts = $this->lockSession($targetOpen->id);
                    $mirror = Operation::create([
                        'tete_de_pont_id'   => $mirrorTdpId,
                        'session_caisse_id' => $ts->id,
                        'journee'           => $ts->journeeIso(),
                        'heure'             => $op->heure,
                        'type_op'           => 'appro_uv',
                        'reglement'         => 'banque',
                        'pdv_numero'        => null,
                        'compte_libelle'    => $source ? $source->label() : '',
                        'montant'           => $op->montant,
                        'reference_op'      => $op->reference_op,
                        'commentaire'       => 'Transfert reçu de ' . ($source ? $source->label() : 'une autre tête de pont'),
                        'statut'            => 'validee',
                        'created_by'        => $user->id,
                        'validated_by'      => $user->id,
                        'validated_at'      => now(),
                    ]);
                    AuditLog::record($user, 'operation.mirror', 'operation', $mirror->id, 'Réception automatique : ' . $this->opSummary($mirror), [], $mirrorTdpId);
                } elseif ($target) {
                    $mirrorMessage = "La réception n'a pas été créée chez {$target->nom} : sa session n'est pas ouverte. Elle devra la saisir elle-même.";
                }
            }

            return ['operation' => $op, 'mirror' => $mirror, 'mirror_message' => $mirrorMessage];
        });
    }

    public function updateOperation(User $user, Operation $op, array $data): Operation
    {
        $this->assertTdpAccess($user, (int) $op->tete_de_pont_id);
        $clean = $this->cleanOperationData($data);

        return DB::transaction(function () use ($user, $op, $clean) {
            $s = $this->lockSession((int) $op->session_caisse_id);
            $this->assertSessionEditable($s);
            $op->refresh();
            if ($user->isAgent() && $op->statut !== 'en_attente') {
                throw new CaisseException('Opération déjà traitée par la tête de pont : modification impossible.');
            }
            if ($op->statut === 'annulee') {
                throw new CaisseException('Une opération annulée ne peut plus être modifiée.');
            }

            $this->assertFunds($s, $clean['type_op'], $clean['reglement'], $clean['montant'], $op->statut === 'en_attente', $op->id);
            if ($op->statut === 'validee') {
                // Le remplacement ne doit pas rendre négatif un solde dont dépendent d'autres opérations.
                $avail = $this->available($s, false, $op->id);
                [$dc, $du] = Caisse::deltas($clean['type_op'], $clean['reglement'], $clean['montant']);
                if ($avail['especes'] + $dc < 0 || $avail['uv'] + $du < 0) {
                    throw new CaisseException('Modification refusée : elle rendrait un solde négatif.');
                }
            }
            if ($clean['pdv_numero']) {
                Pdv::firstOrCreate(['numero' => $clean['pdv_numero']], ['responsable' => '', 'telephone' => '', 'actif' => true]);
            }

            $before = $this->opSummary($op);
            $op->update(array_merge($clean, ['heure' => $clean['heure'] ?: $op->heure]));
            AuditLog::record($user, 'operation.update', 'operation', $op->id, "Modification : {$before} → " . $this->opSummary($op), [], (int) $op->tete_de_pont_id);
            return $op;
        });
    }

    public function validateOperation(User $user, Operation $op): Operation
    {
        if (!$user->canManage()) {
            throw new CaisseException('Seule la tête de pont peut valider une opération.');
        }
        $this->assertTdpAccess($user, (int) $op->tete_de_pont_id);

        return DB::transaction(function () use ($user, $op) {
            $s = $this->lockSession((int) $op->session_caisse_id);
            $this->assertSessionEditable($s);
            $op->refresh();
            if ($op->statut !== 'en_attente') {
                throw new CaisseException('Cette opération a déjà été traitée.');
            }
            $this->assertFunds($s, $op->type_op, $op->reglement, (int) $op->montant, false, $op->id);
            $op->update(['statut' => 'validee', 'validated_by' => $user->id, 'validated_at' => now()]);
            AuditLog::record($user, 'operation.validate', 'operation', $op->id, $this->opSummary($op), [], (int) $op->tete_de_pont_id);
            return $op;
        });
    }

    public function cancelOperation(User $user, Operation $op, string $motif): Operation
    {
        if (!$user->canManage()) {
            throw new CaisseException('Seule la tête de pont peut annuler une opération.');
        }
        $this->assertTdpAccess($user, (int) $op->tete_de_pont_id);
        $motif = trim($motif);
        if (mb_strlen($motif) < 3) {
            throw new CaisseException("Indiquez le motif d'annulation.");
        }

        return DB::transaction(function () use ($user, $op, $motif) {
            $s = $this->lockSession((int) $op->session_caisse_id);
            $this->assertSessionEditable($s);
            $op->refresh();
            if ($op->statut === 'annulee') {
                throw new CaisseException('Cette opération est déjà annulée.');
            }
            if ($op->statut === 'validee') {
                $this->assertRemovalKeepsPositive($s, $op);
            }
            $op->update(['statut' => 'annulee', 'motif_annulation' => $motif, 'validated_by' => $user->id, 'validated_at' => now()]);
            AuditLog::record($user, 'operation.cancel', 'operation', $op->id, $this->opSummary($op) . " — Motif : {$motif}", [], (int) $op->tete_de_pont_id);
            return $op;
        });
    }

    public function deleteOperation(User $user, Operation $op): void
    {
        $this->assertTdpAccess($user, (int) $op->tete_de_pont_id);

        DB::transaction(function () use ($user, $op) {
            $s = $this->lockSession((int) $op->session_caisse_id);
            $this->assertSessionEditable($s);
            $op->refresh();
            if ($user->isAgent() && $op->statut !== 'en_attente') {
                throw new CaisseException('Impossible de supprimer une opération déjà traitée.');
            }
            if ($op->statut === 'validee') {
                $this->assertRemovalKeepsPositive($s, $op);
            }
            $summary = $this->opSummary($op);
            $op->delete();
            AuditLog::record($user, 'operation.delete', 'operation', $op->id, "Suppression : {$summary}", [], (int) $op->tete_de_pont_id);
        });
    }

    /* ==================== Utilitaires ==================== */

    public function opSummary(Operation $op): string
    {
        return Caisse::fullLabel($op->type_op, $op->reglement) . ' · ' . $op->target() . ' · ' . Caisse::formatF($op->montant) . " [{$op->statut}]";
    }

    /**
     * Valide et normalise les champs d'une opération.
     */
    private function cleanOperationData(array $d): array
    {
        $type = (string) ($d['type_op'] ?? '');
        $reglement = (string) ($d['reglement'] ?? '');
        if (!Caisse::isValidCombination($type, $reglement)) {
            throw new CaisseException("Type d'opération invalide.");
        }
        $montant = Caisse::parseMontant($d['montant'] ?? null);
        if ($montant === null || $montant <= 0) {
            throw new CaisseException('Montant invalide : saisissez un montant supérieur à 0.');
        }
        if ($montant > 1_000_000_000) {
            throw new CaisseException('Montant trop élevé : vérifiez la saisie.');
        }

        $pdv = Caisse::digits($d['pdv_numero'] ?? '', 20);
        if (Caisse::needsPdv($type)) {
            if (strlen($pdv) !== 8) {
                throw new CaisseException('Le numéro du PDV doit contenir exactement 8 chiffres.');
            }
            $tdpWithNumber = TeteDePont::where('numero', $pdv)->first();
            if ($tdpWithNumber) {
                throw new CaisseException("Le numéro {$pdv} est celui de la tête de pont « {$tdpWithNumber->nom} » : utilisez « Envoi d'UV » ou « Réception d'UV ».");
            }
        } else {
            $pdv = '';
        }

        $heure = trim((string) ($d['heure'] ?? ''));
        if ($heure !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $heure)) {
            throw new CaisseException('Heure invalide (format HH:MM).');
        }

        $tile = Caisse::TILES[Caisse::tileKey($type, $reglement)];
        $compte = Caisse::needsPdv($type) ? '' : trim((string) ($d['compte_libelle'] ?? ''));
        if (!Caisse::needsPdv($type) && $compte === '') {
            $compte = $tile['default_compte'] ?? '';
        }

        return [
            'type_op'        => $type,
            'reglement'      => $reglement,
            'montant'        => $montant,
            'pdv_numero'     => $pdv !== '' ? $pdv : null,
            'compte_libelle' => mb_substr($compte, 0, 160),
            'heure'          => $heure,
            'reference_op'   => mb_substr(trim((string) ($d['reference_op'] ?? '')), 0, 120),
            'commentaire'    => mb_substr(trim((string) ($d['commentaire'] ?? '')), 0, 1000) ?: null,
        ];
    }
}
