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
        <a class="btn btn-primary" href="index.php">Til forsiden</a>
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
