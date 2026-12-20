<?php
declare(strict_types=1);

/*
 * Nødværktøj til kommandolinjen for én klub (kan ikke køres via webserveren).
 * Klubben vælges med --club=<subdomæne>.
 *
 *   php bin/admin.php --club=<subdomæne> list
 *   php bin/admin.php --club=… create-admin <email> "<navn>"     – spørger efter adgangskode
 *   php bin/admin.php --club=… reset-2fa <email>                 – fjerner nøgler og backup-koder
 *   php bin/admin.php --club=… reset-link <email>                – laver et link til ny adgangskode
 *   php bin/admin.php --club=… make-admin <email>                – gør en bruger til administrator
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../lib/bootstrap.php';

function out(string $s): void { fwrite(STDOUT, $s . PHP_EOL); }
function fail(string $s): never { fwrite(STDERR, 'Fejl: ' . $s . PHP_EOL); exit(1); }

function user_by_email(string $email): array
{
    $st = db()->prepare('SELECT * FROM users WHERE email = ?');
    $st->execute([mb_strtolower($email)]);
    return $st->fetch() ?: fail("ingen bruger med e-mail $email");
}

function ask_password(): string
{
    fwrite(STDOUT, 'Adgangskode: ');
    @system('stty -echo');
    $pw = rtrim((string)fgets(STDIN), "\r\n");
    @system('stty echo');
    fwrite(STDOUT, PHP_EOL . 'Gentag: ');
    @system('stty -echo');
    $pw2 = rtrim((string)fgets(STDIN), "\r\n");
    @system('stty echo');
    fwrite(STDOUT, PHP_EOL);
    if ($err = validate_password($pw, $pw2)) {
        fail($err);
    }
    return $pw;
}

$club = null;
$args = [];
foreach (array_slice($argv, 1) as $a) {
    if (str_starts_with($a, '--club=')) {
        $club = substr($a, 7);
    } else {
        $args[] = $a;
    }
}
[$cmd, $a1, $a2] = array_pad($args, 3, null);
if ($cmd && $club === null) {
    fail('vælg klub med --club=<subdomæne> (se php bin/control.php list)');
}
if ($club !== null) {
    $inst = find_installation_by_slug($club) ?: fail("ingen klub med subdomænet $club");
    tenant_select($inst);
}

switch ($cmd) {
    case 'list':
        foreach (db()->query('SELECT u.*, (SELECT COUNT(*) FROM webauthn_credentials w WHERE w.user_id = u.id) AS k FROM users u ORDER BY id') as $u) {
            out(sprintf('%-4d %-32s %-12s %-24s nøgler: %d', $u['id'], $u['email'], $u['role'], $u['name'], $u['k']));
        }
        break;

    case 'create-admin':
        if (!$a1 || !$a2 || !filter_var($a1, FILTER_VALIDATE_EMAIL)) {
            fail('brug: create-admin <email> "<navn>"');
        }
        $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
        $st->execute([mb_strtolower($a1)]);
        if ($st->fetchColumn()) {
            fail('e-mailen findes allerede – brug make-admin');
        }
        db()->prepare("INSERT INTO users (email, name, password_hash, role, created_at) VALUES (?,?,?,'admin',?)")
            ->execute([mb_strtolower($a1), $a2, hash_password(ask_password()), now()]);
        out("Administrator oprettet. Log ind og registrér en sikkerhedsnøgle.");
        break;

    case 'make-admin':
        $u = user_by_email((string)$a1);
        db()->prepare("UPDATE users SET role = 'admin', session_version = session_version + 1 WHERE id = ?")->execute([$u['id']]);
        out("{$u['name']} er nu administrator.");
        break;

    case 'reset-2fa':
        $u = user_by_email((string)$a1);
        db()->prepare('DELETE FROM webauthn_credentials WHERE user_id = ?')->execute([$u['id']]);
        db()->prepare('DELETE FROM backup_codes WHERE user_id = ?')->execute([$u['id']]);
        db()->prepare('UPDATE users SET session_version = session_version + 1 WHERE id = ?')->execute([$u['id']]);
        out("Nøgler og backup-koder er fjernet for {$u['name']}. Ny nøgle registreres ved næste login.");
        break;

    case 'reset-link':
        $u = user_by_email((string)$a1);
        $raw = create_user_token('reset', $u['email'], $u['name'], null, (int)$u['id'], null);
        out('Link (virker i 24 timer): ' . app_url() . '/accept.php?token=' . $raw);
        break;

    default:
        out(trim(substr((string)file_get_contents(__FILE__), strpos((string)file_get_contents(__FILE__), '/*') + 2, 400), " */\n"));
        exit($cmd ? 1 : 0);
}
