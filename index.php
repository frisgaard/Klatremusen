<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_login();
$uid = (int)$user['id'];

$select = 'SELECT p.*, (SELECT COUNT(*) FROM participants x WHERE x.poll_id = p.id) AS answers,
                  (SELECT MIN(o.date) FROM options o WHERE o.poll_id = p.id) AS first_date,
                  (SELECT MAX(o.date) FROM options o WHERE o.poll_id = p.id) AS last_date,
                  ou.name AS owner_name
           FROM polls p LEFT JOIN users ou ON ou.id = p.owner_id';

// Almindelige brugere ser kun afstemninger, hvor de har alle krævede niveauer.
$restrict = is_staff($user) ? '' : ' AND ' . POLL_VISIBLE_SQL;
$rp = is_staff($user) ? [] : [$uid];

$st = db()->prepare("$select WHERE p.owner_id = ? ORDER BY p.created_at DESC");
$st->execute([$uid]);
$mine = sort_by_date($st->fetchAll());

// Egne afstemninger står under "Mine afstemninger"; den vises kun for dem, der kan oprette
$notMine = can_create_polls($user) ? ' AND (p.owner_id IS NULL OR p.owner_id != ?)' : '';
$np = can_create_polls($user) ? [$uid] : [];

$st = db()->prepare("$select WHERE p.id IN (SELECT poll_id FROM participants WHERE user_id = ?)$notMine$restrict
                     ORDER BY p.updated_at DESC");
$st->execute(array_merge([$uid], $np, $rp));
$answered = sort_by_date($st->fetchAll());

// Åbne afstemninger, man endnu ikke har svaret på
$st = db()->prepare("$select WHERE p.closed = 0
                     AND p.id NOT IN (SELECT poll_id FROM participants WHERE user_id = ?)$notMine$restrict
                     ORDER BY p.created_at DESC LIMIT 200");
$st->execute(array_merge([$uid], $np, $rp));
$open = sort_by_date($st->fetchAll());

// Vagtplaner med åben svarfrist, hvor brugeren kan prioritere kurser
$prioSchedules = [];
$st = db()->prepare('SELECT * FROM schedules WHERE deadline > ? ORDER BY start_date, name');
$st->execute([date('Y-m-d\TH:i')]);
foreach ($st->fetchAll() as $s) {
    $n = count(schedule_courses_for($s, $user));
    if ($n > 0) {
        $prioSchedules[] = $s + ['courses' => $n, 'mine' => count(user_priorities((int)$s['id'], $uid))];
    }
}

$all = [];
if (is_site_admin($user)) {
    $st = db()->prepare("$select WHERE p.owner_id IS NULL OR p.owner_id != ? ORDER BY p.created_at DESC LIMIT 200");
    $st->execute([$uid]);
    $all = sort_by_date($st->fetchAll());
}

/**
 * Sortér på (første) dato og derefter titel: kommende og igangværende først, så dem uden dato, og
 * til sidst de overståede, nyeste først.
 */
function sort_by_date(array $polls): array
{
    $today = date('Y-m-d');
    $group = fn(array $p): int => $p['first_date'] === null ? 1 : ($p['last_date'] >= $today ? 0 : 2);
    usort($polls, function (array $a, array $b) use ($group): int {
        $g = $group($a);
        $date = strcmp((string)$a['first_date'], (string)$b['first_date']);
        return $g <=> $group($b) ?: ($g === 2 ? -$date : $date) ?: compare_titles($a['title'], $b['title']);
    });
    return $polls;
}

function poll_dates(array $p): string
{
    if ($p['first_date'] === null) {
        return '–';
    }
    return $p['first_date'] . ($p['last_date'] !== $p['first_date'] ? ' – ' . $p['last_date'] : '');
}

function poll_status(array $p): string
{
    if ($p['published_at'] === null) {
        return '<span class="badge badge-draft">Kladde</span>';
    }
    if ($p['closed']) {
        return '<span class="badge badge-muted">Afsluttet</span>';
    }
    if (deadline_passed($p)) {
        return '<span class="badge badge-warn">Frist overskredet</span>';
    }
    return '<span class="badge badge-ok">Åben</span>';
}

function poll_table(array $polls, bool $showOwner): void
{
    echo '<div class="table-scroll"><table class="list"><thead><tr><th>Titel</th><th>Dato</th>' . ($showOwner ? '<th>Arrangør</th>' : '')
        . '<th>Status</th><th class="num">Svar</th><th>Svarfrist</th><th>Tildeles</th></tr></thead><tbody>';
    foreach ($polls as $p) {
        $sub = array_filter([POLL_KINDS[$p['kind'] ?? ''] ?? '', category_label($p['category_id'] ?? null)]);
        echo '<tr><td><a href="poll?id=' . h($p['id']) . '">' . h($p['title']) . '</a>'
            . ($sub ? '<div class="muted small">' . h(implode(' · ', $sub)) . '</div>' : '') . '</td>'
            . '<td class="small">' . h(poll_dates($p)) . '</td>'
            . ($showOwner ? '<td>' . h($p['owner_name'] ?? '–') . '</td>' : '')
            . '<td>' . poll_status($p) . '</td><td class="num">' . (int)$p['answers'] . '</td>'
            . '<td class="muted small">' . ($p['deadline'] ? h(str_replace('T', ' ', $p['deadline'])) : '–') . '</td>'
            . '<td class="muted small">' . h($p['assign_date'] ?? '–') . '</td></tr>';
    }
    echo '</tbody></table></div>';
}

page_header(APP_NAME, 'page-home');
?>
<section class="hero hero-left">
    <h1>Hej <?= h($user['name']) ?></h1>
    <?php if (can_create_polls($user)): ?>
        <a class="btn btn-primary btn-large" href="new">+ Opret ny afstemning</a>
    <?php else: ?>
        <p>Når en arrangør sender dig et link til en afstemning, kan du stemme her – du er allerede logget ind.</p>
    <?php endif; ?>
</section>

<?php if (real_role($user) === 'admin' && !is_support($user) && ($signups = signup_pending_count())): ?>
<p class="alert">👋 <?= $signups === 1 ? '1 tilmelding venter' : $signups . ' tilmeldinger venter' ?> på godkendelse. <a href="users">Se tilmeldinger</a></p>
<?php endif; ?>
<?php if (can_create_polls($user)): ?>
<section class="card">
    <h2>Mine afstemninger</h2>
    <?php if ($mine): poll_table($mine, false); else: ?>
        <p class="muted">Du har ikke oprettet nogen afstemninger endnu.</p>
    <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($prioSchedules): ?>
<section class="card highlight prio-card">
    <h2>🔢 Prioritér dine vagter</h2>
    <p class="muted small">Prioritér de kurser, du kan tage, inden svarfristen – 1 er dit førstevalg (primær). Vagterne fordeles efter prioritet, og som hovedregel får man højst én vagt pr. måned.</p>
    <div class="table-scroll"><table class="list prio-table"><thead><tr><th>Vagtplan</th><th>Svarfrist</th><th>Dine prioriteter</th><th></th></tr></thead><tbody>
    <?php foreach ($prioSchedules as $s): ?>
        <tr><td><a href="prioritize?schedule=<?= (int)$s['id'] ?>"><?= h($s['name']) ?></a></td>
            <td class="muted small"><?= h(str_replace('T', ' ', (string)$s['deadline'])) ?></td>
            <td><?= $s['mine'] ? (int)$s['mine'] . ' af ' . (int)$s['courses'] . ' kurser' : '<span class="badge badge-warn">Ikke prioriteret</span> ' . (int)$s['courses'] . ' kurser' ?></td>
            <td><a class="btn btn-tiny btn-primary" href="prioritize?schedule=<?= (int)$s['id'] ?>"><?= $s['mine'] ? 'Ret' : 'Prioritér' ?></a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if ($takeovers = open_takeovers_for($user)): ?>
<section class="card highlight takeover-card">
    <h2>🙋 Ledige vagter du kan tage <span class="muted">(<?= count($takeovers) ?>)</span></h2>
    <p class="muted small">Andre har meldt fra disse vagter. Den første, der tager vagten, får den.</p>
    <div class="table-scroll"><table class="list takeover-table"><thead><tr><th>Vagt</th><th>Afstemning</th><th>Meldt fra</th><th></th></tr></thead><tbody>
    <?php foreach ($takeovers as $c): ?>
        <tr><td><?= h(option_label($c, $c['type'])) ?><?= $c['sessions'] > 1 ? ' <span class="badge">hele kurset · ' . (int)$c['sessions'] . ' gange</span>' : '' ?></td>
            <td><a href="poll?id=<?= h($c['poll_id']) ?>"><?= h($c['title']) ?></a></td>
            <td><?= h($c['user_name']) ?><?= (int)$c['as_trainee'] ? ' <span class="badge badge-trainee">føl-plads</span>' : '' ?></td>
            <td><a class="btn btn-tiny btn-primary" href="poll?id=<?= h($c['poll_id']) ?>">Se vagten</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<?php if (is_staff($user) && ($pending = pending_cancellations())): ?>
<section class="card highlight">
    <h2>⏳ Afbud der venter på godkendelse <span class="muted">(<?= count($pending) ?>)</span></h2>
    <p class="muted small">Alle afbud skal godkendes. Afbud mindst <?= CANCEL_NOTICE_DAYS ?> dage før vagten tilbydes andre og godkendes, når en anden tager vagten. Åbn afstemningen for at godkende eller afvise.</p>
    <div class="table-scroll"><table class="list pending-table"><thead><tr><th>Vagt</th><th>Afstemning</th><th>Hvem</th><th>Begrundelse</th><th>Sendt</th></tr></thead><tbody>
    <?php foreach ($pending as $c): ?>
        <tr><td><?= h($c['date'] . ($c['start_time'] ? ' ' . $c['start_time'] . ($c['end_time'] ? '–' . $c['end_time'] : '') : '')) ?><?= $c['group'] > 1 ? ' <span class="badge">hele kurset · ' . (int)$c['group'] . ' gange</span>' : '' ?></td>
            <td><a href="poll?id=<?= h($c['poll_id']) ?>"><?= h($c['title']) ?></a></td>
            <td><?= h($c['name']) ?><?= (int)$c['offered'] ? ' <span class="badge badge-pending">tilbudt andre</span>' : '' ?></td><td><?= h($c['reason'] ?: '–') ?></td>
            <td class="muted small"><?= h(substr($c['created_at'], 0, 16)) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>

<section class="card">
    <h2>Åbne afstemninger</h2>
    <?php if ($open): poll_table($open, true); else: ?>
        <p class="muted">Der er ingen åbne afstemninger, du mangler at svare på.</p>
    <?php endif; ?>
</section>

<section class="card">
    <h2>Afstemninger jeg har svaret på</h2>
    <?php if ($answered): poll_table($answered, true); else: ?>
        <p class="muted">Du har ikke svaret på nogen afstemninger endnu.</p>
    <?php endif; ?>
</section>

<?php if (is_site_admin($user) && $all): ?>
<section class="card">
    <h2>Alle andre afstemninger <span class="muted small">(kun synligt for administratorer)</span></h2>
    <?php poll_table($all, true); ?>
</section>
<?php endif; ?>
<?php
page_footer();
