<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_staff();
page_header('Kursuskategorier', 'page-categories');
?>
<section class="card">
    <h1>Kursuskategorier</h1>
    <p class="muted">Arrangøren vælger en kursuskategori for hver dato i en afstemning. Standardtidsrummet bruges, når der ikke er valgt et tidsrum.
        Almindelige brugere ser kun afstemninger, hvor de har <strong>alle</strong> de krævede <a href="levels.php">instruktørniveauer</a> for hver dato.</p>
    <?php if (is_site_admin($user)): ?>
        <button type="button" class="btn btn-primary" id="category-add">+ Ny kursuskategori</button>
    <?php else: ?>
        <p class="muted small">Kun administratorer kan rette kursuskategorier.</p>
    <?php endif; ?>
</section>
<div id="categories-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['categories.js']);
