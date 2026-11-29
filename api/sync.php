<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

const VALID_TYPE_OPS = [
    'achat_uv',
    'retour_uv',
    'reglement_especes',
    'annulation_uv',
    'appro_uv',
    'envoi_uv',
    'depot_caisse',
    'apport_caisse',
];

const VALID_REGLEMENTS = [
    'especes',
    'credit',
    'reglement_dette',
    'banque',
    'aucun',
];

const VALID_OP_STATUTS = [
    'en_attente',
    'validee',
    'annulee',
];

const VALID_REC_CATEGORIES = [
    'retour_non_confirme',
    'ecart_montant',
    'erreur_numero_pdv',
    'doublon',
    'transfert_tdp',
    'autre',
];

const VALID_REC_STATUTS = [
    'ouverte',
    'en_cours',
    'resolue',
    'rejetee',
];

function sanitize_iso_timestamp(mixed $value): string
{
    if (!is_string($value) || trim($value) === '') {
        return iso_utc_now();
    }
    try {
        $dt = new DateTimeImmutable($value);
        return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    } catch (Throwable) {
        return iso_utc_now();
    }
}

/**
 * Compare deux horodatages à la milliseconde près (formats ISO / PostgreSQL).
 */
function same_instant(mixed $a, mixed $b): bool
{
    if (!is_string($a) || !is_string($b) || trim($a) === '' || trim($b) === '') {
        return false;
    }
    try {
        $utc = new DateTimeZone('UTC');
        return (new DateTimeImmutable($a))->setTimezone($utc)->format('Y-m-d H:i:s.v')
            === (new DateTimeImmutable($b))->setTimezone($utc)->format('Y-m-d H:i:s.v');
    } catch (Throwable) {
        return false;
    }
}

/**
 * Retourne le libellé d'une session si elle est fermée, sinon null.
 */
function closed_session_label(PDO $pdo, mixed $sessionId): ?string
{
    if (!is_string($sessionId) || $sessionId === '') {
        return null;
    }
    $st = $pdo->prepare('SELECT libelle, journee, statut FROM sessions WHERE id = :id LIMIT 1');
    $st->execute([':id' => $sessionId]);
    $row = $st->fetch();
    if ($row && $row['statut'] === 'fermee') {
        return trim((string) $row['libelle']) . ' du ' . substr((string) $row['journee'], 0, 10);
    }
    return null;
}

/**
 * Verrou des sessions fermées : une opération rattachée à une session fermée
 * ne peut plus être modifiée, annulée ni supprimée, et aucune opération
 * ne peut être ajoutée dans une session fermée.
 *
 * Retourne true si la mutation est un renvoi déjà appliqué (à ignorer sans erreur).
 */
function guard_operation_lock(PDO $pdo, string $opId, ?string $targetSessionId, string $updatedAt): bool
{
    $st = $pdo->prepare('SELECT session_id, updated_at FROM operations WHERE id = :id LIMIT 1');
    $st->execute([':id' => $opId]);
    $existing = $st->fetch();

    if ($existing && same_instant((string) $existing['updated_at'], $updatedAt)) {
        return true;
    }

    if ($existing) {
        $lbl = closed_session_label($pdo, $existing['session_id'] ?? null);
        if ($lbl !== null) {
            throw new RuntimeException(
                "Opération verrouillée : la {$lbl} est fermée. Saisissez une opération de correction dans la session ouverte."
            );
        }
    }

    $lbl = closed_session_label($pdo, $targetSessionId);
    if ($lbl !== null) {
        throw new RuntimeException("La {$lbl} est fermée : impossible d'y enregistrer une opération.");
    }

    return false;
}

/**
 * Version serveur actuelle d'une opération ou d'une session (null si inexistante
 * ou hors du périmètre de l'utilisateur). Utilisée pour annuler côté client
 * une modification refusée.
 */
function fetch_entity_snapshot(PDO $pdo, string $entity, array $payload, array $user): ?array
{
    $id = clean_str($payload['id'] ?? '', 64);
    if ($id === '' || !in_array($entity, ['operation', 'session'], true)) {
        return null;
    }
    try {
        $table = $entity === 'operation' ? 'operations' : 'sessions';
        $st = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id LIMIT 1");
        $st->execute([':id' => $id]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        $scopedTdp = user_scoped_tdp_id($user);
        if ($scopedTdp !== null && (string) $row['tete_de_pont_id'] !== $scopedTdp) {
            return null;
        }
        unset($row['server_updated_at'], $row['created_by'], $row['updated_by'], $row['validated_by'], $row['opened_by'], $row['closed_by']);
        $row['journee'] = substr((string) $row['journee'], 0, 10);
        $intCols = $entity === 'operation'
            ? ['montant']
            : ['numero', 'solde_ouv_especes', 'solde_ouv_uv', 'solde_ferm_especes', 'solde_ferm_uv',
               'theorique_especes', 'theorique_uv', 'ecart_especes', 'ecart_uv',
               'report_ref_especes', 'report_ref_uv', 'ecart_report_especes', 'ecart_report_uv'];
        foreach ($intCols as $c) {
            if (array_key_exists($c, $row) && $row[$c] !== null) {
                $row[$c] = (int) $row[$c];
            }
        }
        if ($entity === 'operation') {
            $row['statut'] = !empty($row['statut']) ? (string) $row['statut'] : 'validee';
            $row['pdv_numero'] = (string) ($row['pdv_numero'] ?? '');
        }
        return $row;
    } catch (Throwable) {
        return null;
    }
}

function handle_sync(): never
{
    $user = require_auth();
    $body = read_json_body();
    $lastSyncAt = isset($body['last_sync_at']) && is_string($body['last_sync_at']) && trim($body['last_sync_at']) !== ''
        ? sanitize_iso_timestamp($body['last_sync_at'])
        : null;
    $mutations = is_array($body['mutations'] ?? null) ? $body['mutations'] : [];

    $pdo = db();
    $appliedSeqs = [];
    $rejected = [];

    $pdo->beginTransaction();
    try {
        $serverTime = iso_utc_now();

        foreach ($mutations as $mut) {
            if (!is_array($mut)) {
                continue;
            }
            $seq = $mut['seq'] ?? null;
            $entity = (string) ($mut['entity'] ?? '');
            $action = (string) ($mut['action'] ?? 'upsert');
            $payload = is_array($mut['payload'] ?? null) ? $mut['payload'] : [];

            // Point de sauvegarde par mutation : une mutation refusée (ou une erreur SQL)
            // est annulée seule, sans invalider le reste de la transaction.
            $pdo->exec('SAVEPOINT sync_mutation');
            try {
                if ($user['role'] === 'consulter') {
                    throw new RuntimeException('Profil Consultation (lecture seule) : modification non autorisée.');
                }
                if ($entity === 'session') {
                    if ($user['role'] === 'agent_saisie') {
                        throw new RuntimeException('Un agent de saisie ne peut pas ouvrir ou fermer une session.');
                    }
                    apply_session_mutation($pdo, $user, $payload, $serverTime);
                } elseif ($entity === 'operation') {
                    apply_operation_mutation($pdo, $user, $action, $payload, $serverTime);
                } elseif ($entity === 'cloture') {
                    if ($user['role'] === 'agent_saisie') {
                        throw new RuntimeException('Accès refusé à la clôture pour un agent de saisie.');
                    }
                    apply_cloture_mutation($pdo, $user, $payload, $serverTime);
                } elseif ($entity === 'reclamation') {
                    if ($user['role'] === 'agent_saisie') {
                        throw new RuntimeException('Accès réservé à la tête de pont et aux administrateurs.');
                    }
                    apply_reclamation_mutation($pdo, $user, $payload, $serverTime);
                } elseif ($entity === 'pdv') {
                    apply_pdv_mutation($pdo, $user, $payload, $serverTime);
                } elseif ($entity === 'tete_de_pont') {
                    if ($user['role'] !== 'admin') {
                        throw new RuntimeException('Seul un administrateur peut modifier les têtes de pont.');
                    }
                    apply_tdp_mutation($pdo, $user, $payload, $serverTime);
                } else {
                    throw new RuntimeException('Entité de synchronisation inconnue : ' . $entity);
                }
                $pdo->exec('RELEASE SAVEPOINT sync_mutation');
                if ($seq !== null) {
                    $appliedSeqs[] = $seq;
                }
            } catch (Throwable $e) {
                $pdo->exec('ROLLBACK TO SAVEPOINT sync_mutation');
                $pdo->exec('RELEASE SAVEPOINT sync_mutation');
                $rejected[] = [
                    'seq'    => $seq,
                    'entity' => $entity,
                    'entity_id' => (string) ($payload['id'] ?? ($payload['numero'] ?? '')),
                    'error'  => ($e instanceof RuntimeException || app_config()['debug'])
                        ? $e->getMessage()
                        : 'Erreur serveur lors de l’enregistrement de cette modification.',
                    // Version officielle actuelle (si l'élément existe déjà) : le client la rétablit.
                    'server_version' => fetch_entity_snapshot($pdo, $entity, $payload, $user),
                ];
            }
        }

        $changes = fetch_sync_changes($pdo, $lastSyncAt, $user);

        $pdo->commit();

        json_response([
            'ok'           => true,
            'server_time'  => $serverTime,
            'applied_seqs' => $appliedSeqs,
            'rejected'     => $rejected,
            'changes'      => $changes,
            'user'         => $user,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = app_config()['debug'] ? $e->getMessage() : 'Erreur serveur durant la synchronisation.';
        json_error($msg, 500, 'SYNC_ERROR');
    }
}

function apply_operation_mutation(PDO $pdo, array $user, string $action, array $p, string $serverTime): void
{
    $id = clean_str($p['id'] ?? '', 64);
    if ($id === '' || !preg_match('/^[A-Za-z0-9\-_]{6,64}$/', $id)) {
        throw new RuntimeException('Identifiant opération invalide.');
    }

    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? null);

    $scopedTdp = user_scoped_tdp_id($user);

    if ($action === 'delete') {
        if ($scopedTdp !== null) {
            $stmtOwn = $pdo->prepare('SELECT tete_de_pont_id, statut FROM operations WHERE id = :id LIMIT 1');
            $stmtOwn->execute([':id' => $id]);
            $existing = $stmtOwn->fetch();
            if ($existing && (string) $existing['tete_de_pont_id'] !== $scopedTdp) {
                throw new RuntimeException('Accès refusé : cette opération appartient à une autre tête de pont.');
            }
            if ($user['role'] === 'agent_saisie' && $existing && ($existing['statut'] ?? '') === 'validee') {
                throw new RuntimeException('Impossible de supprimer une opération déjà validée.');
            }
        }
        if (guard_operation_lock($pdo, $id, null, $updatedAt)) {
            return;
        }
        $deletedAt = sanitize_iso_timestamp($p['deleted_at'] ?? null);
        $stmt = $pdo->prepare(
            'UPDATE operations
             SET deleted_at = :del,
                 updated_by = :uid,
                 updated_at = :upd,
                 server_updated_at = :srv
             WHERE id = :id
               AND updated_at <= :upd'
        );
        $stmt->execute([
            ':del' => $deletedAt,
            ':uid' => $user['id'],
            ':upd' => $updatedAt,
            ':srv' => $serverTime,
            ':id'  => $id,
        ]);
        audit_log($pdo, $user, 'operation.delete', 'operation', $id, "Suppression opération {$id}");
        return;
    }

    $journee = valid_iso_date($p['journee'] ?? null);
    if ($journee === null) {
        throw new RuntimeException('Date de journée invalide.');
    }

    $tdpId = clean_str($p['tete_de_pont_id'] ?? '', 64);
    if ($tdpId === '') {
        throw new RuntimeException('Tête de pont requise.');
    }

    if ($scopedTdp !== null) {
        if ($scopedTdp === '__UNASSIGNED__') {
            throw new RuntimeException("Votre compte n'est affecté à aucune tête de pont. Contactez l'administrateur.");
        }
        if ($tdpId !== $scopedTdp) {
            throw new RuntimeException('Accès refusé : vous ne pouvez agir que sur votre propre tête de pont.');
        }
    }

    $typeOp = (string) ($p['type_op'] ?? '');
    if (!in_array($typeOp, VALID_TYPE_OPS, true)) {
        throw new RuntimeException('Type d’opération invalide.');
    }

    $reglement = (string) ($p['reglement'] ?? 'especes');
    if (!in_array($reglement, VALID_REGLEMENTS, true)) {
        throw new RuntimeException('Mode de règlement invalide.');
    }

    $montant = clean_int($p['montant'] ?? 0, false);
    if ($montant < 0) {
        throw new RuntimeException('Montant négatif interdit.');
    }

    $heure = clean_str($p['heure'] ?? '', 8);
    if ($heure !== '' && !preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $heure)) {
        $heure = '';
    }

    $pdvRaw = clean_str($p['pdv_numero'] ?? '', 40);
    $pdvDigits = preg_replace('/\D/', '', $pdvRaw) ?? '';
    if ($pdvRaw !== '' && !preg_match('/^\d{8}$/', $pdvDigits)) {
        throw new RuntimeException('Le numéro du PDV doit contenir exactement 8 chiffres.');
    }
    $pdvParam = $pdvDigits !== '' ? $pdvDigits : null;
    $sessionId = clean_str($p['session_id'] ?? '', 64);
    $sessionParam = $sessionId !== '' ? $sessionId : null;
    $compteLibelle = clean_str($p['compte_libelle'] ?? '', 160);
    $referenceOp = clean_str($p['reference_op'] ?? '', 120);
    $commentaire = clean_str($p['commentaire'] ?? '', 1000);
    $deletedAt = !empty($p['deleted_at']) ? sanitize_iso_timestamp($p['deleted_at']) : null;

    if (guard_operation_lock($pdo, $id, $sessionParam, $updatedAt)) {
        return;
    }

    $reqStatut = (string) ($p['statut'] ?? ($user['role'] === 'agent_saisie' ? 'en_attente' : 'validee'));
    if (!in_array($reqStatut, VALID_OP_STATUTS, true)) {
        $reqStatut = 'en_attente';
    }
    if ($user['role'] === 'agent_saisie') {
        // Un agent de saisie ne peut jamais valider lui-même ni modifier une opération déjà validée
        $stmtChk = $pdo->prepare('SELECT statut FROM operations WHERE id = :id LIMIT 1');
        $stmtChk->execute([':id' => $id]);
        $existingStatut = $stmtChk->fetchColumn();
        if ($existingStatut === 'validee') {
            throw new RuntimeException('Opération déjà validée par la tête de pont : modification impossible.');
        }
        $statut = 'en_attente';
    } else {
        $statut = $reqStatut;
    }

    $createdByName = clean_str($p['created_by_name'] ?? $user['nom'], 120);
    $validatedBy = ($statut === 'validee' || $statut === 'annulee') ? $user['id'] : null;
    $validatedByName = clean_str(
        $p['validated_by_name'] ?? (($statut === 'validee' || $statut === 'annulee') ? $user['nom'] : ''),
        120
    );
    $validatedAt = ($statut === 'validee' || $statut === 'annulee')
        ? sanitize_iso_timestamp($p['validated_at'] ?? $serverTime)
        : null;

    // Vérifie les soldes d'ouverture et la disponibilité :
    // - lors de la validation (statut = validee)
    // - OU lors d'une saisie par agent_saisie (sa tête de pont doit avoir un solde ouvert et suffisant)
    if ($deletedAt === null && ($statut === 'validee' || $user['role'] === 'agent_saisie')) {
        $effectiveSessionId = $sessionParam;
        if ($effectiveSessionId === null) {
            $stmtOpenSes = $pdo->prepare(
                "SELECT id FROM sessions
                 WHERE journee = :j AND tete_de_pont_id = :tdp AND statut = 'ouverte'
                 ORDER BY numero DESC LIMIT 1"
            );
            $stmtOpenSes->execute([':j' => $journee, ':tdp' => $tdpId]);
            $foundSid = $stmtOpenSes->fetchColumn();
            if ($foundSid !== false) {
                $effectiveSessionId = (string) $foundSid;
            }
        }
        validate_operation_balances(
            $pdo,
            $journee,
            $tdpId,
            $effectiveSessionId,
            $id,
            $typeOp,
            $reglement,
            $montant,
            $user['role'] === 'agent_saisie'
        );
    }

    if ($pdvParam !== null) {
        $insPdv = $pdo->prepare(
            'INSERT INTO pdvs (numero, responsable, actif, created_at, updated_at, server_updated_at)
             VALUES (:num, \'\', :actif, :srv, :srv, :srv)
             ON CONFLICT (numero) DO NOTHING'
        );
        $insPdv->execute([':num' => $pdvParam, ':actif' => db_bool(true), ':srv' => $serverTime]);
    }

    $stmt = $pdo->prepare(
        'INSERT INTO operations (
            id, journee, tete_de_pont_id, session_id, heure, type_op, reglement,
            pdv_numero, compte_libelle, montant, reference_op, commentaire, statut,
            created_by, created_by_name, updated_by, validated_by, validated_by_name, validated_at,
            deleted_at, created_at, updated_at, server_updated_at
        ) VALUES (
            :id, :journee, :tdp, :sid, :heure, :type_op, :reglement,
            :pdv, :compte, :montant, :ref, :comm, :statut,
            :uid, :cbn, :uid, :vby, :vbn, :vat,
            :del, :upd, :upd, :srv
        )
        ON CONFLICT (id) DO UPDATE SET
            journee           = EXCLUDED.journee,
            tete_de_pont_id   = EXCLUDED.tete_de_pont_id,
            session_id        = COALESCE(EXCLUDED.session_id, operations.session_id),
            heure             = EXCLUDED.heure,
            type_op           = EXCLUDED.type_op,
            reglement         = EXCLUDED.reglement,
            pdv_numero        = EXCLUDED.pdv_numero,
            compte_libelle    = EXCLUDED.compte_libelle,
            montant           = EXCLUDED.montant,
            reference_op      = EXCLUDED.reference_op,
            commentaire       = EXCLUDED.commentaire,
            statut            = EXCLUDED.statut,
            updated_by        = EXCLUDED.updated_by,
            validated_by      = EXCLUDED.validated_by,
            validated_by_name = EXCLUDED.validated_by_name,
            validated_at      = EXCLUDED.validated_at,
            deleted_at        = EXCLUDED.deleted_at,
            updated_at        = EXCLUDED.updated_at,
            server_updated_at = EXCLUDED.server_updated_at
        WHERE operations.updated_at <= EXCLUDED.updated_at'
    );

    $stmt->execute([
        ':id'        => $id,
        ':journee'   => $journee,
        ':tdp'       => $tdpId,
        ':sid'       => $sessionParam,
        ':heure'     => $heure,
        ':type_op'   => $typeOp,
        ':reglement' => $reglement,
        ':pdv'       => $pdvParam,
        ':compte'    => $compteLibelle,
        ':montant'   => $montant,
        ':ref'       => $referenceOp,
        ':comm'      => $commentaire,
        ':statut'    => $statut,
        ':uid'       => $user['id'],
        ':cbn'       => $createdByName,
        ':vby'       => $validatedBy,
        ':vbn'       => $validatedByName,
        ':vat'       => $validatedAt,
        ':del'       => $deletedAt,
        ':upd'       => $updatedAt,
        ':srv'       => $serverTime,
    ]);

    $opAction = $statut === 'annulee'
        ? 'operation.cancel'
        : ($statut === 'validee' ? 'operation.validate' : 'operation.create');
    $targetLbl = $pdvParam ? "PDV {$pdvParam}" : ($compteLibelle ?: 'Compte');
    audit_log(
        $pdo,
        $user,
        $opAction,
        'operation',
        $id,
        "{$typeOp} ({$reglement}) · {$targetLbl} · " . number_format($montant, 0, ',', ' ') . " F [{$statut}]"
            . ($statut === 'annulee' && $commentaire !== '' ? " — {$commentaire}" : ''),
        ['journee' => $journee, 'type_op' => $typeOp, 'reglement' => $reglement, 'pdv' => $pdvParam, 'montant' => $montant, 'statut' => $statut, 'commentaire' => $commentaire],
        $tdpId
    );
}

function operation_deltas(string $typeOp, string $reglement, int $montant): array
{
    $m = max(0, $montant);
    $caisse = 0;
    $uv = 0;
    switch ($typeOp) {
        case 'achat_uv':
            $uv = -$m;
            if ($reglement === 'especes') {
                $caisse = $m;
            }
            break;
        case 'retour_uv':
            $uv = $m;
            if ($reglement === 'especes') {
                $caisse = -$m;
            }
            break;
        case 'reglement_especes':
            $caisse = $m;
            break;
        case 'annulation_uv':
            $uv = $m;
            break;
        case 'appro_uv':
            $uv = $m;
            if ($reglement === 'especes') {
                $caisse = -$m;
            }
            break;
        case 'envoi_uv':
            $uv = -$m;
            break;
        case 'depot_caisse':
            $caisse = -$m;
            break;
        case 'apport_caisse':
            $caisse = $m;
            break;
    }
    return [$caisse, $uv];
}

function validate_operation_balances(
    PDO $pdo,
    string $journee,
    string $tdpId,
    ?string $sessionId,
    string $opId,
    string $typeOp,
    string $reglement,
    int $montant,
    bool $includePending = false
): void {
    $caisse = null;
    $uv = null;
    $statutClause = $includePending
        ? "COALESCE(statut, 'validee') IN ('validee', 'en_attente')"
        : "COALESCE(statut, 'validee') = 'validee'";

    if ($sessionId !== null) {
        $stmtS = $pdo->prepare(
            'SELECT solde_ouv_especes, solde_ouv_uv, statut
             FROM sessions
             WHERE id = :sid
             LIMIT 1'
        );
        $stmtS->execute([':sid' => $sessionId]);
        $sess = $stmtS->fetch();
        if (!$sess) {
            throw new RuntimeException('Session introuvable.');
        }
        $caisse = (int) $sess['solde_ouv_especes'];
        $uv = (int) $sess['solde_ouv_uv'];

        $stmtOps = $pdo->prepare(
            "SELECT type_op, reglement, montant
             FROM operations
             WHERE journee = :j
               AND tete_de_pont_id = :tdp
               AND (session_id = :sid OR session_id IS NULL)
               AND deleted_at IS NULL
               AND {$statutClause}
               AND id <> :id"
        );
        $stmtOps->execute([':j' => $journee, ':tdp' => $tdpId, ':sid' => $sessionId, ':id' => $opId]);
        $existingOps = $stmtOps->fetchAll();
    } else {
        $stmtClosed = $pdo->prepare(
            "SELECT COUNT(*) FROM sessions WHERE journee = :j AND tete_de_pont_id = :tdp"
        );
        $stmtClosed->execute([':j' => $journee, ':tdp' => $tdpId]);
        if ((int) $stmtClosed->fetchColumn() > 0) {
            throw new RuntimeException('Aucune session ouverte sur cette tête de pont. Demandez à la tête de pont d’ouvrir une session.');
        }

        $stmtClo = $pdo->prepare(
            'SELECT fond_caisse, stock_uv_debut
             FROM clotures
             WHERE journee = :j AND tete_de_pont_id = :tdp
             LIMIT 1'
        );
        $stmtClo->execute([':j' => $journee, ':tdp' => $tdpId]);
        $clo = $stmtClo->fetch();

        if (!$clo || $clo['fond_caisse'] === null || $clo['stock_uv_debut'] === null) {
            throw new RuntimeException("La tête de pont n'a pas encore de solde d'ouverture pour cette journée.");
        }

        $caisse = (int) $clo['fond_caisse'];
        $uv = (int) $clo['stock_uv_debut'];

        $stmtOps = $pdo->prepare(
            "SELECT type_op, reglement, montant
             FROM operations
             WHERE journee = :j
               AND tete_de_pont_id = :tdp
               AND deleted_at IS NULL
               AND {$statutClause}
               AND id <> :id"
        );
        $stmtOps->execute([':j' => $journee, ':tdp' => $tdpId, ':id' => $opId]);
        $existingOps = $stmtOps->fetchAll();
    }

    foreach ($existingOps as $row) {
        [$dc, $du] = operation_deltas((string) $row['type_op'], (string) $row['reglement'], (int) $row['montant']);
        $caisse += $dc;
        $uv += $du;
    }

    [$nextCaisseDelta, $nextUvDelta] = operation_deltas($typeOp, $reglement, $montant);

    if ($nextUvDelta < 0 && ($uv + $nextUvDelta) < 0) {
        throw new RuntimeException("Stock d'UV insuffisant sur la tête de pont (disponible : {$uv} F, demandé : " . (-$nextUvDelta) . ' F).');
    }
    if ($nextCaisseDelta < 0 && ($caisse + $nextCaisseDelta) < 0) {
        throw new RuntimeException("Solde caisse (espèces) insuffisant sur la tête de pont (disponible : {$caisse} F, demandé : " . (-$nextCaisseDelta) . ' F).');
    }
}

function apply_session_mutation(PDO $pdo, array $user, array $p, string $serverTime): void
{
    $id = clean_str($p['id'] ?? '', 64);
    if ($id === '' || !preg_match('/^[A-Za-z0-9\-_]{6,64}$/', $id)) {
        throw new RuntimeException('Identifiant de session invalide.');
    }

    $journee = valid_iso_date($p['journee'] ?? null);
    $tdpId = clean_str($p['tete_de_pont_id'] ?? '', 64);
    if ($journee === null || $tdpId === '') {
        throw new RuntimeException('Journée et tête de pont requises pour la session.');
    }
    $scopedTdp = user_scoped_tdp_id($user);
    if ($scopedTdp !== null && $tdpId !== $scopedTdp) {
        throw new RuntimeException('Accès refusé : vous ne pouvez gérer que les sessions de votre tête de pont.');
    }

    $numero = max(1, (int) clean_int($p['numero'] ?? 1, false));
    $libelle = clean_str($p['libelle'] ?? "Session #{$numero}", 120);
    $statut = ($p['statut'] ?? 'ouverte') === 'fermee' ? 'fermee' : 'ouverte';
    $openedAt = sanitize_iso_timestamp($p['opened_at'] ?? null);
    $closedAt = !empty($p['closed_at']) ? sanitize_iso_timestamp($p['closed_at']) : null;
    $openedByName = clean_str($p['opened_by_name'] ?? $user['nom'], 120);
    $closedByName = clean_str($p['closed_by_name'] ?? ($statut === 'fermee' ? $user['nom'] : ''), 120);

    $ouvEsp = max(0, (int) clean_int($p['solde_ouv_especes'] ?? 0, false));
    $ouvUv = max(0, (int) clean_int($p['solde_ouv_uv'] ?? 0, false));
    $fermEsp = clean_int($p['solde_ferm_especes'] ?? null, true);
    $fermUv = clean_int($p['solde_ferm_uv'] ?? null, true);
    $theoEsp = clean_int($p['theorique_especes'] ?? null, true);
    $theoUv = clean_int($p['theorique_uv'] ?? null, true);
    $ecartEsp = clean_int($p['ecart_especes'] ?? null, true);
    $ecartUv = clean_int($p['ecart_uv'] ?? null, true);
    $note = clean_str($p['note'] ?? '', 1000);
    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? null);
    $motifReport = clean_str($p['motif_report'] ?? '', 1000);

    // Une session fermée est définitive : ni modification, ni réouverture.
    $stEx = $pdo->prepare('SELECT statut, updated_at FROM sessions WHERE id = :id LIMIT 1');
    $stEx->execute([':id' => $id]);
    $existingSes = $stEx->fetch();
    if ($existingSes) {
        if (same_instant((string) $existingSes['updated_at'], $updatedAt)) {
            return; // renvoi d'une mutation déjà appliquée
        }
        if ($existingSes['statut'] === 'fermee') {
            throw new RuntimeException('Cette session est déjà fermée : elle ne peut plus être modifiée ni rouverte.');
        }
    } else {
        // Règle : une seule session par jour et par tête de pont.
        $stDay = $pdo->prepare(
            'SELECT libelle, statut FROM sessions WHERE journee = :j AND tete_de_pont_id = :tdp AND id <> :id LIMIT 1'
        );
        $stDay->execute([':j' => $journee, ':tdp' => $tdpId, ':id' => $id]);
        $other = $stDay->fetch();
        if ($other) {
            throw new RuntimeException(
                "Une seule session par jour : la journée du {$journee} a déjà une session ("
                . ($other['statut'] === 'fermee' ? 'clôturée' : 'ouverte') . ').'
            );
        }
    }

    // Clôture refusée tant que des opérations de la journée attendent une validation.
    if ($statut === 'fermee') {
        $stPend = $pdo->prepare(
            "SELECT COUNT(*) FROM operations
             WHERE journee = :j AND tete_de_pont_id = :tdp AND deleted_at IS NULL AND statut = 'en_attente'"
        );
        $stPend->execute([':j' => $journee, ':tdp' => $tdpId]);
        $nPend = (int) $stPend->fetchColumn();
        if ($nPend > 0) {
            throw new RuntimeException(
                "Clôture impossible : {$nPend} opération(s) en attente de validation sur la journée du {$journee}."
            );
        }
    }

    // Écart de report (calculé par le serveur à la création) :
    // solde d'ouverture − solde de fermeture compté de la session précédente.
    $prevId = null;
    $refEsp = null;
    $refUv = null;
    $ecartRepEsp = null;
    $ecartRepUv = null;
    if (!$existingSes) {
        $stPrev = $pdo->prepare(
            "SELECT id, solde_ferm_especes, solde_ferm_uv
             FROM sessions
             WHERE tete_de_pont_id = :tdp
               AND statut = 'fermee'
               AND id <> :id
               AND (journee < :j1 OR (journee = :j2 AND numero < :num))
             ORDER BY journee DESC, numero DESC, closed_at DESC
             LIMIT 1"
        );
        $stPrev->execute([':tdp' => $tdpId, ':id' => $id, ':j1' => $journee, ':j2' => $journee, ':num' => $numero]);
        $prev = $stPrev->fetch();
        if ($prev) {
            $prevId = (string) $prev['id'];
            if ($prev['solde_ferm_especes'] !== null) {
                $refEsp = (int) $prev['solde_ferm_especes'];
                $ecartRepEsp = $ouvEsp - $refEsp;
            }
            if ($prev['solde_ferm_uv'] !== null) {
                $refUv = (int) $prev['solde_ferm_uv'];
                $ecartRepUv = $ouvUv - $refUv;
            }
        }
    }

    $stmt = $pdo->prepare(
        'INSERT INTO sessions (
            id, journee, tete_de_pont_id, numero, libelle, statut,
            opened_at, closed_at, opened_by, opened_by_name, closed_by, closed_by_name,
            solde_ouv_especes, solde_ouv_uv, solde_ferm_especes, solde_ferm_uv,
            theorique_especes, theorique_uv, ecart_especes, ecart_uv,
            previous_session_id, report_ref_especes, report_ref_uv,
            ecart_report_especes, ecart_report_uv, motif_report,
            note, updated_at, server_updated_at
        ) VALUES (
            :id, :journee, :tdp, :num, :lib, :statut,
            :oat, :cat, :oby, :obn, :cby, :cbn,
            :oe, :ou, :fe, :fu,
            :te, :tu, :ee, :eu,
            :prev, :rre, :rru,
            :ere, :eru, :mrep,
            :note, :upd, :srv
        )
        ON CONFLICT (id) DO UPDATE SET
            libelle            = EXCLUDED.libelle,
            statut             = EXCLUDED.statut,
            closed_at          = EXCLUDED.closed_at,
            closed_by          = EXCLUDED.closed_by,
            closed_by_name     = EXCLUDED.closed_by_name,
            solde_ferm_especes = EXCLUDED.solde_ferm_especes,
            solde_ferm_uv      = EXCLUDED.solde_ferm_uv,
            theorique_especes  = EXCLUDED.theorique_especes,
            theorique_uv       = EXCLUDED.theorique_uv,
            ecart_especes      = EXCLUDED.ecart_especes,
            ecart_uv           = EXCLUDED.ecart_uv,
            note               = EXCLUDED.note,
            updated_at         = EXCLUDED.updated_at,
            server_updated_at  = EXCLUDED.server_updated_at
        WHERE sessions.updated_at <= EXCLUDED.updated_at'
    );

    $stmt->execute([
        ':id'      => $id,
        ':journee' => $journee,
        ':tdp'     => $tdpId,
        ':num'     => $numero,
        ':lib'     => $libelle,
        ':statut'  => $statut,
        ':oat'     => $openedAt,
        ':cat'     => $closedAt,
        ':oby'     => $user['id'],
        ':obn'     => $openedByName,
        ':cby'     => $statut === 'fermee' ? $user['id'] : null,
        ':cbn'     => $closedByName,
        ':oe'      => $ouvEsp,
        ':ou'      => $ouvUv,
        ':fe'      => $fermEsp,
        ':fu'      => $fermUv,
        ':te'      => $theoEsp,
        ':tu'      => $theoUv,
        ':ee'      => $ecartEsp,
        ':eu'      => $ecartUv,
        ':prev'    => $prevId,
        ':rre'     => $refEsp,
        ':rru'     => $refUv,
        ':ere'     => $ecartRepEsp,
        ':eru'     => $ecartRepUv,
        ':mrep'    => $motifReport,
        ':note'    => $note,
        ':upd'     => $updatedAt,
        ':srv'     => $serverTime,
    ]);

    $sesAction = $statut === 'fermee' ? 'session.close' : 'session.open';
    $sesSum = $statut === 'fermee'
        ? "Fermeture {$libelle} ({$journee}) · Ferm. Esp " . number_format((int) $fermEsp, 0, ',', ' ') . ' F / UV ' . number_format((int) $fermUv, 0, ',', ' ') . " F (Écarts Esp {$ecartEsp} F / UV {$ecartUv} F)"
        : "Ouverture {$libelle} ({$journee}) · Ouv. Esp " . number_format($ouvEsp, 0, ',', ' ') . ' F / UV ' . number_format($ouvUv, 0, ',', ' ') . ' F';
    if (($ecartRepEsp !== null && $ecartRepEsp !== 0) || ($ecartRepUv !== null && $ecartRepUv !== 0)) {
        $sesSum .= ' · ÉCART DE REPORT Esp ' . number_format((int) $ecartRepEsp, 0, ',', ' ')
            . ' F / UV ' . number_format((int) $ecartRepUv, 0, ',', ' ') . ' F'
            . ($motifReport !== '' ? " — Motif : {$motifReport}" : ' — SANS MOTIF');
    }
    audit_log($pdo, $user, $sesAction, 'session', $id, $sesSum, [
        'statut' => $statut, 'ouv_esp' => $ouvEsp, 'ouv_uv' => $ouvUv, 'ferm_esp' => $fermEsp, 'ferm_uv' => $fermUv,
        'previous_session_id' => $prevId, 'ecart_report_esp' => $ecartRepEsp, 'ecart_report_uv' => $ecartRepUv, 'motif_report' => $motifReport,
    ], $tdpId);
}

function apply_cloture_mutation(PDO $pdo, array $user, array $p, string $serverTime): void
{
    $journee = valid_iso_date($p['journee'] ?? null);
    $tdpId = clean_str($p['tete_de_pont_id'] ?? '', 64);
    if ($journee === null || $tdpId === '') {
        throw new RuntimeException('Journée et tête de pont requises pour la clôture.');
    }
    $scopedTdp = user_scoped_tdp_id($user);
    if ($scopedTdp !== null && $tdpId !== $scopedTdp) {
        throw new RuntimeException('Accès refusé : vous ne pouvez modifier que votre propre tête de pont.');
    }

    $id = $journee . '__' . $tdpId;
    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? null);

    $fondCaisse = clean_int($p['fond_caisse'] ?? null, true);
    $especesFermeture = clean_int($p['especes_fermeture'] ?? null, true);
    $stockUvDebut = clean_int($p['stock_uv_debut'] ?? null, true);
    $uvFermeture = clean_int($p['uv_fermeture'] ?? null, true);

    $stmt = $pdo->prepare(
        'INSERT INTO clotures (
            id, journee, tete_de_pont_id,
            fond_caisse, especes_fermeture, stock_uv_debut, uv_fermeture,
            updated_by, updated_at, server_updated_at
        ) VALUES (
            :id, :journee, :tdp,
            :fond, :esp_f, :uv_d, :uv_f,
            :uid, :upd, :srv
        )
        ON CONFLICT (journee, tete_de_pont_id) DO UPDATE SET
            fond_caisse       = EXCLUDED.fond_caisse,
            especes_fermeture = EXCLUDED.especes_fermeture,
            stock_uv_debut    = EXCLUDED.stock_uv_debut,
            uv_fermeture      = EXCLUDED.uv_fermeture,
            updated_by        = EXCLUDED.updated_by,
            updated_at        = EXCLUDED.updated_at,
            server_updated_at = EXCLUDED.server_updated_at
        WHERE clotures.updated_at <= EXCLUDED.updated_at'
    );

    $stmt->execute([
        ':id'      => $id,
        ':journee' => $journee,
        ':tdp'     => $tdpId,
        ':fond'    => $fondCaisse,
        ':esp_f'   => $especesFermeture,
        ':uv_d'    => $stockUvDebut,
        ':uv_f'    => $uvFermeture,
        ':uid'     => $user['id'],
        ':upd'     => $updatedAt,
        ':srv'     => $serverTime,
    ]);

    audit_log(
        $pdo,
        $user,
        'cloture.save',
        'cloture',
        $id,
        "Mise à jour arrêté {$journee} ({$tdpId})",
        ['fond_caisse' => $fondCaisse, 'stock_uv_debut' => $stockUvDebut, 'especes_fermeture' => $especesFermeture, 'uv_fermeture' => $uvFermeture],
        $tdpId
    );
}

function apply_pdv_mutation(PDO $pdo, array $user, array $p, string $serverTime): void
{
    $numero = preg_replace('/\D/', '', clean_str($p['numero'] ?? '', 40)) ?? '';
    if (!preg_match('/^\d{8}$/', $numero)) {
        throw new RuntimeException('Le numéro du PDV doit contenir exactement 8 chiffres.');
    }
    $responsable = clean_str($p['responsable'] ?? '', 160);
    $telephone = clean_str($p['telephone'] ?? '', 40);
    $notes = clean_str($p['notes'] ?? '', 1000);
    $actif = isset($p['actif']) ? (bool) $p['actif'] : true;
    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? null);

    $stmt = $pdo->prepare(
        'INSERT INTO pdvs (numero, responsable, telephone, notes, actif, created_at, updated_at, server_updated_at)
         VALUES (:num, :resp, :tel, :notes, :actif, :upd, :upd, :srv)
         ON CONFLICT (numero) DO UPDATE SET
            responsable       = EXCLUDED.responsable,
            telephone         = EXCLUDED.telephone,
            notes             = EXCLUDED.notes,
            actif             = EXCLUDED.actif,
            updated_at        = EXCLUDED.updated_at,
            server_updated_at = EXCLUDED.server_updated_at
         WHERE pdvs.updated_at <= EXCLUDED.updated_at'
    );
    $stmt->execute([
        ':num'   => $numero,
        ':resp'  => $responsable,
        ':tel'   => $telephone,
        ':notes' => $notes,
        ':actif' => db_bool($actif),
        ':upd'   => $updatedAt,
        ':srv'   => $serverTime,
    ]);

    audit_log($pdo, $user, 'pdv.save', 'pdv', $numero, "PDV {$numero}" . ($responsable !== '' ? " ({$responsable})" : ''), ['numero' => $numero, 'responsable' => $responsable]);
}

function apply_tdp_mutation(PDO $pdo, array $user, array $p, string $serverTime): void
{
    $id = clean_str($p['id'] ?? '', 64);
    $code = clean_str($p['code'] ?? '', 40);
    $nom = clean_str($p['nom'] ?? '', 120);
    $numero = preg_replace('/\D/', '', clean_str($p['numero'] ?? '', 16)) ?? '';
    if ($numero !== '' && !preg_match('/^\d{8}$/', $numero)) {
        throw new RuntimeException('Le numéro de la tête de pont doit contenir 8 chiffres (ou être laissé vide).');
    }
    $sheetName = clean_str($p['sheet_name'] ?? $code, 120);
    $actif = isset($p['actif']) ? (bool) $p['actif'] : true;
    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? null);

    if ($id === '' || $code === '' || $nom === '') {
        throw new RuntimeException('ID, code et nom de la tête de pont sont requis.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO tetes_de_pont (id, code, nom, numero, sheet_name, actif, created_at, updated_at, server_updated_at)
         VALUES (:id, :code, :nom, :num, :sheet, :actif, :upd, :upd, :srv)
         ON CONFLICT (id) DO UPDATE SET
            code              = EXCLUDED.code,
            nom               = EXCLUDED.nom,
            numero            = EXCLUDED.numero,
            sheet_name        = EXCLUDED.sheet_name,
            actif             = EXCLUDED.actif,
            updated_at        = EXCLUDED.updated_at,
            server_updated_at = EXCLUDED.server_updated_at
         WHERE tetes_de_pont.updated_at <= EXCLUDED.updated_at'
    );
    $stmt->execute([
        ':id'    => $id,
        ':code'  => $code,
        ':nom'   => $nom,
        ':num'   => $numero,
        ':sheet' => $sheetName,
        ':actif' => db_bool($actif),
        ':upd'   => $updatedAt,
        ':srv'   => $serverTime,
    ]);

    audit_log($pdo, $user, 'tdp.save', 'tete_de_pont', $id, "Tête de pont {$nom} ({$code}" . ($numero !== '' ? ", SIM {$numero}" : '') . ')', ['code' => $code, 'nom' => $nom, 'numero' => $numero], $id);
}

function apply_reclamation_mutation(PDO $pdo, array $user, array $p, string $serverTime): void
{
    $id = clean_str($p['id'] ?? '', 64);
    if ($id === '' || !preg_match('/^[A-Za-z0-9\-_]{6,64}$/', $id)) {
        throw new RuntimeException('Identifiant réclamation invalide.');
    }

    $journee = valid_iso_date($p['journee'] ?? null);
    $tdpId = clean_str($p['tete_de_pont_id'] ?? '', 64);
    if ($journee === null || $tdpId === '') {
        throw new RuntimeException('Journée et tête de pont requises pour la réclamation.');
    }
    $scopedTdp = user_scoped_tdp_id($user);
    if ($scopedTdp !== null && $tdpId !== $scopedTdp) {
        throw new RuntimeException('Accès refusé : vous ne pouvez gérer que les réclamations de votre tête de pont.');
    }

    $numeroDossier = clean_str($p['numero_dossier'] ?? ('REC-' . str_replace('-', '', $journee)), 40);
    $opId = clean_str($p['operation_id'] ?? '', 64);
    $opIdParam = $opId !== '' ? $opId : null;
    $pdvNum = preg_replace('/\D/', '', clean_str($p['pdv_numero'] ?? '', 40)) ?? '';
    $contactNom = clean_str($p['contact_nom'] ?? '', 160);
    $categorie = (string) ($p['categorie'] ?? 'retour_non_confirme');
    if (!in_array($categorie, VALID_REC_CATEGORIES, true)) {
        $categorie = 'autre';
    }
    $montantDeclare = (int) clean_int($p['montant_declare'] ?? 0, false);
    $montantOp = (int) clean_int($p['montant_operateur'] ?? 0, false);
    $ecart = isset($p['ecart']) && $p['ecart'] !== '' ? (int) clean_int($p['ecart'], false) : ($montantDeclare - $montantOp);
    $refOp = clean_str($p['reference_op'] ?? '', 120);
    $desc = clean_str($p['description'] ?? '', 2000);
    $statut = (string) ($p['statut'] ?? 'ouverte');
    if (!in_array($statut, VALID_REC_STATUTS, true)) {
        $statut = 'ouverte';
    }
    $resNote = clean_str($p['resolution_note'] ?? '', 2000);
    $createdByName = clean_str($p['created_by_name'] ?? $user['nom'], 120);
    $isClosed = ($statut === 'resolue' || $statut === 'rejetee');
    $resolvedBy = $isClosed ? $user['id'] : null;
    $resolvedByName = clean_str($p['resolved_by_name'] ?? ($isClosed ? $user['nom'] : ''), 120);
    $resolvedAt = $isClosed ? sanitize_iso_timestamp($p['resolved_at'] ?? $serverTime) : null;
    $createdAt = sanitize_iso_timestamp($p['created_at'] ?? $serverTime);
    $updatedAt = sanitize_iso_timestamp($p['updated_at'] ?? $serverTime);

    $stmt = $pdo->prepare(
        'INSERT INTO reclamations (
            id, numero_dossier, journee, tete_de_pont_id, operation_id,
            pdv_numero, contact_nom, categorie,
            montant_declare, montant_operateur, ecart, reference_op, description,
            statut, resolution_note,
            created_by, created_by_name, resolved_by, resolved_by_name, resolved_at,
            created_at, updated_at, server_updated_at
        ) VALUES (
            :id, :dos, :j, :tdp, :opid,
            :pdv, :contact, :cat,
            :mdec, :mop, :ecart, :ref, :desc,
            :statut, :rnote,
            :cby, :cbn, :rby, :rbn, :rat,
            :catime, :upd, :srv
        )
        ON CONFLICT (id) DO UPDATE SET
            pdv_numero        = EXCLUDED.pdv_numero,
            contact_nom       = EXCLUDED.contact_nom,
            categorie         = EXCLUDED.categorie,
            montant_declare   = EXCLUDED.montant_declare,
            montant_operateur = EXCLUDED.montant_operateur,
            ecart             = EXCLUDED.ecart,
            reference_op      = EXCLUDED.reference_op,
            description       = EXCLUDED.description,
            statut            = EXCLUDED.statut,
            resolution_note   = EXCLUDED.resolution_note,
            resolved_by       = EXCLUDED.resolved_by,
            resolved_by_name  = EXCLUDED.resolved_by_name,
            resolved_at       = EXCLUDED.resolved_at,
            updated_at        = EXCLUDED.updated_at,
            server_updated_at = EXCLUDED.server_updated_at
        WHERE reclamations.updated_at <= EXCLUDED.updated_at'
    );
    $stmt->execute([
        ':id'      => $id,
        ':dos'     => $numeroDossier,
        ':j'       => $journee,
        ':tdp'     => $tdpId,
        ':opid'    => $opIdParam,
        ':pdv'     => $pdvNum,
        ':contact' => $contactNom,
        ':cat'     => $categorie,
        ':mdec'    => $montantDeclare,
        ':mop'     => $montantOp,
        ':ecart'   => $ecart,
        ':ref'     => $refOp,
        ':desc'    => $desc,
        ':statut'  => $statut,
        ':rnote'   => $resNote,
        ':cby'     => $user['id'],
        ':cbn'     => $createdByName,
        ':rby'     => $resolvedBy,
        ':rbn'     => $resolvedByName,
        ':rat'     => $resolvedAt,
        ':catime'  => $createdAt,
        ':upd'     => $updatedAt,
        ':srv'     => $serverTime,
    ]);

    $recAct = $statut === 'resolue' ? 'reclamation.resolve' : 'reclamation.save';
    audit_log(
        $pdo,
        $user,
        $recAct,
        'reclamation',
        $id,
        "Réclamation {$numeroDossier} ({$categorie}) · PDV " . ($pdvNum ?: '—') . ' · Écart ' . number_format($ecart, 0, ',', ' ') . " F [{$statut}]",
        ['dossier' => $numeroDossier, 'categorie' => $categorie, 'pdv' => $pdvNum, 'ecart' => $ecart, 'statut' => $statut],
        $tdpId
    );
}

function fetch_sync_changes(PDO $pdo, ?string $since, array $user): array
{
    $scopedTdp = user_scoped_tdp_id($user);
    $tdpFilterSelf = $scopedTdp !== null ? ' AND id = :tdp ' : '';
    $tdpFilterCol = $scopedTdp !== null ? ' AND tete_de_pont_id = :tdp ' : '';
    $tdpParams = $scopedTdp !== null ? [':tdp' => $scopedTdp] : [];

    if ($since === null) {
        $cutoff = (new DateTimeImmutable('-65 days'))->format('Y-m-d');

        $stmtTdp = $pdo->prepare(
            "SELECT id, code, nom, numero, sheet_name, actif, updated_at
             FROM tetes_de_pont
             WHERE 1=1 {$tdpFilterSelf}
             ORDER BY nom ASC"
        );
        $stmtTdp->execute($tdpParams);
        $tdps = $stmtTdp->fetchAll();

        $pdvs = $pdo->query(
            'SELECT numero, responsable, telephone, notes, actif, updated_at
             FROM pdvs
             ORDER BY numero ASC'
        )->fetchAll();

        $stmtOps = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id, session_id,
                    heure, type_op, reglement, pdv_numero, compte_libelle,
                    montant, reference_op, commentaire, statut,
                    created_by_name, validated_by_name, validated_at,
                    deleted_at, created_at, updated_at
             FROM operations
             WHERE journee >= :cutoff {$tdpFilterCol}
             ORDER BY journee DESC, heure ASC, created_at ASC"
        );
        $stmtOps->execute([':cutoff' => $cutoff] + $tdpParams);
        $ops = $stmtOps->fetchAll();

        $stmtClo = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id,
                    fond_caisse, especes_fermeture, stock_uv_debut, uv_fermeture, updated_at
             FROM clotures
             WHERE journee >= :cutoff {$tdpFilterCol}"
        );
        $stmtClo->execute([':cutoff' => $cutoff] + $tdpParams);
        $clotures = $stmtClo->fetchAll();

        $stmtSess = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id, numero, libelle, statut,
                    opened_at, closed_at, opened_by_name, closed_by_name,
                    solde_ouv_especes, solde_ouv_uv, solde_ferm_especes, solde_ferm_uv,
                    theorique_especes, theorique_uv, ecart_especes, ecart_uv,
                    previous_session_id, report_ref_especes, report_ref_uv,
                    ecart_report_especes, ecart_report_uv, motif_report,
                    note, updated_at
             FROM sessions
             WHERE journee >= :cutoff {$tdpFilterCol}
             ORDER BY journee DESC, numero DESC"
        );
        $stmtSess->execute([':cutoff' => $cutoff] + $tdpParams);
        $sessions = $stmtSess->fetchAll();

        $stmtRec = $pdo->prepare(
            "SELECT id, numero_dossier, journee, tete_de_pont_id, operation_id,
                    pdv_numero, contact_nom, categorie,
                    montant_declare, montant_operateur, ecart, reference_op, description,
                    statut, resolution_note, created_by_name, resolved_by_name, resolved_at,
                    created_at, updated_at
             FROM reclamations
             WHERE (journee >= :cutoff OR statut IN ('ouverte', 'en_cours')) {$tdpFilterCol}
             ORDER BY journee DESC, created_at DESC"
        );
        $stmtRec->execute([':cutoff' => $cutoff] + $tdpParams);
        $reclamations = $stmtRec->fetchAll();
    } else {
        $stmtTdp = $pdo->prepare(
            "SELECT id, code, nom, numero, sheet_name, actif, updated_at
             FROM tetes_de_pont
             WHERE server_updated_at >= :since {$tdpFilterSelf}
             ORDER BY nom ASC"
        );
        $stmtTdp->execute([':since' => $since] + $tdpParams);
        $tdps = $stmtTdp->fetchAll();

        $stmtPdv = $pdo->prepare(
            'SELECT numero, responsable, telephone, notes, actif, updated_at
             FROM pdvs
             WHERE server_updated_at >= :since
             ORDER BY numero ASC'
        );
        $stmtPdv->execute([':since' => $since]);
        $pdvs = $stmtPdv->fetchAll();

        $stmtOps = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id, session_id,
                    heure, type_op, reglement, pdv_numero, compte_libelle,
                    montant, reference_op, commentaire, statut,
                    created_by_name, validated_by_name, validated_at,
                    deleted_at, created_at, updated_at
             FROM operations
             WHERE server_updated_at >= :since {$tdpFilterCol}
             ORDER BY journee DESC, heure ASC"
        );
        $stmtOps->execute([':since' => $since] + $tdpParams);
        $ops = $stmtOps->fetchAll();

        $stmtClo = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id,
                    fond_caisse, especes_fermeture, stock_uv_debut, uv_fermeture, updated_at
             FROM clotures
             WHERE server_updated_at >= :since {$tdpFilterCol}"
        );
        $stmtClo->execute([':since' => $since] + $tdpParams);
        $clotures = $stmtClo->fetchAll();

        $stmtSess = $pdo->prepare(
            "SELECT id, journee, tete_de_pont_id, numero, libelle, statut,
                    opened_at, closed_at, opened_by_name, closed_by_name,
                    solde_ouv_especes, solde_ouv_uv, solde_ferm_especes, solde_ferm_uv,
                    theorique_especes, theorique_uv, ecart_especes, ecart_uv,
                    previous_session_id, report_ref_especes, report_ref_uv,
                    ecart_report_especes, ecart_report_uv, motif_report,
                    note, updated_at
             FROM sessions
             WHERE server_updated_at >= :since {$tdpFilterCol}
             ORDER BY journee DESC, numero DESC"
        );
        $stmtSess->execute([':since' => $since] + $tdpParams);
        $sessions = $stmtSess->fetchAll();

        $stmtRec = $pdo->prepare(
            "SELECT id, numero_dossier, journee, tete_de_pont_id, operation_id,
                    pdv_numero, contact_nom, categorie,
                    montant_declare, montant_operateur, ecart, reference_op, description,
                    statut, resolution_note, created_by_name, resolved_by_name, resolved_at,
                    created_at, updated_at
             FROM reclamations
             WHERE server_updated_at >= :since {$tdpFilterCol}
             ORDER BY journee DESC, created_at DESC"
        );
        $stmtRec->execute([':since' => $since] + $tdpParams);
        $reclamations = $stmtRec->fetchAll();
    }

    foreach ($tdps as &$t) {
        $t['actif'] = (bool) $t['actif'];
    }
    unset($t);

    foreach ($pdvs as &$p) {
        $p['actif'] = (bool) $p['actif'];
    }
    unset($p);

    foreach ($ops as &$o) {
        $o['montant'] = (int) $o['montant'];
        $o['journee'] = substr((string) $o['journee'], 0, 10);
        $o['statut'] = !empty($o['statut']) ? (string) $o['statut'] : 'validee';
    }
    unset($o);

    foreach ($clotures as &$c) {
        $c['journee'] = substr((string) $c['journee'], 0, 10);
        $c['fond_caisse'] = $c['fond_caisse'] !== null ? (int) $c['fond_caisse'] : null;
        $c['especes_fermeture'] = $c['especes_fermeture'] !== null ? (int) $c['especes_fermeture'] : null;
        $c['stock_uv_debut'] = $c['stock_uv_debut'] !== null ? (int) $c['stock_uv_debut'] : null;
        $c['uv_fermeture'] = $c['uv_fermeture'] !== null ? (int) $c['uv_fermeture'] : null;
    }
    unset($c);

    foreach ($sessions as &$s) {
        $s['journee'] = substr((string) $s['journee'], 0, 10);
        $s['numero'] = (int) $s['numero'];
        $s['solde_ouv_especes'] = (int) $s['solde_ouv_especes'];
        $s['solde_ouv_uv'] = (int) $s['solde_ouv_uv'];
        $s['solde_ferm_especes'] = $s['solde_ferm_especes'] !== null ? (int) $s['solde_ferm_especes'] : null;
        $s['solde_ferm_uv'] = $s['solde_ferm_uv'] !== null ? (int) $s['solde_ferm_uv'] : null;
        $s['theorique_especes'] = $s['theorique_especes'] !== null ? (int) $s['theorique_especes'] : null;
        $s['theorique_uv'] = $s['theorique_uv'] !== null ? (int) $s['theorique_uv'] : null;
        $s['ecart_especes'] = $s['ecart_especes'] !== null ? (int) $s['ecart_especes'] : null;
        $s['ecart_uv'] = $s['ecart_uv'] !== null ? (int) $s['ecart_uv'] : null;
        foreach (['report_ref_especes', 'report_ref_uv', 'ecart_report_especes', 'ecart_report_uv'] as $k) {
            $s[$k] = isset($s[$k]) && $s[$k] !== null ? (int) $s[$k] : null;
        }
        $s['motif_report'] = (string) ($s['motif_report'] ?? '');
    }
    unset($s);

    foreach ($reclamations as &$r) {
        $r['journee'] = substr((string) $r['journee'], 0, 10);
        $r['montant_declare'] = (int) $r['montant_declare'];
        $r['montant_operateur'] = (int) $r['montant_operateur'];
        $r['ecart'] = (int) $r['ecart'];
    }
    unset($r);

    return [
        'tetes_de_pont' => $tdps,
        'pdvs'          => $pdvs,
        'operations'    => $ops,
        'clotures'      => $clotures,
        'sessions'      => $sessions,
        'reclamations'  => $reclamations,
    ];
}
