<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';

function db_driver(): string
{
    return (string) (app_config()['db']['driver'] ?? 'pgsql');
}

function db_is_pgsql(): bool
{
    return db_driver() === 'pgsql';
}

function db_bool(bool $val): string|int
{
    return db_is_pgsql() ? ($val ? 'true' : 'false') : ($val ? 1 : 0);
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $cfg = app_config()['db'];
    $driver = $cfg['driver'] ?? 'pgsql';

    if ($driver === 'sqlite') {
        if (!extension_loaded('pdo_sqlite')) {
            json_error('Extension PHP pdo_sqlite absente pour le mode test local.', 500, 'PDO_SQLITE_MISSING');
        }
        $path = $cfg['sqlite_path'];
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA journal_mode = WAL');
        return $pdo;
    }

    if (empty($cfg['name']) || empty($cfg['user'])) {
        json_error(
            'Base de données non configurée. Copiez api/config.example.php vers api/config.local.php.',
            500,
            'DB_NOT_CONFIGURED'
        );
    }

    if (!extension_loaded('pdo_pgsql')) {
        json_error(
            'Extension PHP pdo_pgsql absente. Activez pdo_pgsql dans cPanel > Select PHP Version.',
            500,
            'PDO_PGSQL_MISSING'
        );
    }

    $dsn = sprintf(
        'pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
        $cfg['host'],
        $cfg['port'],
        $cfg['name'],
        $cfg['sslmode']
    );

    try {
        $pdo = new PDO($dsn, $cfg['user'], $cfg['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
        $pdo->exec("SET TIME ZONE 'UTC'");
    } catch (PDOException $e) {
        $msg = app_config()['debug']
            ? 'Erreur connexion PostgreSQL : ' . $e->getMessage()
            : 'Impossible de se connecter à la base PostgreSQL.';
        json_error($msg, 500, 'DB_CONNECTION_ERROR');
    }

    return $pdo;
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function json_error(string $message, int $status = 400, string $code = 'ERROR', array $extra = []): never
{
    json_response(array_merge([
        'ok'    => false,
        'error' => $message,
        'code'  => $code,
    ], $extra), $status);
}

function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        json_error('Corps JSON invalide.', 400, 'INVALID_JSON');
    }
    return $decoded;
}

function iso_utc_now(): string
{
    return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
}

function valid_iso_date(mixed $value): ?string
{
    if (!is_string($value)) {
        return null;
    }
    $v = trim($value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $v);
    if (!$dt || $dt->format('Y-m-d') !== $v) {
        return null;
    }
    return $v;
}

function clean_int(mixed $value, bool $allowNull = false): ?int
{
    if ($value === null || $value === '') {
        return $allowNull ? null : 0;
    }
    if (is_int($value)) {
        return $value;
    }
    if (is_numeric($value)) {
        return (int) round((float) $value);
    }
    $cleaned = preg_replace('/[^\d\-]/', '', (string) $value);
    if ($cleaned === '' || $cleaned === '-') {
        return $allowNull ? null : 0;
    }
    return (int) $cleaned;
}

function clean_str(mixed $value, int $maxLen = 255): string
{
    if ($value === null) {
        return '';
    }
    $str = trim((string) $value);
    if (function_exists('mb_substr')) {
        return mb_substr($str, 0, $maxLen, 'UTF-8');
    }
    return substr($str, 0, $maxLen);
}
