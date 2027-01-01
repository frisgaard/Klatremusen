/* Globalt kontrolpanel: installationer, support-adgang og globale administratorer */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var data = null, $app = $('#control-app');

    /* ---------- login med passkey / første passkey ---------- */
    $('#ga-mfa').on('click', '.ga-verify', function () {
        var $b = $(this).prop('disabled', true);
        A.api('mfa_options', {}).then(function (r) { return A.webauthnGet(r.publicKey); })
            .then(function (as) { return A.api('mfa_verify', as); })
            .done(function () { location.reload(); })
            .fail(function (e) { if (e && e.name) A.toast(A.webauthnError(e), 'error'); $b.prop('disabled', false); });
    });
    function enroll(name) {
        return A.api('key_register_options', {}).then(function (r) { return A.webauthnCreate(r.publicKey); })
            .then(function (att) { return A.api('key_register', $.extend({ name: name }, att)); })
            .fail(function (e) { if (e && e.name) A.toast(A.webauthnError(e), 'error'); });
    }
    $('#ga-enroll').on('click', '.ga-enroll', function () {
        enroll($('#ga-enroll [name=key_name]').val()).done(function () { location.reload(); });
    });
    if (!$app.length) return;

    /** Ét tekstfelt i en modal; run(tekst) kaldes ved OK, og modalen lukkes, når det lykkes */
    function askText(title, label, value, okLabel, run) {
        var $m = A.modal(title, '<form class="stack"><label class="field"><span>' + esc(label) + '</span>' +
            '<input type="text" name="text" maxlength="253" autocapitalize="none" spellcheck="false" required></label>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">' + esc(okLabel) + '</button></div></form>');
        var $i = $m.find('[name=text]').val(value);
        $m.find('form').on('submit', function (e) {
            e.preventDefault();
            var text = $.trim($i.val()), $b = $(this).find('[type=submit]');
            if (!text) return;
            $b.prop('disabled', true);
            run(text).done(function () { $m.close(); }).fail(function () { $b.prop('disabled', false); });
        });
    }

    function load() { return A.api('overview', {}).done(function (d) { data = d; render(); }); }

    var STATUS = {
        link: ['warn', 'Link udstedt'], active: ['bad', 'Aktiv'], ended: ['', 'Afsluttet'], expired: ['', 'Udløbet']
    };
    var WRITE = { none: 'Læs', pending: 'Skriv afventer', approved: 'Skriv godkendt', rejected: 'Skriv afvist' };

    /* ---------- SSL-certifikater ---------- */
    function dk(ts) { return ts ? ts.slice(8, 10) + '.' + ts.slice(5, 7) + '.' + ts.slice(0, 4) + ' ' + ts.slice(11, 16) : ''; }
    function certFor(host) { return (data.certs.list || []).filter(function (c) { return c.hostname === host; })[0] || null; }
    function webhotel() { return data.certs.mode === 'webhotel'; }
    function certPill(c) {
        if (webhotel()) {
            if (!c) return '<span class="status-pill">Ikke tjekket</span>';
            if (c.status === 'valid') return '<span class="status-pill ' + (c.last_error ? 'warn' : 'ok') + '" title="' + esc(c.last_error || '') + '">HTTPS til ' + dk(c.expires_at).slice(0, 10) + '</span>';
            if (c.status === 'pending') return '<span class="status-pill warn" title="' + esc(c.last_error || '') + '">Mangler opsætning</span>';
            return '<span class="status-pill">Fjernes</span>';
        }
        if (!c) return '<span class="status-pill">Intet SSL</span>';
        if (c.status === 'valid') return '<span class="status-pill ' + (c.last_error ? 'warn' : 'ok') + '" title="' + esc(c.last_error || '') + '">' +
            (c.force_renew ? 'Fornyes' : 'SSL til ' + dk(c.expires_at).slice(0, 10)) + '</span>';
        if (c.status === 'pending') return '<span class="status-pill warn">SSL bestilt</span>';
        if (c.status === 'failed') return '<span class="status-pill bad" title="' + esc(c.last_error || '') + '">SSL fejlet</span>';
        return '<span class="status-pill">SSL fjernes</span>';
    }
    /** Webhotel: hvad der skal gøres hos Simply for et værtsnavn */
    function simplySteps(c) {
        var label = c.hostname.slice(0, -(data.main_domain.length + 1));
        return '<ol class="small simply-steps">' +
            '<li>Opret subdomænet <strong>' + esc(label) + '</strong> i Simply\'s kontrolpanel under <em>Website › Subdomæner</em>' +
            (data.certs.folder ? ' med mappen <code>' + esc(data.certs.folder) + '</code>' : ' med samme mappe som de andre subdomæner') + '.</li>' +
            '<li>Vælg <em>Let\'s Encrypt DV-certifikat</em> ud for <strong>' + esc(c.hostname) + '</strong> under <em>Website › HTTPS-beskyttelse</em>, og slå <em>Tvunget HTTPS</em> til.</li>' +
            '<li>Tryk <em>Tjek nu</em>.</li></ol>';
    }
    function webhotelCard(d) {
        var C = d.certs, h = '<section class="card certs-card"><div class="card-head"><h2>Subdomæner og HTTPS</h2>' +
            '<button type="button" class="btn" data-act="cert-add">+ Overvåg værtsnavn</button></div>' +
            '<p class="muted small">Klatremusen kører på et Simply.com-webhotel. Hver ny klub skal have et subdomæne og et Let\'s Encrypt-certifikat i Simply\'s kontrolpanel ' +
            '(det kan Simply\'s API ikke). Simply fornyer selv certifikaterne. Klatremusen tjekker' + (C.api ? ' via Simply\'s API, at subdomænet findes,' : '') +
            ' at HTTPS virker, og advarer, hvis et certifikat er ved at udløbe.' +
            (C.api ? '' : ' Sæt <code>SIMPLY_API_KEY</code> (læseadgang er nok), så tjekkes subdomænerne også.') + '</p>';
        var age = C.last_run ? (Date.parse(C.now.replace(' ', 'T')) - Date.parse(C.last_run.replace(' ', 'T'))) / 60000 : null;
        var R = d.cron, cronHelp = R.enabled
            ? 'Opret et cronjob i Simply\'s kontrolpanel under <em>Website › Cronjobs</em>, der hvert 5. minut åbner<br><code>' + esc(R.url) + '</code><em>&lt;CRON_KEY fra config.local.php&gt;</em>'
            : 'Sæt <code>CRON_KEY</code> i <code>config.local.php</code> (en lang tilfældig tekst), og opret et cronjob i Simply\'s kontrolpanel under <em>Website › Cronjobs</em>, der hvert 5. minut åbner <code>' + esc(R.url) + 'CRON_KEY</code>';
        if (age === null || age > 30) {
            h += '<div class="alert">Tjekket ' + (age === null ? 'har ikke kørt endnu' : 'kørte sidst ' + esc(dk(C.last_run))) + '. ' + cronHelp + '.</div>';
        } else {
            h += '<p class="muted small">Sidst tjekket ' + esc(dk(C.last_run)) + (R.staffing_last_run ? ' · bemandingstjek ' + esc(dk(R.staffing_last_run)) : '') + '.</p>';
        }
        h += C.list.length ? '<div class="table-scroll"><table class="list cert-table"><thead><tr><th>Værtsnavn</th><th>Bruges af</th><th>Status</th><th></th></tr></thead><tbody>' +
            C.list.map(function (c) {
                var inst = data.installations.filter(function (i) { return i.id === c.installation_id; })[0];
                var owner = inst ? esc(inst.name) : (c.hostname === C.control_host ? 'Kontrolpanelet' : '<span class="muted">Andet</span>');
                var extra = !inst && c.hostname !== C.control_host;
                return '<tr data-host="' + esc(c.hostname) + '"><td>' + esc(c.hostname) + '</td><td class="small">' + owner + '</td>' +
                    '<td>' + certPill(c) + (c.status === 'pending' ? '<div class="small cert-error">' + esc(c.last_error || 'Ikke tjekket endnu.') + '</div>' + simplySteps(c) :
                        (c.last_error ? '<div class="small cert-error">' + esc(c.last_error) + '</div>' : '')) + '</td>' +
                    '<td><div class="actions">' + (c.status !== 'remove' ? '<button type="button" class="btn btn-tiny" data-act="cert-renew">Tjek nu</button>' : '') +
                    (extra && c.status !== 'remove' ? '<button type="button" class="btn btn-tiny btn-danger" data-act="cert-remove">Fjern</button>' : '') + '</div></td></tr>';
            }).join('') + '</tbody></table></div>' : '<p class="muted">Ingen værtsnavne endnu.</p>';
        return h + '</section>';
    }
    function certsCard(d) {
        if (d.certs.mode === 'webhotel') return webhotelCard(d);
        var C = d.certs, h = '<section class="card certs-card"><div class="card-head"><h2>SSL-certifikater</h2>' +
            (C.enabled ? '<button type="button" class="btn" data-act="cert-add">+ Andet værtsnavn</button>' : '') + '</div>';
        if (!C.enabled) {
            return h + '<p class="muted small">Slået fra. Sæt <code>SIMPLY_API_KEY</code> i <code>config.local.php</code> og kør <code>php bin/certs.php run</code> fra cron hvert minut, ' +
                'så henter klatremusen automatisk certifikater fra Let\'s Encrypt til nye klubber (DNS-validering via Simply.com).</p></section>';
        }
        var age = C.last_run ? (Date.parse(C.now.replace(' ', 'T')) - Date.parse(C.last_run.replace(' ', 'T'))) / 60000 : null;
        h += '<p class="muted small">Certifikaterne hentes fra Let\'s Encrypt' + (C.staging ? ' <strong>(test-serveren – certifikaterne er ikke betroede)</strong>' : '') +
            ' med DNS-validering via Simply.com og fornyes automatisk. Nye klubber får et certifikat inden for et par minutter.</p>';
        if (age === null || age > 10) {
            h += '<div class="alert">Certifikatjobbet (<code>php bin/certs.php run</code>) ' + (age === null ? 'har ikke kørt endnu' : 'kørte sidst ' + esc(dk(C.last_run))) +
                '. Tjek, at det ligger i cron.</div>';
        } else {
            h += '<p class="muted small">Certifikatjobbet kørte sidst ' + esc(dk(C.last_run)) + '.</p>';
        }
        h += C.list.length ? '<div class="table-scroll"><table class="list cert-table"><thead><tr><th>Værtsnavn</th><th>Bruges af</th><th>Status</th><th></th></tr></thead><tbody>' +
            C.list.map(function (c) {
                var inst = data.installations.filter(function (i) { return i.id === c.installation_id; })[0];
                var owner = inst ? esc(inst.name) : (c.hostname === C.control_host ? 'Kontrolpanelet' : '<span class="muted">Andet</span>');
                var extra = !inst && c.hostname !== C.control_host;
                return '<tr data-host="' + esc(c.hostname) + '"><td>' + esc(c.hostname) + '</td><td class="small">' + owner + '</td>' +
                    '<td>' + certPill(c) +
                    (c.last_error ? '<div class="small cert-error">' + esc(c.last_error) + (c.next_attempt_at ? ' · prøver igen ' + esc(dk(c.next_attempt_at)) : '') + '</div>' : '') +
                    (c.status === 'valid' && c.next_attempt_at && !c.last_error ? '<div class="muted small">Fornyes ' + esc(dk(c.next_attempt_at).slice(0, 10)) + '</div>' : '') + '</td>' +
                    '<td><div class="actions">' + (c.status !== 'remove' ? '<button type="button" class="btn btn-tiny" data-act="cert-renew">' + (c.status === 'valid' ? 'Forny nu' : 'Prøv igen') + '</button>' : '') +
                    (extra && c.status !== 'remove' ? '<button type="button" class="btn btn-tiny btn-danger" data-act="cert-remove">Fjern</button>' : '') + '</div></td></tr>';
            }).join('') + '</tbody></table></div>' : '<p class="muted">Ingen certifikater endnu.</p>';
        return h + '</section>';
    }

    function render() {
        var d = data, h = '';
        h += '<section class="card"><div class="card-head"><h2>Installationer <span class="muted">(' + d.installations.length + ')</span></h2>' +
            '<button type="button" class="btn btn-primary" data-act="create">+ Ny installation</button></div>';
        if (!d.installations.length) {
            h += '<p class="muted">Der er ingen installationer endnu.</p>';
        } else {
            h += '<div class="table-scroll"><table class="list inst-table"><thead><tr><th>Klub</th><th>Adresse</th><th>Brugere</th><th>Status</th><th></th></tr></thead><tbody>' +
                d.installations.map(function (i) {
                    return '<tr data-id="' + i.id + '" data-slug="' + esc(i.slug) + '"><td><strong>' + esc(i.name) + '</strong><div class="muted small">' + esc(i.admin_email) + '</div></td>' +
                        '<td class="small"><a href="' + esc(i.public_url) + '/" target="_blank" rel="noopener">' + esc(i.public_url.replace(/^https?:\/\//, '')) + '</a>' +
                        (i.custom_domain ? '<div class="muted">→ ' + esc(i.url.replace(/^https?:\/\//, '')) + '</div>' : '') +
                        '<div class="muted">Tabeller ' + esc(i.table_prefix) + '*</div></td>' +
                        '<td>' + (i.users == null ? '<span class="status-pill bad">DB-fejl</span>' : i.users) + '</td>' +
                        '<td>' + (i.status === 'active' ? '<span class="status-pill ok">Aktiv</span>' : '<span class="status-pill bad">Lukket</span>') +
                        (d.certs.enabled ? '<div class="cert-cell">' + certPill(certFor(i.host)) + '</div>' : '') + '</td>' +
                        '<td><div class="actions">' +
                        (i.status === 'active' ? '<button type="button" class="btn btn-tiny btn-primary" data-act="support">Support</button>' : '') +
                        '<button type="button" class="btn btn-tiny" data-act="domain">Eget domæne</button>' +
                        '<button type="button" class="btn btn-tiny" data-act="invite">Inviter admin</button>' +
                        '<button type="button" class="btn btn-tiny" data-act="status">' + (i.status === 'active' ? 'Luk' : 'Åbn') + '</button>' +
                        '<button type="button" class="btn btn-tiny btn-danger" data-act="delete">Slet</button></div></td></tr>';
                }).join('') + '</tbody></table></div>';
        }
        h += '</section>';
        h += certsCard(d);

        h += '<section class="card"><h2>Support-adgang</h2><p class="muted small">Et support-link virker i ' + d.link_minutes +
            ' minutter og kun én gang. Det skal bekræftes med din passkey og giver læseadgang i ' + d.support_minutes +
            ' minutter. Skriveadgang skal godkendes af klubbens administrator via mail.</p>';
        h += d.grants.length ? '<div class="table-scroll"><table class="list grant-table"><thead><tr><th>Klub</th><th>Hvem</th><th>Begrundelse</th><th>Status</th><th>Adgang</th><th></th></tr></thead><tbody>' +
            d.grants.map(function (g) {
                var st = STATUS[g.status];
                return '<tr data-grant="' + g.id + '"><td>' + esc(g.installation) + '</td><td>' + esc(g.admin) + '</td><td class="small">' + esc(g.reason) + '</td>' +
                    '<td><span class="status-pill ' + st[0] + '">' + st[1] + '</span>' + (g.ended_by ? '<div class="muted small">' + esc(g.ended_by) + '</div>' : '') + '</td>' +
                    '<td class="small">' + WRITE[g.write] + (g.write_decided_by ? '<div class="muted">' + esc(g.write_decided_by) + '</div>' : '') + '</td>' +
                    '<td><div class="actions"><button type="button" class="btn btn-tiny" data-act="log">Log</button>' +
                    (g.status === 'active' || g.status === 'link' ? '<button type="button" class="btn btn-tiny btn-danger" data-act="end">Afslut</button>' : '') + '</div></td></tr>';
            }).join('') + '</tbody></table></div>' : '<p class="muted">Ingen support-adgang endnu.</p>';
        h += '</section>';

        h += '<section class="card"><div class="card-head"><h2>Globale administratorer</h2><button type="button" class="btn" data-act="admin-invite">+ Inviter</button></div>' +
            '<table class="list admin-table"><tbody>' + d.admins.map(function (a) {
                return '<tr data-admin="' + a.id + '"><td>' + esc(a.name) + (a.me ? ' <span class="badge">Dig</span>' : '') + '<div class="muted small">' + esc(a.email) + '</div></td>' +
                    '<td class="small">' + a.keys + ' passkey' + (a.keys === 1 ? '' : 's') + '</td>' +
                    '<td>' + (a.me ? '' : '<button type="button" class="btn btn-tiny btn-danger" data-act="admin-delete">Slet</button>') + '</td></tr>';
            }).join('') + '</tbody></table></section>';

        h += '<section class="card"><div class="card-head"><h2>Mine passkeys</h2><button type="button" class="btn" data-act="key-add">+ Tilføj</button></div>' +
            '<table class="list"><tbody>' + d.keys.map(function (k) {
                return '<tr data-key="' + k.id + '"><td>' + esc(k.name) + '<div class="muted small">Oprettet ' + esc(k.created_at) + (k.last_used_at ? ' · brugt ' + esc(k.last_used_at) : '') + '</div></td>' +
                    '<td>' + (d.keys.length > 1 ? '<button type="button" class="btn btn-tiny btn-danger" data-act="key-delete">Slet</button>' : '') + '</td></tr>';
            }).join('') + '</tbody></table></section>';
        $app.html(h);
    }

    function inst(el) { var id = +$(el).closest('tr').data('id'); return data.installations.filter(function (i) { return i.id === id; })[0]; }

    function linkModal(title, intro, link) {
        var $m = A.modal(title, '<p>' + intro + '</p><div class="copy-field"><input type="text" readonly value="' + esc(link) + '">' +
            '<button type="button" class="btn copy-link">Kopiér</button></div>');
        $m.on('click', '.copy-link', function () { A.copy(link); });
    }

    $app.on('click', '[data-act]', function () {
        var act = $(this).data('act'), el = this, i;
        if (act === 'create') {
            var $m = A.modal('Ny installation', '<form class="stack">' +
                '<label class="field"><span>Klubbens navn</span><input type="text" name="name" maxlength="100" required></label>' +
                '<label class="field"><span>Subdomæne (siteID)</span><div class="time-range-edit"><input type="text" name="slug" maxlength="24" pattern="[a-z0-9-]+" required>' +
                '<span class="muted">.' + esc(data.main_domain) + esc(data.app_path) + '/</span></div></label>' +
                '<label class="field"><span>Eget domæne (valgfrit)</span><input type="text" name="custom_domain" placeholder="fx booking.klatreklubben.dk"></label>' +
                '<div class="field-row"><label class="field"><span>Administratorens navn</span><input type="text" name="admin_name" maxlength="80"></label>' +
                '<label class="field"><span>Administratorens e-mail</span><input type="email" name="admin_email" required></label></div>' +
                '<span class="muted small">Klubbens tabeller oprettes i databasen med præfikset <code>' + esc(data.table_prefix) + '&lt;subdomæne&gt;_</code>.' +
                (webhotel() ? ' Bagefter skal subdomænet og HTTPS sættes op hos Simply – vejledningen står under <em>Subdomæner og HTTPS</em>.' :
                    (data.certs.enabled ? ' Et SSL-certifikat til subdomænet bestilles automatisk og er klar efter et par minutter.' : '')) + '</span>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Opret</button></div></form>');
            var f = $m.find('form')[0];
            $(f.name).on('input', function () {
                if (!f.slug.dataset.touched) f.slug.value = this.value.toLowerCase().replace(/æ/g, 'ae').replace(/ø/g, 'oe').replace(/å/g, 'aa').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 24);
            });
            $(f.slug).on('input', function () { this.dataset.touched = 1; });
            $(f).on('submit', function (e) {
                e.preventDefault();
                var $b = $(f).find('[type=submit]').prop('disabled', true).text('Opretter…');
                A.api('installation_create', { name: f.name.value, slug: f.slug.value, custom_domain: f.custom_domain.value, admin_name: f.admin_name.value,
                    admin_email: f.admin_email.value })
                    .done(function (r) {
                        $m.close(); load();
                        linkModal('Installationen er oprettet', 'Klubben kører nu på <a href="' + esc(r.url) + '/" target="_blank" rel="noopener">' + esc(r.url) +
                            '</a>. Administratoren har fået en invitation på mail. Linket kan også kopieres herfra:', r.invite_link);
                    }).always(function () { $b.prop('disabled', false).text('Opret'); });
            });
        } else if (act === 'cert-renew' || act === 'cert-remove' || act === 'cert-add') {
            var host = $(el).closest('tr').data('host');
            var certRun = function (host) { return A.api(act === 'cert-remove' ? 'cert_remove' : 'cert_request', { hostname: host }).done(function () {
                A.toast(webhotel() ? (act === 'cert-remove' ? 'Værtsnavnet fjernes fra listen ved næste tjek' : 'Tjekkes ved næste kørsel af bin/certs.php') :
                    (act === 'cert-remove' ? 'Certifikatet fjernes ved næste kørsel' : 'Certifikatet hentes ved næste kørsel af certifikatjobbet'), 'success');
                load();
            }); };
            if (act === 'cert-add') {
                askText('Tilføj værtsnavn', 'Værtsnavn under ' + data.main_domain + ', fx booking.' + data.main_domain, '', 'Tilføj', certRun);
            } else if (act === 'cert-remove') {
                A.confirm('Fjern certifikatet til ' + host + '?', 'Fjern', true).done(function () { certRun(host); });
            } else {
                certRun(host);
            }
        } else if (act === 'support') {
            i = inst(el);
            var $s = A.modal('Support-adgang til ' + i.name, '<form class="stack">' +
                '<p class="muted small">Du får et engangslink til klubben. Det skal bekræftes med din passkey og giver kun læseadgang. Klubbens administratorer får besked.</p>' +
                '<label class="field"><span>Begrundelse (vises for klubben)</span><textarea name="reason" rows="2" maxlength="500" required></textarea></label>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Lav engangslink</button></div></form>');
            $s.find('form').on('submit', function (e) {
                e.preventDefault();
                A.api('support_start', { installation_id: i.id, reason: this.reason.value }).done(function (r) {
                    $s.close(); load();
                    linkModal('Engangslink', 'Linket virker én gang indtil ' + esc(r.expires_at.slice(11, 16)) + '. <a class="btn btn-primary btn-small open-support" href="' + esc(r.link) +
                        '" target="_blank" rel="noopener">Åbn</a>', r.link);
                });
            });
        } else if (act === 'domain') {
            i = inst(el);
            var $d = A.modal('Eget domæne – ' + i.name, '<form class="stack domain-form">' +
                '<p class="muted small">Klubben kan bruge sit eget domæne, fx <em>booking.klatreklubben.dk</em>. Klubbens webserver sender alt videre (proxy) til <strong>' +
                esc(i.url.replace(/^https?:\/\//, '')) + '</strong>, så den adresse ikke ses. Links i mails peger på klubbens domæne.</p>' +
                '<label class="field"><span>Domæne</span><input type="text" name="custom_domain" value="' + esc(i.custom_domain || '') + '" placeholder="Intet – brug ' + esc(i.slug + '.' + data.main_domain) + '"></label>' +
                '<div class="form-actions"><button type="submit" class="btn btn-primary">Gem domæne</button></div></form>' +
                '<h3>.htaccess til klubbens domæne</h3><p class="muted small">Læg filen som <code>.htaccess</code> i webroden for klubbens domæne. Webserveren skal have mod_proxy og <code>SSLProxyEngine On</code>.</p>' +
                '<textarea class="mono htaccess" rows="14" readonly></textarea>' +
                '<div class="form-actions"><button type="button" class="btn copy-htaccess">Kopiér</button><a class="btn download-htaccess" download="htaccess.txt">Hent fil</a></div>');
            var showHt = function () {
                A.api('installation_htaccess', { installation_id: i.id }).done(function (r) {
                    $d.find('.htaccess').val(r.htaccess);
                    $d.find('.download-htaccess').attr('href', 'data:text/plain;charset=utf-8,' + encodeURIComponent(r.htaccess));
                });
            };
            showHt();
            $d.on('click', '.copy-htaccess', function () { A.copy($d.find('.htaccess').val()); });
            $d.find('.domain-form').on('submit', function (e) {
                e.preventDefault();
                A.api('installation_domain', { installation_id: i.id, custom_domain: this.custom_domain.value }).done(function (r) {
                    i.custom_domain = r.custom_domain; showHt(); load();
                    A.toast(r.custom_domain ? 'Domænet er gemt' : 'Domænet er fjernet', 'success');
                });
            });
        } else if (act === 'invite') {
            i = inst(el);
            var $v = A.modal('Inviter administrator – ' + i.name, '<form class="stack">' +
                '<label class="field"><span>Navn</span><input type="text" name="name" maxlength="80"></label>' +
                '<label class="field"><span>E-mail</span><input type="email" name="email" value="' + esc(i.admin_email) + '" required></label>' +
                '<div class="form-actions"><button type="submit" class="btn btn-primary">Send invitation</button></div></form>');
            $v.find('form').on('submit', function (e) {
                e.preventDefault();
                A.api('installation_invite', { installation_id: i.id, email: this.email.value, name: this.name.value }).done(function (r) {
                    $v.close(); linkModal('Invitationen er sendt', 'Linket kan også kopieres herfra:', r.invite_link);
                });
            });
        } else if (act === 'status') {
            i = inst(el);
            var to = i.status === 'active' ? 'suspended' : 'active';
            var setStatus = function () { A.api('installation_status', { installation_id: i.id, status: to }).done(load); };
            if (to === 'suspended') {
                A.confirm('Luk ' + i.name + '?\n\nIngen kan bruge installationen, før den åbnes igen.', 'Luk klubben', true).done(setStatus);
            } else {
                setStatus();
            }
        } else if (act === 'delete') {
            i = inst(el);
            var $x = A.modal('Slet ' + i.name, '<form class="stack">' +
                '<p><strong>Alle klubbens data slettes</strong> (tabellerne <code>' + esc(i.table_prefix) + '*</code>). Det kan ikke fortrydes.</p>' +
                '<label class="field"><span>Skriv subdomænet (' + esc(i.slug) + ') for at bekræfte</span>' +
                '<input type="text" name="confirm" autocomplete="off" autocapitalize="none" autocorrect="off" spellcheck="false" required></label>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button>' +
                '<button type="submit" class="btn btn-danger" disabled>Slet klubben</button></div></form>');
            var $del = $x.find('[type=submit]');
            $x.find('[name=confirm]').on('input', function () { $del.prop('disabled', $.trim(this.value) !== i.slug); });
            $x.find('form').on('submit', function (e) {
                e.preventDefault();
                $del.prop('disabled', true);
                A.api('installation_delete', { installation_id: i.id, confirm: $.trim(this.elements.confirm.value) }).done(function () {
                    $x.close();
                    A.toast(webhotel() ? 'Installationen er slettet. Husk at slette subdomænet ' + i.slug + ' hos Simply.' : 'Installationen er slettet', 'success');
                    load();
                }).fail(function () { $del.prop('disabled', false); });
            });
        } else if (act === 'end') {
            A.confirm('Afslut support-adgangen?', 'Afslut', true).done(function () {
                A.api('support_end', { grant_id: +$(el).closest('tr').data('grant') }).done(load);
            });
        } else if (act === 'log') {
            A.api('support_log', { grant_id: +$(el).closest('tr').data('grant') }).done(function (r) {
                A.modal('Support-log', r.log.length ? '<table class="list"><tbody>' + r.log.map(function (l) {
                    return '<tr><td class="small">' + esc(l.at) + '</td><td>' + esc(l.action) + '</td><td class="small">' + esc(l.detail) + '</td></tr>';
                }).join('') + '</tbody></table>' : '<p class="muted">Ingen handlinger.</p>');
            });
        } else if (act === 'admin-invite') {
            var $ai = A.modal('Inviter global administrator', '<form class="stack">' +
                '<label class="field"><span>Navn</span><input type="text" name="name" maxlength="80"></label>' +
                '<label class="field"><span>E-mail</span><input type="email" name="email" required></label>' +
                '<div class="form-actions"><button type="submit" class="btn btn-primary">Inviter</button></div></form>');
            $ai.find('form').on('submit', function (e) {
                e.preventDefault();
                A.api('admin_invite', { email: this.email.value, name: this.name.value }).done(function (r) {
                    $ai.close(); linkModal('Invitationen er sendt', 'Linket virker i 2 dage:', r.invite_link);
                });
            });
        } else if (act === 'admin-delete') {
            A.confirm('Slet den globale administrator?', 'Slet', true).done(function () {
                A.api('admin_delete', { admin_id: +$(el).closest('tr').data('admin') }).done(load);
            });
        } else if (act === 'key-add') {
            askText('Ny passkey', 'Navn på den nye passkey', 'Passkey', 'Registrér', function (name) {
                return enroll(name).done(function () { A.toast('Passkeyen er registreret', 'success'); load(); });
            });
        } else if (act === 'key-delete') {
            A.confirm('Slet passkeyen?', 'Slet', true).done(function () {
                A.api('key_delete', { key_id: +$(el).closest('tr').data('key') }).done(load);
            });
        }
    });

    load();
});
