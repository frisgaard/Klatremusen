<?php
declare(strict_types=1);

/*
 * Subdomæner og HTTPS. Kan ikke køres via webserveren.
 *   CERT_MODE 'webhotel': tjek, at subdomænerne findes hos Simply og at HTTPS virker (cron, fx hvert 5. minut).
 *   CERT_MODE 'server':   hent certifikater fra Let's Encrypt via Simply.com DNS (cron, hvert minut).
 *
 *   php bin/certs.php run [<værtsnavn>]   – tjek / hent, forny og fjern
 *   php bin/certs.php list                – vis certifikaterne
 *   php bin/certs.php add <værtsnavn>     – bestil et certifikat til et andet <navn>.MAIN_DOMAIN
 *   php bin/certs.php renew <værtsnavn>   – forny nu (også et gyldigt certifikat)
 *   php bin/certs.php remove <værtsnavn>  – fjern et certifikat, der ikke hører til en klub
 *   php bin/certs.php vhosts              – skriv Apache-vhosts for alle gyldige certifikater igen
 *
 * Cron (som root, eller en bruger der må skrive i CERT_DIR og genindlæse webserveren):
 *   * * * * *  php /sti/til/klatremusen/bin/certs.php run >> /var/log/klatremusen-certs.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../lib/bootstrap.php';

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, 'Fejl: ' . $s . PHP_EOL); exit(1); }

[$cmd, $host] = array_pad(array_slice($argv, 1), 2, null);
$host = $host === null ? null : strtolower(trim($host, ". \t"));

try {
    switch ($cmd) {
        case 'run':
            certs_run($host, function (string $s): void { out(date('Y-m-d H:i:s') . ' ' . $s); });
            break;

        case 'list':
            foreach (control_db()->query('SELECT c.*, i.slug FROM certificates c LEFT JOIN installations i ON i.id = c.installation_id ORDER BY c.hostname') as $c) {
                out(sprintf('%-40s %-8s %-20s %s%s', $c['hostname'], $c['status'], $c['expires_at'] ?? '-', $c['slug'] ? 'klub ' . $c['slug'] : '',
                    $c['last_error'] ? '  [' . $c['last_error'] . ']' : ''));
            }
            break;

        case 'add':
        case 'renew':
            if (!$host) {
                fail("brug: $cmd <værtsnavn>");
            }
            if ($cmd === 'renew' && !cert_find($host)) {
                fail("intet certifikat til $host");
            }
            cert_request($host, null, $cmd === 'renew');
            out("Bestilt: $host – hentes ved næste kørsel af 'php bin/certs.php run'.");
            break;

        case 'remove':
            $c = $host ? cert_find($host) : null;
            if (!$c) {
                fail("intet certifikat til $host");
            }
            if ($c['installation_id'] !== null || $host === control_host()) {
                fail('certifikatet hører til en klub eller kontrolpanelet – slet klubben i stedet');
            }
            cert_release($host);
            out("Fjernes ved næste kørsel: $host");
            break;

        case 'vhosts':
            if (cert_mode() !== 'server' || CERT_VHOST_DIR === '') {
                fail('CERT_VHOST_DIR er ikke sat');
            }
            foreach (control_db()->query("SELECT hostname FROM certificates WHERE status = 'valid'") as $c) {
                cert_write_file(rtrim(CERT_VHOST_DIR, '/') . '/' . $c['hostname'] . '.conf', cert_vhost($c['hostname']));
                out('Skrevet: ' . $c['hostname'] . '.conf');
            }
            break;

        default:
            fail('ukendt kommando. Brug: run [værtsnavn] | list | add <værtsnavn> | renew <værtsnavn> | remove <værtsnavn> | vhosts');
    }
} catch (CertError $e) {
    fail($e->getMessage());
}
