/* Vagtplaner – koordinatorer og administratorer */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#schedules-app'), $form = $('#schedule-add');
    var data = null;

    function load() {
        return A.api('schedules_list', {}).done(function (d) { data = d; render(); });
    }

    function period() {
        var f = $form[0], type = f.period_type.value;
        return { period_type: type, year: +f.year.value, period: +(type === 'month' ? f.month.value : f.half.value) };
    }

    function previewName() {
        var p = period();
        return p.period_type === 'month' ? A.MONTHS_LONG[p.period - 1].replace(/^./, function (c) { return c.toUpperCase(); }) + ' ' + p.year
            : p.period + '. halvår ' + p.year;
    }

    /* Foreslå frister: svarfrist 3 uger før perioden starter kl. 12 (dog tidligst om en uge), tildeling dagen efter */
    var touched = false;
    function suggestDeadlines() {
        if (touched) return;
        var p = period(), start = new Date(p.year, p.period_type === 'month' ? p.period - 1 : (p.period - 1) * 6, 1);
        var d = new Date(start); d.setDate(d.getDate() - 21);
        var min = new Date(); min.setDate(min.getDate() + 7);
        if (d < min) d = min;
        var f = $form[0], a = new Date(d); a.setDate(a.getDate() + 1);
        f.deadline.value = A.ymd(d) + 'T12:00';
        f.assign_date.value = A.ymd(a);
    }
    $form.on('input change', '[name=deadline], [name=assign_date]', function () { touched = true; });

    function syncForm() {
        var half = $form[0].period_type.value === 'half';
        $form.find('.period-month').toggleClass('hidden', half);
        $form.find('.period-half').toggleClass('hidden', !half);
        $('#schedule-name-preview').html('Navn: <strong>' + esc(previewName()) + '</strong>');
        suggestDeadlines();
    }
    $form.on('change', 'select', syncForm);
    syncForm();

    $form.on('submit', function (e) {
        e.preventDefault();
        A.api('schedule_create', $.extend(period(), { deadline: this.deadline.value, assign_date: this.assign_date.value }))
            .done(function (r) { A.toast('Vagtplanen ' + r.name + ' er oprettet', 'success'); touched = false; suggestDeadlines(); load(); });
    });

    function time(c) { return c.start ? c.start + (c.end ? '–' + c.end : '') : 'Hele dagen'; }

    function render() {
        if (!data.schedules.length) {
            $app.html('<section class="card"><p class="muted">Der er ingen vagtplaner endnu.</p></section>');
            return;
        }
        $app.html(data.schedules.map(function (s) {
            var drafts = s.courses.filter(function (c) { return !c.published; }).map(function (c) { return c.poll_id; })
                .filter(function (id, i, a) { return a.indexOf(id) === i; }).length;
            var h = '<section class="card schedule' + (s.past ? ' is-past' : '') + '" data-id="' + s.id + '">' +
                '<div class="schedule-head"><div><h2>' + esc(s.name) + (s.past ? ' <span class="badge badge-muted">Afsluttet</span>' : '') + '</h2>' +
                '<div class="muted small">' + esc(A.fmtDate(s.start, true)) + ' – ' + esc(A.fmtDate(s.end, true)) +
                (s.created_by ? ' · oprettet af ' + esc(s.created_by) : '') +
                (s.published_at ? ' · <span class="published">📣 meldt færdig ' + esc(A.fmtDateTime(s.published_at)) + (s.published_by ? ' af ' + esc(s.published_by) : '') + '</span>' : '') +
                (drafts ? ' · <span class="badge badge-draft">' + drafts + (drafts === 1 ? ' kladde' : ' kladder') + '</span>' : '') + '</div>' +
                '<div class="small schedule-deadlines">' + (s.deadline
                    ? '<span class="' + (s.deadline_passed ? 'muted' : '') + '">⏰ Svarfrist ' + esc(A.fmtDateTime(s.deadline)) + (s.deadline_passed ? ' (overskredet)' : '') + '</span> · ' +
                      '<span>📋 Vagter tildeles ' + esc(A.fmtDate(s.assign_date, true)) + '</span> · <span>🙋 ' + s.people + (s.people === 1 ? ' person' : ' personer') + ' har prioriteret</span>'
                    : '<span class="warn">⚠ Vagtplanen mangler svarfrist og tildelingsdato</span>') + '</div></div>' +
                '<div class="actions">' +
                (!s.past ? '<button type="button" class="btn btn-small schedule-deadlines-edit">⏰ Frister</button>' : '') +
                (s.courses.length && !s.past ? '<button type="button" class="btn btn-small' + (s.deadline_passed ? ' btn-primary' : '') + ' schedule-allocate">🎯 Fordel vagter</button>' : '') +
                (drafts ? '<button type="button" class="btn btn-small btn-primary schedule-publish">📣 Meld ' + (s.published_at ? drafts + ' nye ' : '') + 'færdig</button>' : '') +
                (!s.past && s.deadline && !s.deadline_passed ? '<a class="btn btn-small btn-primary" href="new?kind=fixed&schedule=' + s.id + '">+ Fast kursus</a>' : '') +
                (!s.courses.length ? '<button type="button" class="btn btn-small btn-danger schedule-delete">Slet</button>' : '') +
                '</div></div>';
            if (!s.courses.length) {
                h += '<p class="muted">Ingen kurser tilknyttet endnu.</p>';
            } else {
                h += '<div class="table-scroll"><table class="list schedule-courses"><thead><tr><th>Dato</th><th>Tid</th><th>Kursus</th><th>Titel</th>' +
                    '<th>Prioriteret</th><th>Tildelt</th></tr></thead><tbody>' +
                    s.courses.map(function (c) {
                        return '<tr><td>' + esc(A.fmtDate(c.date, true)) + '</td><td>' + esc(time(c)) + '</td>' +
                            '<td>' + (c.category ? '<span class="cat-pill cat-' + esc(c.color) + '">' + esc(c.category) + '</span>' : '') + '</td>' +
                            '<td><a href="poll?id=' + encodeURIComponent(c.poll_id) + '">' + esc(c.title) + '</a>' + (c.sessions > 1 ? ' <span class="badge badge-muted">gang ' + c.session + '/' + c.sessions + '</span>' : '') + (c.closed ? ' <span class="badge badge-muted">Lukket</span>' : '') + (!c.published ? ' <span class="badge badge-draft">Kladde</span>' : '') + '</td>' +
                            '<td title="Antal der har prioriteret kurset – heraf som 1. prioritet (primær)">' + c.prio + (c.prio1 ? ' <span class="muted small">(' + c.prio1 + ' primær)</span>' : '') + '</td>' +
                            '<td>' + c.assigned + (c.wanted != null ? '<span class="muted">/' + c.wanted + '</span>' : '') + (c.cancellations ? ' <span class="badge badge-cancelled">' + c.cancellations + ' afbud</span>' : '') + (c.pending ? ' <span class="badge badge-pending">' + c.pending + ' venter</span>' : '') + '</td></tr>';
                    }).join('') + '</tbody></table></div>';
            }
            return h + '</section>';
        }).join(''));
    }

    $app.on('click', '.schedule-publish', function () {
        var s = data.schedules.filter(function (x) { return x.id === +$(this).closest('.schedule').data('id'); }.bind(this))[0];
        A.confirm('Meld vagtplanen ' + s.name + ' færdig?\n\nKladderne bliver synlige, og alle med de krævede instruktørniveauer får én samlet mail.', 'Meld færdig').done(function () {
            A.api('schedule_publish', { schedule_id: s.id }).done(function (r) {
                A.toast(r.published + (r.published === 1 ? ' afstemning' : ' afstemninger') + ' meldt færdig – ' + r.mailed + (r.mailed === 1 ? ' bruger har' : ' brugere har') + ' fået mail', 'success');
                load();
            });
        });
    });

    function scheduleOf(el) { var id = +$(el).closest('.schedule').data('id'); return data.schedules.filter(function (x) { return x.id === id; })[0]; }

    /* Frister: gælder alle vagtplanens kurser */
    $app.on('click', '.schedule-deadlines-edit', function () {
        var s = scheduleOf(this);
        var $m = A.modal('Frister – ' + s.name, '<form class="stack">' +
            '<p class="muted small">Fristerne gælder alle kurser i vagtplanen. Instruktørerne kan prioritere kurserne indtil svarfristen; derefter kan vagterne fordeles.</p>' +
            '<div class="field-row"><label class="field"><span>Svarfrist</span><input type="datetime-local" name="deadline" required value="' + esc(s.deadline || '') + '"></label>' +
            '<label class="field"><span>Vagter tildeles</span><input type="date" name="assign_date" required value="' + esc(s.assign_date || '') + '"></label></div>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
        $m.find('form').on('submit', function (e) {
            e.preventDefault();
            A.api('schedule_deadlines_set', { schedule_id: s.id, deadline: this.deadline.value, assign_date: this.assign_date.value })
                .done(function () { $m.close(); A.toast('Fristerne er gemt for alle kurser i ' + s.name, 'success'); load(); });
        });
    });

    /* Fordel vagter efter prioritet */
    function prioBadge(p) { return p ? '<span class="prio-badge' + (p === 1 ? ' p1' : '') + '" title="' + p + '. prioritet">' + p + '</span>' : ''; }
    function monthName(ym) { var p = ym.split('-'); return A.MONTHS_LONG[+p[1] - 1]; }

    function allocationHtml(s, r) {
        var S = r.summary;
        var h = '<div class="alloc-summary">' +
            '<div><strong>' + S.primary_got + '/' + S.primary_wanted + '</strong>får deres primære kursus</div>' +
            '<div><strong>' + S.proposed + '</strong>nye vagter fordeles</div>' +
            '<div><strong class="' + (S.missing ? 'warn' : '') + '">' + S.missing + '</strong>pladser står ubesat</div>' +
            '<div><strong class="' + (S.extra ? 'warn' : '') + '">' + S.extra + '</strong>undtagelser (2+ vagter i en måned)</div></div>';
        if (S.without_shift.length) h += '<p class="small"><strong>Uden vagt:</strong> ' + esc(S.without_shift.join(', ')) + '</p>';
        if (S.no_primary.length) h += '<p class="small"><strong>Får ikke deres primære kursus:</strong> ' + esc(S.no_primary.join(', ')) + '</p>';
        h += '<div class="table-scroll"><table class="list alloc-table"><thead><tr><th>Dato</th><th>Kursus</th><th>Bemanding</th><th>Fordeling</th></tr></thead><tbody>' +
            r.units.map(function (u) {
                var o = u.options[0];
                var names = u.existing.map(function (p) {
                    return '<span class="alloc-name" title="Allerede tildelt">' + esc(p.name) + (p.trainee ? ' <span class="badge badge-trainee">føl</span>' : '') + ' ' + prioBadge(p.priority) + '</span>';
                }).concat(u.proposed.map(function (p) {
                    return '<span class="alloc-name is-new' + (p.why === 'extra' ? ' is-extra' : '') + '"' +
                        (p.why === 'extra' ? ' title="Undtagelse: har allerede en vagt i ' + esc(p.extra_months.map(monthName).join(', ')) + '"' : '') + '>+ ' + esc(p.name) +
                        (p.trainee ? ' <span class="badge badge-trainee">føl</span>' : '') + ' ' + prioBadge(p.priority) + (p.why === 'extra' ? ' ⚠' : '') + '</span>';
                }));
                return '<tr><td class="small">' + esc(A.fmtDate(o.date, true)) + (o.start ? '<br>' + esc(A.fmtTime(o)) : '') + (u.sessions > 1 ? '<br><span class="muted">' + u.sessions + ' gange</span>' : '') + '</td>' +
                    '<td><a href="poll?id=' + encodeURIComponent(u.poll_id) + '">' + esc(u.title) + '</a>' + (u.category ? ' <span class="cat-pill cat-' + esc(u.color) + '">' + esc(u.category) + '</span>' : '') +
                    '<div class="muted small">' + u.candidates + (u.candidates === 1 ? ' har prioriteret' : ' har prioriteret') + '</div></td>' +
                    '<td>' + (u.existing.length + u.proposed.length) + '/' + u.wanted + (u.missing ? ' <span class="badge badge-warn">mangler ' + u.missing + '</span>' : ' <span class="badge badge-ok">fuld</span>') +
                    (u.no_instructor ? '<div class="warn small">Kun føl – ingen instruktør</div>' : '') + '</td>' +
                    '<td>' + (names.join('') || '<span class="muted">Ingen</span>') + '</td></tr>';
            }).join('') + '</tbody></table></div>' +
            '<p class="muted small"><strong>+ Navn</strong> = ny vagt, tallet er personens prioritet. ⚠ = undtagelse fra hovedreglen om højst én vagt pr. måned (kun hvis vagten ellers står ubesat). ' +
            'Eksisterende tildelinger bevares. Du kan rette enkelte vagter bagefter på kursets side.</p>';
        return h;
    }

    $app.on('click', '.schedule-allocate', function () {
        var s = scheduleOf(this), extra = true;
        var $m = A.modal('Fordel vagter – ' + s.name, '<div class="alloc"><div class="loading">Beregner…</div></div>');
        $m.find('.modal').addClass('modal-wide');
        function preview() {
            A.api('schedule_allocate', { schedule_id: s.id, allow_extra: extra }).done(function (r) {
                $m.find('.alloc').html(
                    (r.deadline_passed ? '' : '<p class="alert">Svarfristen er ikke overskredet endnu, så dette er kun et foreløbigt forslag. Vagterne kan fordeles efter ' + esc(A.fmtDateTime(s.deadline)) + '.</p>') +
                    allocationHtml(s, r) +
                    '<label class="check"><input type="checkbox" name="allow_extra"' + (extra ? ' checked' : '') + '> Giv en 2. vagt i en måned, hvis en vagt ellers står ubesat</label>' +
                    '<div class="form-actions"><button type="button" class="btn modal-close">Luk</button>' +
                    '<button type="button" class="btn btn-primary alloc-apply"' + (r.deadline_passed && r.summary.proposed ? '' : ' disabled') + '>Gem fordelingen og send mails</button></div>');
            });
        }
        $m.on('change', '[name=allow_extra]', function () { extra = this.checked; preview(); });
        $m.on('click', '.alloc-apply', function () {
            var $btn = $(this);
            A.confirm('Gem fordelingen?\n\nAlle får en mail med deres nye vagter.', 'Gem og send mails').done(function () {
                $btn.prop('disabled', true);
                A.api('schedule_allocate', { schedule_id: s.id, allow_extra: extra, apply: true }).done(function (r) {
                    $m.close();
                    A.toast(r.summary.proposed + (r.summary.proposed === 1 ? ' vagt er fordelt' : ' vagter er fordelt') + ' – ' + r.mailed + (r.mailed === 1 ? ' person har' : ' personer har') + ' fået mail', 'success');
                    load();
                });
            });
        });
        preview();
    });

    $app.on('click', '.schedule-delete', function () {
        var s = data.schedules.filter(function (x) { return x.id === +$(this).closest('.schedule').data('id'); }.bind(this))[0];
        A.confirm('Slet vagtplanen ' + s.name + '?', 'Slet', true).done(function () {
            A.api('schedule_delete', { schedule_id: s.id }).done(function () { A.toast('Vagtplanen er slettet', 'success'); load(); });
        });
    });

    load();
});
