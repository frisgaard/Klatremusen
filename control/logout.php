<?php
declare(strict_types=1);
const KM_CONTROL_PAGE = true;
require __DIR__ . '/../lib/bootstrap.php';
require __DIR__ . '/../lib/control_auth.php';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    control_check_csrf();
    ga_logout();
}
redirect('login.php');
