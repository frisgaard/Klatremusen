/* Afstemningsside: stem, se resultater, kommentarer og administration */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#poll-app');
    var pollId = String($app.data('poll'));
    var isNew = String($app.data('new')) === '1';
    var data = null;
    var editing = null;                                // {votes:{}} når brugeren udfylder/retter sit svar

    var ICON = { 2: '✓', 1: '(✓)', 0: '✕' };
    var TITLE = { 2: 'Ja', 1: 'Hvis nødvendigt', 0: 'Nej' };

    function shareUrl() { return location.origin + location.pathname + '?id=' + encodeURIComponent(pollId); }
    function exportUrl(params) { return 'export?id=' + encodeURIComponent(pollId) + params; }
    function base(extra) { return $.extend({ poll_id: pollId }, extra); }

    function load() {
        return A.api('get_poll', { id: pollId }, 'GET')
            .done(function (d) {
                data = d;
                if (editing && (!d.poll.can_vote || !d.can_answer)) editing = null;
                if (!editing) startDefaultEditing();
                document.title = d.poll.title + ' · klatremusen';
                render();
            })
            .fail(function (msg, status) {
                if (status === 404) $app.html('<section class="card empty-state"><h1>Afstemningen findes ikke</h1><p>Den er muligvis blevet slettet.</p><a class="btn btn-primary" href="./">Opret en ny</a></section>');
            });
    }

    function findParticipant(id) {
        return data.participants.filter(function (p) { return p.id === id; })[0] || null;
    }

    function startDefaultEditing() {
        // Faste kurser i en vagtplan besvares med en prioritet på vagtplanens side
        editing = (data.poll.can_vote && data.can_answer && !data.own && !data.priority_mode) ? { votes: {} } : null;
    }
    function prioUrl() { return 'prioritize?schedule=' + data.poll.schedule.id; }
    function prioBadge(n) { return n ? '<span class="prio-badge' + (n === 1 ? ' p1' : '') + '" title="' + n + '. prioritet' + (n === 1 ? ' (primær)' : '') + '">' + n + '</span>' : ''; }

    /* ------------------------------------------------------------ render */
    function render() {
        var p = data.poll;
        var h = '';
        if (data.can_manage) h += renderAdminBar();
        else if (data.can_delete || data.can_publish) h += '<section class="card admin-bar"><div class="admin-actions">' +
            (data.can_publish ? '<button type="button" class="btn btn-small btn-primary" data-act="publish">📣 Meld færdig</button>' : '') +
            (data.can_delete ? '<span class="muted small">Ingen har svaret endnu.</span><button type="button" class="btn btn-small btn-danger" data-act="delete">🗑 Slet afstemningen</button>' : '') +
            '</div></section>';
        if (!p.published_at) h += '<section class="banner banner-warn draft-banner"><div>📝 <strong>Kladde</strong> – kun administratorer og koordinatorer kan se afstemningen. ' +
            'Når den er klar, trykker du <strong>Meld færdig</strong>' + (p.schedule ? ' (eller melder hele vagtplanen ' + esc(p.schedule.name) + ' færdig)' : '') +
            '. Så bliver den synlig, og alle med de krævede instruktørniveauer får en mail.</div></section>';
        h += '<section class="card poll-head">' +
            '<div class="poll-meta">' + (p.author_name ? esc(p.author_name) + ' inviterer' : 'Afstemning') +
            ' · ' + esc(p.kind_label || (p.type === 'date' ? 'Tidspunkt' : 'Valg')) + '</div>' +
            '<h1>' + esc(p.title) + (p.category_id ? ' <span class="cat-pill cat-' + esc(p.category_color) + '">' + esc(p.category_label) + '</span>' : '') + '</h1>' +
            (p.description ? '<div class="poll-desc">' + A.richText(p.description) + '</div>' : '') +
            '<div class="poll-facts">' +
            (p.location ? '<span>📍 ' + esc(p.location) + '</span>' : '') +
            (p.schedule ? '<span>🗂 Vagtplan ' + esc(p.schedule.name) + '</span>' : '') +
            (p.sessions > 1 ? '<span class="sessions-fact">🔁 ' + p.sessions + ' gange' + (p.same_instructor ? ' · samme instruktør på alle gange' : '') + '</span>' : '') +
            (p.deadline ? '<span class="' + (p.deadline_passed ? 'warn' : '') + '">⏰ Svarfrist ' + A.fmtDateTime(p.deadline) + (p.deadline_passed ? ' (overskredet)' : '') + '</span>' : '') +
            (p.assign_date ? '<span>📋 Vagter tildeles ' + esc(A.fmtDate(p.assign_date, true)) + '</span>' : '') +
            (p.published_at && (data.can_manage || data.can_approve) ? '<span class="muted">📣 Meldt færdig ' + esc(A.fmtDateTime(p.published_at)) + (p.published_by ? ' af ' + esc(p.published_by) : '') + '</span>' : '') +
            (p.limit_per_option ? '<span>👥 Maks. ' + p.limit_per_option + ' pr. mulighed</span>' : '') +
            '</div></section>';

        h += renderStatus();
        h += renderMyAssignments();
        h += renderTakeovers();
        h += '<section class="card"><div class="table-head"><h2>Svar</h2>' + renderLegend() + '</div>' +
            '<div class="grid-scroll">' + renderTable() + '</div>' + renderTableActions() + '</section>';
        h += renderComments();
        $app.html(h);
    }

    function renderAdminBar() {
        var p = data.poll;
        return '<section class="card admin-bar' + (isNew ? ' highlight' : '') + '">' +
            (isNew ? '<h2>🎉 Afstemningen er oprettet som kladde</h2><p>Tjek den, og tryk <strong>Meld færdig</strong>, når den er klar. Så får alle med de krævede instruktørniveauer en mail med linket. Du finder altid afstemningen under "Afstemninger".</p>' : '<h2>Arrangørpanel</h2>') +
            '<div class="link-row"><label>Link til deltagere</label><div class="copy-field"><input type="text" readonly value="' + esc(shareUrl()) + '"><button type="button" class="btn btn-primary copy">Kopiér</button></div></div>' +
            '<div class="admin-actions">' +
            (data.can_publish ? '<button type="button" class="btn btn-small btn-primary" data-act="publish">📣 Meld færdig</button>' : '') +
            '<button type="button" class="btn btn-small" data-act="edit">✏️ Rediger</button>' +
            (p.kind !== 'fixed' ? '<button type="button" class="btn btn-small" data-act="options">🗓 Muligheder</button>' : '') +
            (p.kind === 'suggest' && p.published_at && !p.closed ? '<a class="btn btn-small' + (p.deadline_passed ? ' btn-primary' : '') + '" href="schedules#enkeltkurser">🎯 Find bedste dato</a>' : '') +
            '<a class="btn btn-small" href="' + esc(exportUrl('&format=csv')) + '">⬇️ Eksportér CSV</a>' +
            '<a class="btn btn-small" href="mailto:?subject=' + encodeURIComponent(p.title) + '&body=' + encodeURIComponent('Hej\n\nSvar venligst her: ' + shareUrl() + '\n') + '">✉️ Send på mail</a>' +
            (p.closed
                ? '<button type="button" class="btn btn-small" data-act="reopen">🔓 Genåbn</button>'
                : '<button type="button" class="btn btn-small" data-act="close">🔒 Luk uden valg</button>') +
            (data.can_delete
                ? '<button type="button" class="btn btn-small btn-danger" data-act="delete">🗑 Slet</button>'
                : '<button type="button" class="btn btn-small btn-danger" data-act="delete" disabled title="Der er svaret på afstemningen, så den kan ikke slettes. Luk den i stedet.">🗑 Slet</button>') +
            '</div></section>';
    }

    function finalOptions() { return data.options.filter(function (o) { return o.final; }); }
    /** Kursets gange: på et enkeltkursus kun de valgte datoer, ellers alle */
    function courseOptions() { return data.poll.kind === 'suggest' && data.poll.sessions > 1 ? finalOptions() : data.options; }

    function renderStatus() {
        var p = data.poll, f = finalOptions();
        if (p.closed) {
            return '<section class="banner banner-final">' +
                (f.length ? '<div><div class="small">Afstemningen er afsluttet – det blev:</div>' + f.map(function (o) {
                    return '<div class="final-row"><strong class="final-label">' + esc(A.optionLabel(o, p.type)) + '</strong>' +
                        (p.type === 'date' ? ' <a class="btn btn-small btn-primary" href="' + esc(exportUrl('&format=ics&option=' + o.id)) + '">📅 Tilføj til kalender</a>' : '') + '</div>';
                }).join('') + '</div>'
                    : '<div><strong>Afstemningen er lukket.</strong> Der kan ikke længere afgives svar.</div>') +
                '</section>';
        }
        if (p.can_vote && !data.can_answer) {
            return '<section class="banner banner-warn level-banner"><div>🔒 Du kan ikke svare, fordi du mangler ' + (data.missing_levels.length > 1 ? 'niveauerne' : 'niveauet') + ' <strong>' + esc(data.missing_levels.join(', ')) + '</strong>. ' + (data.can_assign ? 'Du kan stadig tildele vagter.' : '') + '</div></section>';
        }
        if (data.priority_mode) {
            var mine = data.my_priority, n = data.my_priority_count, sch = esc(p.schedule.name);
            var txt = mine ? 'Du har prioriteret kurset som nr. <strong>' + mine + '</strong>' + (mine === 1 ? ' (primær)' : '') + ' af ' + n + ' kurser i vagtplanen ' + sch + '.'
                : 'Du har ikke prioriteret kurset' + (n ? ' (du har prioriteret ' + n + ' andre kurser i ' + sch + ')' : '') + '.';
            return '<section class="banner ' + (p.deadline_passed ? 'banner-warn' : (mine ? 'banner-ok' : 'banner-warn')) + ' prio-banner"><div>🔢 ' + txt +
                (p.deadline_passed ? ' Svarfristen er overskredet.' : ' Kurserne i en vagtplan besvares ved at prioritere dem: 1 er dit førstevalg.') + '</div>' +
                '<a class="btn ' + (p.deadline_passed ? '' : 'btn-primary') + '" href="' + prioUrl() + '">' + (p.deadline_passed ? 'Se prioriteter' : 'Prioritér vagtplanens kurser') + '</a></section>';
        }
        if (p.deadline_passed) return '<section class="banner banner-warn">Svarfristen er overskredet – der kan ikke længere svares.</section>';
        if (data.own && !editing) return '<section class="banner banner-ok">Tak, dit svar er registreret. Du kan altid rette det ved at klikke ✏️ ud for dit navn.</section>';
        return '';
    }

    /** "Du er tildelt: …" for den indloggede bruger */
    function renderMyAssignments() {
        var mine = data.options.filter(function (o) { return isAssigned(o, data.me.id); });
        if (!mine.length) return '';
        var whole = data.poll.same_instructor, shown = false;
        return '<section class="banner banner-ok my-assignments"><div>📌 <strong>Du er tildelt' + (data.me.trainee ? ' som føl' : '') +
            (whole ? ' hele kurset' : '') + ':</strong>' +
            '<ul class="assignment-list">' + mine.map(function (o) {
                var own = ownCancellation(o);
                // Samme instruktør på alle gange: man melder fra hele kurset – én knap ved første kommende gang
                var btn = !o.past && (!whole || !shown);
                if (btn && whole) shown = true;
                return '<li><span>' + esc(A.optionLabel(o, data.poll.type)) + '</span>' +
                    (own && own.status === 'pending' ? ' <span class="badge badge-pending">⏳ Afbud venter på godkendelse' + (own.offered ? ' – vagten er tilbudt andre' : '') + '</span>'
                        : (own && own.status === 'rejected' ? ' <span class="badge badge-cancelled">Afbud afvist</span>' : '') +
                          (btn ? ' <button type="button" class="btn btn-tiny btn-danger cancel-assignment" data-opt="' + o.id + '">' + (whole ? 'Meld fra hele kurset' : 'Meld fra') + '</button>' : '')) + '</li>';
            }).join('') + '</ul></div></section>';
    }

    /** Vagter, som andre har meldt fra, og som den indloggede kan overtage */
    function renderTakeovers() {
        var items = [];
        data.options.forEach(function (o) {
            (o.takeovers || []).forEach(function (t) { items.push({ o: o, t: t }); });
        });
        if (!items.length) return '';
        return '<section class="banner banner-warn takeovers"><div>🙋 <strong>Ledige vagter du kan tage:</strong>' +
            '<ul class="assignment-list">' + items.map(function (x) {
                return '<li><span>' + (x.t.sessions > 1 ? 'Hele kurset (' + x.t.sessions + ' gange fra ' + esc(A.optionLabel(x.o, data.poll.type)) + ')' : esc(A.optionLabel(x.o, data.poll.type))) + ' – ' + esc(x.t.name) + ' har meldt fra' +
                    (x.t.trainee ? ' (føl-plads)' : '') + '</span> <button type="button" class="btn btn-tiny btn-primary take-shift" data-id="' + x.t.id + '">Tag vagten</button></li>';
            }).join('') + '</ul></div></section>';
    }

    /** Den indloggede brugers seneste afbud på en dato */
    function ownCancellation(o) {
        var mine = o.cancellations.filter(function (c) { return c.user_id === data.me.id; });
        return mine.length ? mine[mine.length - 1] : null;
    }

    function daysUntil(date) {
        var d = A.parseDate(date), t = new Date(); t.setHours(0, 0, 0, 0);
        return Math.round((d - t) / 86400000);
    }

    function cancellationHtml(c) {
        var tip = esc((c.status === 'pending' ? 'Bad om at melde fra ' : 'Meldte fra ') + A.fmtDateTime(c.created_at) + (c.reason ? ': ' + c.reason : '') +
            (c.replaced_by ? ' – vagten er overtaget af ' + c.replaced_by
                : (c.decided_by ? ' – ' + (c.status === 'rejected' ? 'afvist' : 'godkendt') + ' af ' + c.decided_by : '')));
        if (c.status === 'pending') {
            return '<div class="cancelled-name is-pending" title="' + tip + '">⏳ ' + esc(c.name) + ' vil melde fra' +
                (c.offered ? ' <span class="small">(tilbudt andre)</span>' : '') +
                (data.can_approve ? '<div class="decide"><button type="button" class="btn btn-tiny decide-cancel" data-id="' + c.id + '" data-approve="1">Godkend</button>' +
                    '<button type="button" class="btn btn-tiny decide-cancel" data-id="' + c.id + '" data-approve="0">Afvis</button></div>' : '') + '</div>';
        }
        if (c.status === 'rejected') return '<div class="cancelled-name is-rejected" title="' + tip + '">' + esc(c.name) + ': afbud afvist</div>';
        if (c.replaced_by) return '<div class="cancelled-name" title="' + tip + '">↪ ' + esc(c.name) + ' → ' + esc(c.replaced_by) + '</div>';
        return '<div class="cancelled-name" title="' + tip + '">⚠ ' + esc(c.name) + ' meldte fra</div>';
    }

    /** Status for føl/hjælpere uden instruktør (kun administratorer og koordinatorer) */
    function eventHtml(o) {
        var e = o.event;
        if (!e || e.full > 0 || e.trainees + e.helpers === 0) return '';
        if (e.solo_ok) return '<div class="solo-ok" title="' + esc(A.fmtDateTime(e.solo_approved_at)) + '">✔ Føl/hjælpere alene – godkendt af ' + esc(e.solo_approved_by || '?') + '</div>';
        return '<div class="solo-warn">⚠ Ingen instruktør – ' + (e.solo_possible ? 'føl/hjælpere alene kræver godkendelse' : 'føl kan ikke stå alene') + '</div>';
    }

    /** Bemandingsadvarsel sendt af cron (kun for administratorer og koordinatorer) */
    function alertHtml(a) {
        if (!a) return '';
        var tip = esc(A.fmtDateTime(a.sent_at) + (a.detail ? ': ' + a.detail : ''));
        return '<div class="staffing-alert" title="' + tip + '">🚨 Mangler ' + a.missing + ' – ' +
            (a.channel === 'facebook' ? (a.ok ? 'efterlyst på Facebook' : 'Facebook fejlede, staff har fået mail') : 'advarsel sendt på mail') + '</div>';
    }

    function isAssigned(o, userId) {
        return userId != null && o.assigned.some(function (a) { return a.user_id === userId; });
    }

    /** Bemanding: ja-svar fra instruktører i forhold til det ønskede antal, og føl i forhold til max */
    function staffing(o) {
        if (o.instructors_wanted == null && o.trainees_max == null) return '';
        var parts = [];
        if (data.results_hidden) {
            if (o.instructors_wanted != null) parts.push('<span>Ønsker ' + o.instructors_wanted + ' instr.</span>');
            if (o.trainees_max != null) parts.push('<span>' + (o.trainees_max ? 'Max ' + o.trainees_max + ' føl' : 'Ingen føl') + '</span>');
        } else {
            var instr = o.yes - o.yes_trainees;
            if (o.instructors_wanted != null) {
                parts.push('<span class="' + (instr >= o.instructors_wanted ? 'staff-ok' : 'staff-short') + '" title="Instruktører der har svaret ja / ønsket antal">Instr. ' +
                    instr + '/' + o.instructors_wanted + '</span>');
            }
            if (o.trainees_max != null) {
                parts.push(o.trainees_max ? '<span class="' + (o.trainees_full ? 'staff-full' : '') + '" title="Føl der har svaret ja / max">Føl ' +
                    o.yes_trainees + '/' + o.trainees_max + '</span>' : '<span class="muted">Ingen føl</span>');
            }
        }
        var own = o.own_wanted != null || o.own_max != null;
        return '<div class="staffing' + (own ? ' is-own' : '') + '"' + (own ? ' title="Overskrevet for dette kursus"' : '') + '>' + parts.join('') + (own ? '<span class="own-mark">✎</span>' : '') + '</div>';
    }

    function traineeLocked(o) {
        return data.me.trainee && o.trainees_full;
    }

    function renderLegend() {
        if (data.priority_mode) return '<div class="legend"><span>' + prioBadge(1) + ' Tallet er personens prioritet – 1 = primær</span></div>';
        return '<div class="legend"><span><i class="v v2">✓</i> Ja</span>' +
            (data.poll.allow_maybe ? '<span><i class="v v1">(✓)</i> Hvis nødvendigt</span>' : '') +
            '<span><i class="v v0">✕</i> Nej</span></div>';
    }

    function bestIds() {
        if (data.results_hidden) return {};
        var max = 0, ids = {};
        data.options.forEach(function (o) { max = Math.max(max, o.yes * 2 + o.maybe); });
        if (max > 0) data.options.forEach(function (o) { if (o.yes * 2 + o.maybe === max) ids[o.id] = true; });
        return ids;
    }

    function optionHeader(o) {
        var t = data.poll.type;
        var inner = t === 'date'
            ? (function () {
                var d = A.parseDate(o.date);
                var gang = data.poll.sessions > 1 ? courseOptions().indexOf(o) + 1 : 0;
                return (gang ? '<div class="session-badge">Gang ' + gang + '/' + data.poll.sessions + '</div>' : '') + '<div class="oh-m">' + A.MONTHS[d.getMonth()] + '</div><div class="oh-d">' + d.getDate() + '</div>' +
                    '<div class="oh-w">' + A.DAYS[d.getDay()] + '</div><div class="oh-t">' + esc(A.fmtTime(o)) + '</div>' +
                    (o.category ? '<div class="pill pill-cat cat-' + esc(o.category_color) + '">' + esc(o.category_label) + '</div>' : '');
            })()
            : '<div class="oh-txt">' + esc(o.label) + '</div>';
        return inner + staffing(o) + (o.full ? '<div class="pill pill-full">Fuld</div>' : '') +
            (!o.full && traineeLocked(o) ? '<div class="pill pill-full">Ingen plads til føl</div>' : '');
    }

    function renderTable() {
        var p = data.poll, best = bestIds();
        var colCls = function (o) { return (o.final ? ' is-final' : '') + (best[o.id] && !p.closed ? ' is-best' : ''); };
        var count = data.results_hidden ? '' : data.participants.length + (data.participants.length === 1 ? ' deltager' : ' deltagere');

        var h = '<table class="grid"><thead><tr><th class="name-col">' + esc(count) + '</th>';
        data.options.forEach(function (o) { h += '<th class="opt' + colCls(o) + '">' + optionHeader(o) + '</th>'; });
        h += '</tr></thead><tbody>';

        data.participants.forEach(function (pt) {
            h += (editing && data.own && data.own.id === pt.id) ? editRow(colCls) : viewRow(pt, colCls);
        });
        if (editing && !data.own) h += editRow(colCls);
        if (data.results_hidden && !data.participants.length && !editing) {
            h += '<tr><td class="name-col muted" colspan="' + (data.options.length + 1) + '">Ingen svar fra dig endnu.</td></tr>';
        }
        h += '</tbody>';

        if (!data.results_hidden) {
            h += '<tfoot><tr class="sum-row"><th class="name-col">I alt</th>';
            var prim = data.participants.filter(function (x) { return x.priority === 1; }).length;
            data.options.forEach(function (o) {
                if (data.priority_mode) {
                    h += '<td class="' + colCls(o) + '"><span class="sum-yes">' + o.yes + '</span>' + (prim ? '<span class="sum-maybe" title="Har kurset som 1. prioritet"> (' + prim + ' primær)</span>' : '') + '</td>';
                    return;
                }
                h += '<td class="' + colCls(o) + '"><span class="sum-yes">' + (best[o.id] ? '★ ' : '') + o.yes + '</span>' +
                    (p.allow_maybe && o.maybe ? '<span class="sum-maybe"> (+' + o.maybe + ')</span>' : '') + '</td>';
            });
            h += '</tr>';
            if (data.can_assign || data.options.some(function (o) { return o.assigned.length || o.cancellations.length || o.staffing_alert; })) {
                h += '<tr class="assign-row"><th class="name-col small muted">Tildelt</th>';
                data.options.forEach(function (o) {
                    h += '<td class="' + colCls(o) + '">' + o.assigned.map(function (a) {
                        return '<div class="assigned-name' + (a.trainee ? ' is-trainee' : '') + '">' + esc(a.name) + (a.trainee ? ' <span class="badge badge-trainee">føl</span>' : '') + '</div>';
                    }).join('') + (o.helpers ? '<div class="assigned-name is-helper">+ ' + o.helpers + (o.helpers === 1 ? ' hjælper' : ' hjælpere') + '</div>' : '') +
                        o.cancellations.map(cancellationHtml).join('') + eventHtml(o) + alertHtml(o.staffing_alert) +
                        (data.can_assign && !(p.same_instructor && courseOptions().indexOf(o) < 0) ? '<button type="button" class="btn btn-tiny assign" data-opt="' + o.id + '">Tildel</button>' : '') +
                        (o.event && !o.past ? '<button type="button" class="btn btn-tiny event-staff" data-opt="' + o.id + '">Bemanding</button>' : '') + '</td>';
                });
                h += '</tr>';
            }
            if (data.can_manage && !p.closed) {
                h += '<tr class="choose-row"><th class="name-col small muted">Vælg endeligt</th>';
                data.options.forEach(function (o) {
                    h += '<td class="' + colCls(o) + '"><button type="button" class="btn btn-tiny choose" data-opt="' + o.id + '">Vælg</button></td>';
                });
                h += '</tr>';
            }
            h += '</tfoot>';
        } else {
            h += '<caption class="caption-hidden">Arrangøren har valgt at skjule de andres svar.</caption>';
        }
        return h + '</table>';
    }

    function viewRow(pt, colCls) {
        var p = data.poll, mine = data.own && data.own.id === pt.id;
        var canEdit = p.can_vote && data.can_answer && mine && !editing && !data.priority_mode;
        var canDelete = (mine && !p.closed) || data.can_manage;
        var h = '<tr class="' + (mine ? 'own-row' : '') + '"><th class="name-col"><span class="pname">' + esc(pt.name) + '</span>' +
            (mine ? ' <span class="badge">Dig</span>' : '') +
            (pt.trainee ? ' <span class="badge badge-trainee">Føl</span>' : '') +
            '<span class="row-tools">' +
            (canEdit ? '<button type="button" class="icon-btn edit-row-btn" data-pid="' + pt.id + '" title="Rediger" aria-label="Rediger svar">✏️</button>' : '') +
            (canDelete ? '<button type="button" class="icon-btn del-row-btn" data-pid="' + pt.id + '" title="Slet" aria-label="Slet svar">🗑</button>' : '') +
            '</span></th>';
        data.options.forEach(function (o) {
            var v = pt.votes[o.id] || 0;
            var asg = isAssigned(o, pt.user_id);
            if (data.priority_mode) {
                var pr = pt.priority;
                h += '<td class="cell prio ' + (pr ? 'v2' : 'v0') + colCls(o) + (asg ? ' is-assigned' : '') + '" title="' + esc(pt.name + ': ' + (pr ? pr + '. prioritet' : 'ikke prioriteret') + (asg ? ' – tildelt' : '')) + '">' +
                    (pr ? prioBadge(pr) : ICON[0]) + '</td>';
                return;
            }
            h += '<td class="cell v' + v + colCls(o) + (asg ? ' is-assigned' : '') + '" title="' + esc(pt.name + ': ' + TITLE[v] + (asg ? ' – tildelt' : '')) + '">' + ICON[v] + '</td>';
        });
        return h + '</tr>';
    }

    function editRow(colCls) {
        var h = '<tr class="edit-row"><th class="name-col"><span class="pname">' + esc(data.me.name) + '</span> <span class="badge">Dig</span>' +
            (data.me.trainee ? ' <span class="badge badge-trainee">Føl</span>' : '') + '</th>';
        var orig = data.own ? findParticipant(data.own.id) : null;
        data.options.forEach(function (o) {
            var v = editing.votes[o.id] || 0;
            var wasYes = orig && orig.votes[o.id] === 2;
            var tLocked = traineeLocked(o) && !wasYes && v !== 2;
            var locked = (o.full || tLocked) && !wasYes && v !== 2;
            h += '<td class="' + colCls(o).trim() + '"><button type="button" class="toggle v' + v + '" data-opt="' + o.id + '"' +
                (locked ? ' disabled title="' + (o.full ? 'Ingen ledige pladser' : 'Ingen plads til flere føl') + '"' : ' title="' + TITLE[v] + ' – klik for at ændre"') +
                ' aria-label="' + esc(A.optionLabel(o, data.poll.type)) + ': ' + TITLE[v] + '">' + (locked ? '—' : ICON[v]) + '</button></td>';
        });
        return h + '</tr>';
    }

    function renderTableActions() {
        if (!editing) return '';
        var hint = data.poll.allow_maybe ? 'Klik på felterne: ✓ ja → (✓) hvis nødvendigt → ✕ nej.' : 'Klik på felterne for at skifte mellem ja og nej.';
        return '<div class="table-actions"><span class="muted small">' + hint + '</span><div>' +
            (data.own ? '<button type="button" class="btn cancel-edit">Annullér</button> ' : '') +
            '<button type="button" class="btn btn-primary save-vote">' + (data.own ? 'Gem ændringer' : 'Gem mit svar') + '</button></div></div>';
    }

    function renderComments() {
        var h = '<section class="card comments"><h2>Kommentarer <span class="muted">(' + data.comments.length + ')</span></h2>';
        if (data.comments.length) {
            h += '<ul class="comment-list">' + data.comments.map(function (c) {
                return '<li><div class="comment-head"><strong>' + esc(c.name) + '</strong> <span class="muted small">' + A.fmtDateTime(c.created_at) + '</span>' +
                    (c.can_delete ? ' <button type="button" class="icon-btn del-comment" data-id="' + c.id + '" aria-label="Slet kommentar">🗑</button>' : '') +
                    '</div><div class="comment-body">' + A.richText(c.body) + '</div></li>';
            }).join('') + '</ul>';
        } else {
            h += '<p class="muted">Ingen kommentarer endnu.</p>';
        }
        h += '<form class="comment-form">' +
            '<textarea name="body" rows="2" maxlength="2000" placeholder="Skriv en kommentar…" required></textarea>' +
            '<button type="submit" class="btn">Send</button></form></section>';
        return h;
    }

    /* ------------------------------------------------------------ voting */
    $app.on('click', '.toggle', function () {
        var id = $(this).data('opt'), v = editing.votes[id] || 0;
        var next = v === 0 ? 2 : (v === 2 ? (data.poll.allow_maybe ? 1 : 0) : 0);
        editing.votes[id] = next;
        $(this).removeClass('v0 v1 v2').addClass('v' + next).text(ICON[next])
            .attr('title', TITLE[next] + ' – klik for at ændre');
    });

    $app.on('click', '.edit-row-btn', function () {
        var pt = findParticipant($(this).data('pid'));
        editing = { votes: $.extend({}, pt.votes) };
        render();
    });

    $app.on('click', '.cancel-edit', function () { editing = null; startDefaultEditing(); render(); });
    $app.on('click', '.save-vote', save);

    function save() {
        $app.find('.save-vote').prop('disabled', true);
        A.api('save_vote', base({ votes: editing.votes })).done(function () {
            editing = null;
            A.toast('Dit svar er gemt', 'success');
            load();
        }).always(function () { $app.find('.save-vote').prop('disabled', false); });
    }

    $app.on('click', '.del-row-btn', function () {
        var pt = findParticipant($(this).data('pid'));
        A.confirm('Slet svaret fra "' + pt.name + '"?', 'Slet', true).done(function () {
            A.api('delete_participant', base({ participant_id: pt.id })).done(function () {
                editing = null;
                load();
            });
        });
    });

    /* ------------------------------------------------------------ comments */
    $app.on('submit', '.comment-form', function (e) {
        e.preventDefault();
        var f = this;
        if (!$.trim(f.body.value)) { A.toast('Skriv en kommentar', 'error'); return; }
        A.api('add_comment', base({ body: f.body.value })).done(function () {
            load();
        });
    });
    $app.on('click', '.del-comment', function () {
        var id = $(this).data('id');
        A.confirm('Slet kommentaren?', 'Slet', true).done(function () { A.api('delete_comment', base({ comment_id: id })).done(load); });
    });

    /* ------------------------------------------------------------ admin */
    $app.on('click', '.copy', function () { A.copy(shareUrl()); });
    $app.on('focus', '.copy-field input', function () { this.select(); });

    /* Meld fra en tildelt vagt */
    $app.on('click', '.cancel-assignment', function () {
        var o = data.options.filter(function (x) { return x.id === +$(this).data('opt'); }.bind(this))[0];
        var late = !o.date || daysUntil(o.date) < data.cancel_notice_days, whole = data.poll.same_instructor;
        var rest = whole ? data.options.filter(function (x) { return !x.past && isAssigned(x, data.me.id) && !(ownCancellation(x) && ownCancellation(x).status === 'pending'); }) : [o];
        var $m = A.modal(whole ? 'Meld fra hele kurset' : 'Meld fra', '<form class="stack">' +
            (whole ? '<p>Kurset skal have samme instruktør på alle gange, så du melder fra <strong>alle ' + rest.length + ' kommende gange</strong>: ' +
                rest.map(function (x) { return esc(A.optionLabel(x, data.poll.type)); }).join(', ') + '.</p>'
                : '<p>Vil du melde fra vagten <strong>' + esc(A.optionLabel(o, data.poll.type)) + '</strong>?</p>') +
            '<div class="alert">Alle afbud skal godkendes. ' + (late
                ? 'Der er under ' + data.cancel_notice_days + ' dage til vagten, så dit afbud skal <strong>godkendes af en administrator eller koordinator</strong>.'
                : 'Vagten tilbydes alle, der kan tage den og ikke har sagt nej. Når en af dem <strong>tager vagten</strong>, er dit afbud godkendt. En administrator eller koordinator kan også godkende det.') +
            ' Du er stadig tildelt vagten, indtil afbuddet er godkendt.</div>' +
            '<label class="field"><span>Begrundelse (valgfri)</span><textarea name="reason" rows="2" maxlength="500"></textarea></label>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Fortryd</button>' +
            '<button type="submit" class="btn btn-danger">Send afbud</button></div></form>');
        $m.find('form').on('submit', function (e) {
            e.preventDefault();
            A.api('assign_cancel', base({ option_id: o.id, reason: this.reason.value }))
                .done(function (r) {
                    $m.close();
                    A.toast(r.offered ? 'Dit afbud er sendt – ' + (r.sessions > 1 ? 'kurset' : 'vagten') + ' er tilbudt ' + r.notified + ' andre' : 'Dit afbud er sendt til godkendelse', 'success');
                    editing = null; load();
                });
        });
    });

    /* Overtag en vagt, som en anden har meldt fra */
    $app.on('click', '.take-shift', function () {
        var whole = data.poll.same_instructor, id = $(this).data('id');
        A.confirm(whole ? 'Vil du tage hele kurset?\n\nDu bliver tildelt alle de ledige gange med det samme.' : 'Vil du tage vagten?\n\nDu bliver tildelt den med det samme.',
            whole ? 'Tag kurset' : 'Tag vagten').done(function () {
            A.api('cancel_takeover', { cancellation_id: id })
                .done(function () { A.toast('Vagten er din – tak!', 'success'); editing = null; load(); })
                .fail(function () { load(); });
        });
    });

    /* Hjælpere og godkendelse af føl/hjælpere alene på en vagt */
    $app.on('click', '.event-staff', function () {
        var o = data.options.filter(function (x) { return x.id === +$(this).data('opt'); }.bind(this))[0], e = o.event;
        var $m = A.modal('Bemanding – ' + A.optionLabel(o, data.poll.type), '<form class="stack">' +
            '<p>Tildelt: <strong>' + e.full + '</strong> instruktør' + (e.full === 1 ? '' : 'er') + ' og <strong>' + e.trainees + '</strong> føl. Kurset kræver ' + e.required + '.</p>' +
            '<fieldset class="field"><legend>Bemandingsmål for dette kursus</legend><div class="field-row">' +
            '<label class="field"><span>Ønskede instruktører</span>' + A.numField('instructors_wanted', o.own_wanted, 'Standard: ' + (o.cat_wanted != null ? o.cat_wanted : 'ikke angivet')) + '</label>' +
            '<label class="field"><span>Max antal føl</span>' + A.numField('trainees_max', o.own_max, 'Standard: ' + (o.cat_max != null ? o.cat_max : 'ingen grænse')) + '</label></div>' +
            '<span class="muted small">Kun hele tal fra 1. Lad feltet være tomt for at bruge kursuskategoriens standard (' + esc(o.category_label || 'ingen kategori') + ').</span></fieldset>' +
            (e.helpers_allowed
                ? '<label class="field"><span>Hjælpere med sikringskursus (fx fundet via Facebook)</span><input type="number" name="helpers" min="0" max="99" value="' + o.helpers + '"></label>'
                : '<p class="muted small">Kurset tillader ikke hjælpere.</p>') +
            '<label class="check"><input type="checkbox" name="solo"' + (e.solo_ok ? ' checked' : '') + '> Godkend at føl og hjælpere står alene uden instruktør</label>' +
            '<p class="muted small solo-help">Føl og hjælpere må kun stå alene, hvis de er mindst 2, og der ikke er en instruktør, der ikke er føl. Godkendelsen nulstilles, hvis tildelingerne eller antallet af hjælpere ændres.</p>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
        var f = $m.find('form')[0];
        function sync() {
            var h = f.helpers ? (+f.helpers.value || 0) : 0, possible = e.full === 0 && e.trainees + h >= 2;
            f.solo.disabled = !possible; if (!possible) f.solo.checked = false;
        }
        $(f).on('input change', '[name=helpers]', sync); sync();
        $(f).on('submit', function (ev) {
            ev.preventDefault();
            A.api('event_staff_set', base({ option_id: o.id, helpers: f.helpers ? f.helpers.value : 0, solo_approved: f.solo.checked,
                instructors_wanted: f.instructors_wanted.value, trainees_max: f.trainees_max.value }))
                .done(function () { $m.close(); A.toast('Bemandingen er gemt', 'success'); load(); });
        });
    });

    /* Godkend / afvis et afbud */
    $app.on('click', '.decide-cancel', function () {
        var approve = $(this).data('approve') === 1, id = $(this).data('id');
        A.confirm(approve ? 'Godkend afbuddet?\n\nPersonen fjernes fra vagten.' : 'Afvis afbuddet?\n\nPersonen forbliver tildelt vagten.',
            approve ? 'Godkend' : 'Afvis').done(function () {
            A.api('cancel_decide', { cancellation_id: id, approve: approve })
                .done(function () { A.toast(approve ? 'Afbuddet er godkendt' : 'Afbuddet er afvist', 'success'); load(); });
        });
    });

    /* Tildel instruktører og føl til en dato */
    $app.on('click', '.assign', function () {
        var o = data.options.filter(function (x) { return x.id === +$(this).data('opt'); }.bind(this))[0];
        var whole = data.poll.same_instructor, course = courseOptions();
        var title = whole ? 'Tildel hele kurset (' + course.length + ' gange)' : 'Tildel – ' + A.optionLabel(o, data.poll.type);
        var people = data.participants.filter(function (pt) { return pt.user_id != null; });
        // Samme instruktør på alle gange: man skal have sagt ja (eller hvis nødvendigt) til alle gangene
        var minVote = function (pt) {
            return whole ? Math.min.apply(null, course.map(function (x) { return pt.votes[x.id] || 0; })) : (pt.votes[o.id] || 0);
        };
        var prio = function (pt) { return pt.priority || 999; };
        people.sort(function (a, b) { return (data.priority_mode ? prio(a) - prio(b) : 0) || minVote(b) - minVote(a) || a.name.localeCompare(b.name, 'da'); });
        if (!people.length) {
            A.modal(title, '<p>Ingen har svaret endnu. Man kan kun tildele personer, der har svaret på afstemningen.</p>');
            return;
        }
        var $m = A.modal(title, '<form class="stack">' +
            (whole ? '<p class="alert">Kurset skal have <strong>samme instruktør på alle gange</strong>. Tildelingen gælder alle ' + course.length +
                ' gange, og kun dem, der har sagt ja til alle gangene, kan vælges.</p>' : '') +
            '<p class="muted small">Vælg de instruktører og føl, der skal undervise. Hver tildeling tæller som et kursus' +
            ' – også for føl, der er føl til et bestemt antal kurser.</p>' +
            '<div class="checks assign-list">' + people.map(function (pt) {
                var v = minVote(pt), has = isAssigned(o, pt.user_id), blocked = whole && v === 0 && !has;
                return '<label class="check' + (blocked ? ' muted' : '') + '"' + (blocked ? ' title="Har ikke sagt ja til alle gangene"' : '') + '><input type="checkbox" name="uid" value="' + pt.user_id + '" data-trainee="' + (pt.trainee ? 1 : 0) + '"' +
                    (has ? ' checked' : '') + (blocked ? ' disabled' : '') + '> ' + (data.priority_mode && pt.priority ? prioBadge(pt.priority) : '<i class="v v' + v + '" title="' + TITLE[v] + '">' + ICON[v] + '</i>') + ' ' +
                    esc(pt.name) + (pt.trainee ? ' <span class="badge badge-trainee">Føl</span>' : '') +
                    (blocked ? ' <span class="muted small">– ikke ja til alle gange</span>' : '') +
                    o.cancellations.filter(function (c) { return c.user_id === pt.user_id && c.status !== 'rejected'; }).map(function (c) {
                        return ' <span class="badge ' + (c.status === 'pending' ? 'badge-pending' : 'badge-cancelled') + '" title="' + esc(c.reason || '') + '">' +
                            (c.status === 'pending' ? 'vil melde fra' : 'meldte fra') + ' ' + esc(A.fmtDateTime(c.created_at)) + '</span>';
                    }).join('') + '</label>';
            }).join('') + '</div>' +
            '<p class="assign-count small"></p>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
        var $f = $m.find('form');
        function count() {
            var $c = $f.find('[name=uid]:checked');
            var nT = $c.filter('[data-trainee=1]').length, nI = $c.length - nT;
            var tooMany = o.trainees_max != null && nT > o.trainees_max;
            $f.find('.assign-count').html('Instruktører: <strong>' + nI + '</strong>' + (o.instructors_wanted != null ? ' af ' + o.instructors_wanted + ' ønskede' : '') +
                ' · Føl: <strong class="' + (tooMany ? 'warn' : '') + '">' + nT + '</strong>' + (o.trainees_max != null ? ' (max ' + o.trainees_max + ')' : ''));
            $f.find('[type=submit]').prop('disabled', tooMany);
        }
        $f.on('change', '[name=uid]', count); count();
        $f.on('submit', function (e) {
            e.preventDefault();
            A.api('assign_set', base({ option_id: o.id, user_ids: $f.find('[name=uid]:checked').map(function () { return +this.value; }).get() }))
                .done(function () { $m.close(); A.toast('Tildelingen er gemt', 'success'); load(); });
        });
    });

    $app.on('click', '.choose', function () {
        var o = data.options.filter(function (x) { return x.id === +$(this).data('opt'); }.bind(this))[0];
        A.confirm('Vælg "' + A.optionLabel(o, data.poll.type) + '" og luk afstemningen?', 'Vælg og luk').done(function () {
            A.api('close_poll', base({ option_id: o.id })).done(function () { A.toast('Afstemningen er afsluttet', 'success'); editing = null; load(); });
        });
    });

    $app.on('click', '[data-act]', function () {
        var act = $(this).data('act');
        if (act === 'close') {
            A.confirm('Luk afstemningen uden at vælge en mulighed?', 'Luk afstemningen').done(function () {
                A.api('close_poll', base({})).done(function () { editing = null; load(); });
            });
        } else if (act === 'reopen') {
            A.api('reopen_poll', base({})).done(function () { editing = null; load(); });
        } else if (act === 'publish') {
            A.confirm('Meld afstemningen færdig?\n\nDen bliver synlig, og alle med de krævede instruktørniveauer får en mail.', 'Meld færdig').done(function () {
                A.api('poll_publish', base({})).done(function (r) {
                    A.toast('Afstemningen er meldt færdig – ' + r.mailed + (r.mailed === 1 ? ' bruger har' : ' brugere har') + ' fået mail', 'success');
                    isNew = false; editing = null; load();
                });
            });
        } else if (act === 'delete') {
            A.confirm('Slet afstemningen permanent?\n\nDet kan ikke fortrydes.', 'Slet', true).done(function () {
                A.api('delete_poll', base({})).done(function () { location.href = './'; });
            });
        } else if (act === 'edit') {
            openEditModal();
        } else if (act === 'options') {
            openOptionsModal();
        }
    });

    function openEditModal() {
        var p = data.poll;
        var $m = A.modal('Rediger afstemning',
            '<form class="edit-form">' +
            '<label class="field"><span>Titel *</span><input type="text" name="title" maxlength="200" required></label>' +
            (p.kind ? '<label class="field"><span>Kursuskategori' + (p.kind === 'suggest' ? ' (gælder alle datoer)' : '') + '</span>' + catSelect('category_id', p.category_id, null, true) + '</label>' : '') +
            (p.type === 'date' ? '<fieldset class="field edit-dates"><legend>Dato og tidsrum</legend><div class="edit-date-rows"></div></fieldset>' : '') +
            '<label class="field"><span>Beskrivelse</span><textarea name="description" rows="4" maxlength="5000"></textarea></label>' +
            '<div class="field-row"><label class="field"><span>Sted</span><input type="text" name="location" maxlength="300"></label>' +
            '<label class="field"><span>Arrangør</span><input type="text" name="author_name" maxlength="80"></label></div>' +
            (data.priority_mode ? '' : '<label class="check"><input type="checkbox" name="allow_maybe"> Tillad "Hvis nødvendigt"</label>') +
            '<label class="check"><input type="checkbox" name="hide_results"> Skjul svar for deltagerne</label>' +
            (data.priority_mode ? '' : '<label class="check"><input type="checkbox" name="use_limit"> Maks. antal "ja" pr. mulighed <input type="number" name="limit_per_option" min="1" class="input-small"></label>') +
            (data.priority_mode
                ? '<p class="hint">Svarfrist og tildeling af vagter følger vagtplanen ' + esc(p.schedule.name) + ' og rettes under <a href="schedules">Vagtplaner</a>.</p>'
                : '<div class="field-row"><label class="field"><span>Sidste svarfrist *</span><input type="datetime-local" name="deadline" required></label>' +
                  '<label class="field"><span>Tildeling af vagter *</span><input type="date" name="assign_date" required></label></div>') +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button> <button type="submit" class="btn btn-primary">Gem</button></div></form>');
        var f = $m.find('form')[0];
        f.title.value = p.title; f.description.value = p.description; f.location.value = p.location; f.author_name.value = p.author_name;
        var pm = data.priority_mode;
        if (!pm) {
            f.allow_maybe.checked = p.allow_maybe;
            f.use_limit.checked = !!p.limit_per_option; f.limit_per_option.value = p.limit_per_option || 1;
            f.deadline.value = p.deadline || ''; f.assign_date.value = p.assign_date || '';
            var sync = function () { f.limit_per_option.disabled = !f.use_limit.checked; };
            $(f).on('change', '[name=use_limit]', sync); sync();
        }
        f.hide_results.checked = p.hide_results;
        var dates = p.type === 'date' ? dateEditor($m, f) : null;
        $(f).on('submit', function (e) {
            e.preventDefault();
            var err = dates ? dates.error() : '';
            if (err) { A.toast(err, 'error'); return; }
            askAnswers().then(askTitle).then(function () {
                return !pm && p.allow_maybe && !f.allow_maybe.checked
                    ? A.confirm('Eksisterende "Hvis nødvendigt"-svar bliver ændret til "Nej". Fortsæt?', 'Fortsæt') : null;
            }).done(save);
        });
        /** Er der svaret, skal arrangøren vide, at svarene følger med over på de nye datoer */
        function askAnswers() {
            var n = data.participants.length, ids = {};
            data.options.forEach(function (o) { o.assigned.forEach(function (a) { ids[a.user_id] = 1; }); });
            var t = Object.keys(ids).length;
            if (!dates || (!n && !t) || !dates.changed()) return $.Deferred().resolve().promise();
            return A.confirm('Gem ændringerne?\n\n' + n + (n === 1 ? ' person har' : ' personer har') + ' allerede svaret' +
                (t ? ', og ' + t + ' er tildelt en vagt' : '') +
                '. Svar og tildelinger bevares, men ingen får automatisk besked om ændringen.' +
                (dates.categoryChanged() ? '\n\nNogle af dem har måske ikke det niveau, den nye kategori kræver.' : ''), 'Gem alligevel');
        }
        /** Ny kategori eller dato: spørg, om titlen skal være "<kategori> - <måned> <årstal>" */
        function askTitle() {
            var want = dates && dates.titleChanged() ? dates.title() : '', cur = $.trim(f.title.value), d = $.Deferred();
            if (!want || want === cur) return d.resolve().promise();
            A.confirm('Skal titlen være «' + want + '»?\n\nNu er den «' + cur + '».', 'Ja, skift titlen', false, 'Behold titlen')
                .done(function () { f.title.value = want; d.resolve(); })
                .fail(function (why) { if (why === 'no') d.resolve(); else d.reject(); });   // Escape: tilbage til formularen
            return d.promise();
        }
        function save() {
            A.api('update_poll', base({
                title: f.title.value, description: f.description.value, location: f.location.value, author_name: f.author_name.value,
                allow_maybe: pm ? p.allow_maybe : f.allow_maybe.checked, hide_results: f.hide_results.checked,
                limit_per_option: pm ? (p.limit_per_option || '') : (f.use_limit.checked ? f.limit_per_option.value : ''),
                deadline: pm ? p.deadline : f.deadline.value, assign_date: pm ? p.assign_date : f.assign_date.value,
                category_id: f.category_id ? f.category_id.value : undefined,
                options: dates && dates.changed() ? dates.payload() : undefined
            })).done(function (r) {
                $m.close();
                if (r.conflicts && r.conflicts.length) {
                    A.toast('Gemt – men overlapper med «' + r.conflicts[0].title + '»' + (r.conflicts.length > 1 ? ' m.fl.' : ''), 'error');
                } else {
                    A.toast('Gemt', 'success');
                }
                load();
            });
        }
    }

    /** Dato og tidsrum for hver af afstemningens datoer i "Rediger afstemning" */
    function dateEditor($m, f) {
        var p = data.poll, fixed = p.kind === 'fixed', $box = $m.find('.edit-date-rows');
        var row = function (o) { return { id: o.id, date: o.date, start: o.start || '', end: o.end || '', all_day: !o.start, category: o.category }; };
        var orig = data.options.map(row), rows = data.options.map(row), lastCat = catById(p.category_id);

        function cat(r) { return f.category_id ? catById(+f.category_id.value) : catById(r.category); }
        function categoryChanged() { return !!f.category_id && +f.category_id.value !== p.category_id; }
        function origOf(r) { return orig.filter(function (o) { return o.id === r.id; })[0]; }
        function moved(r) { var o = origOf(r); return !o || o.date !== r.date; }
        function rowChanged(r) { var o = origOf(r); return !o || o.date !== r.date || o.start !== r.start || o.end !== r.end || o.all_day !== r.all_day; }
        function gap() { var c = fixed ? cat() : null; return c && c.gap_days && rows.length === c.sessions ? c.gap_days : 0; }
        function applyGap() {
            var g = gap();
            if (!g || !rows[0].date) return;
            rows.forEach(function (r, i) {
                if (!i) return;
                var d = A.parseDate(rows[0].date); d.setDate(d.getDate() + i * g); r.date = A.ymd(d);
            });
        }
        function rowError(r, i) {
            if (!r.date) return 'Vælg en dato.';
            if (moved(r) && r.date < A.ymd(new Date())) return 'Datoen er overstået.';
            if (fixed && p.schedule && moved(r) && (r.date < p.schedule.start || r.date > p.schedule.end)) return 'Datoen ligger uden for vagtplanen ' + p.schedule.name + '.';
            if (fixed && p.schedule && moved(r) && r.date < p.schedule.assign_date) return 'Vagterne tildeles først ' + A.fmtDate(p.schedule.assign_date, true) + '.';
            if (fixed && rows.some(function (o, j) { return j !== i && o.date === r.date; })) return 'Gangene skal ligge på forskellige datoer.';
            return rowChanged(r) || categoryChanged() ? A.courseTimeError(cat(r), r.start, r.end, r.all_day) : '';
        }
        function render() {
            var g = gap(), c = fixed ? cat() : null;
            $box.html((g ? '<p class="muted small">' + esc(c.name) + ' holdes ' + esc(A.gapText(c.gap, c.gap_unit)) + ' – ret datoen for 1. gang, så følger de næste med.</p>' : '') +
                rows.map(function (r, i) {
                    var k = cat(r);
                    return '<div class="edit-date" data-i="' + i + '">' + (fixed && rows.length > 1 ? '<strong class="session-no">Gang ' + (i + 1) + '</strong>' : '') +
                        '<div class="field-row"><label class="field"><span>Dato</span><input type="date" class="ed-date" value="' + esc(r.date) + '"' + (g && i ? ' readonly tabindex="-1"' : '') + '></label>' +
                        '<label class="field"><span>Fra</span><input type="time" class="ed-start" value="' + esc(r.start) + '"' + (r.all_day && !(k && k.start) ? ' disabled' : '') + '></label>' +
                        '<label class="field"><span>Til</span><input type="time" class="ed-end" value="' + esc(r.end) + '"' + (r.all_day && !(k && k.start) ? ' disabled' : '') + '></label></div>' +
                        (k && k.start ? '' : '<label class="check"><input type="checkbox" class="ed-allday"' + (r.all_day ? ' checked' : '') + '> Hele dagen</label>') +
                        '<div class="ed-error field-error">' + esc(rowError(r, i)) + '</div></div>';
                }).join(''));
        }
        function errors() { $box.find('.edit-date').each(function (i) { $(this).find('.ed-error').text(rowError(rows[i], i)); }); }

        $box.on('input change', '.ed-date, .ed-start, .ed-end', function () {
            var $r = $(this).closest('.edit-date'), i = $r.data('i'), r = rows[i];
            r.date = $r.find('.ed-date').val(); r.start = $r.find('.ed-start').val(); r.end = $r.find('.ed-end').val();
            if (r.start || r.end) r.all_day = false;
            if (!i) { applyGap(); $box.find('.edit-date').each(function (j) { if (j) $(this).find('.ed-date').val(rows[j].date); }); }
            errors();
        }).on('change', '.ed-allday', function () {
            var r = rows[$(this).closest('.edit-date').data('i')];
            r.all_day = this.checked;
            if (r.all_day) r.start = r.end = '';
            render();
        });
        $(f).on('change', '[name=category_id]', function () {
            var c = cat();
            // Et fast kursus har én dato pr. gang
            if (fixed) {
                var n = categoryChanged() ? Math.max(1, c.sessions || 1) : orig.length;
                rows = rows.slice(0, n);
                while (rows.length < n) {
                    var back = orig[rows.length];
                    rows.push(back ? $.extend({}, back) : { id: 0, date: '', start: '', end: '', all_day: true, category: c.id });
                }
            }
            // Standardtider følger den nye kategori; egne tider bevares
            rows.forEach(function (r) {
                if (r.all_day || (lastCat && r.start === (lastCat.start || '') && r.end === (lastCat.end || ''))) {
                    r.start = c.start || ''; r.end = c.end || ''; r.all_day = !c.start;
                }
            });
            lastCat = c;
            applyGap();
            render();
        });
        render();
        return {
            categoryChanged: categoryChanged,
            changed: function () { return categoryChanged() || rows.length !== orig.length || rows.some(rowChanged); },
            titleChanged: function () { return categoryChanged() || rows.length !== orig.length || rows.some(moved); },
            title: function () {
                var names = {};
                rows.forEach(function (r) { var c = cat(r); names[c ? c.name : ''] = 1; });
                names = Object.keys(names);
                return names.length === 1 && names[0] ? A.courseTitle(names[0], rows.map(function (r) { return r.date; })) : '';
            },
            error: function () {
                var msg = '';
                rows.some(function (r, i) { var e = rowError(r, i); if (e) msg = (rows.length > 1 ? (fixed ? 'Gang ' : 'Dato ') + (i + 1) + ': ' : '') + e; return !!e; });
                errors();
                return msg;
            },
            payload: function () { return rows.map(function (r) { return { id: r.id, date: r.date, start: r.start, end: r.end, all_day: r.all_day }; }); }
        };
    }

    /** Vælger til kursus (K1, Ny i klatring, …). Med optionId bruges den til at ændre en eksisterende dato. */
    function catSelect(name, current, optionId, required) {
        var cats = data.categories || [];
        return '<select' + (name ? ' name="' + name + '"' : '') +
            (optionId ? ' class="option-cat" data-id="' + optionId + '" aria-label="Kursus"' : '') + '>' +
            (required ? '' : '<option value="">Intet kursus</option>') +
            cats.map(function (c) {
                return '<option value="' + c.id + '"' + (String(c.id) === String(current) ? ' selected' : '') + '>' + esc(c.name) + '</option>';
            }).join('') + '</select>';
    }

    /** "Uden tidspunkt: Ny i klatring 18:00–21:00, K1 17:00–21:00, øvrige hele dagen." */
    function catById(id) {
        return (data.categories || []).filter(function (c) { return c.id === id; })[0] || null;
    }

    function pollCat() { return catById(data.poll.category_id); }

    function defaultTimesHint() {
        var parts = (data.categories || []).filter(function (c) { return c.start; })
            .map(function (c) { return esc(c.name) + ' ' + esc(c.start) + '–' + esc(c.end); });
        return parts.length ? 'Uden tidspunkt: ' + parts.join(', ') + ', øvrige hele dagen.' : '';
    }

    function openOptionsModal() {
        var isDate = data.poll.type === 'date';
        var perOption = isDate && !data.poll.kind;   // gamle afstemninger: kursus pr. dato
        var $m = A.modal('Muligheder', '<ul class="option-admin-list"></ul>' +
            '<form class="add-option-form"><h3>Tilføj mulighed</h3>' +
            (isDate
                ? '<div class="field-row add-date-row"><label class="field"><span>Dato</span><input type="date" name="date" required></label>' +
                  '<label class="field"><span>Fra</span><input type="time" name="start"></label>' +
                  '<label class="field"><span>Til</span><input type="time" name="end"></label>' +
                  (!perOption && pollCat() && !pollCat().start ? '<label class="check add-allday"><input type="checkbox" name="all_day" checked> Hele dagen</label>' : '') +
                  (perOption ? '<label class="field"><span>Kursus</span>' + catSelect('category', '') + '</label>' : '') + '</div>'
                : '<label class="field"><span>Tekst</span><input type="text" name="label" maxlength="200" required></label>') +
            (perOption ? '<p class="muted small">' + defaultTimesHint() + '</p>' : '') +
            (isDate && !perOption ? '<p class="muted small">Datoen får afstemningens kategori (' + esc(data.poll.category_label) + ')' +
                (pollCat() && pollCat().start ? ' og skal have et tidsrum (standard ' + esc(pollCat().start) + '–' + esc(pollCat().end) + ')' : ' – vælg et tidsrum eller hele dagen') +
                (pollCat() && pollCat().min_hours ? '. Den skal vare mindst ' + esc(A.hoursText(pollCat().min_hours)) : '') + '.</p>' : '') +
            '<div class="form-actions"><button type="submit" class="btn btn-primary">Tilføj</button></div></form>');

        var af = $m.find('.add-option-form')[0];
        if (isDate && !perOption && pollCat()) {
            if (pollCat().start) { af.start.value = pollCat().start; af.end.value = pollCat().end; }
            var syncAllDay = function () {
                if (!af.all_day) return;
                $(af.start).add(af.end).prop('disabled', af.all_day.checked);
                if (af.all_day.checked) { af.start.value = ''; af.end.value = ''; }
            };
            $(af).on('change', '[name=all_day]', syncAllDay); syncAllDay();
        }
        function list() {
            $m.find('.option-admin-list').html(data.options.map(function (o) {
                var label = isDate ? A.fmtDate(o.date, true) + (o.start ? ', ' + A.fmtTime(o) : '') : o.label;
                return '<li><span>' + esc(label) + '</span>' +
                    (perOption ? ' ' + catSelect('', o.category || '', o.id) : '') +
                    (data.results_hidden ? '' : ' <span class="muted small">' + o.yes + ' ja</span>') +
                    ' <button type="button" class="icon-btn del-option" data-id="' + o.id + '" aria-label="Slet">🗑</button></li>';
            }).join(''));
        }
        list();
        $m.on('change', '.option-cat', function () {
            A.api('update_option', base({ option_id: $(this).data('id'), category: $(this).val() }))
                .done(function () { A.toast('Holdet er ændret', 'success'); load(); });
        });
        $m.on('click', '.del-option', function () {
            var id = $(this).data('id');
            A.confirm('Slet muligheden?\n\nSvar på den forsvinder også.', 'Slet', true).done(function () {
                A.api('delete_option', base({ option_id: id })).done(function () { load().done(list); });
            });
        });
        $m.on('submit', '.add-option-form', function (e) {
            e.preventDefault();
            var f = this;
            var opt = isDate ? { date: f.date.value, start: f.start.value, end: f.end.value, all_day: !!(f.all_day && f.all_day.checked), category: f.category ? f.category.value : '' } : { label: f.label.value };
            if (isDate ? !opt.date : !$.trim(opt.label)) { A.toast('Udfyld feltet', 'error'); return; }
            var err = isDate && !perOption ? A.courseTimeError(pollCat(), opt.start, opt.end, opt.all_day) : '';
            if (err) { A.toast(err, 'error'); return; }
            A.api('add_options', base({ options: [opt] })).done(function (r) {
                if (!isDate) f.label.value = '';
                if (r.conflicts && r.conflicts.length) {
                    A.toast('Tilføjet – men overlapper med «' + r.conflicts[0].title + '»' + (r.conflicts.length > 1 ? ' m.fl.' : ''), 'error');
                } else {
                    A.toast('Tilføjet', 'success');
                }
                load().done(list);
            });
        });
    }

    /* Hent nye svar når fanen får fokus igen (hvis man ikke er midt i at redigere) */
    $(window).on('focus', function () {
        var busy = editing && (data.own || Object.keys(editing.votes).length);
        if (data && !busy && !$('.modal-backdrop').length) load();
    });

    load();
});
