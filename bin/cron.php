<?php
/**
 * Køres fast, fx hver time:
 *   17 * * * *  php /sti/til/klatremusen/bin/cron.php
 *
 * Tjekker for hver aktiv klub bemandingen STAFFING_ALERT_DAYS dage før hvert event og efterlyser
 * hjælpere på Facebook eller advarer administratorer og koordinatorer pr. mail.
 * Med --club=<subdomæne> køres kun for én klub.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../lib/bootstrap.php';

$only = null;
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--club=')) {
        $only = substr($a, 7);
    }
}
each_installation(function (array $inst) use ($only) {
    if ($only !== null && $inst['slug'] !== $only) {
        return;
    }
    foreach (check_staffing() as $line) {
        echo date('Y-m-d H:i') . ' [' . $inst['slug'] . '] ' . $line . PHP_EOL;
    }
});
