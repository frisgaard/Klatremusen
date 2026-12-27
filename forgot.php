<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

/*
 * Glemt adgangskode: brugeren beder selv om et link til at vælge en ny adgangskode.
 * Svaret er det samme, uanset om e-mailen findes, så siden ikke afslører hvem der er bruger.
 * Administratorer og koordinatorer skal stadig bekræfte med sikkerhedsnøgle/backup-kode bagefter.
 */

if (auth_state() === 'ok') {
    redirect('account');
}

$error = null;
$sent = false;
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $ipKey = 'forgot-ip:' . client_ip();
    $emailKey = 'forgot:' . $email;
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Skriv en gyldig e-mailadresse.';
    } elseif (too_many_failures($ipKey, 10) || too_many_failures($emailKey, 3)) {
        $error = 'Der er bedt om for mange links. Vent 15 minutter og prøv igen.';
    } else {
        // Tæller hvert forsøg, så der ikke kan sendes mange mails til samme adresse
        record_failure($ipKey, $emailKey);
        $st = db()->prepare('SELECT * FROM users WHERE email = ?');
        $st->execute([$email]);
        if ($u = $st->fetch()) {
            $link = app_url() . '/accept?token=' . create_user_token('reset', $u['email'], $u['name'], null, (int)$u['id'], null);
            send_mail($u['email'], 'Nulstil din adgangskode til ' . APP_NAME,
                "Hej {$u['name']}\n\nDer er bedt om at nulstille din adgangskode. Du kan vælge en ny her (linket virker i 24 timer og kan bruges én gang):\n$link\n\n"
                . (role_requires_mfa($u['role']) ? "Du skal stadig bekræfte med din sikkerhedsnøgle eller en backup-kode, når du logger ind.\n\n" : '')
                . "Har du ikke selv bedt om det, kan du se bort fra mailen – din adgangskode er uændret.\n");
        }
        $sent = true;
    }
}

page_header('Glemt adgangskode', 'page-auth');
if ($sent):
    auth_card_start('Tjek din mail', 'Hvis <strong>' . h($email) . '</strong> har en konto, har vi sendt et link til at vælge en ny adgangskode. Linket virker i 24 timer. Kommer der ingen mail, så tjek spam-mappen eller kontakt en administrator.');
    echo '<a class="btn btn-primary btn-block" href="login">Tilbage til log ind</a></section>';
else:
    auth_card_start('Glemt adgangskode', 'Skriv din e-mail, så sender vi et link, hvor du kan vælge en ny adgangskode.');
    form_error($error);
    ?>
    <form method="post" action="forgot" class="stack">
        <?= csrf_field() ?>
        <label class="field"><span>E-mail</span>
            <input type="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus>
        </label>
        <button type="submit" class="btn btn-primary btn-block">Send link</button>
    </form>
    <p class="muted small center"><a href="login">Tilbage til log ind</a></p>
    </section>
    <?php
endif;
page_footer();
