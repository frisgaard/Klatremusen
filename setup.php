<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

// Kun tilgængelig indtil den første bruger er oprettet
if (users_exist()) {
    redirect('login.php');
}

$error = null;
$name = $email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $name = trim((string)($_POST['name'] ?? ''));
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $password = (string)($_POST['password'] ?? '');
    if ($name === '' || mb_strlen($name) > 80) {
        $error = 'Skriv dit navn.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'E-mailadressen er ugyldig.';
    } else {
        $error = validate_password($password, (string)($_POST['confirm'] ?? ''));
    }
    if (!$error) {
        $db = db();
        $db->exec('BEGIN IMMEDIATE');
        if (users_exist()) {
            $db->exec('ROLLBACK');
            redirect('login.php');
        }
        $db->prepare("INSERT INTO users (email, name, password_hash, role, created_at) VALUES (?,?,?,'admin',?)")
           ->execute([$email, $name, hash_password($password), now()]);
        $uid = (int)$db->lastInsertId();
        $db->exec('COMMIT');
        $st = $db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$uid]);
        login_user($st->fetch(), false);
        redirect('account.php');
    }
}

page_header('Opsætning', 'page-auth');
auth_card_start('Opret første administrator', 'Der er ingen brugere endnu. Opret administratorkontoen – bagefter registrerer du en sikkerhedsnøgle (FIDO2) og får backup-koder.');
form_error($error);
?>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span>Navn</span><input type="text" name="name" value="<?= h($name) ?>" maxlength="80" required autofocus></label>
        <label class="field"><span>E-mail</span><input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required></label>
        <label class="field"><span>Adgangskode (mindst <?= PASSWORD_MIN_LENGTH ?> tegn)</span>
            <input type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
        <label class="field"><span>Gentag adgangskode</span>
            <input type="password" name="confirm" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
        <button type="submit" class="btn btn-primary btn-block">Opret administrator</button>
    </form>
</section>
<?php
page_footer();
