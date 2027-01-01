<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

if (!users_exist()) {
    redirect('setup');
}

$user = session_user();
$state = auth_state($user);
if (isset($_GET['next'])) {
    $_SESSION['login_next'] = safe_next($_GET['next']);
}
$next = safe_next($_SESSION['login_next'] ?? '');

if ($state === 'ok') {
    unset($_SESSION['login_next']);
    redirect($next);
}
if ($state === 'enroll') {
    redirect('account');
}

$error = null;
$email = '';
if ($state === 'none' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    $ipKey = 'login-ip:' . client_ip();
    $emailKey = 'login:' . $email;

    if (too_many_failures($ipKey, 30) || too_many_failures($emailKey, 8)) {
        $error = 'For mange mislykkede forsøg. Vent 15 minutter og prøv igen.';
    } else {
        $st = db()->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([$email]);
        $found = $st->fetch() ?: null;
        // Kør altid password_verify, så svartiden ikke afslører om e-mailen findes
        $hash = $found['password_hash'] ?? '$2y$10$qjXR9TYYYlv/55ACP2aBzeOUEea2P3DMIspc3z6fhR2Zxk0JS5YD6';
        if (password_verify($password, $hash) && $found) {
            if (password_needs_rehash($found['password_hash'], PASSWORD_DEFAULT)) {
                db()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([hash_password($password), $found['id']]);
            }
            login_user($found, !role_requires_mfa($found['role']));
            $state = auth_state($found);
            if ($state === 'ok') {
                unset($_SESSION['login_next']);
                redirect($next);
            }
            redirect($state === 'enroll' ? 'account' : 'login');
        }
        record_failure($ipKey, $emailKey);
        $error = 'Forkert e-mail eller adgangskode.';
    }
}

page_header('Log ind', 'page-auth');

if ($state === 'verify'):
    auth_card_start('Bekræft dit login', 'Hej ' . h($user['name']) . '. Som ' . h(mb_strtolower(role_label(real_role($user)))) . ' skal du bekræfte med din sikkerhedsnøgle.');
    ?>
    <div id="mfa" data-next="<?= h($next) ?>">
        <button type="button" class="btn btn-primary btn-large btn-block" id="use-key">🔑 Brug sikkerhedsnøgle</button>
        <p class="muted small center" id="key-status"></p>
        <details class="backup-details">
            <summary>Har du ikke din nøgle? Brug en backup-kode</summary>
            <form id="code-form" class="stack">
                <label class="field"><span>Backup-kode</span>
                    <input type="text" name="code" autocomplete="one-time-code" placeholder="xxxxx-xxxxx" maxlength="20" required>
                </label>
                <button type="submit" class="btn">Bekræft med backup-kode</button>
            </form>
        </details>
        <form method="post" action="logout" class="center">
            <?= csrf_field() ?>
            <button type="submit" class="link-btn">Annullér og log ud</button>
        </form>
    </div>
    </section>
    <?php
    page_footer(['login.js']);
    exit;
endif;

auth_card_start('Log ind');
form_error($error);
?>
    <form method="post" action="login" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span>E-mail</span>
            <input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus>
        </label>
        <label class="field"><span>Adgangskode</span>
            <input type="password" name="password" autocomplete="current-password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Log ind</button>
    </form>
    <p class="muted small center"><a href="forgot">Glemt adgangskode?</a></p>
    <div id="passkey-login" class="passkey-login" data-next="<?= h($next) ?>">
        <div class="or-line"><span>eller</span></div>
        <button type="button" class="btn btn-block" id="use-passkey">🔑 Log ind med passkey</button>
        <p class="muted small center" id="passkey-status">Uden adgangskode – med fingeraftryk, ansigt eller PIN på din enhed eller sikkerhedsnøgle.</p>
    </div>
</section>
<?php
page_footer(['login.js']);
