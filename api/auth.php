<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/audit.php';

function get_bearer_token(): ?string
{
    $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($header === '' && function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strtolower($k) === 'authorization') {
                $header = (string) $v;
                break;
            }
        }
    }
    if (preg_match('/^\s*Bearer\s+([A-Za-z0-9\-_\.]+)\s*$/i', $header, $m)) {
        return $m[1];
    }
    return null;
}

function hash_token(string $token): string
{
    $secret = app_config()['app_secret'];
    if ($secret !== '') {
        return hash_hmac('sha256', $token, $secret);
    }
    return hash('sha256', $token);
}

function create_user_token(int $userId, string $deviceLabel = ''): array
{
    $pdo = db();
    $ttlDays = max(1, min(90, app_config()['token_ttl_days']));
    $rawToken = bin2hex(random_bytes(32));
    $tokenHash = hash_token($rawToken);
    $now = iso_utc_now();
    $expiresAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->modify("+{$ttlDays} days")
        ->format('Y-m-d\TH:i:s.u\Z');

    $del = $pdo->prepare('DELETE FROM user_tokens WHERE expires_at < :now');
    $del->execute([':now' => $now]);

    $stmt = $pdo->prepare(
        'INSERT INTO user_tokens (token_hash, user_id, device_label, expires_at, created_at, last_used_at)
         VALUES (:hash, :uid, :device, :exp, :now, :now)'
    );
    $stmt->execute([
        ':hash'   => $tokenHash,
        ':uid'    => $userId,
        ':device' => clean_str($deviceLabel, 120),
        ':exp'    => $expiresAt,
        ':now'    => $now,
    ]);

    return [
        'token'      => $rawToken,
        'expires_at' => $expiresAt,
    ];
}

function require_auth(?string $requiredRole = null): array
{
    $token = get_bearer_token();
    if ($token === null) {
        json_error('Authentification requise.', 401, 'UNAUTHORIZED');
    }

    $pdo = db();
    $now = iso_utc_now();
    $stmt = $pdo->prepare(
        'SELECT u.id, u.username, u.nom, u.role, u.tete_de_pont_id, u.actif, t.expires_at
         FROM user_tokens t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.token_hash = :hash
           AND t.expires_at > :now
         LIMIT 1'
    );
    $stmt->execute([':hash' => hash_token($token), ':now' => $now]);
    $row = $stmt->fetch();

    if (!$row || !(bool) $row['actif']) {
        json_error('Session expirée ou compte désactivé. Veuillez vous reconnecter.', 401, 'TOKEN_INVALID');
    }

    $upd = $pdo->prepare('UPDATE user_tokens SET last_used_at = :now WHERE token_hash = :hash');
    $upd->execute([':now' => $now, ':hash' => hash_token($token)]);

    $user = [
        'id'              => (int) $row['id'],
        'username'        => $row['username'],
        'nom'             => $row['nom'],
        'role'            => $row['role'],
        'tete_de_pont_id' => $row['tete_de_pont_id'] ?: null,
    ];

    if ($requiredRole !== null && $user['role'] !== $requiredRole) {
        json_error('Accès réservé aux administrateurs.', 403, 'FORBIDDEN');
    }

    return $user;
}

/**
 * Retourne l'identifiant de tête de pont auquel l'utilisateur est restreint,
 * ou null s'il a accès à toutes les têtes de pont (Admin, ou Consultation sans affectation).
 * Une tête de pont ou un agent de saisie ne peut voir que sa propre tête de pont.
 */
function user_scoped_tdp_id(array $user): ?string
{
    $role = (string) ($user['role'] ?? '');
    if ($role === 'admin') {
        return null;
    }
    $tdpId = isset($user['tete_de_pont_id']) && trim((string) $user['tete_de_pont_id']) !== ''
        ? trim((string) $user['tete_de_pont_id'])
        : null;
    if ($role === 'consulter') {
        return $tdpId;
    }
    return $tdpId ?? '__UNASSIGNED__';
}

function handle_login(): never
{
    $body = read_json_body();
    $username = strtolower(clean_str($body['username'] ?? '', 64));
    $password = (string) ($body['password'] ?? '');
    $device = clean_str($body['device'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? ''), 120);

    if ($username === '' || $password === '') {
        json_error('Identifiant et mot de passe requis.', 400, 'MISSING_CREDENTIALS');
    }

    $pdo = db();
    $stmt = $pdo->prepare(
        'SELECT id, username, nom, password_hash, role, tete_de_pont_id, actif
         FROM users
         WHERE LOWER(username) = :u
         LIMIT 1'
    );
    $stmt->execute([':u' => $username]);
    $user = $stmt->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        audit_log(
            $pdo,
            ['username' => $username, 'nom' => $user['nom'] ?? '', 'role' => $user['role'] ?? ''],
            'auth.login_fail',
            'auth',
            $username,
            "Échec de connexion pour l'identifiant « {$username} »",
            ['reason' => !$user ? 'unknown_user' : 'bad_password']
        );
        json_error('Identifiant ou mot de passe incorrect.', 401, 'INVALID_CREDENTIALS');
    }

    if (!(bool) $user['actif']) {
        audit_log(
            $pdo,
            ['id' => (int) $user['id'], 'username' => $user['username'], 'nom' => $user['nom'], 'role' => $user['role']],
            'auth.login_fail',
            'auth',
            (string) $user['id'],
            "Tentative de connexion sur compte désactivé « {$user['username']} »",
            ['reason' => 'account_disabled']
        );
        json_error('Ce compte est désactivé. Contactez un administrateur.', 403, 'ACCOUNT_DISABLED');
    }

    $session = create_user_token((int) $user['id'], $device);

    $userObj = [
        'id'              => (int) $user['id'],
        'username'        => $user['username'],
        'nom'             => $user['nom'],
        'role'            => $user['role'],
        'tete_de_pont_id' => $user['tete_de_pont_id'] ?: null,
    ];

    audit_log(
        $pdo,
        $userObj,
        'auth.login_ok',
        'auth',
        (string) $userObj['id'],
        "Connexion réussie ({$userObj['nom']} · {$userObj['role']})",
        ['device' => $device],
        $userObj['tete_de_pont_id']
    );

    json_response([
        'ok'         => true,
        'token'      => $session['token'],
        'expires_at' => $session['expires_at'],
        'user'       => $userObj,
    ]);
}

function handle_logout(): never
{
    $token = get_bearer_token();
    if ($token !== null) {
        $pdo = db();
        $stmtU = $pdo->prepare(
            'SELECT u.id, u.username, u.nom, u.role, u.tete_de_pont_id
             FROM user_tokens t
             INNER JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = :hash LIMIT 1'
        );
        $stmtU->execute([':hash' => hash_token($token)]);
        $uRow = $stmtU->fetch();
        if ($uRow) {
            audit_log(
                $pdo,
                $uRow,
                'auth.logout',
                'auth',
                (string) $uRow['id'],
                "Déconnexion ({$uRow['nom']})",
                [],
                $uRow['tete_de_pont_id'] ?: null
            );
        }
        $stmt = $pdo->prepare('DELETE FROM user_tokens WHERE token_hash = :hash');
        $stmt->execute([':hash' => hash_token($token)]);
    }
    json_response(['ok' => true]);
}

function handle_me(): never
{
    $user = require_auth();
    json_response(['ok' => true, 'user' => $user]);
}

function handle_change_password(): never
{
    $user = require_auth();
    $body = read_json_body();
    $current = (string) ($body['current_password'] ?? '');
    $next = (string) ($body['new_password'] ?? '');

    if (strlen($next) < 6) {
        json_error('Le nouveau mot de passe doit contenir au moins 6 caractères.', 400);
    }

    $pdo = db();
    $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id');
    $stmt->execute([':id' => $user['id']]);
    $row = $stmt->fetch();

    if (!$row || !password_verify($current, $row['password_hash'])) {
        json_error('Mot de passe actuel incorrect.', 400);
    }

    $upd = $pdo->prepare('UPDATE users SET password_hash = :hash, updated_at = :now WHERE id = :id');
    $upd->execute([
        ':hash' => password_hash($next, PASSWORD_DEFAULT),
        ':now'  => iso_utc_now(),
        ':id'   => $user['id'],
    ]);

    audit_log($pdo, $user, 'auth.password_change', 'auth', (string) $user['id'], 'Changement de mot de passe');

    json_response(['ok' => true]);
}
