<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_staff();
page_header('Instruktørniveauer', 'page-levels');
?>
<section class="card">
    <h1>Instruktørniveauer</h1>
    <p class="muted">Niveauerne tildeles brugerne under <?= is_site_admin($user) ? '<a href="users.php">Brugere</a>' : 'Brugere' ?>,
        og kursuskategorierne under <a href="categories.php">Kurser</a> angiver, hvilke niveauer et hold kræver.
        En almindelig bruger ser kun afstemninger, hvor vedkommende har alle de krævede niveauer for hver dato.</p>
    <?php if (is_site_admin($user)): ?>
    <form id="level-add" class="inline-form">
        <label class="field"><span>Nyt niveau</span><input type="text" name="name" maxlength="80" required placeholder="F.eks. Instruktør 1"></label>
        <button type="submit" class="btn btn-primary">Tilføj</button>
    </form>
    <?php else: ?>
    <p class="muted small">Kun administratorer kan rette instruktørniveauer.</p>
    <?php endif; ?>
</section>
<div id="levels-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['levels.js']);
