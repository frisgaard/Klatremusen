<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$u = require_page_admin();
$saved = false;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    if (is_support($u)) {
        support_check_action($u, 'settings_save');
    }
    setting_set('facebook_page_id', trim(mb_substr((string)($_POST['facebook_page_id'] ?? ''), 0, 60)));
    // Tomt felt = behold det gemte token (det vises aldrig igen)
    $token = trim((string)($_POST['facebook_page_token'] ?? ''));
    if ($token !== '' || isset($_POST['facebook_clear'])) {
        setting_set('facebook_page_token', isset($_POST['facebook_clear']) ? '' : mb_substr($token, 0, 1000));
    }
    redirect('settings.php?saved=1');
}
$hasToken = setting('facebook_page_token') !== '';
page_header('Indstillinger');
?>
<section class="card">
    <h1>Indstillinger for <?= h(club_name()) ?></h1>
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-ok">Indstillingerne er gemt.</div><?php endif; ?>
    <form method="post" class="stack">
        <?= csrf_field() ?>
        <fieldset class="field"><legend>Klubbens Facebook-side</legend>
            <p class="muted small">Bruges til at efterlyse hjælpere med sikringskursus, når et kursus mangler instruktører få dage før. Kræver side-id og et sideadgangstoken med tilladelsen <em>pages_manage_posts</em>.</p>
            <label class="field"><span>Side-id</span><input type="text" name="facebook_page_id" value="<?= h(setting('facebook_page_id')) ?>" maxlength="60"></label>
            <label class="field"><span>Sideadgangstoken</span><input type="password" name="facebook_page_token" autocomplete="off"
                placeholder="<?= $hasToken ? 'Gemt – skriv et nyt for at skifte' : 'Ikke sat' ?>"></label>
            <?php if ($hasToken): ?><label class="check"><input type="checkbox" name="facebook_clear"> Fjern det gemte token</label><?php endif; ?>
        </fieldset>
        <div class="form-actions"><button type="submit" class="btn btn-primary">Gem</button></div>
    </form>
</section>
<section class="card">
    <h2>Support</h2>
    <p class="muted">Se hvornår klatremusens support har haft adgang til klubben, og afbryd en aktiv support-session.</p>
    <a class="btn" href="support.php">Support-adgang</a>
</section>
<?php
page_footer();
