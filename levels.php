<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_staff();
page_header('Instruktørniveauer', 'page-levels');
?>
<section class="card">
    <h1>Instruktørniveauer</h1>
    <p class="muted">Niveauerne tildeles brugerne under <?= is_site_admin($user) ? '<a href="users">Brugere</a>' : 'Brugere' ?>,
        og kursuskategorierne under <a href="categories">Kurser</a> angiver, hvilke niveauer et hold kræver.
        En almindelig bruger ser kun afstemninger, hvor vedkommende har alle de krævede niveauer for hver dato.</p>
    <p class="muted">Niveauerne er bygget op hierarkisk: et niveau, der <strong>arver fra</strong> et andet, kan alt det niveau kan
        – og alt det, det selv arver, osv. Har en bruger fx <em>Instruktør 2</em>, som arver fra <em>Instruktør 1</em>,
        kan brugeren også dække kurser, der kræver Instruktør 1. Listen viser det niveau med flest underniveauer først og de niveauer, det arver fra, indrykket nedenunder.</p>
    <?php if (is_site_admin($user)): ?>
    <form id="level-add" class="inline-form">
        <label class="field"><span>Nyt niveau</span><input type="text" name="name" maxlength="80" required placeholder="F.eks. Instruktør 2"></label>
        <label class="field"><span>Arver fra</span><select name="parent_id"><option value="">Intet – bundniveau</option></select></label>
        <button type="submit" class="btn btn-primary">Tilføj</button>
    </form>
    <?php else: ?>
    <p class="muted small">Kun administratorer kan rette instruktørniveauer.</p>
    <?php endif; ?>
</section>
<div id="levels-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['levels.js']);
