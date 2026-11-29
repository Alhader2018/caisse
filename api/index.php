<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/sync.php';
require_once __DIR__ . '/reports.php';
require_once __DIR__ . '/admin.php';

// CORS same-origin / preflight safety
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

set_exception_handler(function (Throwable $e): void {
    $msg = app_config()['debug']
        ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
        : 'Erreur interne du serveur.';
    json_error($msg, 500, 'SERVER_ERROR');
});

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = '';

if (isset($_GET['route']) && is_string($_GET['route'])) {
    $path = '/' . ltrim($_GET['route'], '/');
} else {
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
    $pos = strpos($uri, '/api/');
    if ($pos !== false) {
        $path = substr($uri, $pos + 4); // garde le slash initial: /sync, /auth/login...
    } elseif (str_ends_with($uri, '/api')) {
        $path = '/';
    } else {
        $path = $uri;
    }
}
$path = '/' . trim($path, '/');

if ($path === '/health' && $method === 'GET') {
    $dbOk = false;
    $dbErr = null;
    try {
        db()->query('SELECT 1');
        $dbOk = true;
    } catch (Throwable $e) {
        $dbErr = app_config()['debug'] ? $e->getMessage() : 'indisponible';
    }
    json_response([
        'ok'          => $dbOk,
        'server_time' => iso_utc_now(),
        'database'    => $dbOk ? 'connected' : $dbErr,
    ], $dbOk ? 200 : 503);
}

if ($path === '/auth/login' && $method === 'POST') {
    handle_login();
}
if ($path === '/auth/logout' && $method === 'POST') {
    handle_logout();
}
if ($path === '/auth/me' && $method === 'GET') {
    handle_me();
}
if ($path === '/auth/password' && $method === 'POST') {
    handle_change_password();
}

if ($path === '/sync' && $method === 'POST') {
    handle_sync();
}

if ($path === '/pdv-accounts' && $method === 'GET') {
    handle_pdv_accounts();
}

if ($path === '/users' && $method === 'GET') {
    handle_users_list();
}
if ($path === '/users' && $method === 'POST') {
    handle_users_save();
}

if ($path === '/pdvs/import' && $method === 'POST') {
    handle_pdvs_bulk_import();
}

if ($path === '/audit-logs' && $method === 'GET') {
    handle_audit_logs();
}

json_error('Route API introuvable : ' . $method . ' ' . $path, 404, 'NOT_FOUND');
