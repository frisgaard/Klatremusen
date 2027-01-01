<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_admin();
page_header('Brugere', 'page-users');
?>
<section class="card">
    <h1>Invitér bruger</h1>
    <form id="invite-form" class="invite-form">
        <label class="field"><span>E-mail *</span><input type="email" name="email" maxlength="254" required></label>
        <label class="field"><span>Navn</span><input type="text" name="name" maxlength="80"></label>
        <label class="field"><span>Rolle</span>
            <select name="role">
                <option value="user">Bruger – kan stemme</option>
                <option value="coordinator">Koordinator – kan også oprette afstemninger</option>
                <option value="admin">Administrator – kan også styre brugere</option>
            </select>
        </label>
        <fieldset class="field" id="invite-levels" hidden>
            <legend>Instruktørniveauer</legend>
            <div class="checks"></div>
            <p class="muted small">Vælg kun det højeste niveau – de niveauer, det arver fra, følger automatisk med.</p>
        </fieldset>
        <button type="submit" class="btn btn-primary">Send invitation</button>
    </form>
    <p class="muted small">Koordinatorer og administratorer skal registrere en sikkerhedsnøgle (FIDO2), når de opretter kontoen.</p>
</section>
<div id="signup-app"></div>
<div id="users-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['users.js']);
