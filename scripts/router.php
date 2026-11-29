<?php
declare(strict_types=1);

/**
 * Routeur de développement local pour : php -S 127.0.0.1:8080 scripts/router.php
 * (Reproduit les règles .htaccess d'Apache cPanel en local.)
 */
$uriPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$docRoot = dirname(__DIR__);
$filePath = realpath($docRoot . $uriPath);

if (str_starts_with($uriPath, '/api/') || $uriPath === '/api') {
    $_GET['route'] = ltrim(substr($uriPath, 4), '/');
    require $docRoot . '/api/index.php';
    return true;
}

if ($uriPath === '/sw.js' && is_file($docRoot . '/sw.js')) {
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: no-cache, no-store, must-revalidate');
    readfile($docRoot . '/sw.js');
    return true;
}

if ($filePath !== false && str_starts_with($filePath, $docRoot) && is_file($filePath)) {
    return false;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');
readfile($docRoot . '/index.html');
return true;
