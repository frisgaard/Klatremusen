# klatremusen – en simpel, selvhostet Doodle-erstatning

Skrevet i PHP (8.1–8.5) med MySQL/MariaDB og jQuery. Ingen build-step og ingen Composer.

Én installation kan køre mange klubber: et **globalt kontrolpanel** på `control.klatretech.dk/musen/`
opretter klubberne, og hver klub får sit eget subdomæne (`<siteID>.klatretech.dk/musen/`) og sine
egne tabeller i den fælles database. En klub kan aldrig se en anden klubs data.


## Skærmbilleder
Fra en demo-klub med opdigtede medlemmer.

| | |
|---|---|
| ![Forside](docs/screenshots/02-forside.png) **Forsiden** – dine afstemninger, svarfrister og tildelingsdatoer | ![Afstemning](docs/screenshots/03-afstemning-arrangoer.png) **Afstemning set af arrangøren** – svar, bemanding (instruktører og føl) og tildeling |
| ![Stem](docs/screenshots/04-afstemning-stem.png) **Afstemning set af et medlem** – klik ja/nej pr. dato | ![Opret](docs/screenshots/05-opret-afstemning.png) **Opret afstemning** – forslag til datoer eller fast kursus i en vagtplan |
| ![Vagtplaner](docs/screenshots/06-vagtplaner.png) **Vagtplaner** – måneder og halvår med tilknyttede kurser | ![Kurser](docs/screenshots/07-kurser.png) **Kurser** – tidsrum, krævet niveau, antal instruktører og føl |
| ![Niveauer](docs/screenshots/08-niveauer.png) **Instruktørniveauer** – hierarkiske | ![Brugere](docs/screenshots/09-brugere.png) **Brugere** – invitationer, roller, niveauer og føl |
| ![Min konto](docs/screenshots/10-min-konto.png) **Min konto** – passkeys og backup-koder | ![Indstillinger](docs/screenshots/11-indstillinger.png) **Indstillinger** – bemandingstjek og Facebook |
| ![Log ind](docs/screenshots/01-log-ind.png) **Log ind** | ![Kontrolpanel](docs/screenshots/14-kontrolpanel.png) **Det globale kontrolpanel** – klubber, SSL-certifikater og support |
| ![Mobil forside](docs/screenshots/12-mobil-forside.png) **På mobilen** – forsiden | ![Mobil vagt](docs/screenshots/13-mobil-vagt.png) **På mobilen** – et fast kursus |
| ![Subdomæner og HTTPS](docs/screenshots/15-webhotel-subdomaener.png) **Simply-webhotel** – vejledning og tjek af subdomæner og HTTPS pr. klub | |

## Brugere og roller
| Rolle | Kan |
|---|---|
| **Bruger** | stemme og kommentere (kræver login) |
| **Koordinator** | det samme + oprette og administrere sine egne afstemninger og tildele vagter på alle afstemninger |
| **Administrator** | det hele + administrere alle afstemninger og alle brugere |

- **Udvidede rettigheder aktiveres efter behov:** administratorer og koordinatorer har almindelige brugerrettigheder, når de logger ind, og ser klubben som en almindelig bruger med deres egne niveauer. I bjælken øverst aktiverer de selv deres rolle i **0,5–4 timer** (standard 4). Koordinatorer kan aktivere *Koordinator*; administratorer kan vælge *Administrator* eller *Koordinator*. Rettighederne bortfalder, når tiden er gået, ved *Afslut nu* og ved log ud. Aktiveringen gælder kun den browser, den er lavet i
- Kun **administratorer** kan invitere brugere og ændre andre brugeres rolle, navn og e-mail. De kan også sende links til ny adgangskode, nulstille sikkerhedsnøgler og slette brugere.
- **Tilmeldingslink:** under **Brugere** kan en administrator lave ét link (7, 30 eller 90 dage, eller uden udløb) til en fælles besked. Alle med linket kan skrive navn og e-mail. En administrator godkender én eller flere ad gangen og vælger instruktørniveauer; derefter får personen en almindelig invitation på mail og opretter sin konto som bruger. Linket kan lukkes eller udskiftes når som helst. Administratorerne får en mail ved den første tilmelding i en bølge. Der kan højst vente 300 tilmeldinger, og siden afslører ikke, om en e-mail allerede har en konto
- Man kan **ikke slette sig selv** eller ændre sin egen rolle, og **den sidste administrator** kan hverken slettes eller degraderes.
- **Administratorer og koordinatorer skal bruge to-faktor-login:** adgangskode + **FIDO2/WebAuthn-sikkerhedsnøgle** (YubiKey, Windows Hello, Touch ID eller en passkey på telefonen). De får desuden **10 backup-koder**, som hver kun virker én gang. Første nøgle registreres ved første login. Indtil da har kontoen kun adgang til siden "Min konto".
- **Login med passkey alene:** alle brugere kan registrere passkeys under *Min konto* og derefter trykke **🔑 Log ind med passkey** på login-siden – uden e-mail og adgangskode. Passkeyen skal bekræfte brugeren med fingeraftryk, ansigt eller PIN (*user verification*), så den i sig selv er to faktorer (noget man har + noget man er/ved) og giver også administratorer og koordinatorer fuldt login. En nøgle uden PIN/biometri kan stadig bruges som andet trin efter adgangskoden. Almindelige brugere kan fjerne alle deres passkeys og bruge adgangskode; backup-koder får kun administratorer og koordinatorer
- **Glemt adgangskode** (`forgot.php`): brugeren skriver sin e-mail og får et link (gyldigt i 24 timer, kan bruges én gang; et nyt link gør det forrige ugyldigt). Svaret er det samme, uanset om e-mailen findes, og der sendes højst 3 links pr. e-mail og 10 pr. IP-adresse pr. kvarter. Ny adgangskode logger brugeren ud på andre enheder, og administratorer og koordinatorer skal stadig bekræfte med nøgle eller backup-kode. Kontrolpanelets globale administratorer bruger stadig `bin/control.php`
- **Invitationer** gælder i 7 dage og kan kun bruges én gang. Er `MAIL_FROM` sat (i `config.local.php`), sendes de som e-mail. Ellers får administratoren et link, der kan kopieres. Brugerens **instruktørniveauer** kan vælges allerede ved invitationen og tildeles, når kontoen oprettes.
- Når en brugers rolle eller adgangskode ændres, eller nøglerne nulstilles, bliver brugeren logget ud på alle enheder.
- Login er beskyttet mod gætteforsøg (8 forkerte forsøg pr. konto pr. 15 minutter).
- Afstemninger deles stadig via link, men man skal være logget ind for at se dem og stemme.

### Første opstart af en klub
Klubbens første administrator oprettes ikke på klubbens side, men inviteres fra kontrolpanelet, når klubben oprettes (se nedenfor). Invitationen gælder i 7 dage.

### FIDO2 kræver HTTPS
Sikkerhedsnøgler virker kun over **HTTPS** (eller på `localhost` under udvikling). Nøgler er bundet til det domæne, brugeren står på – klubbens subdomæne eller dens eget domæne. Skifter en klub domæne, skal nøglerne registreres igen.

### Nødadgang (kommandolinje)
Hvis klubbens eneste administrator har mistet både nøgle og backup-koder (vælg klubben med `--club=`):
```
php bin/admin.php --club=klatreklubben list
php bin/admin.php --club=klatreklubben reset-2fa anne@firma.dk     # fjerner nøgler, så en ny kan registreres
php bin/admin.php --club=klatreklubben reset-link anne@firma.dk    # link til ny adgangskode
php bin/admin.php --club=klatreklubben make-admin kim@firma.dk
php bin/admin.php --club=klatreklubben create-admin ny@firma.dk "Navn"
```

## Kontrolpanel og klubber
klatremusen ligger altid under stien `/musen/`, så subdomænerne også kan bruges af andre systemer:

| Hvad | Adresse |
|---|---|
| Kontrolpanelet | `https://control.klatretech.dk/musen/` |
| En klub (fx Østjysk Klatreklub, siteID `ojkk`) | `https://ojkk.klatretech.dk/musen/` |

Alle sider har pæne adresser uden `.php` (fx `/musen/poll?id=…`). Gamle adresser med `.php` sendes videre til den pæne adresse.

Kontrolpanelet bruges kun af **globale administratorer**. De logger ind med adgangskode **og altid passkey**.

Den første globale administrator oprettes på serveren:
```
php bin/control.php create-admin dig@example.dk "Dit navn"
```
Kommandoen giver et link, hvor du vælger adgangskode og registrerer din passkey. Derefter kan du invitere flere globale administratorer fra kontrolpanelet. Mister du din passkey: `php bin/control.php reset-passkeys dig@example.dk`.

I kontrolpanelet kan du:
- **oprette en klub:** navn, subdomæne (siteID), evt. eget domæne og administratorens e-mail. Klubbens tabeller oprettes automatisk med præfikset `klatremusen_<siteID>_`, og administratoren får en invitation på mail
- lukke og åbne en klub, invitere en ny administrator, sætte eget domæne og hente `.htaccess` til det
- **slette en klub** (skriv subdomænet for at bekræfte). Alle klubbens tabeller slettes også
- give **support-adgang** til en klub (se nedenfor)

Fra kommandolinjen: `php bin/control.php list`, `create-installation <siteID> "<navn>" <admin-email> [--domain=…]` og `htaccess <siteID>`.

### Support-adgang
Globale administratorer har **ingen adgang** til klubbernes data, medmindre klubben godkender det:
1. I kontrolpanelet laver den globale administrator et **engangslink** til klubben med en begrundelse. Linket virker kun én gang og i 15 minutter (`SUPPORT_LINK_MINUTES`).
2. Linket åbnes på klubbens subdomæne og skal **bekræftes med den globale administrators passkey**. Det giver **læseadgang** i 2 timer (`SUPPORT_SESSION_MINUTES`). Klubbens administratorer får straks en mail om det.
3. Skal support **rette** noget, beder support om skriveadgang med en begrundelse. Klubbens administratorer får en **mail med et godkendelseslink**. Først når en af dem er logget ind og har godkendt, kan support skrive.
4. Support kan aldrig stemme, melde afbud, overtage vagter, kommentere eller ændre egne kontooplysninger på vegne af nogen.
5. Alt logges. Klubbens administratorer kan under **Support** se, hvem der har haft adgang, hvad der er sket, og afbryde en session med det samme.

### Klubbens eget domæne (proxy)
En klub kan bruge sit eget domæne, fx `booking.klatreklubben.dk`, så brugerne aldrig ser `<siteID>.klatretech.dk/musen`. klatremusen ligger da i roden af klubbens domæne (`https://booking.klatreklubben.dk/poll?id=…`):
1. Skriv domænet som **Eget domæne** på klubben i kontrolpanelet. Så peger links i mails på klubbens domæne, og passkeys bindes til det.
2. Tryk **Eget domæne** på klubben og hent den udfyldte `.htaccess` (eller kør `php bin/control.php htaccess <siteID>`). Skabelonen ligger i `proxy/htaccess.dist`, hvor `https://#klubbens-siteID#.klatretech.dk/musen/` er adressen, der proxy'es til.
3. Læg filen som `.htaccess` i webroden for klubbens domæne. Webserveren dér skal have `mod_rewrite`, `mod_proxy` og `mod_proxy_http`, **`SSLProxyEngine On`** i virtual host-konfigurationen (det kan ikke stå i `.htaccess`) og et TLS-certifikat til domænet. Mange webhoteller tillader ikke proxy i `.htaccess`, så spørg udbyderen.

klatremusen genkender klubbens domæne både via `X-Forwarded-Host` (som mod_proxy sætter) og via `Host` (hvis proxyen bruger `ProxyPreserveHost On`). Andre værdier i `X-Forwarded-Host` ignoreres.

### Flyt en gammel SQLite-installation
Den tidligere udgave brugte én SQLite-fil pr. installation. Flyt den over i en ny klub:
```
php bin/control.php import-sqlite klatreklubben "Klatreklubben" /sti/til/data/klatremusen.sqlite --domain=gammelt.domæne.dk
```
Filen ændres ikke. Brugere, adgangskoder, afstemninger, vagter og kurser kommer med. Passkeys virker kun, hvis klubben bruger det samme domæne som før – registrér det derfor som eget domæne med `--domain`. Facebook-oplysningerne skal indtastes igen under **Indstillinger**.

## Funktioner
- **Titlen forudfyldes** med kursustype og måned, fx *K1 - Marts 2027* (eller *K2 - Marts–April 2027*, når datoerne ligger i flere måneder), og følger med, når kursustype eller datoer ændres. Har arrangøren selv skrevet titlen, spørger en popup, om den skal beholdes eller overskrives. Vælger man at beholde den, spørges der ikke igen, før kursustypen skiftes. Tømmes feltet, udfyldes det automatisk igen
- **To typer afstemninger:**
  - **Forslag til datoer:** vælg flere datoer i en klikbar kalender med et eller flere tidsrum pr. dato. Hele afstemningen har én titel og **én kursuskategori**. Overlapper en dato og et tidsrum med en anden afstemning, vises en advarsel, men afstemningen kan stadig oprettes
  - **Fast kursus i vagtplan:** én kategori og én dato og ét tidsrum **pr. gang** i en valgt vagtplan (kursustypen bestemmer, hvor mange gange kurset holdes). Datoerne skal ligge i vagtplanens periode, være forskellige, og tidsrummene må ikke overlappe noget andet kursus eller nogen anden afstemning – der kan kun være ét kursus ad gangen, uanset kategori. Svarfrist og tildeling følger vagtplanen, og kurserne skal ligge på eller efter vagtplanens tildelingsdato
  - **Alle kursusdatoer skal have et tidsrum** (både start og slut). Har kursustypen et standardtidsrum (fra start: Ny i klatring 18:00–21:00 og K1 17:00–21:00), står det forudfyldt og skal bruges eller erstattes af et andet tidsrum. Har kursustypen ikke et standardtidsrum, står **hele dagen** forudfyldt, og den kan erstattes af et tidsrum. Har kursustypen en **minimum varighed**, skal hvert tidsrum vare mindst så længe. Afsluttede afstemninger optager kun den dato, der blev valgt
  - **Kurser over flere gange:** afstemningen viser én kolonne pr. gang ("Gang 1/3" …). Kræver kursustypen **samme instruktør på alle gange**, tildeles instruktører og føl hele kurset på én gang, og kun dem, der har sagt ja (eller hvis nødvendigt) til alle gangene, kan vælges. Et afbud gælder så alle kommende gange: det tilbydes samlet ("hele kurset"), kun til dem der kan tage alle gangene, og godkendes eller afvises samlet. Uden kravet tildeles hver gang for sig
  - **Tid mellem gangene:** kursustypen kan have et fast interval i dage eller uger (fx *hver uge* eller *hver 10. dag*). Så vælger arrangøren kun datoen for 1. gang, og de næste gange beregnes og kan ikke rettes. Tiderne følger gang 1, men kan rettes på den enkelte gang. Serveren afviser kurser, hvor gangene ikke ligger med præcis det interval. Uden interval vælges hver dato frit. Intervallet gælder kun nye kurser – eksisterende kurser ændres ikke
- **Svarfrist og tildeling af vagter** er påkrævet på alle afstemninger. Tildelingsdatoen kan ikke ligge før svarfristen. For faste kurser sættes begge **på vagtplanen** og gælder alle dens kurser
- **Vagtplaner** (`schedules.php`): koordinatorer og administratorer opretter vagtplaner for en måned eller et halvår med **svarfrist og tildelingsdato** (foreslås 3 uger før perioden). Navnet dannes af perioden (fx *Marts 2027* eller *1. halvår 2027*) og er unikt. **⏰ Frister** retter fristerne for alle vagtplanens kurser på én gang; tildelingen skal ligge senest på vagtplanens første kommende kursus. Når svarfristen er overskredet, kan der ikke lægges nye kurser i vagtplanen, før fristen rykkes. Siden viser de tilknyttede faste kurser med antal prioriteringer (heraf primære) og tildelte i forhold til ønsket antal. En vagtplan kan kun slettes, når den ikke har kurser
- **Prioriteter i stedet for ja/nej** (`prioritize.php`): instruktørerne svarer på en vagtplan ved at vælge de kurser, de kan tage, og sætte dem i rækkefølge – **1 er førstevalget (primær)**, 2 det næste osv. Kurser uden prioritet betyder "kan ikke". Forsiden viser vagtplaner med åben svarfrist (*🔢 Prioritér dine vagter*), mailen ved færdigmelding linker til siden, og kursets egen side viser prioriteterne (tallene i tabellen) og ens egen prioritet. Et ja på kursets side (via API) sætter kurset sidst i prioriteringen, et nej fjerner det. Efter svarfristen er siden låst
- **🎯 Fordel vagter** (på vagtplansiden): viser et forslag – også før svarfristen – og gemmer det, når svarfristen er overskredet. Hver person får én mail med sine nye vagter (og prioriteten). Reglerne, i rækkefølge:
  1. **Flest muligt forskellige får deres primære kursus**
  2. Resten fordeles i runder efter prioritet, så **alle får én vagt, før nogen får to**
  3. **Hovedregel: højst én vagt pr. kalendermåned** – vagter i andre vagtplaner og afstemninger tæller med. Kun hvis en vagt ellers står ubesat, kan en person få en 2. vagt i en måned; det markeres med ⚠ som undtagelse og kan slås fra i dialogen
  4. Aldrig to vagter på samme tid, aldrig igen en vagt man har meldt fra, højst kursets antal føl, og et føl tager aldrig den sidste plads, så der er plads til en instruktør, der ikke er føl
  5. Ved lige vilkår går vagten til den, der har haft færrest vagter det seneste år (derefter en fast rækkefølge – samme forslag hver gang)

  Eksisterende tildelinger bevares; kun ledige pladser fordeles. Et kursus over flere gange med samme instruktør er én vagt, ellers er hver gang en vagt. Ønsket antal instruktører kommer fra kursustypen eller kurset (standard 1). Vagter kan stadig rettes enkeltvis med **Tildel** på kursets side
- **Enkeltkurser** (fanen på vagtplansiden): kurser med *forslag til datoer*. **🎯 Find bedste dato** finder efter svarfristen de datoer, der kan bemandes bedst, og fordeler vagterne efter samme regler som i vagtplanen. *Ja* tæller som 1. prioritet (primær) og *Hvis nødvendigt* som 2. Der vælges lige så mange datoer, som kursustypen har gange (med fast interval og samme instruktør, hvis kursustypen kræver det). Op til fem forslag vises i rækkefølge: intet overlap med fastlagte kurser, en instruktør på alle gange, færrest manglende, færrest undtagelser, flest primære ønsker, flest ja. Når et forslag gemmes, lukkes afstemningen med datoerne, og de nye vagter sendes på mail
- **Opgradering:** eksisterende vagtplaner får den seneste svarfrist og tildelingsdato blandt deres kurser, og eksisterende ja-svar på faste kurser bliver til en foreløbig prioritering (ja før *hvis nødvendigt*, ellers efter dato), som instruktørerne kan rette
- Afstemninger oprettet før typerne fandtes, beholder deres kursus pr. dato (og tekstafstemninger virker stadig)
- **Kurser** (`categories.php`): kursuskategorierne med navn, farve, standardtidsrum og det **instruktørniveau** kurset kræver (højst ét, valgt i en rulleliste – vælg det laveste niveau, der kan undervise på kurset), ønsket antal instruktører, max antal føl om **hjælpere med sikringskursus** er tilladt, **minimum varighed** (i hele og halve timer), og om kurset **holdes over flere gange** (antal gange, 2–20) – og i så fald om det **skal være samme instruktør på alle gangene**. Koordinatorer og administratorer kan se siden, men kun administratorer kan rette
- **Niveauer** (`levels.php`): instruktørniveauerne. Koordinatorer kan se dem, kun administratorer kan oprette, rette og slette. Niveauerne tildeles den enkelte bruger ved invitationen eller senere under **Brugere → Niveauer**
- **Hierarkiske niveauer:** hvert niveau kan **arve fra** ét andet niveau og kan så alt det niveau kan – og alt det, det selv arver, osv. Arver *Instruktør 3* fra *Instruktør 2*, som arver fra *Instruktør 1*, kan en bruger med Instruktør 3 dække kurser, der kræver et hvilket som helst af de tre. Tildel derfor kun brugerens højeste niveau, og lad kurser kræve det laveste niveau, der kan undervise på dem. Et niveau kan ikke arve fra sig selv eller sine egne underniveauer. Slettes et niveau i midten, arver dets underniveauer fra det slettede niveaus forælder
- **Niveauerne vises som et træ** med det niveau, der har flest underniveauer, øverst og de niveauer, det arver fra, indrykket nedenunder (fx *Klippeklatreinstruktør 3* › *Klippeklatreinstruktør 2* › *Klippeklatreinstruktør 1*). Ved lige mange underniveauer sorteres efter navn. Arver flere niveauer fra det samme, vises det fælles underniveau fuldt under det første og som en henvisning (*se ovenfor*) under de andre. Rullelister og lister med afkrydsning på Brugere og Kurser følger samme rækkefølge, med hvert niveau én gang
- **Bemanding pr. kursus:** hvert kursus kan have et **ønsket antal instruktører** og et **max antal føl**. Kolonnehovedet på hver dato viser fx *Instr. 1/2* og *Føl 0/1*. Det ønskede antal instruktører er et mål – flere kan stadig svare ja. Max føl er et loft: når det er nået, kan flere føl ikke svare ja på den dato (tomt felt = ingen grænse). Felterne tager kun hele tal fra 1. Begge værdier kan **overskrives for det enkelte kursus** (den enkelte dato) under **Bemanding** på afstemningen – tomt felt bruger kursuskategoriens standard, og overskrevne værdier markeres med ✎ i kolonnehovedet. Max kan ikke sættes lavere end antallet af allerede tildelte føl
- **Føl:** en administrator kan under **Brugere → Føl** markere en bruger som føl – indtil det fjernes, til brugeren er tildelt et antal kurser, eller indtil en dato. Status ophæves automatisk, når antallet er nået, eller på datoen. Føl tæller ikke som instruktører, og de vises med et Føl-mærke. Føl skal stadig have de krævede instruktørniveauer for at se afstemningerne
- **Tildeling:** koordinatorer og administratorer med aktive rettigheder kan tildele vagter på alle afstemninger, uanset deres egne niveauer (men kun svare, hvor de selv har niveauet). De tildeler instruktører og føl til hver dato med **Tildel** under svarskemaet. Man kan tildele alle, der har svaret, og dialogen viser deres svar og hvor mange instruktører og føl, der er valgt. Hver tildeling tæller som ét kursus. Tildelte vises i rækken *Tildelt* og med blå ramme i skemaet, og den tildelte ser et banner øverst på afstemningen
- **Afbud:** kan en tildelt instruktør eller et føl alligevel ikke, trykker vedkommende **Meld fra** i banneret øverst på afstemningen (med valgfri begrundelse). **Alle afbud skal godkendes** – indtil da er personen stadig tildelt vagten. Godkendelsen kan ske på to måder:
  - **Mindst 7 dage før vagten** tilbydes vagten automatisk alle, der kan se afstemningen, ikke allerede har vagten og ikke har svaret *nej* på datoen (også dem, der slet ikke har svaret). De får en mail og ser vagten under **Ledige vagter du kan tage** på forsiden og øverst på afstemningen. Den første, der trykker **Tag vagten**, bliver tildelt (og står med *ja*), og afbuddet er dermed godkendt. Et føl kan kun overtage en føl-plads
  - En **administrator eller koordinator** kan altid **godkende** eller **afvise** et ventende afbud i rækken *Tildelt*. Under 7 dage før er det den eneste måde
  - Ventende afbud vises øverst på forsiden for administratorer og koordinatorer (med *tilbudt andre*, hvis vagten er udbudt) og på vagtplansiden. Arrangøren får en mail ved afbud, og den der meldte fra får en mail, når afbuddet er godkendt, afvist eller vagten er overtaget. Fjerner arrangøren selv personen fra vagten med **Tildel**, regnes et ventende afbud som godkendt. Skal et fast kursus flyttes, rettes kategori, dato og tidsrum under *Rediger* på afstemningen; datoen skal ligge inden for vagtplanen, og antallet af gange kan kun ændres, før nogen har svaret. Et godkendt afbud trækkes fra et føls antal kurser
- **Bemandingstjek (kræver cron, se nedenfor):** **4 dage før** et event tjekkes, om det har nok instruktører. Et event er et fast kursus, den valgte dato i en afsluttet afstemning eller en dato med tildelte vagter. Kravet er kursets *ønskede antal instruktører* (eller 1, hvis det ikke er angivet). **Føl og hjælpere tæller med, så længe der også er mindst én instruktør, der ikke er føl**, på vagten. Uden en sådan instruktør må føl og hjælpere kun stå alene, hvis de er **mindst 2**, og en administrator eller koordinator har **godkendt** det (knappen **Bemanding** i rækken *Tildelt*, hvor man også registrerer antal hjælpere med sikringskursus). Godkendelsen nulstilles, når tildelingerne eller antallet af hjælpere ændres. Tildelte med et ventende afbud tæller ikke. Mangler der instruktører:
  - er **hjælpere med sikringskursus tilladt** på kurset (sættes under *Kurser*), **og** er der mindst én instruktør, der ikke er føl, på vagten, lægges en efterlysning på **klubbens Facebook-side**, og administratorer og koordinatorer får besked på mail. Fejler opslaget, får de teksten på mail, så den kan deles manuelt
  - ellers får alle **administratorer og koordinatorer en advarsel pr. mail** – også når hjælpere er tilladt, men der ingen instruktør er, for hjælpere må ikke stå alene uden godkendelse
  - Der sendes kun én besked pr. event. Bliver eventet fuldt bemandet igen, nulstilles det, så et nyt frafald giver en ny besked. Arrangøren kan se advarslen i rækken *Tildelt*
- **Synlighed:** en almindelig bruger ser kun afstemninger, hvor vedkommende har det krævede niveau for **hver** dato – direkte eller gennem arv. Andre afstemninger vises ikke på forsiden, og linket giver "ingen adgang". Kræver et kursus ingen niveauer, kan alle se det. Koordinatorer og administratorer ser altid alle afstemninger, men kan kun svare, prioritere og overtage vagter, hvis de selv har de krævede niveauer
- Svarene **Ja / Hvis nødvendigt / Nej**. "Hvis nødvendigt" kan slås fra
- Deltagere kan **rette og slette deres eget svar** fra enhver enhed, fordi svaret hører til deres konto
- **Arrangørpanel** for ejeren og administratorer: redigér titel, kursuskategori, datoer, tidsrum og indstillinger (ændres kategori eller dato, spørges der, om titlen skal være *Kursuskategori - Måned årstal*; svar og tildelinger bevares), tilføj eller slet muligheder, slet svar og kommentarer
- **Kladde og færdigmelding:** en ny afstemning er en **kladde**, som kun administratorer og koordinatorer kan se. Når den er klar, trykker en administrator eller koordinator **📣 Meld færdig** på afstemningen – eller melder en hel **vagtplan** færdig på vagtplansiden, så alle dens kladder bliver synlige på én gang. Derefter får alle brugere med de krævede instruktørniveauer **én samlet mail** med de afstemninger, der er klar til dem (titel, datoer, svarfrist og link). Kurser, der lægges i en vagtplan efter færdigmeldingen, er kladder, indtil de meldes færdige enkeltvis eller med *Meld N nye færdig*. Afstemninger, der fandtes før opdateringen, regnes som færdigmeldte
- **Sletning af afstemninger:** administratorer og koordinatorer (også dem, der ikke har oprettet den) kan slette en afstemning, så længe **ingen har svaret** på den. Når der er svar, kan den kun lukkes
- **Vælg endeligt tidspunkt** og luk afstemningen → deltagerne kan hente en **.ics-kalenderfil**
- **Skjulte resultater** (kun arrangøren ser svarene)
- **Begrænsning af antal "ja" pr. mulighed** (fx tilmelding til tider med få pladser)
- **Svarfrist**
- Kommentarer, **CSV-eksport** (åbner korrekt i dansk Excel), "Send på mail"-link
- Forsiden viser "Åbne afstemninger" (som man ikke har svaret på endnu), "Mine afstemninger" og "Afstemninger jeg har svaret på". Administratorer ser desuden alle andre afstemninger. Listerne er sorteret efter kursusdato og derefter titel: de kommende først, derefter dem uden dato og til sidst de overståede
- Mobilvenligt layout, hvor navnekolonnen bliver stående når man scroller vandret
- Sikkerhed: CSRF-token, prepared statements, output-escaping, CSP-headere og `Referrer-Policy`, så arrangørnøglen ikke lækker

## Installation
1. **DNS:** en wildcard-post (`*.klatretech.dk`) til serveren. Kontrolpanelet bruger `control.klatretech.dk`.
2. **TLS:** klatremusen kan selv hente et Let's Encrypt-certifikat til hver klub og til kontrolpanelet via Simply.com's DNS-API (se *SSL-certifikater* nedenfor). Alternativt et wildcard-certifikat til `*.klatretech.dk`.
3. **Webserver:** PHP 8.1+ med `pdo_mysql`, `mbstring`, `openssl` og `sodium`. Stien `/musen/` på **alle** subdomæner skal pege på klatremusen-mappen. Resten af subdomænerne er fri til andre systemer.

   **Apache** (kræver `mod_rewrite`; al routing og spærring står i `.htaccess`):
   ```
   <VirtualHost *:443>
       ServerName  control.klatretech.dk
       ServerAlias *.klatretech.dk
       DocumentRoot /var/www/klatretech          # andre systemer kan bo her
       Alias /musen /var/www/klatremusen
       <Directory /var/www/klatremusen>
           AllowOverride All
           Require all granted
       </Directory>
       # SSLEngine on + certifikat …
   </VirtualHost>
   ```
   Med `Alias` skal der stå `RewriteBase /musen/` i `.htaccess` lige efter `RewriteEngine On`. Ligger mappen i stedet fysisk som `<DocumentRoot>/musen`, er der intet at rette.

   **nginx** (`.htaccess` virker ikke – kun `assets/` serveres direkte, alt andet går til `app.php`):
   ```
   location = /musen { return 301 /musen/; }
   location ^~ /musen/assets/ {
       alias /var/www/klatremusen/assets/;
   }
   location ^~ /musen/ {
       include fastcgi_params;
       fastcgi_param SCRIPT_FILENAME /var/www/klatremusen/app.php;
       fastcgi_param SCRIPT_NAME     /musen/app.php;
       fastcgi_pass  unix:/run/php/php8.3-fpm.sock;
   }
   ```
4. **MySQL/MariaDB:** én database og én bruger med fulde rettigheder til den:
   ```sql
   CREATE DATABASE klatretech CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'klatremusen'@'localhost' IDENTIFIED BY 'lang-tilfældig-kode';
   GRANT ALL ON klatretech.* TO 'klatremusen'@'localhost';
   ```
   Alt ligger i den database med præfikser: kontrolpanelet i `klatremusen_global_*` og hver klub i `klatremusen_<siteID>_*` (fx `klatremusen_ojkk_users`; bindestreger i siteID bliver til `_`). Databasen kan deles med andre systemer, så længe deres tabeller ikke starter med `klatremusen_`.
5. Opret `config.local.php` (se nedenfor), og kør `php bin/control.php create-admin dig@example.dk "Dit navn"`.
6. Sæt cron op (se nedenfor).

Tabellerne oprettes og opdateres automatisk. `data/` bruges kun til fx `mail.log` og `cron.log`.

**Adskillelse af klubberne:** alle klubber deler databasebruger, så adskillelsen sker i programmet. Hver forbindelse oversætter tabelnavne til netop én klubs præfiks (`lib/db.php`), og kontrolpanelet og klubberne kan ikke nå hinandens sider eller sessioner.

**Udvikling:** `php -S 127.0.0.1:8000 bin/router.php` efterligner `.htaccess` (sæt `PUBLIC_SCHEME`/`PUBLIC_PORT` og `MAIN_DOMAIN = 'klatremusen.localhost'`, og åbn `http://control.klatremusen.localhost:8000/musen/`).

### Indstillinger: `config.local.php`
Ret ikke i `config.php`. Opret i stedet `config.local.php` i roden – den er ikke i git (så `git pull` overskriver den ikke) og er spærret for webben. Alt, der ikke står i den, får standardværdien:
```php
<?php
const MAIN_DOMAIN       = 'klatretech.dk';               // klubber på <siteID>.MAIN_DOMAIN
const CONTROL_SUBDOMAIN = 'control';                     // kontrolpanelet på control.MAIN_DOMAIN
const APP_PATH          = '/musen';                      // stien på alle subdomænerne
const APP_KEY     = '…64 hex-tegn…';                     // php -r "echo bin2hex(random_bytes(32));" – mist den ikke
const MAIL_FROM   = 'klatremusen <noreply@example.dk>';  // tom = der sendes ingen mails

// Send mails via SMTP med login (anbefalet – mange webhoteller afviser mails fra PHP's mail()).
// Uden SMTP_HOST bruges mail().
const SMTP_HOST   = 'smtp.example.dk';
const SMTP_PORT   = 587;                                 // 587 med 'tls' (STARTTLS) eller 465 med 'ssl'
const SMTP_SECURE = 'tls';
const SMTP_USER   = 'noreply@example.dk';                // normalt hele mailadressen
const SMTP_PASS   = '…';                                 // mailkontoens adgangskode

const DB_HOST      = '127.0.0.1';
const DB_NAME      = 'klatretech';
const DB_USER      = 'klatremusen';
const DB_PASS      = '…';
const TABLE_PREFIX = 'klatremusen_';                     // → klatremusen_global_*, klatremusen_<siteID>_*

const CANCEL_NOTICE_DAYS  = 7;   // afbud mindst så mange dage før tilbydes andre
const STAFFING_ALERT_DAYS = 4;   // standard for bemandingstjekket (klubben kan ændre det under Indstillinger)

// const MAIL_LOG_FILE = __DIR__ . '/data/mail.log';     // skriv alle mails i en logfil (fx til test)
```

### Mail
Mails sendes som almindelig tekst (UTF-8) fra `MAIL_FROM`. Med `SMTP_HOST` logger systemet ind på mailserveren med `SMTP_USER`/`SMTP_PASS` (STARTTLS på port 587 eller SSL på port 465; serverens certifikat tjekkes, og adgangskoden sendes aldrig ukrypteret). Forbindelsen genbruges, når der sendes mange mails på én gang. Brug en rigtig mailkonto på klubbens/hoveddomænets domæne, og lad `MAIL_FROM` være **den samme adresse** som `SMTP_USER` – ellers afviser mange modtagere mailen (SPF/DMARC).

Test opsætningen fra kommandolinjen:
```
php bin/control.php mail-test dig@example.dk
```
Kommandoen viser afsender og metode og, hvis det fejler, serverens svar (fx forkert login). Fejl ved afsendelse skrives også i fejlloggen (`ERROR_LOG_FILE`) og, for bemandingstjekket, i dets status.

### Cron (bemandingstjek)
Bemandingstjekket køres af `bin/cron.php` for alle aktive klubber (eller kun én med `--club=<siteID>`). Den kan køres fra kommandolinjen eller via cron-URL'en. Læg den i webserverbrugerens crontab, fx én gang i timen:
```
17 * * * *  php /sti/til/klatremusen/bin/cron.php >> /sti/til/klatremusen/data/cron.log 2>&1
```
Uden cron sendes der hverken Facebook-opslag eller advarsler. Kør den gerne én gang i hånden for at se, at den virker. Kan dit webhotel kun køre cron via en URL, så brug cron-URL'en (se *Simply.com-webhotel*).

### Fejlsøgning og fejllog
I `config.local.php`:
```php
const APP_DEBUG      = false;                          // true = vis fejl og detaljer (kun midlertidigt)
const ERROR_LOG_FILE = __DIR__ . '/data/error.log';    // '' = webserverens egen PHP-log
```
- **`APP_DEBUG = false`** (drift): PHP-fejl og advarsler vises aldrig for brugerne – også selvom webhotellet har `display_errors` slået til. En serverfejl giver en kort besked („Der opstod en fejl“) og skrives i fejlloggen.
- **`APP_DEBUG = true`** (fejlsøgning): PHP-advarsler vises på siderne, og en serverfejl viser fejlbesked, fil, linje og stakspor. API-svarene får felterne `debug` og `warnings`, som også skrives i browserens konsol (F12). Detaljerne kan afsløre stier, SQL og data, så slå det fra igen, når fejlen er fundet.
- **`ERROR_LOG_FILE`**: alle fejl, advarsler og `[klatremusen]`-beskeder skrives hertil. `data/` kan ikke hentes udefra. Kommandolinjen og cron skriver desuden fejl på stderr.

### Simply.com-webhotel (standard: `CERT_MODE = 'webhotel'`)
På et almindeligt webhotel styrer Simply selv webserveren og certifikaterne, og Simply's API kan hverken oprette subdomæner eller lægge certifikater op (det kan kun liste subdomænerne). Derfor:

1. **Placering:** læg klatremusen i `public_html/musen` (fx `git clone … public_html/musen` via SSH). `.htaccess` virker uden ændringer.
2. **Database:** brug webhotellets MySQL-database i `DB_*`.
3. **For hver klub (og én gang for kontrolpanelet)** i Simply's kontrolpanel:
   - *Website › Subdomæner:* opret subdomænet (fx `ojkk`) med mappen `/public_html`, så alle subdomæner viser den samme mappe og dermed `/musen/`. Mappen kan ikke ændres bagefter.
   - *Website › HTTPS-beskyttelse:* vælg *Let's Encrypt DV-certifikat* for `ojkk.klatretech.dk`, og slå *Tvunget HTTPS* til. Simply fornyer selv certifikatet.
4. **Kontrolpanelet** viser under *Subdomæner og HTTPS* præcis, hvad der mangler for hver klub, og tjekker, at subdomænet findes og peger på den rigtige mappe (via Simply's API) og at HTTPS virker. Det advarer, hvis et certifikat udløber inden for 14 dage.
5. **I `config.local.php`:**
   ```php
   const WEBHOTEL_FOLDER = '/public_html';   // mappen alle subdomæner skal pege på
   const SIMPLY_API_KEY  = '…';              // valgfri; en nøgle med kun læseadgang er nok
   ```
   **Mail:** Simply sender ikke mails fra PHP's `mail()` uden login. Opret en mailkonto (fx `noreply@klatretech.dk`) under *Mail* i Simply's kontrolpanel, og send via den:
   ```php
   const MAIL_FROM   = 'Klatremusen <noreply@klatretech.dk>';
   const SMTP_HOST   = 'smtp.simply.com';   // se Simply's mailopsætning, hvis det ikke virker
   const SMTP_PORT   = 587;
   const SMTP_SECURE = 'tls';
   const SMTP_USER   = 'noreply@klatretech.dk';
   const SMTP_PASS   = '…';
   ```
   og test med `php bin/control.php mail-test dig@example.dk`.
6. **Cron via URL:** Simply's cronsystem kan kun åbne en adresse. Sæt en lang, tilfældig nøgle i `config.local.php`:
   ```php
   const CRON_KEY = '…';   // php -r "echo bin2hex(random_bytes(24));"
   ```
   og opret et cronjob i Simply's kontrolpanel under *Website › Cronjobs*, der **hvert 5. minut** åbner
   ```
   https://control.klatretech.dk/musen/cron?key=<CRON_KEY>
   ```
   Brug præcis den adresse (uden `.php`) – Simply's cron følger ikke viderestillinger. Hver kørsel tjekker subdomæner og HTTPS; bemandingstjekket (Facebook-opslag og advarsler) køres højst én gang i timen. Svaret er en kort tekstlog, og kørslerne skrives også i `data/cron.log`. Uden `CRON_KEY` svarer adressen 404. Nøglen står i adressen og kan derfor havne i webserverens adgangslog; skift den, hvis den er blevet set af andre.

   Har du SSH og `crontab`, kan du i stedet køre `php bin/certs.php run` og `php bin/cron.php` direkte.

Når en klub slettes, fjernes den fra listen, men subdomænet skal slettes i hånden hos Simply.

### Egen server: SSL-certifikater fra Let's Encrypt (`CERT_MODE = 'server'`)
Har du din egen server med root-adgang, kan klatremusen selv hente certifikaterne. Når en klub oprettes, bestilles et certifikat til `<siteID>.klatretech.dk` automatisk (og ét til `control.klatretech.dk`). Valideringen sker via DNS (dns-01): klatremusen opretter TXT-posten `_acme-challenge.<værtsnavn>` gennem Simply.com's API, Let's Encrypt tjekker den, og posten slettes igen. Det er en PHP-udgave af [certbot-dns-simply](https://github.com/JohNan/certbot-dns-simply) med en indbygget ACME-klient, så certbot ikke skal installeres. Certifikaterne fornyes automatisk 30 dage før udløb.

I kontrolpanelet ser du under **SSL-certifikater** status, udløb og eventuelle fejl, og du kan forny et certifikat, prøve igen efter en fejl og tilføje certifikater til andre værtsnavne under hoveddomænet (fx til andre systemer). Slettes en klub, fjernes dens certifikat også. Fejlede forsøg gentages med stigende pause (15 min → højst et døgn), så Let's Encrypts grænser ikke rammes.

**Opsætning:**
1. Opret en API-nøgle hos Simply.com (**Konto → API-nøgler**).
2. I `config.local.php`:
   ```php
   const CERT_MODE           = 'server';
   const SIMPLY_API_KEY      = '…';
   const ACME_EMAIL          = 'dig@example.dk';      // Let's Encrypt skriver hertil, hvis et certifikat ikke bliver fornyet
   const CERT_DIR            = '/var/lib/klatremusen/certs';
   const CERT_VHOST_DIR      = '/etc/apache2/klatremusen-sites';     // kun Apache
   const CERT_VHOST_INCLUDE  = '/etc/apache2/klatretech-common.conf'; // kun Apache
   const CERT_RELOAD_COMMAND = 'apachectl configtest && apachectl graceful';
   // const ACME_DIRECTORY = 'https://acme-staging-v02.api.letsencrypt.org/directory';  // prøv først mod test-serveren
   ```
3. Kør certifikatjobbet fra **roots** crontab hvert minut (det skal kunne skrive i `CERT_DIR` og genindlæse webserveren; sørg for, at klatremusen-mappen ikke kan skrives af webserverbrugeren):
   ```
   * * * * *  php /var/www/klatremusen/bin/certs.php run >> /var/log/klatremusen-certs.log 2>&1
   ```
   Kontrolpanelet advarer, hvis jobbet ikke har kørt i 10 minutter.

Filerne lægges i `CERT_DIR/live/<værtsnavn>/` (`fullchain.pem`, `privkey.pem`, `cert.pem`, `chain.pem`). Private nøgler gemmes kun dér (0600) – aldrig i databasen.

**Apache** vælger certifikat ud fra værtsnavnet (SNI), så hvert værtsnavn får sin egen vhost, som klatremusen skriver i `CERT_VHOST_DIR`. Læg det fælles indhold (DocumentRoot, `Alias /musen …` osv.) i `CERT_VHOST_INCLUDE`, og inkludér vhost'erne i den globale konfiguration:
```
# /etc/apache2/klatretech-common.conf
DocumentRoot /var/www/klatretech
Alias /musen /var/www/klatremusen
<Directory /var/www/klatremusen>
    AllowOverride All
    Require all granted
</Directory>

# /etc/apache2/sites-enabled/klatretech.conf
<VirtualHost *:80>
    ServerName  klatretech.dk
    ServerAlias *.klatretech.dk
    Include /etc/apache2/klatretech-common.conf
</VirtualHost>
IncludeOptional /etc/apache2/klatremusen-sites/*.conf
```
(`a2enmod ssl rewrite`. Når et certifikat er hentet, kan du sende port 80 videre til https.)

**nginx** kan vælge certifikatet direkte ud fra værtsnavnet, så `CERT_VHOST_DIR` skal ikke sættes:
```
server {
    listen 443 ssl;
    server_name *.klatretech.dk;
    ssl_certificate     /var/lib/klatremusen/certs/live/$ssl_server_name/fullchain.pem;
    ssl_certificate_key /var/lib/klatremusen/certs/live/$ssl_server_name/privkey.pem;
    # … location-blokkene fra Installation
}
```
med `CERT_RELOAD_COMMAND = 'nginx -s reload'`.

Fra kommandolinjen: `php bin/certs.php list`, `run [værtsnavn]`, `add <værtsnavn>`, `renew <værtsnavn>`, `remove <værtsnavn>` og `vhosts` (skriv alle Apache-vhosts igen).

### Facebook-siden
Hver klub sætter selv Facebook op under **Indstillinger** (kun klubbens administratorer):
- **Slå efterlysning til/fra.** Slået fra får administratorer og koordinatorer i stedet en mail med teksten, så de selv kan dele den.
- **Antal dage før kurset**, bemandingen tjekkes (standard 4).
- **Teksten i opslaget** med pladsholdere som `{kursus}`, `{tidspunkt}`, `{, sted}`, `{antal_tekst}` og `{klub}`.
- **Side-id og sideadgangstoken** (Page Access Token med `pages_manage_posts`).
- **App-id og app-hemmelighed** fra klubbens app på developers.facebook.com. Med dem signeres alle kald (`appsecret_proof`), og man kan indsætte et kortvarigt brugertoken fra Graph API Explorer og få gemt et **sidetoken, der ikke udløber**.
- **Test forbindelsen** viser navnet på den side, opslagene lægges på.

Token og app-hemmelighed gemmes krypteret (med `APP_KEY`) i klubbens tabeller og vises aldrig igen. Opslag laves via Graph API (`POST /{side-id}/feed`). Fejler et opslag, får administratorer og koordinatorer teksten på mail.

### Adgangsspærring
Kun filerne i `assets/` hentes direkte. Alle andre adresser går gennem frontcontrolleren `app.php`, som kun kender de offentlige sider – alt andet (`data/`, `lib/`, `bin/`, `control/`, `proxy/`, `.git`, `config.php` …) svarer 404.

**Apache:** `.htaccess` i roden sørger for det og spærrer desuden skjulte filer og filer som `config.local.php`, `*.sqlite`, `*.log` og `*.sql`. Den kræver `mod_rewrite` og `AllowOverride All` for mappen. Mangler `mod_rewrite`, giver siden fejl 500 i stedet for at åbne for alt. Er `AllowOverride` slået fra, ignorerer Apache filen helt. Tjek derfor efter installationen, at fx `https://ojkk.klatretech.dk/musen/data/mail.log` og `…/musen/.git/config` svarer 403 eller 404.

**nginx:** konfigurationen under Installation sender kun `assets/` direkte og alt andet til `app.php`, så der er intet ekstra at spærre.

## Filer
| Fil | Indhold |
|---|---|
| `app.php` | Frontcontroller: pæne adresser, viderestilling fra `.php` og valg af side |
| `bin/router.php` | Router til PHP's indbyggede webserver (udvikling) |
| `index.php` | Oversigt over afstemninger |
| `assets/create.js` | Formularen til at oprette en afstemning |
| `poll.php` / `assets/poll.js` | Afstemningsside (deltager og arrangør) |
| `api.php` | JSON-API, som jQuery kalder |
| `export.php` | CSV- og ICS-eksport |
| `lib/bootstrap.php` | Valg af klub ud fra værtsnavnet, sessioner og hjælpefunktioner |
| `lib/db.php` | MySQL-forbindelse med tabelpræfikser og skemaer for klubberne og kontrolpanelet |
| `lib/tenant.php` | Klubber: adresser, opslag, oprettelse og sletning af tabeller, eget domæne, proxy-`.htaccess` |
| `lib/support.php` / `support.php` | Support-adgang: engangslink, passkey, skriveadgang og log |
| `lib/control_auth.php` | Globale administratorer: login, passkeys og invitationer |
| `control/` / `assets/control.js` | Det globale kontrolpanel |
| `bin/control.php` | Kontrolpanelet fra kommandolinjen (første admin, klubber, import af SQLite) |
| `proxy/htaccess.dist` | Skabelon til proxy fra klubbens eget domæne |
| `lib/certs.php` / `bin/certs.php` | SSL-certifikater: ACME-klient (Let's Encrypt), Simply.com DNS, filer, vhosts og fornyelse |
| `settings.php` | Klubbens indstillinger: bemandingstjek og Facebook (til/fra, tekst, side, app, token) |
| `lib/legacy_sqlite.php` | Den gamle SQLite-udgaves migreringer (kun til import) |
| `lib/auth.php` | Sessioner, roller, 2FA-tilstand, invitationer, backup-koder, rate limiting |
| `lib/shifts.php` | Afbud, overtagelse af vagter og bemandingstjek (Facebook/mail) |
| `lib/single.php` / `assets/single.js` | Enkeltkurser: bedste datoer og fordeling af vagter |
| `lib/schedule.php` | Vagtplanens frister, prioriteter og fordeling af vagter |
| `prioritize.php`, `assets/prioritize.js` | Prioritering af en vagtplans kurser (1 = primær) |
| `lib/errors.php` | Fejlvisning og fejllog (APP_DEBUG, ERROR_LOG_FILE) |
| `bin/cron.php` | Bemandingstjekket, køres af cron |
| `control/cron.php` | Cron via URL (`/musen/cron?key=…` på kontrolpanelets adresse) til webhoteller uden crontab |
| `lib/mail.php` | Afsendelse af mails: SMTP med login (STARTTLS/SSL) eller `mail()` |
| `signup.php` / `lib/signup.php` | Tilmelding via klubbens tilmeldingslink |
| `forgot.php` | Glemt adgangskode: link til ny adgangskode på mail |
| `lib/webauthn.php` + `lib/vendor/webauthn/` | FIDO2 via [lbuchs/WebAuthn](https://github.com/lbuchs/WebAuthn) (MIT) |
| `login.php`, `accept.php`, `logout.php` | Login (inkl. andet trin), invitationer og ny adgangskode |
| `users.php` / `assets/users.js` | Brugeradministration |
| `account.php` / `assets/account.js` | Min konto: navn, adgangskode, sikkerhedsnøgler, backup-koder |
| `elevate.php` | Aktivér eller afslut udvidede rettigheder |
| `new.php` | Opret afstemning (koordinatorer og administratorer) |
| `bin/admin.php` | Nødværktøj til kommandolinjen |
| `assets/common.js` | Fælles jQuery-hjælpere (api, toast, modal, datoformat) |
