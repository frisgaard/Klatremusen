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

    function syncForm() {
        var half = $form[0].period_type.value === 'half';
        $form.find('.period-month').toggleClass('hidden', half);
        $form.find('.period-half').toggleClass('hidden', !half);
        $('#schedule-name-preview').html('Navn: <strong>' + esc(previewName()) + '</strong>');
    }
    $form.on('change', 'select', syncForm);
    syncForm();

    $form.on('submit', function (e) {
        e.preventDefault();
        A.api('schedule_create', period()).done(function (r) { A.toast('Vagtplanen ' + r.name + ' er oprettet', 'success'); load(); });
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
                (drafts ? ' · <span class="badge badge-draft">' + drafts + (drafts === 1 ? ' kladde' : ' kladder') + '</span>' : '') + '</div></div>' +
                '<div class="actions">' +
                (drafts ? '<button type="button" class="btn btn-small btn-primary schedule-publish">📣 Meld ' + (s.published_at ? drafts + ' nye ' : '') + 'færdig</button>' : '') +
                (!s.past ? '<a class="btn btn-small btn-primary" href="new.php?kind=fixed&schedule=' + s.id + '">+ Fast kursus</a>' : '') +
                (!s.courses.length ? '<button type="button" class="btn btn-small btn-danger schedule-delete">Slet</button>' : '') +
                '</div></div>';
            if (!s.courses.length) {
                h += '<p class="muted">Ingen kurser tilknyttet endnu.</p>';
            } else {
                h += '<div class="table-scroll"><table class="list schedule-courses"><thead><tr><th>Dato</th><th>Tid</th><th>Kursus</th><th>Titel</th>' +
                    '<th>Svar</th><th>Tildelt</th><th>Svarfrist</th><th>Tildeles</th></tr></thead><tbody>' +
                    s.courses.map(function (c) {
                        return '<tr><td>' + esc(A.fmtDate(c.date, true)) + '</td><td>' + esc(time(c)) + '</td>' +
                            '<td>' + (c.category ? '<span class="cat-pill cat-' + esc(c.color) + '">' + esc(c.category) + '</span>' : '') + '</td>' +
                            '<td><a href="poll.php?id=' + encodeURIComponent(c.poll_id) + '">' + esc(c.title) + '</a>' + (c.sessions > 1 ? ' <span class="badge badge-muted">gang ' + c.session + '/' + c.sessions + '</span>' : '') + (c.closed ? ' <span class="badge badge-muted">Lukket</span>' : '') + (!c.published ? ' <span class="badge badge-draft">Kladde</span>' : '') + '</td>' +
                            '<td>' + c.answers + '</td><td>' + c.assigned + (c.cancellations ? ' <span class="badge badge-cancelled">' + c.cancellations + ' afbud</span>' : '') + (c.pending ? ' <span class="badge badge-pending">' + c.pending + ' venter</span>' : '') + '</td>' +
                            '<td class="small">' + (c.deadline ? esc(A.fmtDateTime(c.deadline)) : '–') + '</td>' +
                            '<td class="small">' + (c.assign_date ? esc(A.fmtDate(c.assign_date)) : '–') + '</td></tr>';
                    }).join('') + '</tbody></table></div>';
            }
            return h + '</section>';
        }).join(''));
    }

    $app.on('click', '.schedule-publish', function () {
        var s = data.schedules.filter(function (x) { return x.id === +$(this).closest('.schedule').data('id'); }.bind(this))[0];
        if (confirm('Meld vagtplanen ' + s.name + ' færdig? Kladderne bliver synlige, og alle med de krævede instruktørniveauer får én samlet mail.')) {
            A.api('schedule_publish', { schedule_id: s.id }).done(function (r) {
                A.toast(r.published + (r.published === 1 ? ' afstemning' : ' afstemninger') + ' meldt færdig – ' + r.mailed + (r.mailed === 1 ? ' bruger har' : ' brugere har') + ' fået mail', 'success');
                load();
            });
        }
    });

    $app.on('click', '.schedule-delete', function () {
        var s = data.schedules.filter(function (x) { return x.id === +$(this).closest('.schedule').data('id'); }.bind(this))[0];
        if (confirm('Slet vagtplanen ' + s.name + '?')) {
            A.api('schedule_delete', { schedule_id: s.id }).done(function () { A.toast('Vagtplanen er slettet', 'success'); load(); });
        }
    });

    load();
});
