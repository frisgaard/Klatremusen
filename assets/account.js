/* Min konto: navn, adgangskode, sikkerhedsnøgler (FIDO2) og backup-koder */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#account-app');
    var data = null;

    function load() {
        return A.api('account_get', {}).done(function (d) { data = d; render(); });
    }

    function render() {
        var u = data.user, enroll = data.state === 'enroll', h = '';
        if (enroll) {
            h += '<section class="card admin-bar highlight"><h2>🔐 Registrér din sikkerhedsnøgle</h2>' +
                '<p>Som ' + esc(u.role_label.toLowerCase()) + ' skal du logge ind med en FIDO2-sikkerhedsnøgle ' +
                '(fx YubiKey, Windows Hello, Touch ID eller en passkey på din telefon) ud over din adgangskode. ' +
                'Registrér en nøgle nu for at fortsætte.</p>' +
                (A.webauthnSupported() ? '' : '<div class="alert alert-error">Din browser kan ikke bruge sikkerhedsnøgler på denne adresse. Sikkerhedsnøgler kræver HTTPS (eller localhost).</div>') +
                '<div class="key-add"><input type="text" class="key-name" maxlength="60" placeholder="Navn på nøglen, fx YubiKey blå" value="Min sikkerhedsnøgle">' +
                '<button type="button" class="btn btn-primary add-key">🔑 Registrér sikkerhedsnøgle</button></div></section>';
            $app.html(h);
            return;
        }

        h += '<section class="card"><h1>Min konto</h1><p class="muted">' + esc(u.email) + ' · <span class="badge">' + esc(u.role_label) + '</span></p>' +
            '<form class="name-form inline-form"><label class="field"><span>Navn</span><input type="text" name="name" maxlength="80" required value="' + esc(u.name) + '"></label>' +
            '<button type="submit" class="btn">Gem navn</button></form>' +
            '<p class="small"><strong>Dine instruktørniveauer:</strong> ' + ((data.levels || []).length
                ? data.levels.map(function (n) { return '<span class="level-badge">' + esc(n) + '</span>'; }).join(' ')
                : '<span class="muted">Ingen</span>') +
            ((data.levels_inherited || []).length ? ' <span class="muted">– inkl. arvede:</span> ' + data.levels_inherited.map(function (n) {
                return '<span class="level-badge level-inherited">' + esc(n) + '</span>'; }).join(' ') : '') +
            ' <span class="muted">– tildeles af en administrator.</span></p>' +
            (data.trainee ? '<p class="small"><span class="badge badge-trainee">Føl</span> ' + (data.trainee.mode === 'courses'
                ? 'Du er føl, til du er tildelt ' + data.trainee.courses + ' kurser (' + data.trainee.done + ' indtil nu).'
                : data.trainee.mode === 'date' ? 'Du er føl indtil ' + esc(A.fmtDate(data.trainee.until, true)) + '.'
                    : 'Du er føl, indtil en administrator fjerner det.') + '</p>' : '') +
            '</section>';

        h += '<section class="card"><h2>Skift adgangskode</h2><form class="pw-form stack narrow">' +
            '<label class="field"><span>Nuværende adgangskode</span><input type="password" name="current" autocomplete="current-password" required></label>' +
            '<label class="field"><span>Ny adgangskode</span><input type="password" name="password" autocomplete="new-password" required></label>' +
            '<label class="field"><span>Gentag ny adgangskode</span><input type="password" name="confirm" autocomplete="new-password" required></label>' +
            '<div><button type="submit" class="btn">Skift adgangskode</button></div>' +
            '<p class="muted small">Du bliver logget ud på dine andre enheder.</p></form></section>';

        h += '<section class="card"><h2>Passkeys og sikkerhedsnøgler</h2>' +
            '<p class="muted">Med en passkey kan du logge ind uden adgangskode – med fingeraftryk, ansigt eller PIN på telefonen, computeren eller en sikkerhedsnøgle (fx YubiKey). ' +
            (data.mfa_required ? 'Som ' + esc(data.user.role_label.toLowerCase()) + ' bruger du også nøglen som andet trin, når du logger ind med adgangskode.' : 'Du kan stadig logge ind med adgangskode.') + '</p>';
        if (!data.keys.length) {
            h += '<p class="muted small">Du har ingen passkeys endnu.</p>';
        } else {
            h += '<ul class="key-list">' + data.keys.map(function (k) {
                return '<li><span class="key-icon">🔑</span><div><strong>' + esc(k.name) + '</strong><div class="muted small">Tilføjet ' +
                    A.fmtDateTime(k.created_at) + (k.last_used_at ? ' · sidst brugt ' + A.fmtDateTime(k.last_used_at) : ' · aldrig brugt') +
                    '</div></div><button type="button" class="btn btn-small btn-danger del-key" data-id="' + k.id + '"' +
                    (data.mfa_required && data.keys.length <= 1 ? ' disabled title="Du skal have mindst én nøgle"' : '') + '>Fjern</button></li>';
            }).join('') + '</ul>';
        }
        h += '<div class="key-add"><input type="text" class="key-name" maxlength="60" placeholder="Navn, fx Min telefon eller YubiKey">' +
            '<button type="button" class="btn add-key">+ Tilføj passkey</button></div>' +
            '<p class="muted small">Tip: Registrér gerne en ekstra som reserve.</p></section>';
        if (data.mfa_required) {

            h += '<section class="card"><h2>Backup-koder</h2><p>Bruges hvis du ikke har din sikkerhedsnøgle ved hånden. Hver kode virker én gang.</p>' +
                '<p><strong class="' + (data.codes_left <= 3 ? 'warn' : '') + '">' + data.codes_left + ' ubrugte koder tilbage.</strong></p>' +
                '<button type="button" class="btn regen-codes">Lav nye backup-koder</button></section>';
        }
        $app.html(h);
    }

    function showCodes(codes, after) {
        var $m = A.modal('Dine backup-koder',
            '<p>Gem koderne et sikkert sted, fx i en adgangskode-manager eller udskrevet. <strong>De vises kun denne ene gang.</strong> Hver kode kan bruges én gang.</p>' +
            '<ol class="codes">' + codes.map(function (c) { return '<li><code>' + esc(c) + '</code></li>'; }).join('') + '</ol>' +
            '<div class="form-actions"><button type="button" class="btn copy-codes">Kopiér</button>' +
            '<button type="button" class="btn download-codes">Download</button>' +
            '<button type="button" class="btn btn-primary codes-done">Jeg har gemt dem</button></div>');
        var text = 'Backup-koder til ' + document.title.split(' · ').pop() + ' (' + location.host + ')\n\n' + codes.join('\n') + '\n';
        $m.on('click', '.copy-codes', function () { A.copy(text); });
        $m.on('click', '.download-codes', function () {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(new Blob([text], { type: 'text/plain' }));
            a.download = 'backup-koder.txt';
            document.body.appendChild(a); a.click(); a.remove();
        });
        $m.off('click', '.modal-close');
        $m.find('.modal-close').on('click', function () { A.confirm('Har du gemt koderne?\n\nDe kan ikke vises igen.', 'Ja, de er gemt').done(function () { $m.close(); after(); }); });
        $m.on('click', '.codes-done', function () { $m.close(); after(); });
    }

    $app.on('click', '.add-key', function () {
        if (!A.webauthnSupported()) { A.toast('Sikkerhedsnøgler kræver HTTPS og en understøttet browser.', 'error'); return; }
        var name = $.trim($app.find('.key-name').val()) || 'Sikkerhedsnøgle';
        var $btn = $(this).prop('disabled', true);
        var wasEnroll = data.state === 'enroll';
        A.api('key_register_options', {}).then(function (r) {
            return A.webauthnCreate(r.publicKey);
        }).then(function (att) {
            return A.api('key_register', $.extend({ name: name }, att));
        }).done(function (r) {
            A.toast('Passkeyen er registreret', 'success');
            var after = function () { if (wasEnroll) location.href = './'; else load(); };
            if (r.codes) showCodes(r.codes, after); else after();
        }).fail(function (err) {
            if (typeof err !== 'string') A.toast(A.webauthnError(err), 'error');
            $btn.prop('disabled', false);
        });
    });

    $app.on('click', '.del-key', function () {
        var id = $(this).data('id');
        A.confirm('Fjern passkeyen?\n\nDen kan derefter ikke bruges til at logge ind.', 'Fjern', true).done(function () {
            A.api('key_delete', { key_id: id }).done(function () { A.toast('Nøglen er fjernet'); load(); });
        });
    });

    $app.on('click', '.regen-codes', function () {
        A.confirm('Lav nye backup-koder?\n\nDe gamle holder op med at virke.', 'Lav nye koder').done(function () {
            A.api('codes_regenerate', {}).done(function (r) { showCodes(r.codes, load); });
        });
    });

    $app.on('submit', '.name-form', function (e) {
        e.preventDefault();
        A.api('account_update', { name: this.name.value }).done(function () { A.toast('Navnet er gemt', 'success'); location.reload(); });
    });

    $app.on('submit', '.pw-form', function (e) {
        e.preventDefault();
        var f = this;
        A.api('account_password', { current: f.current.value, password: f.password.value, confirm: f.confirm.value }).done(function () {
            f.reset();
            A.toast('Adgangskoden er skiftet', 'success');
        });
    });

    load();
});
