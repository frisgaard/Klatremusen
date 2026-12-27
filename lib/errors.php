<?php
declare(strict_types=1);

/*
 * Fejlvisning og fejllog – styres af APP_DEBUG og ERROR_LOG_FILE i config.local.php.
 *
 *   APP_DEBUG = false (drift):   PHP-fejl/advarsler vises aldrig for brugerne; serverfejl giver en
 *                                kort besked ("Der opstod en fejl") og skrives i fejlloggen.
 *   APP_DEBUG = true (fejlsøgning): PHP-fejl/advarsler vises på siden, og serverfejl viser
 *                                fejlbesked, fil, linje og stakspor – også i API-svarene (feltet "debug").
 *
 * Fejlloggen er ERROR_LOG_FILE, eller webserverens/PHP's egen log, når den er tom.
 * Indlæses lige efter config.php, før alt andet.
 */

if (!defined('KM_ERRORS_LOADED')) {
    define('KM_ERRORS_LOADED', true);

    error_reporting(E_ALL);
    ini_set('log_errors', '1');
    if (ERROR_LOG_FILE !== '') {
        $__dir = dirname(ERROR_LOG_FILE);
        if (!is_dir($__dir)) {
            @mkdir($__dir, 0700, true);
        }
        ini_set('error_log', ERROR_LOG_FILE);
        unset($__dir);
    }
    if (PHP_SAPI === 'cli') {
        ini_set('display_errors', 'stderr');   // kommandolinjen og cron: altid på stderr
    } else {
        ini_set('display_errors', APP_DEBUG ? '1' : '0');
        ini_set('html_errors', '0');
        set_exception_handler('km_uncaught');
        register_shutdown_function('km_fatal');
    }
}

/**
 * Under fejlsøgning: saml PHP-advarsler i API-kald, så de kan sendes med i JSON-svaret
 * (feltet "warnings") i stedet for at ødelægge det. PHP logger dem stadig som normalt.
 */
function km_collect_warnings(): void
{
    if (!APP_DEBUG) {
        return;
    }
    $GLOBALS['km_warnings'] = [];
    set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
        if (error_reporting() & $no) {
            $GLOBALS['km_warnings'][] = $msg . ' (' . km_short_path($file) . ':' . $line . ')';
        }
        return false;   // videre til PHP's egen håndtering (fejlloggen)
    });
}

/** Felter til et JSON-svar under fejlsøgning: indsamlede advarsler (og fejlen, hvis der er en) */
function km_debug_fields(?Throwable $e = null): array
{
    if (!APP_DEBUG) {
        return [];
    }
    $f = [];
    if ($e) {
        $f['debug'] = km_debug_info($e);
    }
    if (!empty($GLOBALS['km_warnings'])) {
        $f['warnings'] = array_slice(array_values(array_unique($GLOBALS['km_warnings'])), 0, 50);
    }
    return $f;
}

/** Detaljer om en fejl til fejlsøgning – kun med APP_DEBUG, ellers null */
function km_debug_info(Throwable $e): ?array
{
    if (!APP_DEBUG) {
        return null;
    }
    $info = ['type' => get_class($e), 'message' => $e->getMessage(), 'file' => km_short_path($e->getFile()),
             'line' => $e->getLine(), 'trace' => array_map('km_short_path', explode("\n", $e->getTraceAsString()))];
    if ($e->getPrevious()) {
        $info['previous'] = km_debug_info($e->getPrevious());
    }
    return $info;
}

/** Fejlbesked til brugeren ved en serverfejl: generel i drift, med selve fejlen under fejlsøgning */
function km_server_error_message(Throwable $e, string $generic = 'Der opstod en serverfejl. Prøv igen.'): string
{
    return APP_DEBUG ? 'Serverfejl: ' . $e->getMessage() . ' (' . km_short_path($e->getFile()) . ':' . $e->getLine() . ')' : $generic;
}

/** Stier relativt til klatremusen-mappen, så serverens mappestruktur ikke afsløres unødigt */
function km_short_path(string $s): string
{
    return str_replace(dirname(__DIR__) . '/', '', $s);
}

/** Fatale PHP-fejl på sider: venlig fejlside i stedet for en tom side (API'erne har deres egen) */
function km_fatal(): void
{
    $err = error_get_last();
    if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true) || defined('KM_JSON_API') || headers_sent()) {
        return;
    }
    km_uncaught(new ErrorException($err['message'], 0, $err['type'], $err['file'], $err['line']), false);
}

/** Ufangede undtagelser på sider (API'erne fanger selv deres) */
function km_uncaught(Throwable $e, bool $log = true): void
{
    if ($log) {
        error_log('[klatremusen] ufanget fejl: ' . $e);   // fatale fejl logger PHP selv
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $json = false;
    foreach (headers_list() as $h) {
        $json = $json || stripos($h, 'content-type: application/json') === 0;
    }
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: ' . ($json ? 'application/json' : 'text/html') . '; charset=utf-8');
        header('Cache-Control: no-store');
    }
    if ($json) {
        echo json_encode(['ok' => false, 'error' => km_server_error_message($e)] + (APP_DEBUG ? ['debug' => km_debug_info($e)] : []),
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        return;
    }
    $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $body = '<h1>Der opstod en fejl</h1><p>Siden kunne ikke vises. Prøv igen om lidt – sker det igen, så kontakt klubbens administrator.</p>';
    if (APP_DEBUG && $log) {
        $body .= '<p><strong>' . $esc(get_class($e)) . ':</strong> ' . $esc($e->getMessage()) . '</p>'
            . '<p><code>' . $esc(km_short_path($e->getFile())) . ':' . $e->getLine() . '</code></p>'
            . '<pre>' . $esc(km_short_path($e->getTraceAsString())) . '</pre>'
            . '<p class="d">APP_DEBUG er slået til i config.local.php – slå det fra igen, når fejlen er fundet.</p>';
    }
    echo '<!DOCTYPE html><html lang="da"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>Fejl</title><style>body{font-family:system-ui,sans-serif;background:#f5f7fb;color:#1d2433;'
        . 'display:grid;place-items:center;min-height:90vh;margin:0}main{background:#fff;padding:32px 40px;border-radius:12px;'
        . 'box-shadow:0 4px 16px rgba(16,24,40,.08);max-width:' . (APP_DEBUG ? '960px' : '480px') . ';overflow:auto}'
        . 'pre{font-size:12px;background:#f5f7fb;padding:12px;border-radius:8px;white-space:pre-wrap}.d{color:#b42318}</style></head>'
        . '<body><main>' . $body . '</main></body></html>';
}
