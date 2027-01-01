<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

/* Offentlig tilmelding via klubbens tilmeldingslink (se lib/signup.php). */

$raw = (string)($_GET['token'] ?? '');
if (!signup_token_valid($raw)) {
    http_response_code(404);
    page_header('Ugyldigt link', 'page-auth');
    auth_card_start('Linket virker ikke', 'Tilmeldingslinket er udløbet eller lukket. Bed en administrator om et nyt.');
    echo '<a class="btn btn-primary" href="login">Gå til log ind</a></section>';
    page_footer();
    exit;
}

$error = null;
$sent = false;
$name = '';
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $name = trim(preg_replace('/[\s\p{C}]+/u', ' ', (string)($_POST['name'] ?? '')) ?? '');
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $ipKey = 'signup-ip:' . client_ip();
    if ($name === '' || mb_strlen($name) > 80) {
        $error = 'Skriv dit navn (højst 80 tegn).';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Skriv en gyldig e-mailadresse.';
    } elseif (too_many_failures($ipKey, SIGNUP_MAX_PER_IP) || signup_pending_count() >= SIGNUP_MAX_PENDING) {
        $error = 'Der er kommet for mange tilmeldinger. Prøv igen senere, eller kontakt en administrator.';
    } else {
        record_failure($ipKey);
        signup_request_add($name, $email);
        $sent = true;
    }
}

page_header('Tilmelding', 'page-auth');
if ($sent):
    auth_card_start('Tak, ' . $name, 'Din tilmelding er sendt. Når en administrator har godkendt den, får du en mail til <strong>' . h($email)
        . '</strong> med et link, hvor du vælger din adgangskode. Tjek også spam-mappen.');
    echo '<p class="muted small">Har du allerede en konto med den e-mail, så <a href="login">log ind</a> i stedet.</p></section>';
else:
    auth_card_start('Tilmeld dig ' . club_name(), 'Skriv dit navn og din e-mail. En administrator godkender tilmeldingen, og så får du en mail, hvor du opretter din konto.');
    form_error($error);
    ?>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span>Navn</span>
            <input type="text" name="name" value="<?= h($name) ?>" maxlength="80" autocomplete="name" required autofocus>
        </label>
        <label class="field"><span>E-mail</span>
            <input type="email" name="email" value="<?= h($email) ?>" maxlength="254" autocomplete="email" required>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Send tilmelding</button>
    </form>
    <p class="muted small center">Har du allerede en konto? <a href="login">Log ind</a></p>
    </section>
    <?php
endif;
page_footer();
