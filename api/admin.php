<?php
declare(strict_types=1);

require_once __DIR__ . '/auth.php';

function handle_users_list(): never
{
    require_auth('admin');
    $pdo = db();
    $rows = $pdo->query(
        'SELECT id, username, nom, role, tete_de_pont_id, actif, created_at, updated_at
         FROM users
         ORDER BY role ASC, nom ASC'
    )->fetchAll();

    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
        $r['actif'] = (bool) $r['actif'];
        $r['tete_de_pont_id'] = $r['tete_de_pont_id'] ?: null;
    }
    unset($r);

    json_response(['ok' => true, 'users' => $rows]);
}

function handle_users_save(): never
{
    $admin = require_auth('admin');
    $body = read_json_body();
    $id = isset($body['id']) && $body['id'] !== '' ? (int) $body['id'] : null;
    $username = strtolower(clean_str($body['username'] ?? '', 64));
    $nom = clean_str($body['nom'] ?? '', 120);
    $rawRole = (string) ($body['role'] ?? 'agent_saisie');
    $allowedRoles = ['admin', 'tete_de_pont', 'agent_saisie', 'consulter', 'caissier'];
    $role = in_array($rawRole, $allowedRoles, true) ? $rawRole : 'agent_saisie';
    $tdpIdRaw = clean_str($body['tete_de_pont_id'] ?? '', 64);
    $tdpIdParam = $tdpIdRaw !== '' ? $tdpIdRaw : null;
    $actif = isset($body['actif']) ? (bool) $body['actif'] : true;
    $password = (string) ($body['password'] ?? '');

    if ($username === '' || !preg_match('/^[a-z0-9._\-]{2,64}$/', $username)) {
        json_error('Identifiant invalide (2 à 64 caractères : lettres, chiffres, ., _, - sans espace).', 400);
    }
    if ($nom === '') {
        json_error('Nom complet requis.', 400);
    }
    if (in_array($role, ['agent_saisie', 'tete_de_pont', 'caissier'], true) && $tdpIdParam === null) {
        json_error('Un compte agent de saisie ou tête de pont doit obligatoirement être affecté à une tête de pont.', 400);
    }

    $pdo = db();
    $now = iso_utc_now();

    if ($id === null) {
        if (strlen($password) < 6) {
            json_error('Mot de passe requis (6 caractères minimum).', 400);
        }
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (username, nom, password_hash, role, tete_de_pont_id, actif, created_at, updated_at)
                 VALUES (:u, :nom, :hash, :role, :tdp, :actif, :now, :now)
                 RETURNING id, username, nom, role, tete_de_pont_id, actif'
            );
            $stmt->execute([
                ':u'     => $username,
                ':nom'   => $nom,
                ':hash'  => password_hash($password, PASSWORD_DEFAULT),
                ':role'  => $role,
                ':tdp'   => $tdpIdParam,
                ':actif' => db_bool($actif),
                ':now'   => $now,
            ]);
            $created = $stmt->fetch();
            $created['id'] = (int) $created['id'];
            $created['actif'] = (bool) $created['actif'];
            $created['tete_de_pont_id'] = $created['tete_de_pont_id'] ?: null;
            audit_log(
                $pdo,
                $admin,
                'user.create',
                'user',
                (string) $created['id'],
                "Création utilisateur « {$username} » ({$nom} · {$role})",
                ['username' => $username, 'nom' => $nom, 'role' => $role, 'tete_de_pont_id' => $tdpIdParam],
                $tdpIdParam
            );
            json_response(['ok' => true, 'user' => $created], 201);
        } catch (PDOException $e) {
            if ($e->getCode() === '23505' || $e->getCode() === '23000') {
                json_error('Cet identifiant existe déjà.', 409);
            }
            throw $e;
        }
    }

    if ($id === $admin['id'] && !$actif) {
        json_error('Vous ne pouvez pas désactiver votre propre compte administrateur.', 400);
    }

    if ($password !== '' && strlen($password) < 6) {
        json_error('Le nouveau mot de passe doit contenir au moins 6 caractères.', 400);
    }

    try {
        if ($password !== '') {
            $stmt = $pdo->prepare(
                'UPDATE users
                 SET username = :u, nom = :nom, role = :role, tete_de_pont_id = :tdp, actif = :actif,
                     password_hash = :hash, updated_at = :now
                 WHERE id = :id'
            );
            $stmt->execute([
                ':u'     => $username,
                ':nom'   => $nom,
                ':role'  => $role,
                ':tdp'   => $tdpIdParam,
                ':actif' => db_bool($actif),
                ':hash'  => password_hash($password, PASSWORD_DEFAULT),
                ':now'   => $now,
                ':id'    => $id,
            ]);
        } else {
            $stmt = $pdo->prepare(
                'UPDATE users
                 SET username = :u, nom = :nom, role = :role, tete_de_pont_id = :tdp, actif = :actif, updated_at = :now
                 WHERE id = :id'
            );
            $stmt->execute([
                ':u'     => $username,
                ':nom'   => $nom,
                ':role'  => $role,
                ':tdp'   => $tdpIdParam,
                ':actif' => db_bool($actif),
                ':now'   => $now,
                ':id'    => $id,
            ]);
        }

        if (!$actif) {
            $delTok = $pdo->prepare('DELETE FROM user_tokens WHERE user_id = :id');
            $delTok->execute([':id' => $id]);
        }

        audit_log(
            $pdo,
            $admin,
            'user.update',
            'user',
            (string) $id,
            "Modification utilisateur « {$username} » ({$nom} · {$role} · " . ($actif ? 'actif' : 'désactivé') . ')',
            ['username' => $username, 'nom' => $nom, 'role' => $role, 'tete_de_pont_id' => $tdpIdParam, 'actif' => $actif, 'password_changed' => $password !== ''],
            $tdpIdParam
        );

        json_response(['ok' => true]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23505' || $e->getCode() === '23000') {
            json_error('Cet identifiant est déjà utilisé par un autre compte.', 409);
        }
        throw $e;
    }
}

function handle_pdvs_bulk_import(): never
{
    $user = require_auth();
    if (in_array($user['role'], ['consulter', 'agent_saisie'], true)) {
        json_error('Accès refusé : votre profil ne permet pas d’importer des PDV.', 403, 'FORBIDDEN');
    }
    $body = read_json_body();
    $items = is_array($body['items'] ?? null) ? $body['items'] : [];
    if (empty($items)) {
        json_error('Aucun PDV à importer.', 400);
    }
    if (count($items) > 5000) {
        json_error('Import limité à 5 000 PDV par lot.', 400);
    }

    $pdo = db();
    $now = iso_utc_now();
    $pdo->beginTransaction();
    $count = 0;
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO pdvs (numero, responsable, telephone, notes, actif, created_at, updated_at, server_updated_at)
             VALUES (:num, :resp, :tel, :notes, :actif, :now, :now, :now)
             ON CONFLICT (numero) DO UPDATE SET
                responsable       = CASE WHEN EXCLUDED.responsable <> \'\' THEN EXCLUDED.responsable ELSE pdvs.responsable END,
                telephone         = CASE WHEN EXCLUDED.telephone <> \'\' THEN EXCLUDED.telephone ELSE pdvs.telephone END,
                notes             = CASE WHEN EXCLUDED.notes <> \'\' THEN EXCLUDED.notes ELSE pdvs.notes END,
                actif             = EXCLUDED.actif,
                updated_at        = EXCLUDED.updated_at,
                server_updated_at = EXCLUDED.server_updated_at'
        );
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $num = preg_replace('/\D/', '', clean_str($item['numero'] ?? '', 40)) ?? '';
            if (!preg_match('/^\d{8}$/', $num)) {
                continue;
            }
            $stmt->execute([
                ':num'   => $num,
                ':resp'  => clean_str($item['responsable'] ?? '', 160),
                ':tel'   => clean_str($item['telephone'] ?? '', 40),
                ':notes' => clean_str($item['notes'] ?? '', 1000),
                ':actif' => db_bool(true),
                ':now'   => $now,
            ]);
            $count++;
        }
        $pdo->commit();
        audit_log($pdo, $user, 'pdv.import', 'pdv', 'bulk', "Import massif de {$count} PDV", ['count' => $count]);
        json_response(['ok' => true, 'imported' => $count]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $msg = app_config()['debug'] ? $e->getMessage() : 'Erreur lors de l’import PDV.';
        json_error($msg, 500);
    }
}
