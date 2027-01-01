<?php
declare(strict_types=1);

/*
 * Frontcontroller: alle forespørgsler under APP_PATH (fx /musen/) – undtagen filerne i assets/ –
 * sendes hertil af .htaccess (eller nginx / bin/router.php).
 *
 *   https://<siteID>.MAIN_DOMAIN/musen/poll?id=…   → poll.php (klubben)
 *   https://control.MAIN_DOMAIN/musen/login        → control/login.php (kontrolpanelet)
 *
 * Gamle adresser med .php sendes videre til den pæne adresse (kun GET/HEAD, så POST fra en
 * gammel side ikke mistes). Kun siderne nedenfor kan nås; alt andet giver 404.
 */

if (is_file(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/errors.php';

const TENANT_PAGES = ['index', 'poll', 'new', 'api', 'export', 'login', 'logout', 'accept', 'setup', 'account', 'users',
    'levels', 'categories', 'schedules', 'settings', 'support', 'prioritize', 'forgot', 'elevate', 'signup'];
const CONTROL_PAGES = ['index', 'login', 'logout', 'accept', 'api', 'cron'];

function app_not_found(): never
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Siden findes ikke.\n";
    exit;
}

$base = rtrim(APP_PATH, '/');
$uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
$path = rawurldecode((string)parse_url($uri, PHP_URL_PATH));
$query = (string)parse_url($uri, PHP_URL_QUERY);
$method = (string)($_SERVER['REQUEST_METHOD'] ?? 'GET');

// /musen → /musen/ (relativt, så det også virker bag klubbens proxy)
if ($base !== '' && $path === $base) {
    header('Location: ' . basename($base) . '/' . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}
if (!str_starts_with($path, $base . '/')) {
    app_not_found();
}
$rest = substr($path, strlen($base) + 1);
if ($rest === '') {
    $page = 'index';
    $legacy = false;
} elseif (preg_match('/^([a-z][a-z0-9-]*)(\.php)?$/', $rest, $m)) {
    $page = $m[1];
    $legacy = isset($m[2]) && $m[2] !== '';
} else {
    app_not_found();
}

$host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')) ?? '');
$isControl = $host === CONTROL_SUBDOMAIN . '.' . strtolower(trim(MAIN_DOMAIN, '. '));
if (!in_array($page, $isControl ? CONTROL_PAGES : TENANT_PAGES, true)) {
    app_not_found();
}

// Gamle .php-adresser (og /index) → pæn adresse
if (($legacy || $rest === 'index') && in_array($method, ['GET', 'HEAD'], true)) {
    header('Location: ' . ($page === 'index' ? './' : $page) . ($query !== '' ? '?' . $query : ''), true, 301);
    exit;
}

$dir = $isControl ? __DIR__ . '/control' : __DIR__;
// Siderne ser sig selv som /musen/<side>.php (bruges til menuen og til link-beregning)
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $base . '/' . $page . '.php';
$_SERVER['SCRIPT_FILENAME'] = $dir . '/' . $page . '.php';
chdir($dir);
define('KM_PAGE_FILE', $dir . '/' . $page . '.php');
unset($base, $uri, $path, $query, $method, $rest, $page, $legacy, $m, $host, $isControl, $dir);
require KM_PAGE_FILE;
