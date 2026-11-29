<?php
declare(strict_types=1);

/**
 * Charge la configuration depuis api/config.local.php ou les variables d'environnement.
 */
function app_config(): array
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }

    $localPath = __DIR__ . '/config.local.php';
    $fileCfg = is_file($localPath) ? require $localPath : [];
    if (!is_array($fileCfg)) {
        $fileCfg = [];
    }

    $db = $fileCfg['db'] ?? [];
    $cfg = [
        'db' => [
            'driver'      => getenv('CAISSE_DB_DRIVER') ?: ($db['driver'] ?? 'pgsql'),
            'host'        => getenv('CAISSE_DB_HOST') ?: ($db['host'] ?? '127.0.0.1'),
            'port'        => getenv('CAISSE_DB_PORT') ?: ($db['port'] ?? '5432'),
            'name'        => getenv('CAISSE_DB_NAME') ?: ($db['name'] ?? ''),
            'user'        => getenv('CAISSE_DB_USER') ?: ($db['user'] ?? ''),
            'pass'        => getenv('CAISSE_DB_PASS') ?: ($db['pass'] ?? ''),
            'sslmode'     => getenv('CAISSE_DB_SSLMODE') ?: ($db['sslmode'] ?? 'prefer'),
            'sqlite_path' => getenv('CAISSE_SQLITE_PATH') ?: ($db['sqlite_path'] ?? (__DIR__ . '/../database/local_test.sqlite')),
        ],
        'app_secret'     => getenv('CAISSE_APP_SECRET') ?: ($fileCfg['app_secret'] ?? ''),
        'token_ttl_days' => (int) (getenv('CAISSE_TOKEN_TTL_DAYS') ?: ($fileCfg['token_ttl_days'] ?? 30)),
        'timezone'       => getenv('CAISSE_TIMEZONE') ?: ($fileCfg['timezone'] ?? 'Africa/Bamako'),
        'debug'          => (bool) ($fileCfg['debug'] ?? false),
        'setup_key'      => getenv('CAISSE_SETUP_KEY') ?: ($fileCfg['setup_key'] ?? ''),
    ];

    if (!empty($cfg['timezone'])) {
        @date_default_timezone_set($cfg['timezone']);
    }

    return $cfg;
}
