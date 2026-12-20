<?php
declare(strict_types=1);

/*
 * Globale administratorer (kontrolpanelet). Login kræver altid adgangskode + passkey.
 * Deres passkeys hører til hoveddomænet (MAIN_DOMAIN) og kan derfor også bruges til at bekræfte
 * en support-adgang på en klubs subdomæne – men en klubs egne brugere kan ikke bruge dem.
 */

require_once __DIR__ . '/webauthn.php';

function ga_find(int $id): ?array
{
    $st = control_db()->prepare('SELECT * FROM global_admins WHERE id = ?');
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function ga_find_by_email(string $email): ?array
{
    $st = control_db()->prepare('SELECT * FROM global_admins WHERE email = ?');
    $st->execute([mb_strtolower($email)]);
    return $st->fetch() ?: null;
}

function ga_exist(): bool
{
    return (bool)control_db()->query('SELECT 1 FROM global_admins LIMIT 1')->fetchColumn();
}

/** Den globale administrator i sessionen (uanset om passkey er bekræftet) */
function ga_session_admin(): ?array
{
    $id = (int)($_SESSION['ga'] ?? 0);
    if ($id <= 0) {
        return null;
    }
    $a = ga_find($id);
    if (!$a || (int)$a['session_version'] !== (int)($_SESSION['ga_sv'] ?? -1)) {
        ga_logout();
        return null;
    }
    return $a;
}

function ga_key_count(int $adminId): int
{
    $st = control_db()->prepare('SELECT COUNT(*) FROM global_admin_keys WHERE admin_id = ?');
    $st->execute([$adminId]);
    return (int)$st->fetchColumn();
}

/** none / verify (mangler passkey) / enroll (skal registrere første passkey) / ok */
function ga_state(?array $a = null): string
{
    $a = $a ?? ga_session_admin();
    if (!$a) {
        return 'none';
    }
    if (!empty($_SESSION['ga_mfa'])) {
        return 'ok';
    }
    return ga_key_count((int)$a['id']) > 0 ? 'verify' : 'enroll';
}

function ga_current(): ?array
{
    $a = ga_session_admin();
    return $a && ga_state($a) === 'ok' ? $a : null;
}

function ga_login(array $a): void
{
    session_regenerate_id(true);
    $_SESSION['ga'] = (int)$a['id'];
    $_SESSION['ga_sv'] = (int)$a['session_version'];
    $_SESSION['ga_mfa'] = false;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    control_db()->prepare('UPDATE global_admins SET last_login_at = ? WHERE id = ?')->execute([now(), $a['id']]);
}

function ga_logout(): void
{
    $_SESSION = ['ctx' => $_SESSION['ctx'] ?? null];
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
}

function ga_too_many(string $key, int $max = 8, int $window = 900): bool
{
    control_db()->prepare('DELETE FROM control_failures WHERE created_at < ?')->execute([time() - 86400]);
    $st = control_db()->prepare('SELECT COUNT(*) FROM control_failures WHERE k = ? AND created_at > ?');
    $st->execute([$key, time() - $window]);
    return (int)$st->fetchColumn() >= $max;
}

function ga_record_failure(string ...$keys): void
{
    $st = control_db()->prepare('INSERT INTO control_failures (k, created_at) VALUES (?, ?)');
    foreach ($keys as $k) {
        $st->execute([$k, time()]);
    }
}

/* ------------------------------------------------------------------ passkeys */

function ga_keys(int $adminId): array
{
    $st = control_db()->prepare('SELECT * FROM global_admin_keys WHERE admin_id = ? ORDER BY id');
    $st->execute([$adminId]);
    return $st->fetchAll();
}

function ga_create_args(array $a): object
{
    $exclude = array_map(fn($c) => b64url_decode($c['credential_id']), ga_keys((int)$a['id']));
    $w = wa(main_domain());
    $args = $w->getCreateArgs(hash('sha256', 'klatremusen-global-' . $a['id'], true), $a['email'], $a['name'],
        120, true, 'required', null, $exclude);
    $args->publicKey->attestation = 'none';
    wa_store_challenge('ga-create', $w->getChallenge());
    return $args;
}

function ga_finish_create(array $a, array $in, string $name): void
{
    $challenge = wa_take_challenge('ga-create');
    $clientDataJSON = b64url_decode((string)($in['clientDataJSON'] ?? ''));
    wa_check_client_data($clientDataJSON);
    try {
        $data = wa(main_domain())->processCreate($clientDataJSON, b64url_decode((string)($in['attestationObject'] ?? '')),
            $challenge, true, true, false);
    } catch (Throwable $e) {
        throw new ApiError('Passkey kunne ikke registreres: ' . $e->getMessage(), 400);
    }
    control_db()->prepare('INSERT INTO global_admin_keys (admin_id, credential_id, public_key, sign_count, name, created_at) VALUES (?,?,?,?,?,?)')
        ->execute([$a['id'], b64url_encode($data->credentialId), $data->credentialPublicKey, (int)$data->signatureCounter,
                   $name !== '' ? $name : 'Passkey', now()]);
}

/** Udfordring til at bekræfte en global administrator med passkey (brugerbekræftelse kræves) */
function ga_get_args(int $adminId, string $purpose): object
{
    $ids = array_map(fn($c) => b64url_decode($c['credential_id']), ga_keys($adminId));
    if (!$ids) {
        throw new ApiError('Der er ingen passkey registreret.', 400);
    }
    $w = wa(main_domain());
    $args = $w->getGetArgs($ids, 120, true, true, true, true, true, 'required');
    wa_store_challenge($purpose, $w->getChallenge());
    return $args;
}

function ga_finish_get(int $adminId, array $in, string $purpose): void
{
    $challenge = wa_take_challenge($purpose);
    $st = control_db()->prepare('SELECT * FROM global_admin_keys WHERE credential_id = ? AND admin_id = ?');
    $st->execute([(string)($in['id'] ?? ''), $adminId]);
    $cred = $st->fetch();
    if (!$cred) {
        throw new ApiError('Passkeyen hører ikke til den globale administrator.', 403);
    }
    $clientDataJSON = b64url_decode((string)($in['clientDataJSON'] ?? ''));
    wa_check_client_data($clientDataJSON);
    $w = wa(main_domain());
    try {
        $w->processGet($clientDataJSON, b64url_decode((string)($in['authenticatorData'] ?? '')),
            b64url_decode((string)($in['signature'] ?? '')), $cred['public_key'], $challenge, (int)$cred['sign_count'], true, true);
    } catch (Throwable $e) {
        error_log('[klatremusen] global passkey: ' . $e->getMessage());
        throw new ApiError('Passkeyen kunne ikke bekræftes.', 403);
    }
    control_db()->prepare('UPDATE global_admin_keys SET sign_count = ?, last_used_at = ? WHERE id = ?')
        ->execute([(int)($w->getSignatureCounter() ?? $cred['sign_count']), now(), $cred['id']]);
}

/* ------------------------------------------------------------- invitationer */

/** Invitation til en ny global administrator (eller den første, via bin/control.php). Returnerer linket. */
function ga_create_invite(string $email, string $name, ?int $createdBy): string
{
    $raw = bin2hex(random_bytes(24));
    control_db()->prepare('DELETE FROM global_admin_invites WHERE email = ? AND used_at IS NULL')->execute([$email]);
    control_db()->prepare('INSERT INTO global_admin_invites (token_hash, email, name, created_by, created_at, expires_at) VALUES (?,?,?,?,?,?)')
        ->execute([hash('sha256', $raw), $email, $name, $createdBy, now(), (new DateTimeImmutable('+2 days'))->format('Y-m-d H:i:s')]);
    $link = control_url() . '/accept.php?token=' . $raw;
    send_mail($email, 'Invitation: global administrator i klatremusen',
        "Hej" . ($name !== '' ? " $name" : '') . "\n\nDu er inviteret som global administrator i klatremusens kontrolpanel.\n"
        . "Opret din konto og din passkey her (linket virker i 2 dage):\n$link\n");
    return $link;
}

function ga_find_invite(string $raw): ?array
{
    if (!preg_match('/^[a-f0-9]{48}$/', $raw)) {
        return null;
    }
    $st = control_db()->prepare('SELECT * FROM global_admin_invites WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?');
    $st->execute([hash('sha256', $raw), now()]);
    return $st->fetch() ?: null;
}

/* ------------------------------------------------------------------ layout */

function control_header(string $title, ?array $admin = null): void
{
    ?><!DOCTYPE html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <title><?= h($title) ?> · <?= h(APP_NAME) ?> kontrolpanel</title>
    <link rel="stylesheet" href="../assets/style.css?v=20">
</head>
<body class="page-control">
<header class="topbar">
    <div class="wrap topbar-inner">
        <a class="brand" href="./"><span class="brand-mark" aria-hidden="true">✓</span> <?= h(APP_NAME) ?> <span class="muted small">kontrolpanel</span></a>
        <?php if ($admin): ?>
        <nav class="nav">
            <form method="post" action="logout.php" class="nav-logout">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <span class="nav-user" title="<?= h($admin['email']) ?>"><?= h($admin['name']) ?></span>
                <button type="submit" class="btn btn-small btn-ghost">Log ud</button>
            </form>
        </nav>
        <?php endif; ?>
    </div>
</header>
<main class="wrap">
<?php
}

function control_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="footer wrap"><?= h(APP_NAME) ?> · globalt kontrolpanel</footer>
<script src="../assets/vendor/jquery.min.js"></script>
<script src="../assets/common.js?v=20"></script>
<?php foreach ($scripts as $s): ?><script src="../assets/<?= h($s) ?>?v=20"></script><?php endforeach; ?>
</body>
</html>
<?php
}

function control_check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Formularen er udløbet. Gå tilbage, genindlæs siden og prøv igen.');
    }
}
