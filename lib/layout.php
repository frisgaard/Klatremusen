<?php
declare(strict_types=1);

function page_header(string $title, string $bodyClass = ''): void
{
    $full = ($title === APP_NAME ? '' : $title . ' · ') . club_name() . ' · ' . APP_NAME;
    $u = session_user();
    $state = auth_state($u);
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $nav = function (string $href, string $label) use ($here): string {
        $page = ($href === './' ? 'index' : $href) . '.php';
        return '<a class="nav-link' . ($here === $page ? ' active' : '') . '" href="' . h($href) . '">' . h($label) . '</a>';
    };
    ?><!DOCTYPE html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <?php if (!empty($GLOBALS['KM_API_URL'])): ?><meta name="api-url" content="<?= h($GLOBALS['KM_API_URL']) ?>"><?php endif; ?>
    <title><?= h($full) ?></title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%232563eb'/><path d='M9 16.5l4.5 4.5L23 11' stroke='white' stroke-width='3.5' fill='none' stroke-linecap='round' stroke-linejoin='round'/></svg>">
    <link rel="stylesheet" href="assets/style.css?v=33">
</head>
<body class="<?= h($bodyClass) ?>">
<header class="topbar">
    <div class="wrap topbar-inner">
        <a class="brand" href="./"><span class="brand-mark" aria-hidden="true">✓</span> <?= h(club_name()) ?></a>
        <?php if ($u): ?>
        <nav class="nav">
            <?php if ($state === 'ok'): ?>
                <?= $nav('./', 'Afstemninger') ?>
                <?php if (can_create_polls($u)): ?><?= $nav('new', '+ Ny afstemning') ?><?php endif; ?>
                <?php if (is_staff($u)): ?><?= $nav('schedules', 'Vagtplaner') ?><?= $nav('categories', 'Kurser') ?><?= $nav('levels', 'Niveauer') ?><?php endif; ?>
                <?php if (is_site_admin($u)): ?><?= $nav('users', 'Brugere') ?><?= $nav('settings', 'Indstillinger') ?><?php endif; ?>
                <?php if (!is_support($u)): ?><?= $nav('account', 'Min konto') ?><?php endif; ?>
            <?php endif; ?>
            <form method="post" action="logout" class="nav-logout">
                <?= csrf_field() ?>
                <span class="nav-user" title="<?= h($u['email']) ?>"><?= h($u['name']) ?></span>
                <button type="submit" class="btn btn-small btn-ghost"><?= is_support($u) ? 'Afslut support' : 'Log ud' ?></button>
            </form>
        </nav>
        <?php endif; ?>
    </div>
</header>
<?php if (is_support($u) && ($g = support_session())): ?>
<div class="support-banner<?= (int)$g['write_approved'] === 1 ? ' is-write' : '' ?>"><div class="wrap">
    🛟 <strong>Support-session</strong> – <?= (int)$g['write_approved'] === 1 ? 'skriveadgang godkendt' : 'kun læseadgang' ?>
    · slutter kl. <?= h(substr($g['session_expires_at'], 11, 5)) ?>
    · <a href="support">Support-adgang</a>
</div></div>
<?php endif; ?>
<?php if ($state === 'ok' && elevation_roles($u) && empty($GLOBALS['KM_HIDE_ELEVATION_BAR'])): ?>
<div class="elevation-bar<?= isset($u['elevated_until']) ? ' is-active' : '' ?>"><div class="wrap">
<?php if (isset($u['elevated_until'])): ?>
    <span>🔓 <strong><?= h(role_label($u['role'])) ?></strong> er aktiv til kl. <?= h(date('H:i', $u['elevated_until'])) ?></span>
    <form method="post" action="elevate">
        <?= csrf_field() ?>
        <input type="hidden" name="mode" value="end">
        <button type="submit" class="btn btn-small">Afslut nu</button>
    </form>
<?php else: ?>
    <span>👤 Du har almindelige brugerrettigheder</span>
    <?= elevation_form($u, current_page_url()) ?>
<?php endif; ?>
</div></div>
<?php endif; ?>
<main class="wrap">
<?php
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="footer wrap">
    <?= h(club_name()) ?> · <?= h(APP_NAME) ?> · find det tidspunkt der passer alle
</footer>
<script src="assets/vendor/jquery.min.js"></script>
<script src="assets/common.js?v=33"></script>
<?php foreach ($scripts as $s): ?>
<script src="assets/<?= h($s) ?>?v=33"></script>
<?php endforeach; ?>
</body>
</html>
<?php
}

function auth_card_start(string $title, string $intro = ''): void
{
    echo '<section class="card auth-card"><h1>' . h($title) . '</h1>';
    if ($intro !== '') {
        echo '<p class="muted">' . $intro . '</p>';
    }
}

function form_error(?string $error): void
{
    if ($error) {
        echo '<div class="alert alert-error" role="alert">' . h($error) . '</div>';
    }
}
