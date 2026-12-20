<?php
declare(strict_types=1);
const KM_CONTROL_PAGE = true;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/control_auth.php';
require __DIR__ . '/../lib/layout.php';

$raw = (string)($_GET['token'] ?? '');
$inv = ga_find_invite($raw);
if ($inv && ga_find_by_email($inv['email'])) {
    $inv = null;
}
if (!$inv) {
    http_response_code(404);
    control_header('Ugyldigt link');
    auth_card_start('Linket er ugyldigt', 'Invitationen er udløbet, allerede brugt eller forkert.');
    echo '</section>';
    control_footer();
    exit;
}
$error = null;
$name = $inv['name'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    control_check_csrf();
    $name = trim((string)($_POST['name'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $error = ($name === '' || mb_strlen($name) > 80) ? 'Skriv dit navn.' : validate_password($password, (string)($_POST['confirm'] ?? ''));
    if (!$error) {
        $db = control_db();
        $db->beginTransaction();
        $upd = $db->prepare('UPDATE global_admin_invites SET used_at = ? WHERE id = ? AND used_at IS NULL');
        $upd->execute([now(), $inv['id']]);
        if ($upd->rowCount() !== 1) {
            $db->rollBack();
            redirect('login.php');
        }
        $db->prepare('INSERT INTO global_admins (email, name, password_hash, created_at) VALUES (?,?,?,?)')
           ->execute([$inv['email'], $name, hash_password($password), now()]);
        $id = (int)$db->lastInsertId();
        $db->commit();
        ga_login(ga_find($id));
        redirect('./');
    }
}
control_header('Opret konto');
auth_card_start('Global administrator', 'Opret din konto til klatremusens kontrolpanel. Bagefter registrerer du en passkey – den skal bruges ved hvert login og til support-adgang hos klubberne.');
form_error($error);
?>
    <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <label class="field"><span>E-mail</span><input type="email" value="<?= h($inv['email']) ?>" disabled></label>
        <label class="field"><span>Navn</span><input type="text" name="name" value="<?= h($name) ?>" maxlength="80" required></label>
        <label class="field"><span>Adgangskode (mindst <?= PASSWORD_MIN_LENGTH ?> tegn)</span><input type="password" name="password" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
        <label class="field"><span>Gentag adgangskode</span><input type="password" name="confirm" minlength="<?= PASSWORD_MIN_LENGTH ?>" autocomplete="new-password" required></label>
        <button type="submit" class="btn btn-primary btn-block">Opret konto</button>
    </form>
</section>
<?php
control_footer();
