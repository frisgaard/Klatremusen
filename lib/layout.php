<?php
declare(strict_types=1);

function page_header(string $title, string $bodyClass = ''): void
{
    $full = $title === APP_NAME ? APP_NAME : $title . ' · ' . APP_NAME;
    $u = session_user();
    $state = auth_state($u);
    $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $nav = function (string $href, string $label) use ($here): string {
        return '<a class="nav-link' . ($here === $href ? ' active' : '') . '" href="' . h($href) . '">' . h($label) . '</a>';
    };
    ?><!DOCTYPE html>
<html lang="da">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= h(csrf_token()) ?>">
    <title><?= h($full) ?></title>
    <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%232563eb'/><path d='M9 16.5l4.5 4.5L23 11' stroke='white' stroke-width='3.5' fill='none' stroke-linecap='round' stroke-linejoin='round'/></svg>">
    <link rel="stylesheet" href="assets/style.css?v=12">
</head>
<body class="<?= h($bodyClass) ?>">
<header class="topbar">
    <div class="wrap topbar-inner">
        <a class="brand" href="./"><span class="brand-mark" aria-hidden="true">✓</span> <?= h(APP_NAME) ?></a>
        <?php if ($u): ?>
        <nav class="nav">
            <?php if ($state === 'ok'): ?>
                <?= $nav('index.php', 'Afstemninger') ?>
                <?php if (can_create_polls($u)): ?><?= $nav('new.php', '+ Ny afstemning') ?><?php endif; ?>
                <?php if (is_staff($u)): ?><?= $nav('schedules.php', 'Vagtplaner') ?><?= $nav('categories.php', 'Kurser') ?><?= $nav('levels.php', 'Niveauer') ?><?php endif; ?>
                <?php if (is_site_admin($u)): ?><?= $nav('users.php', 'Brugere') ?><?php endif; ?>
                <?= $nav('account.php', 'Min konto') ?>
            <?php endif; ?>
            <form method="post" action="logout.php" class="nav-logout">
                <?= csrf_field() ?>
                <span class="nav-user" title="<?= h($u['email']) ?>"><?= h($u['name']) ?></span>
                <button type="submit" class="btn btn-small btn-ghost">Log ud</button>
            </form>
        </nav>
        <?php endif; ?>
    </div>
</header>
<main class="wrap">
<?php
}

function page_footer(array $scripts = []): void
{
    ?>
</main>
<footer class="footer wrap">
    <?= h(APP_NAME) ?> · find det tidspunkt der passer alle
</footer>
<script src="assets/vendor/jquery.min.js"></script>
<script src="assets/common.js?v=12"></script>
<?php foreach ($scripts as $s): ?>
<script src="assets/<?= h($s) ?>?v=12"></script>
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
