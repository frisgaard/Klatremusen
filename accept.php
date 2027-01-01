<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$raw = (string)($_GET['token'] ?? '');
$token = find_user_token($raw);
$error = null;

if ($token && $token['type'] === 'invite') {
    $st = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $st->execute([$token['email']]);
    if ($st->fetchColumn()) {
        $token = null; // e-mailen er allerede i brug
    }
}

if (!$token) {
    http_response_code(404);
    page_header('Ugyldigt link', 'page-auth');
    auth_card_start('Linket er ugyldigt', 'Linket er udløbet, allerede brugt eller forkert. Bed en administrator om et nyt.');
    echo '<a class="btn btn-primary" href="login">Gå til log ind</a></section>';
    page_footer();
    exit;
}

$isInvite = $token['type'] === 'invite';
$name = $token['name'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $password = (string)($_POST['password'] ?? '');
    $error = validate_password($password, (string)($_POST['confirm'] ?? ''));
    if ($isInvite) {
        $name = trim((string)($_POST['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 80) {
            $error = 'Skriv dit navn (højst 80 tegn).';
        }
    }
    if (!$error) {
        $db = db();
        $db->beginTransaction();
        try {
            $upd = $db->prepare('UPDATE user_tokens SET used_at = ? WHERE id = ? AND used_at IS NULL');
            $upd->execute([now(), $token['id']]);
            if ($upd->rowCount() !== 1) {
                throw new RuntimeException('token already used');
            }
            if ($isInvite) {
                $db->prepare('INSERT INTO users (email, name, password_hash, role, created_at) VALUES (?,?,?,?,?)')
                   ->execute([mb_strtolower($token['email']), $name, hash_password($password), $token['role'], now()]);
                $uid = (int)$db->lastInsertId();
                $db->prepare('INSERT INTO user_levels (user_id, level_id) SELECT ?, level_id FROM user_token_levels WHERE token_id = ?')
                   ->execute([$uid, $token['id']]);
            } else {
                $uid = (int)$token['user_id'];
                $db->prepare('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?')
                   ->execute([hash_password($password), $uid]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollBack();
            error_log('[klatremusen] accept: ' . $e->getMessage());
            redirect('accept?token=' . rawurlencode($raw));
        }
        $st = $db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$uid]);
        $u = $st->fetch();
        login_user($u, !role_requires_mfa($u['role']));
        $state = auth_state($u);
        redirect($state === 'ok' ? './' : ($state === 'enroll' ? 'account' : 'login'));
    }
}

page_header($isInvite ? 'Opret konto' : 'Ny adgangskode', 'page-auth');
if ($isInvite) {
    auth_card_start('Velkommen til ' . APP_NAME,
        'Du er inviteret som <strong>' . h(mb_strtolower(role_label((string)$token['role']))) . '</strong>. Vælg dit navn og en adgangskode.'
        . (role_requires_mfa((string)$token['role']) ? ' Derefter skal du registrere en sikkerhedsnøgle (FIDO2).' : ''));
} else {
    auth_card_start('Vælg ny adgangskode');
}
form_error($error);
?>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span>E-mail</span>
            <input type="email" value="<?= h($token['email']) ?>" autocomplete="username" readonly>
        </label>
        <?php if ($isInvite): ?>
        <label class="field"><span>Dit navn</span>
            <input type="text" name="name" value="<?= h($name) ?>" maxlength="80" required autofocus>
        </label>
        <?php endif; ?>
        <label class="field"><span>Adgangskode (mindst <?= PASSWORD_MIN_LENGTH ?> tegn)</span>
            <input type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required <?= $isInvite ? '' : 'autofocus' ?>>
        </label>
        <label class="field"><span>Gentag adgangskode</span>
            <input type="password" name="confirm" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block"><?= $isInvite ? 'Opret konto' : 'Gem adgangskode' ?></button>
    </form>
</section>
<?php
page_footer();
