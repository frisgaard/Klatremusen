<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_login(true);
page_header('Min konto', 'page-account');
?>
<div id="account-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['account.js']);
