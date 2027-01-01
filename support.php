<?php
declare(strict_types=1);

/*
 * Support-adgang for globale administratorer (se lib/support.php).
 *
 *   support?token=…    engangslink fra kontrolpanelet – bekræftes med passkey
 *   support?approve=…  klubbens administrator godkender/afviser skriveadgang
 *   support            i en support-session: status, anmod om skriveadgang, afslut
 *                          for klubbens administratorer: oversigt og afbrydelse af support
 *   support?api=1&action=options|verify   JSON til passkey-bekræftelsen
 */

require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/control_auth.php';
require __DIR__ . '/lib/layout.php';

$inst = current_installation();

/** Engangslinket: gyldigt, ubrugt, ikke udløbet og til denne klub */
function link_grant(string $raw, array $inst): ?array
{
    $g = support_grant_by_token($raw);
    if (!$g || (int)$g['installation_id'] !== (int)$inst['id'] || $g['used_at'] !== null
        || $g['ended_at'] !== null || $g['link_expires_at'] <= now()) {
        return null;
    }
    return $g;
}

/* ------------------------------------------------------- JSON: passkey-bekræftelse */
if (isset($_GET['api'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !hash_equals(csrf_token(), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) {
            throw new ApiError('Din session er udløbet. Genindlæs siden og prøv igen.', 419);
        }
        $in = json_decode((string)file_get_contents('php://input'), true);
        $in = is_array($in) ? $in : [];
        $g = link_grant((string)($in['token'] ?? ''), $inst);
        if (!$g) {
            throw new ApiError('Linket er ugyldigt, udløbet eller allerede brugt. Lav et nyt i kontrolpanelet.', 410);
        }
        if (ga_too_many('support:' . client_ip(), 20)) {
            throw new ApiError('For mange forsøg. Vent et kvarter.', 429);
        }
        $action = (string)($_GET['action'] ?? '');
        if ($action === 'options') {
            echo json_encode(['ok' => true, 'publicKey' => ga_get_args((int)$g['admin_id'], 'support-' . $g['id'])->publicKey]);
            exit;
        }
        if ($action !== 'verify') {
            throw new ApiError('Ukendt handling', 400);
        }
        try {
            ga_finish_get((int)$g['admin_id'], $in, 'support-' . $g['id']);
        } catch (ApiError $e) {
            ga_record_failure('support:' . client_ip());
            throw $e;
        }
        $exp = (new DateTimeImmutable('+' . SUPPORT_SESSION_MINUTES . ' minutes'))->format('Y-m-d H:i:s');
        $upd = control_db()->prepare('UPDATE support_grants SET used_at = ?, session_expires_at = ? WHERE id = ? AND used_at IS NULL');
        $upd->execute([now(), $exp, $g['id']]);
        if ($upd->rowCount() !== 1) {
            throw new ApiError('Linket er allerede brugt.', 410);
        }
        // Ny, ren session: support er ikke logget ind som nogen af klubbens brugere
        session_regenerate_id(true);
        $_SESSION = ['ctx' => KM_CONTEXT, 'last_seen' => time(), 'support' => ['grant' => (int)$g['id']],
                     'csrf' => bin2hex(random_bytes(32))];
        support_log((int)$g['id'], 'start', client_ip());
        support_mail_admins('Support har adgang til ' . $inst['name'],
            "{$g['admin_name']} ({$g['admin_email']}) fra klatremusen-support har nu LÆSEADGANG til jeres installation"
            . " indtil kl. " . substr($exp, 11, 5) . ".\n\nBegrundelse: {$g['reason']}\n\n"
            . "Support kan ikke ændre noget, medmindre en administrator godkender skriveadgang. "
            . "Du kan se og afbryde support-adgang her:\n" . app_url() . "/support\n");
        echo json_encode(['ok' => true, 'redirect' => './']);
    } catch (ApiError $e) {
        http_response_code($e->getCode());
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        error_log('[klatremusen] support: ' . $e);
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => km_server_error_message($e, 'Der opstod en serverfejl.')], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

/* ------------------------------------------------------------- engangslinket */
if (isset($_GET['token'])) {
    $raw = (string)$_GET['token'];
    $g = link_grant($raw, $inst);
    $GLOBALS['KM_API_URL'] = 'support?api=1';
    page_header('Support-adgang', 'page-auth');
    if (!$g) {
        auth_card_start('Linket er ugyldigt', 'Support-linket er udløbet, allerede brugt eller hører ikke til denne klub. Lav et nyt i kontrolpanelet.');
        echo '</section>';
    } else {
        auth_card_start('Support-adgang til ' . $inst['name'],
            'Bekræft med din passkey som global administrator. Du får <strong>læseadgang</strong> i '
            . SUPPORT_SESSION_MINUTES . ' minutter, og klubbens administratorer får besked. Skriveadgang skal godkendes af klubben.');
        echo '<dl class="kv"><dt>Global administrator</dt><dd>' . h($g['admin_name']) . '</dd><dt>Begrundelse</dt><dd>' . h($g['reason']) . '</dd>'
            . '<dt>Linket udløber</dt><dd>' . h(substr($g['link_expires_at'], 11, 5)) . '</dd></dl>'
            . '<div id="support-login" data-token="' . h($raw) . '"><button type="button" class="btn btn-primary btn-block support-verify">🔑 Bekræft med passkey</button></div></section>';
    }
    page_footer($g ? ['support.js'] : []);
    exit;
}

/* --------------------------------------------- klubbens administrator: godkend skriveadgang */
if (isset($_GET['approve'])) {
    $raw = (string)$_GET['approve'];
    $u = require_page_admin();
    if (is_support($u)) {
        http_response_code(403);
        exit('Skriveadgang skal godkendes af en af klubbens egne administratorer.');
    }
    $g = support_grant_by_token($raw, 'write_token_hash');
    if ($g && (int)$g['installation_id'] !== (int)$inst['id']) {
        $g = null;
    }
    $error = null;
    if ($g && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_form_csrf();
        if (!support_grant_active($g)) {
            $error = 'Support-sessionen er allerede slut.';
        } elseif ($g['write_decided_at'] !== null) {
            $error = 'Anmodningen er allerede behandlet.';
        } else {
            $ok = ($_POST['decision'] ?? '') === 'approve';
            $upd = control_db()->prepare('UPDATE support_grants SET write_approved = ?, write_decided_at = ?, write_decided_by = ?
                                          WHERE id = ? AND write_decided_at IS NULL AND write_token_hash = ?');
            $upd->execute([$ok ? 1 : 0, now(), $u['name'] . ' <' . $u['email'] . '>', $g['id'], hash('sha256', $raw)]);
            support_log((int)$g['id'], $ok ? 'write_approved' : 'write_rejected', $u['name'] . ' <' . $u['email'] . '>');
            redirect('support?decided=' . ($ok ? 1 : 0));
        }
    }
    page_header('Godkend skriveadgang');
    echo '<section class="card"><h1>Skriveadgang til support</h1>';
    form_error($error);
    if (!$g || $g['write_requested_at'] === null) {
        echo '<p>Linket er ugyldigt.</p>';
    } elseif ($g['write_decided_at'] !== null) {
        echo '<p>Anmodningen er allerede ' . ((int)$g['write_approved'] === 1 ? 'godkendt' : 'afvist') . ' af ' . h($g['write_decided_by']) . '.</p>';
    } elseif (!support_grant_active($g)) {
        echo '<p>Support-sessionen er allerede slut, så der er intet at godkende.</p>';
    } else {
        echo '<p><strong>' . h($g['admin_name']) . '</strong> (' . h($g['admin_email']) . ') fra klatremusen-support beder om '
            . '<strong>skriveadgang</strong> til ' . h($inst['name']) . ' resten af support-sessionen (til kl. '
            . h(substr($g['session_expires_at'], 11, 5)) . ').</p>'
            . '<dl class="kv"><dt>Begrundelse for support</dt><dd>' . h($g['reason']) . '</dd>'
            . '<dt>Begrundelse for skriveadgang</dt><dd>' . h($g['write_reason']) . '</dd></dl>'
            . '<p class="muted small">Med skriveadgang kan support ændre afstemninger, kurser, brugere og indstillinger som en administrator. Alle ændringer logges. Support kan aldrig stemme eller melde afbud for nogen.</p>'
            . '<form method="post" class="form-actions">' . csrf_field()
            . '<button type="submit" name="decision" value="reject" class="btn">Afvis</button>'
            . '<button type="submit" name="decision" value="approve" class="btn btn-primary">Godkend skriveadgang</button></form>';
    }
    echo '</section>';
    page_footer();
    exit;
}

/* --------------------------------------------------------------- support-session */
$u = require_page_login();
if (is_support($u)) {
    $g = support_session();
    $msg = null;
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        check_form_csrf();
        if (($_POST['action'] ?? '') === 'end') {
            support_end($g, 'support');
            logout_user();
            page_header('Support afsluttet', 'page-auth');
            auth_card_start('Support-sessionen er afsluttet');
            echo '</section>';
            page_footer();
            exit;
        }
        if (($_POST['action'] ?? '') === 'request_write' && $g['write_decided_at'] === null && $g['write_requested_at'] === null) {
            $reason = trim(mb_substr((string)($_POST['reason'] ?? ''), 0, 500));
            if ($reason === '') {
                $msg = ['error', 'Skriv hvorfor der er brug for skriveadgang.'];
            } else {
                $raw = bin2hex(random_bytes(32));
                control_db()->prepare('UPDATE support_grants SET write_token_hash = ?, write_reason = ?, write_requested_at = ? WHERE id = ?')
                    ->execute([hash('sha256', $raw), $reason, now(), $g['id']]);
                support_log((int)$g['id'], 'write_requested', $reason);
                $n = support_mail_admins('Support beder om skriveadgang til ' . $inst['name'],
                    "{$g['admin_name']} ({$g['admin_email']}) fra klatremusen-support beder om SKRIVEADGANG til jeres installation.\n\n"
                    . "Begrundelse: $reason\n\nGodkend eller afvis her (kræver at du er logget ind som administrator):\n"
                    . app_url() . '/support?approve=' . $raw . "\n\nGør du ingenting, har support kun læseadgang.\n");
                redirect('support?requested=' . $n);
            }
        }
    }
    page_header('Support-adgang');
    $g = support_grant((int)$g['id']);
    echo '<section class="card"><h1>Support-session</h1>';
    if ($msg) {
        form_error($msg[1]);
    }
    if (isset($_GET['requested'])) {
        echo '<div class="alert alert-ok">Anmodningen er sendt til ' . (int)$_GET['requested'] . ' administrator(er).</div>';
    }
    $write = $g['write_requested_at'] === null ? '<span class="status-pill">Kun læseadgang</span>'
        : ($g['write_decided_at'] === null ? '<span class="status-pill warn">Skriveadgang afventer godkendelse</span>'
        : ((int)$g['write_approved'] === 1 ? '<span class="status-pill bad">Skriveadgang godkendt af ' . h($g['write_decided_by']) . '</span>'
        : '<span class="status-pill">Skriveadgang afvist af ' . h($g['write_decided_by']) . '</span>'));
    echo '<dl class="kv"><dt>Klub</dt><dd>' . h($inst['name']) . '</dd><dt>Global administrator</dt><dd>' . h($g['admin_name']) . '</dd>'
        . '<dt>Begrundelse</dt><dd>' . h($g['reason']) . '</dd><dt>Slutter</dt><dd>' . h($g['session_expires_at']) . '</dd>'
        . '<dt>Adgang</dt><dd class="support-status">' . $write . '</dd></dl>';
    if ($g['write_requested_at'] === null) {
        echo '<form method="post" class="stack request-write">' . csrf_field() . '<input type="hidden" name="action" value="request_write">'
            . '<label class="field"><span>Hvorfor er der brug for skriveadgang?</span><textarea name="reason" rows="2" maxlength="500" required></textarea></label>'
            . '<button type="submit" class="btn">Anmod klubbens administratorer om skriveadgang</button></form>';
    }
    echo '<form method="post" class="form-actions">' . csrf_field() . '<input type="hidden" name="action" value="end">'
        . '<button type="submit" class="btn btn-danger end-support">Afslut support-session</button></form></section>';
    page_footer();
    exit;
}

/* ------------------------------------------------- klubbens administrator: oversigt */
if (!is_site_admin($u) && real_role($u) === 'admin') {
    elevation_required($u);
}
if (!is_site_admin($u)) {
    http_response_code(403);
    exit('Kun administratorer har adgang til denne side.');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    $g = support_grant((int)($_POST['grant'] ?? 0));
    if ($g && (int)$g['installation_id'] === (int)$inst['id'] && ($_POST['action'] ?? '') === 'revoke') {
        support_end($g, $u['name'] . ' <' . $u['email'] . '>');
    }
    redirect('support');
}
$st = control_db()->prepare('SELECT g.*, a.name AS admin_name, (SELECT COUNT(*) FROM support_log l WHERE l.grant_id = g.id) AS log_count
                             FROM support_grants g JOIN global_admins a ON a.id = g.admin_id
                             WHERE g.installation_id = ? AND g.used_at IS NOT NULL ORDER BY g.id DESC LIMIT 30');
$st->execute([$inst['id']]);
$grants = $st->fetchAll();
$logSt = control_db()->prepare('SELECT at, action, detail FROM support_log WHERE grant_id = ? ORDER BY id');
page_header('Support-adgang');
?>
<section class="card">
    <h1>Support-adgang</h1>
    <?php if (isset($_GET['decided'])): ?><div class="alert alert-ok">Skriveadgangen er <?= $_GET['decided'] === '1' ? 'godkendt' : 'afvist' ?>.</div><?php endif; ?>
    <p class="muted">Klatremusens globale administratorer kan kun få adgang til klubben via et engangslink, som de skal bekræfte med deres passkey. De får kun læseadgang; skriveadgang kræver, at en af klubbens administratorer godkender det via mail. Her kan du se al support-adgang og afbryde en aktiv session.</p>
    <?php if (!$grants): ?><p>Support har ikke haft adgang til klubben.</p><?php else: ?>
    <div class="table-scroll"><table class="list support-table"><thead><tr><th>Start</th><th>Hvem</th><th>Begrundelse</th><th>Adgang</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($grants as $g): $active = support_grant_active($g); ?>
        <tr><td class="small"><?= h($g['used_at']) ?></td><td><?= h($g['admin_name']) ?></td><td class="small"><?= h($g['reason']) ?></td>
            <td class="small"><?= (int)$g['write_approved'] === 1 ? 'Skriv (godkendt af ' . h($g['write_decided_by']) . ')' : 'Læs' ?></td>
            <td><?= $active ? '<span class="status-pill warn">Aktiv til ' . h(substr($g['session_expires_at'], 11, 5)) . '</span>'
                : '<span class="status-pill">Slut' . ($g['ended_by'] ? ' – ' . h($g['ended_by']) : '') . '</span>' ?></td>
            <td><?php if ($active): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="grant" value="<?= (int)$g['id'] ?>">
                <button type="submit" name="action" value="revoke" class="btn btn-tiny btn-danger">Afbryd</button></form><?php endif; ?></td></tr>
        <?php if ((int)$g['log_count'] > 0): $logSt->execute([$g['id']]); ?>
        <tr class="support-log"><td></td><td colspan="5" class="small muted"><?= implode(' · ', array_map(fn($l) => h(substr($l['at'], 11, 5) . ' ' . $l['action'] . ($l['detail'] !== '' && $l['action'] !== 'start' ? ': ' . $l['detail'] : '')), $logSt->fetchAll())) ?></td></tr>
        <?php endif; ?>
    <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
</section>
<?php
page_footer();
