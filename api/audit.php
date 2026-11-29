<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

function client_ip(): string
{
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    if ($xff !== '') {
        $parts = explode(',', $xff);
        return clean_str(trim($parts[0]), 64);
    }
    return clean_str($_SERVER['REMOTE_ADDR'] ?? 'cli', 64);
}

function client_ua(): string
{
    return clean_str($_SERVER['HTTP_USER_AGENT'] ?? (PHP_SAPI === 'cli' ? 'CLI' : ''), 200);
}

/**
 * Enregistre une trace d'audit (connexion ou toute action métier).
 */
function audit_log(
    ?PDO $pdo,
    ?array $user,
    string $action,
    string $entityType,
    string $entityId,
    string $summary,
    array $details = [],
    ?string $tdpId = null
): void {
    try {
        $conn = $pdo ?? db();
        $stmt = $conn->prepare(
            'INSERT INTO audit_logs (
                created_at, user_id, username, user_nom, user_role,
                action, entity_type, entity_id, tete_de_pont_id,
                summary, details_json, ip_address, user_agent
            ) VALUES (
                :cat, :uid, :uname, :unom, :urole,
                :act, :etype, :eid, :tdp,
                :sum, :det, :ip, :ua
            )'
        );
        $stmt->execute([
            ':cat'   => iso_utc_now(),
            ':uid'   => isset($user['id']) ? (int) $user['id'] : null,
            ':uname' => clean_str($user['username'] ?? '', 64),
            ':unom'  => clean_str($user['nom'] ?? '', 120),
            ':urole' => clean_str($user['role'] ?? '', 24),
            ':act'   => clean_str($action, 64),
            ':etype' => clean_str($entityType, 32),
            ':eid'   => clean_str($entityId, 64),
            ':tdp'   => $tdpId !== null && $tdpId !== '' ? clean_str($tdpId, 64) : null,
            ':sum'   => clean_str($summary, 600),
            ':det'   => json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}',
            ':ip'    => client_ip(),
            ':ua'    => client_ua(),
        ]);
    } catch (Throwable) {
        // Ne jamais bloquer une opération métier à cause d'un souci de log
    }
}

function handle_audit_logs(): never
{
    require_auth('admin');

    $pdo = db();
    $where = ['1 = 1'];
    $params = [];

    $username = strtolower(clean_str($_GET['username'] ?? '', 64));
    if ($username !== '') {
        $where[] = 'LOWER(username) = :uname';
        $params[':uname'] = $username;
    }

    $category = clean_str($_GET['category'] ?? '', 32);
    if ($category !== '' && $category !== 'all') {
        $where[] = 'entity_type = :cat';
        $params[':cat'] = $category;
    }

    $from = valid_iso_date($_GET['from'] ?? null);
    if ($from !== null) {
        $where[] = 'created_at >= :dfrom';
        $params[':dfrom'] = $from . 'T00:00:00Z';
    }

    $to = valid_iso_date($_GET['to'] ?? null);
    if ($to !== null) {
        $where[] = 'created_at <= :dto';
        $params[':dto'] = $to . 'T23:59:59.999999Z';
    }

    $q = clean_str($_GET['q'] ?? '', 120);
    if ($q !== '') {
        $where[] = '(LOWER(summary) LIKE :q OR LOWER(username) LIKE :q OR LOWER(user_nom) LIKE :q OR LOWER(action) LIKE :q OR LOWER(ip_address) LIKE :q)';
        $params[':q'] = '%' . strtolower($q) . '%';
    }

    $limit = max(20, min(500, (int) ($_GET['limit'] ?? 200)));

    $sql = 'SELECT id, created_at, user_id, username, user_nom, user_role,
                   action, entity_type, entity_id, tete_de_pont_id,
                   summary, details_json, ip_address, user_agent
            FROM audit_logs
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY id DESC
            LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$r) {
        $r['id'] = (int) $r['id'];
    }
    unset($r);

    json_response([
        'ok'   => true,
        'logs' => $rows,
    ]);
}
