<?php
/**
 * Køres fast, fx hver time:
 *   17 * * * *  php /sti/til/klatremusen/bin/cron.php
 *
 * Tjekker bemandingen STAFFING_ALERT_DAYS dage før hvert event og efterlyser hjælpere på
 * Facebook eller advarer administratorer og koordinatorer pr. mail.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}
require __DIR__ . '/../lib/bootstrap.php';

if (APP_URL === '') {
    fwrite(STDERR, "Advarsel: APP_URL er ikke sat i config.local.php, så links i mails peger på http://localhost\n");
}
$log = check_staffing();
foreach ($log as $line) {
    echo date('Y-m-d H:i') . ' ' . $line . PHP_EOL;
}
