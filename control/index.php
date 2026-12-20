<?php
declare(strict_types=1);
const KM_CONTROL_PAGE = true;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/control_auth.php';
require __DIR__ . '/../lib/layout.php';

$a = ga_session_admin();
$state = ga_state($a);
if ($state === 'none') {
    if (!ga_exist()) {
        control_header('Opsætning');
        auth_card_start('Ingen globale administratorer', 'Opret den første globale administrator på serveren:<br><code>php bin/control.php create-admin din@email.dk "Dit navn"</code><br>Kommandoen giver et link, hvor du vælger adgangskode og registrerer din passkey.');
        echo '</section>';
        control_footer();
        exit;
    }
    redirect('login.php');
}
control_header('Kontrolpanel', $a);
if ($state === 'verify'): ?>
    <section class="card auth-card" id="ga-mfa"><h1>Bekræft med passkey</h1>
        <p class="muted">Bekræft dit login med din passkey.</p>
        <button type="button" class="btn btn-primary btn-block ga-verify">🔑 Brug passkey</button></section>
<?php elseif ($state === 'enroll'): ?>
    <section class="card auth-card" id="ga-enroll"><h1>Registrér en passkey</h1>
        <p class="muted">Globale administratorer skal altid bruge en passkey – ved login og når du bekræfter support-adgang hos en klub.</p>
        <label class="field"><span>Navn på nøglen</span><input type="text" name="key_name" value="Passkey" maxlength="100"></label>
        <button type="button" class="btn btn-primary btn-block ga-enroll">🔑 Registrér passkey</button></section>
<?php else: ?>
    <div id="control-app"><p class="muted">Henter…</p></div>
<?php endif;
control_footer(['control.js']);
