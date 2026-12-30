<?php
declare(strict_types=1);

/*
 * Kontrolpanel fra kommandolinjen (kan ikke køres via webserveren).
 *
 *   php bin/control.php create-admin <email> "<navn>"         – invitation til global administrator
 *   php bin/control.php reset-passkeys <email>                 – fjern en global administrators passkeys
 *   php bin/control.php list                                   – vis installationer
 *   php bin/control.php create-installation <subdomæne> "<klubnavn>" <admin-email> [--domain=eget.domæne.dk]
 *   php bin/control.php import-sqlite <subdomæne> "<klubnavn>" <sti/til/klatremusen.sqlite> [--domain=...]
 *   php bin/control.php htaccess <subdomæne>                   – .htaccess til klubbens eget domæne
 *   php bin/control.php mail-test <email>                      – send en testmail (tjek SMTP-opsætningen)
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/control_auth.php';

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, 'Fejl: ' . $s . PHP_EOL); exit(1); }

$args = [];
$opts = [];
foreach (array_slice($argv, 1) as $a) {
    if (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opts[$m[1]] = $m[2];
    } else {
        $args[] = $a;
    }
}
[$cmd, $a1, $a2, $a3] = array_pad($args, 4, null);

function cli_domain(array $opts): ?string
{
    $d = strtolower(trim((string)($opts['domain'] ?? ''), ". /"));
    if ($d === '') {
        return null;
    }
    if (!valid_domain($d) || $d === main_domain() || str_ends_with($d, '.' . main_domain())) {
        fail("ugyldigt domæne: $d");
    }
    return $d;
}

function set_domain(array $inst, ?string $d): array
{
    if ($d !== null) {
        control_db()->prepare('UPDATE installations SET custom_domain = ? WHERE id = ?')->execute([$d, $inst['id']]);
    }
    return find_installation((int)$inst['id']);
}

try {
    switch ($cmd) {
        case 'create-admin':
            if (!$a1 || !filter_var($a1, FILTER_VALIDATE_EMAIL)) {
                fail('brug: create-admin <email> "<navn>"');
            }
            if (ga_find_by_email(mb_strtolower($a1))) {
                fail('der findes allerede en global administrator med den e-mail');
            }
            out('Invitation (virker i 2 dage): ' . ga_create_invite(mb_strtolower($a1), (string)$a2, null));
            break;

        case 'reset-passkeys':
            $ga = ga_find_by_email(mb_strtolower((string)$a1)) ?: fail("ingen global administrator med e-mail $a1");
            control_db()->prepare('DELETE FROM global_admin_keys WHERE admin_id = ?')->execute([$ga['id']]);
            out("Passkeys er fjernet for {$ga['name']}. En ny registreres ved næste login.");
            break;

        case 'mail-test':
            if (!$a1 || !filter_var($a1, FILTER_VALIDATE_EMAIL)) {
                fail('brug: mail-test <email>');
            }
            if (MAIL_FROM === '') {
                fail('MAIL_FROM er ikke sat i config.local.php');
            }
            out('Afsender: ' . MAIL_FROM);
            out(SMTP_HOST === ''
                ? 'Metode:   PHP mail() (SMTP_HOST er ikke sat)'
                : 'Metode:   SMTP ' . SMTP_HOST . ':' . SMTP_PORT . ' (' . SMTP_SECURE . ')' . (SMTP_USER !== '' ? ', login som ' . SMTP_USER : ', uden login'));
            if (!mail_send($a1, 'Testmail fra ' . APP_NAME, "Hej\n\nDette er en testmail fra " . APP_NAME . ".\nKommer den frem, er mailopsætningen i orden.\n\nÆ Ø Å æ ø å\n")) {
                fail('mailen kunne ikke sendes: ' . mail_last_error());
            }
            out(SMTP_HOST === ''
                ? 'mail() tog imod mailen. Kommer den ikke frem, så sæt SMTP_HOST, SMTP_USER og SMTP_PASS.'
                : "Serveren tog imod mailen til $a1. Tjek indbakken (og spam).");
            break;

        case 'list':
            foreach (control_db()->query('SELECT * FROM installations ORDER BY slug') as $i) {
                out(sprintf('%-20s %-10s %-30s %-28s %s%s', $i['slug'], $i['status'], $i['name'], tenant_prefix($i['slug']) . '*', tenant_url($i),
                    $i['custom_domain'] ? ' (' . tenant_public_url($i) . ')' : ''));
            }
            break;

        case 'create-installation':
            if (!$a1 || !$a2 || !$a3 || !filter_var($a3, FILTER_VALIDATE_EMAIL)) {
                fail('brug: create-installation <subdomæne> "<klubnavn>" <admin-email> [--domain=...]');
            }
            $d = cli_domain($opts);
            $inst = set_domain(provision_installation(mb_strtolower($a1), $a2, mb_strtolower($a3), null), $d);
            out('Oprettet: ' . tenant_public_url($inst));
            out('Invitation til administratoren: ' . invite_installation_admin($inst, mb_strtolower($a3)));
            break;

        case 'import-sqlite':
            if (!$a1 || !$a2 || !$a3 || !is_file($a3)) {
                fail('brug: import-sqlite <subdomæne> "<klubnavn>" <sti/til/klatremusen.sqlite> [--domain=...]');
            }
            $d = cli_domain($opts);
            require_once __DIR__ . '/../lib/legacy_sqlite.php';
            // Arbejd på en kopi, så den gamle fil ikke ændres
            $copy = tempnam(sys_get_temp_dir(), 'kmimp');
            copy($a3, $copy);
            $lite = new PDO('sqlite:' . $copy, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            legacy_migrate($lite);
            $admin = $lite->query("SELECT email FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetchColumn() ?: '';
            $inst = set_domain(provision_installation(mb_strtolower($a1), $a2, (string)$admin, null, false), $d);
            tenant_select($inst);
            $my = db();
            $tables = ['users', 'user_tokens', 'webauthn_credentials', 'backup_codes', 'instructor_levels', 'user_levels', 'categories',
                'category_levels', 'schedules', 'polls', 'options', 'participants', 'votes', 'comments', 'assignments',
                'assignment_cancellations', 'staffing_alerts'];
            $my->exec('SET FOREIGN_KEY_CHECKS = 0');
            $my->beginTransaction();
            foreach ($tables as $t) {
                $liteCols = array_column($lite->query("PRAGMA table_info($t)")->fetchAll(), 'name');
                if (!$liteCols) {
                    continue;
                }
                $st = $my->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
                $st->execute([tenant_prefix($inst['slug']) . $t]);
                $cols = array_values(array_intersect($liteCols, $st->fetchAll(PDO::FETCH_COLUMN)));
                $ins = $my->prepare("INSERT INTO $t (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')');
                $n = 0;
                foreach ($lite->query("SELECT \"" . implode('","', $cols) . "\" FROM $t") as $row) {
                    $ins->execute(array_values($row));
                    $n++;
                }
                out(sprintf('  %-26s %d', $t, $n));
            }
            $my->commit();
            $my->exec('SET FOREIGN_KEY_CHECKS = 1');
            @unlink($copy);
            out('Importeret: ' . tenant_public_url($inst));
            out('Brugerne logger ind som før. Passkeys virker kun, hvis klubben bruger samme domæne som før (registrér det med --domain).');
            break;

        case 'htaccess':
            $inst = find_installation_by_slug((string)$a1) ?: fail("ingen installation med subdomænet $a1");
            fwrite(STDOUT, proxy_htaccess($inst));
            break;

        default:
            $src = (string)file_get_contents(__FILE__);
            out(trim(substr($src, strpos($src, '/*') + 2, strpos($src, '*/') - strpos($src, '/*') - 2), " *\n"));
            exit($cmd ? 1 : 0);
    }
} catch (ApiError $e) {
    fail($e->getMessage());
}
