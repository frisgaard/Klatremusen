<?php
declare(strict_types=1);
const KM_CONTROL_PAGE = true;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/control_auth.php';
require __DIR__ . '/../lib/layout.php';

if (ga_session_admin()) {
    redirect('./');
}
$error = null;
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    control_check_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $ipKey = 'ga-ip:' . client_ip();
    $emailKey = 'ga-email:' . $email;
    if (ga_too_many($ipKey, 30) || ga_too_many($emailKey, 8)) {
        $error = 'For mange forkerte forsøg. Vent et kvarter og prøv igen.';
    } else {
        $a = ga_find_by_email($email);
        if ($a && password_verify((string)($_POST['password'] ?? ''), $a['password_hash'])) {
            ga_login($a);
            redirect('./');
        }
        ga_record_failure($ipKey, $emailKey);
        $error = 'Forkert e-mail eller adgangskode.';
    }
}
control_header('Log ind');
auth_card_start('Kontrolpanel', 'Kun for klatremusens globale administratorer. Efter adgangskoden skal du bekræfte med din passkey.');
form_error($error);
?>
    <form method="post" class="stack">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <label class="field"><span>E-mail</span><input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus></label>
        <label class="field"><span>Adgangskode</span><input type="password" name="password" autocomplete="current-password" required></label>
        <button type="submit" class="btn btn-primary btn-block">Log ind</button>
    </form>
</section>
<?php
control_footer();
