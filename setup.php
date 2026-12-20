<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

// Klubbens første administrator oprettes altid via en invitation fra kontrolpanelet
if (users_exist()) {
    redirect('login.php');
}
page_header('Ny installation', 'page-auth');
auth_card_start('Installationen er klar', 'Der er ingen brugere endnu. Klubbens første administrator har fået en invitation på mail, da installationen blev oprettet. Brug linket i den mail. Er linket udløbet, kan der sendes et nyt fra kontrolpanelet.');
echo '</section>';
page_footer();
