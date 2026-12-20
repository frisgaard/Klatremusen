<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_form_csrf();
    // "Afslut support" i en support-session afslutter også adgangen i kontrolpanelet
    if (!empty($_SESSION['support']) && ($g = support_session())) {
        support_end($g, 'support');
    }
    logout_user();
}
redirect('login.php');
