<?php
// Grundlæggende indstillinger for klatremusen.
// Alle kan i stedet sættes i config.local.php (fx const MAIN_DOMAIN = '...';), som ikke er i git
// og derfor ikke overskrives ved en opdatering. Se readme.md.
defined('APP_NAME') || define('APP_NAME', 'klatremusen');
defined('APP_TIMEZONE') || define('APP_TIMEZONE', 'Europe/Copenhagen');

/*
 * Adresser. Subdomænerne under MAIN_DOMAIN kan deles med andre systemer; klatremusen ligger altid
 * under stien APP_PATH:
 *   kontrolpanelet:  https://CONTROL_SUBDOMAIN.MAIN_DOMAIN/musen/   (fx https://control.klatretech.dk/musen/)
 *   en klub:         https://<siteID>.MAIN_DOMAIN/musen/            (fx https://ojkk.klatretech.dk/musen/)
 * DNS skal have en wildcard-post (*.MAIN_DOMAIN), og webserveren skal sende APP_PATH på alle
 * subdomæner til denne mappe (se readme.md).
 */
defined('MAIN_DOMAIN') || define('MAIN_DOMAIN', 'klatretech.dk');
defined('CONTROL_SUBDOMAIN') || define('CONTROL_SUBDOMAIN', 'control');
defined('APP_PATH') || define('APP_PATH', '/musen');      // '' = i roden af subdomænet
defined('PUBLIC_SCHEME') || define('PUBLIC_SCHEME', 'https');
defined('PUBLIC_PORT') || define('PUBLIC_PORT', '');   // kun hvis der ikke bruges 443/80, fx '8080'

// Hemmelig nøgle (mindst 32 tegn) til kryptering af fx klubbernes Facebook-tokens.
// Lav en med: php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"  – og mist den ikke.
defined('APP_KEY') || define('APP_KEY', '');

/*
 * Database. Alt ligger i én MySQL/MariaDB-database. Tabellerne har præfikser:
 *   kontrolpanelet:  TABLE_PREFIX . 'global_'          (fx klatremusen_global_installations)
 *   en klub:         TABLE_PREFIX . '<siteID>_'        (fx klatremusen_ojkk_users)
 * Bindestreger i et siteID bliver til understreger i tabelnavnene.
 */
defined('DB_HOST') || define('DB_HOST', '127.0.0.1');
defined('DB_PORT') || define('DB_PORT', 3306);
defined('DB_NAME') || define('DB_NAME', '');
defined('DB_USER') || define('DB_USER', '');
defined('DB_PASS') || define('DB_PASS', '');
defined('TABLE_PREFIX') || define('TABLE_PREFIX', 'klatremusen_');

// Support: engangslinket gælder så mange minutter, og en support-session så mange minutter
defined('SUPPORT_LINK_MINUTES') || define('SUPPORT_LINK_MINUTES', 15);
defined('SUPPORT_SESSION_MINUTES') || define('SUPPORT_SESSION_MINUTES', 120);

// Afsenderadresse til mails, fx 'klatremusen <noreply@example.dk>'.
// Tom = der sendes ingen mails; administratoren får i stedet et link, som kan kopieres.
defined('MAIL_FROM') || define('MAIL_FROM', '');

// Log brugeren ud efter så mange sekunders inaktivitet
defined('SESSION_IDLE_TIMEOUT') || define('SESSION_IDLE_TIMEOUT', 8 * 3600);

// Minimumslængde for adgangskoder
defined('PASSWORD_MIN_LENGTH') || define('PASSWORD_MIN_LENGTH', 10);
