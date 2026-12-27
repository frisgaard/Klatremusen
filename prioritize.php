<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

/* Prioritér kurserne i en vagtplan: 1 = primær, 2, 3 … Alle indloggede brugere. */
$user = require_page_login();
$id = (int)($_GET['schedule'] ?? 0);
page_header('Prioritér vagter', 'page-prioritize');
?>
<div id="prioritize-app" data-schedule="<?= $id ?>"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['prioritize.js']);
