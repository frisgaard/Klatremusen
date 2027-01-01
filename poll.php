<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_login();
$id = (string)($_GET['id'] ?? '');
$poll = find_poll($id);

if (!$poll) {
    http_response_code(404);
    page_header('Ikke fundet');
    ?>
    <section class="card empty-state">
        <h1>Afstemningen findes ikke</h1>
        <p>Linket er måske forkert, eller afstemningen er blevet slettet.</p>
        <a class="btn btn-primary" href="./">Til forsiden</a>
    </section>
    <?php
    page_footer();
    exit;
}

if (!can_view_poll($poll, $user)) {
    http_response_code(403);
    page_header('Ingen adgang');
    ?>
    <section class="card empty-state">
        <h1>Du kan ikke se denne afstemning</h1>
        <p>Afstemningen indeholder kurser, som kræver instruktørniveauer, du ikke har.
           Kontakt en administrator, hvis du mener, det er en fejl.</p>
        <?php if (can_elevate_further($user)): ?><p>Som <?= h(mb_strtolower(role_label(real_role($user)))) ?> kan du se den, når du har aktiveret dine rettigheder øverst på siden.</p><?php endif; ?>
        <a class="btn btn-primary" href="./">Til forsiden</a>
    </section>
    <?php
    page_footer();
    exit;
}

page_header($poll['title'], 'page-poll');
?>
<div id="poll-app"
     data-poll="<?= h($poll['id']) ?>"
     data-new="<?= isset($_GET['new']) ? '1' : '0' ?>">
    <div class="loading">Indlæser…</div>
</div>
<?php
page_footer(['poll.js']);
