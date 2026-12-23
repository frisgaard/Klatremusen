<?php
/*
 * Router til PHP's indbyggede webserver under udvikling (gør det samme som .htaccess):
 *
 *   php -S 127.0.0.1:8000 bin/router.php
 *
 * Med MAIN_DOMAIN = 'klatremusen.localhost', PUBLIC_SCHEME = 'http' og PUBLIC_PORT = '8000' i
 * config.local.php ligger kontrolpanelet så på http://control.klatremusen.localhost:8000/musen/
 * og en klub på http://<siteID>.klatremusen.localhost:8000/musen/ (*.localhost peger på maskinen selv).
 */
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
if (is_file($root . '/config.local.php')) {
    require_once $root . '/config.local.php';
}
require_once $root . '/config.php';

$base = rtrim(APP_PATH, '/');
$path = rawurldecode((string)parse_url((string)$_SERVER['REQUEST_URI'], PHP_URL_PATH));
// Kun filerne i assets/ serveres direkte
if (preg_match('#^' . preg_quote($base, '#') . '/assets/([A-Za-z0-9._/-]+)$#', $path, $m) && !str_contains($m[1], '..')
    && is_file($file = $root . '/assets/' . $m[1])) {
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon'];
    header('Content-Type: ' . ($types[pathinfo($file, PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    header('Cache-Control: max-age=3600');
    readfile($file);
    return true;
}
$_SERVER['SCRIPT_NAME'] = $base . '/app.php';
require $root . '/app.php';
