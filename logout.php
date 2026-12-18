<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    logout_user();
}
redirect('login.php');
