<?php
// Grundlæggende indstillinger for klatremusen
const APP_NAME     = 'klatremusen';
const APP_TIMEZONE = 'Europe/Copenhagen';

// Den offentlige adresse, fx 'https://klatremusen.example.dk' (uden / til sidst).
// Bruges i invitationslinks og til FIDO2/WebAuthn. Bør sættes i produktion.
// Tom = udledes af forespørgslen.
const APP_URL = '';

// Afsenderadresse til invitationer og nulstillingslinks, fx 'klatremusen <noreply@example.dk>'.
// Tom = der sendes ingen mails; administratoren får i stedet et link, som kan kopieres.
const MAIL_FROM = '';

// Log brugeren ud efter så mange sekunders inaktivitet
const SESSION_IDLE_TIMEOUT = 8 * 3600;

// Minimumslængde for adgangskoder
const PASSWORD_MIN_LENGTH = 10;

// SQLite-databasen oprettes automatisk. Mappen skal være skrivbar for webserveren
// og bør ligge uden for webroden i produktion (eller være beskyttet, se data/.htaccess).
define('DB_PATH', __DIR__ . '/data/klatremusen.sqlite');
