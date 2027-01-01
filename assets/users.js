/* Brugeradministration (kun administratorer) */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#users-app');
    var data = null;

    function load() {
        return A.api('users_list', {}).done(function (d) { data = d; render(); renderInviteLevels(); renderSignup(); });
    }

    function roleSelect(u) {
        return '<select class="role-select" data-id="' + u.id + '"' + (u.is_self ? ' disabled title="Du kan ikke ændre din egen rolle"' : '') + '>' +
            Object.keys(data.roles).map(function (r) {
                return '<option value="' + r + '"' + (r === u.role ? ' selected' : '') + '>' + esc(data.roles[r]) + '</option>';
            }).join('') + '</select>';
    }

    function mfaStatus(u) {
        if (!u.mfa_required) return '<span class="muted">Ikke krævet</span>';
        if (!u.keys) return '<span class="badge badge-warn">Ingen nøgle endnu</span>';
        return '<span class="badge badge-ok">' + u.keys + (u.keys === 1 ? ' nøgle' : ' nøgler') + '</span> ' +
            '<span class="small ' + (u.codes_left <= 3 ? 'warn' : 'muted') + '">' + u.codes_left + ' koder</span>';
    }

    /** Tildelte niveauer + de niveauer brugeren har gennem arv (vises lysere) */
    function levelBadges(u) {
        var inherited = {};
        data.levels.forEach(function (l) {
            if (u.level_ids.indexOf(l.id) >= 0) l.inherits.forEach(function (id) { inherited[id] = true; });
        });
        var out = data.levels.filter(function (l) { return u.level_ids.indexOf(l.id) >= 0; })
            .map(function (l) { return '<span class="level-badge">' + esc(l.name) + '</span>'; })
            .concat(data.levels.filter(function (l) { return inherited[l.id] && u.level_ids.indexOf(l.id) < 0; })
                .map(function (l) { return '<span class="level-badge level-inherited" title="Arvet">' + esc(l.name) + '</span>'; }));
        return out.length ? '<div class="badges">' + out.join(' ') + '</div>' : '<span class="muted small">Ingen</span>';
    }

    function levelChecks(selected) {
        return data.levels.map(function (l) {
            return '<label class="check" style="padding-left:' + (l.depth * 22) + 'px"><input type="checkbox" name="level" value="' + l.id + '"' +
                (selected.indexOf(l.id) >= 0 ? ' checked' : '') + '> ' + esc(l.name) + '</label>';
        }).join('');
    }

    function checkedLevels($root) {
        return $root.find('[name=level]:checked').map(function () { return +this.value; }).get();
    }

    /** Niveauerne i invitationsformularen; det, der allerede er krydset af, bevares */
    function renderInviteLevels() {
        var $f = $('#invite-levels'), selected = checkedLevels($f);
        $f.prop('hidden', !data.levels.length).find('.checks').html(levelChecks([]));
        $f.find('[name=level]').each(function () { this.checked = selected.indexOf(+this.value) >= 0; });
    }

    /* ---------- tilmeldingslink og ventende tilmeldinger ---------- */
    var $signup = $('#signup-app');

    function renderSignup() {
        var l = data.signup_link, s = data.signups, active = l && !l.expired;
        var h = '<section class="card signup-link"><h2>Tilmeldingslink</h2>' +
            '<p class="muted small">Del linket i en fælles besked. Alle med linket kan skrive navn og e-mail, men får først adgang, når en administrator har godkendt dem.</p>';
        if (active) {
            h += '<div class="copy-field"><input type="text" readonly aria-label="Tilmeldingslink" value="' + esc(l.url) + '"><button type="button" class="btn btn-primary signup-copy">Kopiér</button></div>' +
                '<p class="small muted">' + (l.expires_at ? 'Virker til ' + esc(A.fmtDateTime(l.expires_at)) : 'Udløber ikke') + '</p>';
        } else if (l) {
            h += '<p class="warn small">Linket udløb ' + esc(A.fmtDateTime(l.expires_at)) + '.</p>';
        }
        h += '<div class="actions signup-actions"><label>Gyldighed <select class="signup-days"><option value="7">7 dage</option><option value="30" selected>30 dage</option><option value="90">90 dage</option><option value="0">Udløber ikke</option></select></label>' +
            '<button type="button" class="btn btn-small' + (active ? '' : ' btn-primary') + ' signup-create">' + (active ? 'Lav nyt link' : 'Lav tilmeldingslink') + '</button>' +
            (active ? '<button type="button" class="btn btn-small btn-danger signup-revoke">Luk linket</button>' : '') + '</div></section>';
        if (s.length) {
            h += '<section class="card highlight signup-requests"><h2>Ventende tilmeldinger <span class="muted">(' + s.length + ')</span></h2>' +
                '<div class="table-scroll"><table class="list"><thead><tr><th><input type="checkbox" class="signup-all" aria-label="Vælg alle"></th><th>Navn</th><th>E-mail</th><th>Tilmeldt</th><th></th></tr></thead><tbody>' +
                s.map(function (r) {
                    return '<tr data-signup="' + r.id + '"><td><input type="checkbox" class="signup-pick" aria-label="Vælg ' + esc(r.name) + '"></td><td><strong>' + esc(r.name) + '</strong></td><td>' + esc(r.email) + '</td>' +
                        '<td class="muted small">' + esc(A.fmtDateTime(r.created_at)) + '</td><td class="actions"><button type="button" class="btn btn-tiny btn-primary signup-approve">Godkend</button>' +
                        '<button type="button" class="btn btn-tiny btn-danger signup-reject">Afvis</button></td></tr>';
                }).join('') + '</tbody></table></div><div class="actions signup-actions"><button type="button" class="btn btn-small btn-primary signup-approve-picked" disabled>Godkend valgte</button>' +
                '<button type="button" class="btn btn-small btn-danger signup-reject-picked" disabled>Afvis valgte</button></div></section>';
        }
        $signup.html(h);
    }

    function signupById(id) { return data.signups.filter(function (r) { return r.id === +id; })[0]; }
    function picked() { return $signup.find('.signup-pick:checked').map(function () { return signupById($(this).closest('tr').data('signup')); }).get(); }
    function rowSignup(el) { return [signupById($(el).closest('tr').data('signup'))]; }
    function namesOf(list) { return list.map(function (r) { return r.name + ' (' + r.email + ')'; }); }

    function createLink() {
        A.api('signup_link_create', { days: +$signup.find('.signup-days').val() }).done(function (r) {
            data.signup_link = r.signup_link;
            renderSignup();
            A.toast('Tilmeldingslinket er klar til at dele', 'success');
        });
    }

    function approve(list) {
        var one = list.length === 1;
        var $m = A.modal(one ? 'Godkend ' + list[0].name : 'Godkend ' + list.length + ' tilmeldinger', '<form class="stack">' +
            '<p class="small">' + namesOf(list).map(esc).join('<br>') + '</p>' +
            (data.levels.length ? '<fieldset class="field"><legend>Instruktørniveauer' + (one ? '' : ' (gælder alle de valgte)') + '</legend><div class="checks">' + levelChecks([]) + '</div>' +
                '<p class="muted small">Vælg kun det højeste niveau – de niveauer, det arver fra, følger automatisk med.</p></fieldset>' : '') +
            '<p class="muted small">' + (one ? 'Personen' : 'Hver person') + ' får en mail med et link til at vælge adgangskode og bliver oprettet som almindelig bruger.</p>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Godkend</button></div></form>');
        $m.find('form').on('submit', function (e) {
            e.preventDefault();
            var $b = $(this).find('[type=submit]').prop('disabled', true);
            A.api('signup_approve', { request_ids: list.map(function (r) { return r.id; }), level_ids: checkedLevels($(this)) }).done(function (r) {
                $m.close();
                var n = r.approved.length, missing = r.approved.filter(function (a) { return !a.mailed; });
                if (missing.length) {
                    A.modal('Godkendt – send selv linket', '<p>Der kunne ikke sendes mail til ' + (missing.length === 1 ? 'denne person' : 'disse personer') + '. Send selv linket. Det er personligt og virker i 7 dage.</p>' +
                        missing.map(function (a) {
                            return '<p class="small"><strong>' + esc(a.name) + '</strong> ' + esc(a.email) + '</p><div class="copy-field"><input type="text" readonly value="' + esc(a.link) + '"><button type="button" class="btn copy-one">Kopiér</button></div>';
                        }).join('')).on('click', '.copy-one', function () { A.copy($(this).prev().val()); });
                } else {
                    A.toast(n ? n + (n === 1 ? ' tilmelding er godkendt, og der er sendt en mail' : ' tilmeldinger er godkendt, og der er sendt mails') : 'De valgte har allerede en konto', 'success');
                }
                load();
            }).fail(function () { $b.prop('disabled', false); });
        });
    }

    function reject(list) {
        A.confirm((list.length === 1 ? 'Afvis ' + list[0].name : 'Afvis ' + list.length + ' tilmeldinger') + '?\n\nNavn og e-mail slettes. Der sendes ingen mail.', 'Afvis', true).done(function () {
            A.api('signup_reject', { request_ids: list.map(function (r) { return r.id; }) }).done(load);
        });
    }

    $signup.on('click', '.signup-copy', function () { A.copy(data.signup_link.url); });
    $signup.on('click', '.signup-create', function () {
        if (data.signup_link && !data.signup_link.expired) {
            A.confirm('Lav et nyt tilmeldingslink?\n\nDet nuværende link holder op med at virke. Ventende tilmeldinger bevares.', 'Lav nyt link').done(createLink);
        } else {
            createLink();
        }
    });
    $signup.on('click', '.signup-revoke', function () {
        A.confirm('Luk tilmeldingslinket?\n\nIngen kan tilmelde sig med det længere. Ventende tilmeldinger bevares.', 'Luk linket', true).done(function () {
            A.api('signup_link_revoke', {}).done(load);
        });
    });
    $signup.on('click', '.signup-approve', function () { approve(rowSignup(this)); });
    $signup.on('click', '.signup-reject', function () { reject(rowSignup(this)); });
    $signup.on('click', '.signup-approve-picked', function () { approve(picked()); });
    $signup.on('click', '.signup-reject-picked', function () { reject(picked()); });
    $signup.on('change', '.signup-all', function () { $signup.find('.signup-pick').prop('checked', this.checked); });
    $signup.on('change', '[type=checkbox]', function () { $signup.find('.signup-approve-picked, .signup-reject-picked').prop('disabled', !picked().length); });

    function traineeStatus(t) {
        if (!t) return '<span class="muted small">Nej</span>';
        var d = t.mode === 'courses' ? t.done + ' af ' + t.courses + ' kurser'
            : t.mode === 'date' ? 'til ' + A.fmtDate(t.until, true) : 'indtil det fjernes';
        return '<span class="badge badge-trainee">Føl</span> <span class="small muted">' + esc(d) + '</span>';
    }

    function render() {
        var adminCount = data.users.filter(function (u) { return u.role === 'admin'; }).length;
        var h = '<section class="card"><h2>Brugere <span class="muted">(' + data.users.length + ')</span></h2>' +
            '<div class="table-scroll"><table class="list users-table"><thead><tr><th>Navn</th><th>E-mail</th><th>Rolle</th><th>Niveauer</th><th>Føl</th><th>2FA</th><th>Sidst logget ind</th><th></th></tr></thead><tbody>';
        data.users.forEach(function (u) {
            var lastAdmin = u.role === 'admin' && adminCount <= 1;
            h += '<tr data-id="' + u.id + '"><td><strong>' + esc(u.name) + '</strong>' + (u.is_self ? ' <span class="badge">Dig</span>' : '') + '</td>' +
                '<td>' + esc(u.email) + '</td><td>' + roleSelect(u) + '</td><td>' + levelBadges(u) + '</td><td>' + traineeStatus(u.trainee) + '</td><td>' + mfaStatus(u) + '</td>' +
                '<td class="muted small">' + (u.last_login_at ? A.fmtDateTime(u.last_login_at) : 'Aldrig') + '</td>' +
                '<td><div class="actions">' +
                '<button type="button" class="btn btn-tiny" data-act="edit">Rediger</button>' +
                '<button type="button" class="btn btn-tiny" data-act="levels">Niveauer</button>' +
                '<button type="button" class="btn btn-tiny" data-act="trainee">Føl</button>' +
                '<button type="button" class="btn btn-tiny" data-act="reset-pw">Ny adgangskode</button>' +
                (!u.is_self && u.keys ? '<button type="button" class="btn btn-tiny" data-act="reset-mfa">Nulstil nøgler</button>' : '') +
                (!u.is_self && !lastAdmin ? '<button type="button" class="btn btn-tiny btn-danger" data-act="delete">Slet</button>' : '') +
                '</div></td></tr>';
        });
        h += '</tbody></table></div></section>';

        h += '<section class="card"><h2>Ventende invitationer <span class="muted">(' + data.invites.length + ')</span></h2>';
        if (!data.invites.length) {
            h += '<p class="muted">Ingen ventende invitationer.</p>';
        } else {
            h += '<div class="table-scroll"><table class="list"><thead><tr><th>E-mail</th><th>Navn</th><th>Rolle</th><th>Niveauer</th><th>Inviteret af</th><th>Udløber</th><th></th></tr></thead><tbody>';
            data.invites.forEach(function (i) {
                h += '<tr data-invite="' + i.id + '"><td>' + esc(i.email) + '</td><td>' + esc(i.name) + '</td><td>' + esc(data.roles[i.role] || i.role) + '</td><td>' + levelBadges(i) + '</td>' +
                    '<td>' + esc(i.invited_by || '–') + '</td><td class="small ' + (i.expired ? 'warn' : 'muted') + '">' +
                    (i.expired ? 'Udløbet' : A.fmtDateTime(i.expires_at)) + '</td>' +
                    '<td class="actions"><button type="button" class="btn btn-small invite-renew">Nyt link</button> ' +
                    '<button type="button" class="btn btn-small btn-danger invite-revoke">Tilbagekald</button></td></tr>';
            });
            h += '</tbody></table></div>';
        }
        h += '</section>';
        $app.html(h);
    }

    function userById(id) { return data.users.filter(function (u) { return u.id === +id; })[0]; }

    function showLink(title, text, r) {
        A.modal(title, '<p>' + text + '</p>' +
            (r.mailed ? '<div class="alert alert-ok">Der er sendt en e-mail med linket.</div>'
                : '<div class="alert">Der er ikke sendt nogen e-mail' + (data.mail_enabled ? ' (afsendelse fejlede)' : ' (MAIL_FROM er ikke sat i config.php)') + '. Send selv linket til personen.</div>') +
            '<div class="copy-field"><input type="text" readonly value="' + esc(r.link) + '"><button type="button" class="btn btn-primary copy-link">Kopiér</button></div>')
            .on('click', '.copy-link', function () { A.copy(r.link); });
    }

    $('#invite-form').on('submit', function (e) {
        e.preventDefault();
        var f = this;
        A.api('invite_user', { email: f.email.value, name: f.name.value, role: f.role.value, level_ids: checkedLevels($(f)) }).done(function (r) {
            showLink('Invitation oprettet', 'Linket virker i 7 dage og kan kun bruges én gang.', r);
            f.reset();
            load();
        });
    });

    $app.on('change', '.role-select', function () {
        var $s = $(this), u = userById($s.data('id')), role = $s.val();
        var msg = 'Skift ' + u.name + ' til ' + data.roles[role] + '?';
        if (role !== 'user' && u.role === 'user') msg += '\n\nBrugeren skal registrere en sikkerhedsnøgle ved næste login.';
        A.confirm(msg, 'Skift rolle').then(function () {
            return A.api('user_update', { user_id: u.id, name: u.name, email: u.email, role: role });
        }).done(function () { A.toast('Rollen er ændret', 'success'); load(); })
            .fail(function () { $s.val(u.role); });
    });

    $app.on('click', '[data-act]', function () {
        var act = $(this).data('act'), u = userById($(this).closest('tr').data('id'));
        if (act === 'edit') {
            var $m = A.modal('Rediger ' + u.name, '<form class="stack">' +
                '<label class="field"><span>Navn</span><input type="text" name="name" maxlength="80" required></label>' +
                '<label class="field"><span>E-mail</span><input type="email" name="email" maxlength="254" required></label>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
            var f = $m.find('form')[0];
            f.name.value = u.name; f.email.value = u.email;
            $(f).on('submit', function (e) {
                e.preventDefault();
                A.api('user_update', { user_id: u.id, name: f.name.value, email: f.email.value, role: u.role })
                    .done(function () { $m.close(); A.toast('Gemt', 'success'); load(); });
            });
        } else if (act === 'levels') {
            if (!data.levels.length) {
                A.modal('Instruktørniveauer', '<p>Der er ingen instruktørniveauer endnu. Opret dem under <a href="levels">Niveauer</a>.</p>');
                return;
            }
            var $lm = A.modal('Instruktørniveauer for ' + u.name, '<form class="stack"><div class="checks">' +
                levelChecks(u.level_ids) + '</div>' +
                '<p class="muted small">Niveauerne arver nedefra: et niveau giver automatisk også de niveauer, det står under. Vælg derfor kun det højeste niveau.</p>' +
                (u.role === 'user' ? '<p class="muted small">Brugeren ser kun afstemninger, hvor alle datoernes kurser kan dækkes med de valgte niveauer.</p>'
                    : '<p class="muted small">Koordinatorer og administratorer ser altid alle afstemninger.</p>') +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
            $lm.find('form').on('submit', function (e) {
                e.preventDefault();
                A.api('user_levels_set', { user_id: u.id, level_ids: checkedLevels($(this)) })
                    .done(function () { $lm.close(); A.toast('Niveauerne er gemt', 'success'); load(); });
            });
        } else if (act === 'trainee') {
            var t = u.trainee || { mode: '' };
            var tomorrow = new Date(); tomorrow.setDate(tomorrow.getDate() + 1);
            var $tm = A.modal('Føl – ' + u.name, '<form class="stack trainee-form">' +
                '<div class="checks">' +
                '<label class="check"><input type="radio" name="mode" value=""> Ikke føl</label>' +
                '<label class="check"><input type="radio" name="mode" value="manual"> Føl, indtil det fjernes</label>' +
                '<label class="check"><input type="radio" name="mode" value="courses"> Føl til et antal tildelte kurser: ' +
                '<input type="number" name="courses" min="1" max="999" class="input-small" aria-label="Antal kurser"></label>' +
                '<label class="check"><input type="radio" name="mode" value="date"> Føl indtil datoen: ' +
                '<input type="date" name="until" min="' + A.ymd(tomorrow) + '" aria-label="Dato"></label>' +
                '</div>' +
                (u.trainee && u.trainee.mode === 'courses' ? '<p class="small">Tildelt som føl indtil nu: <strong>' + u.trainee.done + '</strong> kurser.</p>' : '') +
                '<p class="muted small">Føl-status ophæves automatisk, når antallet af kurser er tildelt, eller når datoen er nået. ' +
                'Et føl tæller ikke som instruktør, og kurserne kan sætte et loft over antallet af føl.</p>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
            var tf = $tm.find('form')[0];
            $(tf).find('[name=mode][value="' + (t.mode || '') + '"]').prop('checked', true);
            tf.courses.value = t.courses || ''; tf.until.value = t.until || '';
            $(tf).on('focus input', '[name=courses]', function () { $(tf).find('[name=mode][value=courses]').prop('checked', true); });
            $(tf).on('focus change', '[name=until]', function () { $(tf).find('[name=mode][value=date]').prop('checked', true); });
            $(tf).on('submit', function (e) {
                e.preventDefault();
                var mode = $(tf).find('[name=mode]:checked').val() || '';
                A.api('user_trainee_set', { user_id: u.id, mode: mode, courses: tf.courses.value, until: tf.until.value })
                    .done(function () { $tm.close(); A.toast(mode ? 'Brugeren er markeret som føl' : 'Føl-status er fjernet', 'success'); load(); });
            });
        } else if (act === 'reset-pw') {
            A.confirm('Lav et link, så ' + u.name + ' kan vælge en ny adgangskode?', 'Lav link').done(function () {
                A.api('user_reset_password', { user_id: u.id }).done(function (r) {
                    showLink('Link til ny adgangskode', 'Linket virker i 24 timer. Sikkerhedsnøglen kræves stadig ved login.', r);
                });
            });
        } else if (act === 'reset-mfa') {
            A.confirm('Fjern alle sikkerhedsnøgler og backup-koder for ' + u.name + '?\n\nBrug dette hvis nøglen er mistet. Brugeren logges ud og skal registrere en ny nøgle ved næste login.', 'Fjern', true).done(function () {
                A.api('user_reset_mfa', { user_id: u.id }).done(function () { A.toast('Nøglerne er nulstillet', 'success'); load(); });
            });
        } else if (act === 'delete') {
            A.confirm('Slet ' + u.name + ' (' + u.email + ') permanent?\n\nBrugerens svar bliver stående under navnet, og afstemninger brugeren har oprettet kan fortsat administreres af administratorer.', 'Slet', true).done(function () {
                A.api('user_delete', { user_id: u.id }).done(function () { A.toast('Brugeren er slettet', 'success'); load(); });
            });
        }
    });

    $app.on('click', '.invite-renew', function () {
        A.api('invite_renew', { invite_id: $(this).closest('tr').data('invite') }).done(function (r) {
            showLink('Nyt invitationslink', 'Det gamle link virker ikke længere. Det nye virker i 7 dage.', r);
            load();
        });
    });
    $app.on('click', '.invite-revoke', function () {
        var id = $(this).closest('tr').data('invite');
        A.confirm('Tilbagekald invitationen?', 'Tilbagekald', true).done(function () {
            A.api('invite_revoke', { invite_id: id }).done(load);
        });
    });

    load();
});
