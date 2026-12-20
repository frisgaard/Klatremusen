<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

/* Klubbens egne indstillinger: Facebook-efterlysning af hjælpere og bemandingstjek. Kun administratorer. */

$u = require_page_admin();
$msg = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $action = (string)($_POST['action'] ?? 'save');
    if (is_support($u)) {
        support_check_action($u, 'settings_' . $action);
    }
    $str = fn(string $k, int $max) => trim(mb_substr(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', '', (string)($_POST[$k] ?? '')) ?? '', 0, $max));
    if ($action === 'save') {
        $days = filter_var($_POST['staffing_alert_days'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 30]]);
        $pageId = $str('facebook_page_id', 60);
        $appId = $str('facebook_app_id', 60);
        $text = str_replace("\r\n", "\n", $str('facebook_message', 2000));
        if ($days === false) {
            $msg = ['error', 'Antal dage skal være et helt tal fra 1 til 30.'];
        } elseif ($pageId !== '' && !preg_match('/^[A-Za-z0-9.]{1,60}$/', $pageId)) {
            $msg = ['error', 'Side-id skal være sidens nummer (eller brugernavn) – kun bogstaver, tal og punktum.'];
        } elseif ($appId !== '' && !preg_match('/^\d{5,30}$/', $appId)) {
            $msg = ['error', 'App-id består kun af tal.'];
        } else {
            setting_set('facebook_enabled', isset($_POST['facebook_enabled']) ? '1' : '0');
            setting_set('staffing_alert_days', (string)$days);
            if ($pageId !== setting('facebook_page_id')) {
                setting_set('facebook_page_name', '');
            }
            setting_set('facebook_page_id', $pageId);
            setting_set('facebook_app_id', $appId);
            setting_set('facebook_message', $text === '' || $text === FACEBOOK_DEFAULT_MESSAGE ? '' : $text);
            // Hemmeligheder vises aldrig igen: tomt felt = behold den gemte
            foreach (['facebook_page_token' => 1000, 'facebook_app_secret' => 200] as $k => $max) {
                $v = $str($k, $max);
                if (isset($_POST[$k . '_clear'])) {
                    setting_set($k . '_enc', '');
                } elseif ($v !== '') {
                    setting_set($k . '_enc', encrypt_secret($v));
                }
            }
            redirect('settings.php?saved=1');
        }
    } elseif ($action === 'test') {
        [$ok, $txt] = facebook_test();
        $msg = $ok ? ['ok', 'Forbindelsen virker. Opslag lægges på siden "' . $txt . '".'] : ['error', $txt];
    } elseif ($action === 'exchange') {
        $user = $str('user_token', 1000);
        [$ok, $txt] = $user === '' ? [false, 'Indsæt et brugertoken.'] : facebook_exchange_token($user);
        $msg = $ok ? ['ok', 'Der er gemt et sideadgangstoken til "' . $txt . '", som ikke udløber.'] : ['error', $txt];
    }
}

$cfg = fb_config();
$hasToken = setting('facebook_page_token_enc') !== '';
$hasSecret = setting('facebook_app_secret_enc') !== '';
$fromConfig = !$hasToken && FACEBOOK_PAGE_TOKEN !== '';
$example = facebook_message(['title' => 'K1 for nybegyndere', 'location' => 'Klatrehallen', 'date' => date('Y-m-d', strtotime('+4 days')),
    'start_time' => '17:00', 'end_time' => '21:00', 'all_day' => 0, 'label' => null, 'type' => 'date'],
    ['missing' => 2, 'category' => 'K1'], $cfg['message']);
page_header('Indstillinger');
?>
<section class="card settings">
    <h1>Indstillinger for <?= h(club_name()) ?></h1>
    <?php if (isset($_GET['saved'])): ?><div class="alert alert-ok">Indstillingerne er gemt.</div><?php endif; ?>
    <?php if ($msg): ?><div class="alert alert-<?= $msg[0] === 'ok' ? 'ok' : 'error' ?>" role="alert"><?= h($msg[1]) ?></div><?php endif; ?>
    <form method="post" action="settings.php" class="stack" id="settings-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="save">
        <fieldset class="field"><legend>Bemandingstjek</legend>
            <p class="muted small">Mangler et kursus instruktører det valgte antal dage før, efterlyses hjælpere på Facebook (hvis kurset tillader hjælpere, og der er mindst én instruktør, der ikke er føl). Ellers får administratorer og koordinatorer en advarsel på mail.</p>
            <label class="field"><span>Tjek bemandingen så mange dage før kurset</span>
                <input type="number" name="staffing_alert_days" min="1" max="30" step="1" value="<?= staffing_alert_days() ?>" class="num-from-1" required></label>
        </fieldset>

        <fieldset class="field"><legend>Facebook-opslag ved manglende instruktører</legend>
            <label class="check"><input type="checkbox" name="facebook_enabled" <?= $cfg['enabled'] ? 'checked' : '' ?>>
                <strong>Efterlys hjælpere på klubbens Facebook-side</strong></label>
            <p class="muted small">Slået fra: administratorer og koordinatorer får i stedet en mail med teksten, som de selv kan dele.</p>

            <label class="field"><span>Tekst i opslaget</span>
                <textarea name="facebook_message" rows="6" maxlength="2000"><?= h($cfg['message']) ?></textarea></label>
            <p class="muted small">Pladsholdere: <?= implode(', ', array_map(fn($k, $v) => '<code>' . h($k) . '</code> ' . h($v), array_keys(FACEBOOK_PLACEHOLDERS), FACEBOOK_PLACEHOLDERS)) ?>. Tom tekst = standardteksten.</p>
            <details class="small"><summary>Eksempel med den gemte tekst</summary><pre class="fb-preview"><?= h($example) ?></pre></details>

            <h3>Facebook-siden</h3>
            <label class="field"><span>Side-id</span><input type="text" name="facebook_page_id" value="<?= h($cfg['page_id']) ?>" maxlength="30" placeholder="fx 123456789012345"></label>
            <label class="field"><span>Sideadgangstoken (Page Access Token)</span><input type="password" name="facebook_page_token" autocomplete="off"
                placeholder="<?= $hasToken ? 'Gemt – skriv et nyt for at skifte' : ($fromConfig ? 'Sat i config.local.php' : 'Ikke sat') ?>"></label>
            <?php if ($hasToken): ?><label class="check"><input type="checkbox" name="facebook_page_token_clear"> Fjern det gemte token</label><?php endif; ?>
            <?php if ($cfg['page_name'] !== ''): ?><p class="small">Forbundet til siden <strong><?= h($cfg['page_name']) ?></strong>.</p><?php endif; ?>

            <h3>Facebook-app</h3>
            <p class="muted small">Fra din app på developers.facebook.com (Indstillinger → Grundlæggende). Med app-id og app-hemmelighed signeres alle kald (<code>appsecret_proof</code>), og du kan lave et sidetoken, der ikke udløber (nedenfor).</p>
            <div class="field-row">
                <label class="field"><span>App-id</span><input type="text" name="facebook_app_id" inputmode="numeric" value="<?= h($cfg['app_id']) ?>" maxlength="30"></label>
                <label class="field"><span>App-hemmelighed (App Secret)</span><input type="password" name="facebook_app_secret" autocomplete="off"
                    placeholder="<?= $hasSecret ? 'Gemt – skriv en ny for at skifte' : 'Ikke sat' ?>"></label>
            </div>
            <?php if ($hasSecret): ?><label class="check"><input type="checkbox" name="facebook_app_secret_clear"> Fjern den gemte app-hemmelighed</label><?php endif; ?>
            <p class="muted small">Token og app-hemmelighed gemmes krypteret og vises aldrig igen.</p>
        </fieldset>
        <div class="form-actions"><button type="submit" class="btn btn-primary">Gem</button></div>
    </form>

    <div class="fb-tools">
        <form method="post" action="settings.php" class="inline-form"><?= csrf_field() ?><input type="hidden" name="action" value="test">
            <button type="submit" class="btn fb-test">Test forbindelsen til Facebook</button></form>
        <form method="post" action="settings.php" class="stack fb-exchange"><?= csrf_field() ?><input type="hidden" name="action" value="exchange">
            <h3>Lav et sidetoken, der ikke udløber</h3>
            <ol class="small muted">
                <li>Gem side-id, app-id og app-hemmelighed ovenfor.</li>
                <li>Åbn Graph API Explorer på developers.facebook.com, vælg jeres app, og lav et <strong>brugertoken</strong> med tilladelserne <code>pages_manage_posts</code>, <code>pages_read_engagement</code> og <code>pages_show_list</code>. Du skal være administrator af siden.</li>
                <li>Indsæt brugertokenet her. Det bruges kun til at hente sidetokenet og gemmes ikke.</li>
            </ol>
            <label class="field"><span>Brugertoken</span><input type="password" name="user_token" autocomplete="off" required></label>
            <div class="form-actions"><button type="submit" class="btn">Hent og gem sidetoken</button></div>
        </form>
    </div>
</section>
<section class="card">
    <h2>Support</h2>
    <p class="muted">Se hvornår klatremusens support har haft adgang til klubben, og afbryd en aktiv support-session.</p>
    <a class="btn" href="support.php">Support-adgang</a>
</section>
<?php
page_footer();
