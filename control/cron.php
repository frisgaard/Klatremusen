<?php
declare(strict_types=1);

/*
 * Cron via URL – til webhoteller, hvor cron kun kan kalde en adresse (fx Simply's cronsystem):
 *
 *   https://control.MAIN_DOMAIN/musen/cron?key=CRON_KEY
 *
 * Kør fx hvert 5. minut. Hver gang tjekkes subdomæner/HTTPS (bin/certs.php run); bemandingstjekket
 * (bin/cron.php) køres højst én gang i timen. Slået fra, når CRON_KEY er tom.
 */
const KM_CONTROL_PAGE = true;
const KM_NO_SESSION = true;   // ingen cookie til cron
require __DIR__ . '/../lib/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
if (CRON_KEY === '') {
    http_response_code(404);
    echo "Ikke fundet\n";
    exit;
}
if (strlen(CRON_KEY) < 20 || !hash_equals(CRON_KEY, (string)($_GET['key'] ?? ''))) {
    usleep(300000);   // gør gætteri langsomt
    http_response_code(403);
    echo "Forkert nøgle\n";
    exit;
}

ignore_user_abort(true);
@set_time_limit(300);
$dir = __DIR__ . '/../data';
if (!is_dir($dir)) {
    @mkdir($dir, 0700, true);
}
$lock = fopen($dir . '/cron-web.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Kører allerede\n";
    exit;
}

$lines = [];
$log = function (string $s) use (&$lines): void { $lines[] = date('Y-m-d H:i:s') . ' ' . $s; };
$code = 200;
try {
    if (certs_enabled()) {
        certs_run(null, $log);
    }
    $last = control_setting('staffing_last_run');
    if ($last === null || $last <= date('Y-m-d H:i:s', time() - 55 * 60)) {
        control_setting_set('staffing_last_run', now());
        $log('Bemandingstjek');
        run_staffing_all(null, $log);
    } else {
        $log('Bemandingstjek springes over (kørte ' . $last . ')');
    }
    control_setting_set('cron_url_last_run', now());
} catch (Throwable $e) {
    error_log('[klatremusen] cron: ' . $e);
    $log('FEJL: ' . $e->getMessage());
    $code = 500;
} finally {
    flock($lock, LOCK_UN);
    fclose($lock);
}
@file_put_contents($dir . '/cron.log', implode("\n", $lines) . "\n", FILE_APPEND | LOCK_EX);
http_response_code($code);
echo implode("\n", $lines), "\n";
