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

    function load() { return A.api('overview', {}).done(function (d) { data = d; render(); }); }

    var STATUS = {
        link: ['warn', 'Link udstedt'], active: ['bad', 'Aktiv'], ended: ['', 'Afsluttet'], expired: ['', 'Udløbet']
    };
    var WRITE = { none: 'Læs', pending: 'Skriv afventer', approved: 'Skriv godkendt', rejected: 'Skriv afvist' };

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
                        '<div class="muted">DB ' + esc(i.db_name) + (i.provisioned ? '' : ' (manuel)') + '</div></td>' +
                        '<td>' + (i.users == null ? '<span class="status-pill bad">DB-fejl</span>' : i.users) + '</td>' +
                        '<td>' + (i.status === 'active' ? '<span class="status-pill ok">Aktiv</span>' : '<span class="status-pill bad">Lukket</span>') + '</td>' +
                        '<td><div class="actions">' +
                        (i.status === 'active' ? '<button type="button" class="btn btn-tiny btn-primary" data-act="support">Support</button>' : '') +
                        '<button type="button" class="btn btn-tiny" data-act="domain">Eget domæne</button>' +
                        '<button type="button" class="btn btn-tiny" data-act="invite">Inviter admin</button>' +
                        '<button type="button" class="btn btn-tiny" data-act="status">' + (i.status === 'active' ? 'Luk' : 'Åbn') + '</button>' +
                        '<button type="button" class="btn btn-tiny btn-danger" data-act="delete">Slet</button></div></td></tr>';
                }).join('') + '</tbody></table></div>';
        }
        h += '</section>';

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
                '<span class="muted">.' + esc(data.main_domain) + '</span></div></label>' +
                '<label class="field"><span>Eget domæne (valgfrit)</span><input type="text" name="custom_domain" placeholder="fx booking.klatreklubben.dk"></label>' +
                '<div class="field-row"><label class="field"><span>Administratorens navn</span><input type="text" name="admin_name" maxlength="80"></label>' +
                '<label class="field"><span>Administratorens e-mail</span><input type="email" name="admin_email" required></label></div>' +
                '<label class="check"><input type="checkbox" name="manual"' + (data.can_provision ? '' : ' checked disabled') + '> Brug en database, der allerede er oprettet</label>' +
                '<div class="manual-db" ' + (data.can_provision ? 'hidden' : '') + '><div class="field-row">' +
                '<label class="field"><span>Database</span><input type="text" name="db_name"></label>' +
                '<label class="field"><span>Bruger</span><input type="text" name="db_user"></label>' +
                '<label class="field"><span>Adgangskode</span><input type="password" name="db_pass" autocomplete="off"></label></div>' +
                '<span class="muted small">Databasen skal være tom, og brugeren må kun have adgang til den database.</span></div>' +
                (data.can_provision ? '<span class="muted small">Ellers oprettes databasen ' + esc(data.db_prefix) + '&lt;subdomæne&gt; og en bruger, der kun har adgang til den.</span>' : '') +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Opret</button></div></form>');
            var f = $m.find('form')[0];
            $(f.manual).on('change', function () { $m.find('.manual-db').prop('hidden', !this.checked); });
            $(f.name).on('input', function () {
                if (!f.slug.dataset.touched) f.slug.value = this.value.toLowerCase().replace(/æ/g, 'ae').replace(/ø/g, 'oe').replace(/å/g, 'aa').replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 24);
            });
            $(f.slug).on('input', function () { this.dataset.touched = 1; });
            $(f).on('submit', function (e) {
                e.preventDefault();
                var $b = $(f).find('[type=submit]').prop('disabled', true).text('Opretter…');
                A.api('installation_create', { name: f.name.value, slug: f.slug.value, custom_domain: f.custom_domain.value, admin_name: f.admin_name.value,
                    admin_email: f.admin_email.value, manual: f.manual.checked, db_name: f.db_name.value, db_user: f.db_user.value, db_pass: f.db_pass.value })
                    .done(function (r) {
                        $m.close(); load();
                        linkModal('Installationen er oprettet', 'Klubben kører nu på <a href="' + esc(r.url) + '/" target="_blank" rel="noopener">' + esc(r.url) +
                            '</a>. Administratoren har fået en invitation på mail. Linket kan også kopieres herfra:', r.invite_link);
                    }).always(function () { $b.prop('disabled', false).text('Opret'); });
            });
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
            if (to === 'suspended' && !confirm('Luk ' + i.name + '? Ingen kan bruge installationen, før den åbnes igen.')) return;
            A.api('installation_status', { installation_id: i.id, status: to }).done(load);
        } else if (act === 'delete') {
            i = inst(el);
            var c = prompt('Slet ' + i.name + (i.provisioned ? ' OG HELE DATABASEN ' + i.db_name : '') + '? Det kan ikke fortrydes.\n\nSkriv subdomænet (' + i.slug + ') for at bekræfte:');
            if (c === null) return;
            A.api('installation_delete', { installation_id: i.id, confirm: c }).done(function () { A.toast('Installationen er slettet', 'success'); load(); });
        } else if (act === 'end') {
            if (!confirm('Afslut support-adgangen?')) return;
            A.api('support_end', { grant_id: +$(el).closest('tr').data('grant') }).done(load);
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
            if (!confirm('Slet den globale administrator?')) return;
            A.api('admin_delete', { admin_id: +$(el).closest('tr').data('admin') }).done(load);
        } else if (act === 'key-add') {
            var name = prompt('Navn på den nye passkey:', 'Passkey');
            if (name !== null) enroll(name).done(function () { A.toast('Passkeyen er registreret', 'success'); load(); });
        } else if (act === 'key-delete') {
            if (!confirm('Slet passkeyen?')) return;
            A.api('key_delete', { key_id: +$(el).closest('tr').data('key') }).done(load);
        }
    });

    load();
});
