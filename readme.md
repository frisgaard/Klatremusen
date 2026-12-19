# klatremusen – en simpel, selvhostet Doodle-erstatning

Skrevet i PHP (8.1+) med SQLite og jQuery. Ingen build-step og ingen Composer.

## Brugere og roller
| Rolle | Kan |
|---|---|
| **Bruger** | stemme og kommentere (kræver login) |
| **Koordinator** | det samme + oprette og administrere sine egne afstemninger |
| **Administrator** | det hele + administrere alle afstemninger og alle brugere |

- Kun **administratorer** kan invitere brugere og ændre andre brugeres rolle, navn og e-mail. De kan også sende links til ny adgangskode, nulstille sikkerhedsnøgler og slette brugere.
- Man kan **ikke slette sig selv** eller ændre sin egen rolle, og **den sidste administrator** kan hverken slettes eller degraderes.
- **Administratorer og koordinatorer skal bruge to-faktor-login:** adgangskode + **FIDO2/WebAuthn-sikkerhedsnøgle** (YubiKey, Windows Hello, Touch ID eller en passkey på telefonen). De får desuden **10 backup-koder**, som hver kun virker én gang. Første nøgle registreres ved første login. Indtil da har kontoen kun adgang til siden "Min konto".
- **Invitationer** gælder i 7 dage og kan kun bruges én gang. Er `MAIL_FROM` sat i `config.php`, sendes de som e-mail. Ellers får administratoren et link, der kan kopieres.
- Når en brugers rolle eller adgangskode ændres, eller nøglerne nulstilles, bliver brugeren logget ud på alle enheder.
- Login er beskyttet mod gætteforsøg (8 forkerte forsøg pr. konto pr. 15 minutter).
- Afstemninger deles stadig via link, men man skal være logget ind for at se dem og stemme.

### Første opstart
Åbn siden. Når der ikke findes nogen brugere, vises en side, hvor du opretter den første administrator. Gør det med det samme efter installationen.

### FIDO2 kræver HTTPS
Sikkerhedsnøgler virker kun over **HTTPS** (eller på `http://localhost` under udvikling). Sæt `APP_URL` i `config.php` til den præcise offentlige adresse, fx `https://klatremusen.firma.dk`. Nøgler er bundet til domænet, så skifter du domæne, skal nøglerne registreres igen.

### Nødadgang (kommandolinje)
Hvis den eneste administrator har mistet både nøgle og backup-koder:
```
php bin/admin.php list
php bin/admin.php reset-2fa anne@firma.dk     # fjerner nøgler, så en ny kan registreres
php bin/admin.php reset-link anne@firma.dk    # link til ny adgangskode
php bin/admin.php make-admin kim@firma.dk
php bin/admin.php create-admin ny@firma.dk "Navn"
```

## Funktioner
- **To typer afstemninger:**
  - **Forslag til datoer:** vælg flere datoer i en klikbar kalender med valgfrie tidspunkter pr. dato. Hele afstemningen har én titel og **én kursuskategori**. Overlapper en dato og et tidsrum med en anden afstemning, vises en advarsel, men afstemningen kan stadig oprettes
  - **Fast kursus i vagtplan:** én kategori, én dato og ét tidsrum i en valgt vagtplan. Datoen skal ligge i vagtplanens periode, og tidsrummet må ikke overlappe noget andet kursus eller nogen anden afstemning – der kan kun være ét kursus ad gangen, uanset kategori
  - Uden tidspunkt bruges kategoriens standardtidsrum (fra start: Ny i klatring 18:00–21:00 og K1 17:00–21:00, de andre hele dagen). Afsluttede afstemninger optager kun den dato, der blev valgt
- **Svarfrist og tildeling af vagter** er påkrævet på alle afstemninger. Tildelingsdatoen kan ikke ligge før svarfristen, og for faste kurser senest på kursusdagen
- **Vagtplaner** (`schedules.php`): koordinatorer og administratorer opretter vagtplaner for en måned eller et halvår. Navnet dannes af perioden (fx *Marts 2027* eller *1. halvår 2027*) og er unikt. Siden viser de tilknyttede faste kurser med svar, tildelinger og frister. En vagtplan kan kun slettes, når den ikke har kurser. Generering af færdige vagtplaner kommer senere
- Afstemninger oprettet før typerne fandtes, beholder deres kursus pr. dato (og tekstafstemninger virker stadig)
- **Kurser** (`categories.php`): kursuskategorierne med navn, farve, standardtidsrum og de **instruktørniveauer** kurset kræver. Koordinatorer og administratorer kan se siden, men kun administratorer kan rette
- **Niveauer** (`levels.php`): instruktørniveauerne. Koordinatorer kan se dem, kun administratorer kan oprette, rette og slette. Niveauerne tildeles den enkelte bruger under **Brugere → Niveauer**
- **Hierarkiske niveauer:** hvert niveau kan **arve fra** ét andet niveau og kan så alt det niveau kan – og alt det, det selv arver, osv. Arver *Instruktør 3* fra *Instruktør 2*, som arver fra *Instruktør 1*, kan en bruger med Instruktør 3 dække kurser, der kræver et hvilket som helst af de tre. Tildel derfor kun brugerens højeste niveau, og lad kurser kræve det laveste niveau, der kan undervise på dem. Et niveau kan ikke arve fra sig selv eller sine egne underniveauer. Slettes et niveau i midten, arver dets underniveauer fra det slettede niveaus forælder
- **Bemanding pr. kursus:** hvert kursus kan have et **ønsket antal instruktører** og et **max antal føl**. Kolonnehovedet på hver dato viser fx *Instr. 1/2* og *Føl 0/1*. Det ønskede antal instruktører er et mål – flere kan stadig svare ja. Max føl er et loft: når det er nået, kan flere føl ikke svare ja på den dato (tomt felt = ingen grænse, 0 = ingen føl)
- **Føl:** en administrator kan under **Brugere → Føl** markere en bruger som føl – indtil det fjernes, til brugeren er tildelt et antal kurser, eller indtil en dato. Status ophæves automatisk, når antallet er nået, eller på datoen. Føl tæller ikke som instruktører, og de vises med et Føl-mærke. Føl skal stadig have de krævede instruktørniveauer for at se afstemningerne
- **Tildeling:** arrangøren tildeler instruktører og føl til hver dato med **Tildel** under svarskemaet. Man kan tildele alle, der har svaret, og dialogen viser deres svar og hvor mange instruktører og føl, der er valgt. Hver tildeling tæller som ét kursus. Tildelte vises i rækken *Tildelt* og med blå ramme i skemaet, og den tildelte ser et banner øverst på afstemningen
- **Afbud:** kan en tildelt instruktør eller et føl alligevel ikke, trykker vedkommende **Meld fra** i banneret øverst på afstemningen (med valgfri begrundelse). Sker det **mindst 7 dage før** vagten, fjernes tildelingen med det samme, og svaret på datoen bliver *nej*. Er der **under 7 dage** til vagten, bliver afbuddet en anmodning: personen er stadig tildelt, indtil en administrator eller koordinator **godkender** eller **afviser** det i rækken *Tildelt*. Ventende afbud vises øverst på forsiden for administratorer og koordinatorer og på vagtplansiden. Arrangøren får en mail ved afbud, og den der meldte fra får en mail, når afbuddet er behandlet (hvis `MAIL_FROM` er sat). Fjerner arrangøren selv personen fra vagten med **Tildel**, regnes et ventende afbud som godkendt. Antallet af dage kan ændres med `define('CANCEL_NOTICE_DAYS', 7);` i `config.php`. Afbud er den eneste rettelse, der laves i vagterne – datoer og tider på faste kurser rettes ikke. Et godkendt afbud trækkes fra et føls antal kurser
- **Synlighed:** en almindelig bruger ser kun afstemninger, hvor vedkommende har **alle** de krævede niveauer for **hver** dato – direkte eller gennem arv. Andre afstemninger vises ikke på forsiden, og linket giver "ingen adgang". Kræver et kursus ingen niveauer, kan alle se det. Koordinatorer og administratorer ser altid alle afstemninger
- Svarene **Ja / Hvis nødvendigt / Nej**. "Hvis nødvendigt" kan slås fra
- Deltagere kan **rette og slette deres eget svar** fra enhver enhed, fordi svaret hører til deres konto
- **Arrangørpanel** for ejeren og administratorer: redigér titel og indstillinger, tilføj eller slet muligheder, slet svar og kommentarer
- **Vælg endeligt tidspunkt** og luk afstemningen → deltagerne kan hente en **.ics-kalenderfil**
- **Skjulte resultater** (kun arrangøren ser svarene)
- **Begrænsning af antal "ja" pr. mulighed** (fx tilmelding til tider med få pladser)
- **Svarfrist**
- Kommentarer, **CSV-eksport** (åbner korrekt i dansk Excel), "Send på mail"-link
- Forsiden viser "Åbne afstemninger" (som man ikke har svaret på endnu), "Mine afstemninger" og "Afstemninger jeg har svaret på". Administratorer ser desuden alle andre afstemninger
- Mobilvenligt layout, hvor navnekolonnen bliver stående når man scroller vandret
- Sikkerhed: CSRF-token, prepared statements, output-escaping, CSP-headere og `Referrer-Policy`, så arrangørnøglen ikke lækker

## Installation
1. Kopiér mappen til webserveren (Apache eller nginx med PHP 8.1+ og udvidelserne `pdo_sqlite`, `mbstring` og `openssl`).
2. Giv webserveren skriveadgang til `data/` (fx `chown www-data data`).
3. Åbn siden. Databasen oprettes automatisk.

Prøv det lokalt: `php -S localhost:8000` i mappen, og åbn derefter http://localhost:8000

### Adgangsspærring
**Apache:** al spærring står i `.htaccess` i roden. Den kræver `mod_rewrite` og `AllowOverride All` for mappen. Den spærrer:
- mapperne `data/`, `lib/` og `bin/`
- alle skjulte filer og mapper (`.git`, `.gitignore`, `.htaccess`, `.env` …), undtagen `.well-known` til fx Let's Encrypt
- `config.php`, `config.local.php`, `readme.md` og filer som `*.sqlite`, `*.bak`, `*.log`, `*.sql`
- mappeoversigter

Mangler `mod_rewrite`, giver siden fejl 500 i stedet for at åbne for alt. Er `AllowOverride` slået fra, ignorerer Apache filen helt. Tjek derfor efter installationen, at fx `https://dit-domæne/data/` og `https://dit-domæne/.git/config` svarer 403.

**nginx:** `.htaccess` virker ikke. Tilføj i stedet i `server`-blokken:
```
location ~ ^/(data|lib|bin)(/|$) { deny all; }
location ~ /\.(?!well-known/) { deny all; }
location ~ ^/(config(\.local)?\.php|readme\.md)$ { deny all; }
location ~ \.(sqlite|sqlite-wal|sqlite-shm|db|bundle|log|bak|old|orig|swp|dist|sql|sh|ini|md)$ { deny all; }
```
Det bedste er stadig at flytte `DB_PATH` i `config.php` uden for webroden.

## Filer
| Fil | Indhold |
|---|---|
| `index.php` | Oversigt over afstemninger |
| `assets/create.js` | Formularen til at oprette en afstemning |
| `poll.php` / `assets/poll.js` | Afstemningsside (deltager og arrangør) |
| `api.php` | JSON-API, som jQuery kalder |
| `export.php` | CSV- og ICS-eksport |
| `lib/bootstrap.php` | Database, skema/migreringer og hjælpefunktioner |
| `lib/auth.php` | Sessioner, roller, 2FA-tilstand, invitationer, backup-koder, rate limiting |
| `lib/webauthn.php` + `lib/vendor/webauthn/` | FIDO2 via [lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn) (MIT) |
| `login.php`, `accept.php`, `setup.php`, `logout.php` | Login (inkl. andet trin), invitationer og ny adgangskode, første admin |
| `users.php` / `assets/users.js` | Brugeradministration |
| `account.php` / `assets/account.js` | Min konto: navn, adgangskode, sikkerhedsnøgler, backup-koder |
| `new.php` | Opret afstemning (koordinatorer og administratorer) |
| `bin/admin.php` | Nødværktøj til kommandolinjen |
| `assets/common.js` | Fælles jQuery-hjælpere (api, toast, modal, datoformat) |
