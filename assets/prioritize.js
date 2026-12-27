/* Prioritér kurserne i en vagtplan: 1 = primær, 2, 3 … */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#prioritize-app');
    var sid = +$app.data('schedule');
    var data = null, order = [], dirty = false;

    function load() {
        A.api('schedule_priorities_get', { schedule_id: sid }).done(function (d) {
            data = d;
            order = d.courses.filter(function (c) { return c.priority != null; })
                .sort(function (a, b) { return a.priority - b.priority; }).map(function (c) { return c.poll_id; });
            dirty = false;
            render();
        }).fail(function (msg, status) {
            if (status === 404 || status === 422) $app.html('<section class="card empty-state"><h1>Vagtplanen findes ikke</h1><a class="btn btn-primary" href="./">Til forsiden</a></section>');
        });
    }

    function course(id) { return data.courses.filter(function (c) { return c.poll_id === id; })[0]; }
    function month(d) { var x = A.parseDate(d); return A.MONTHS_LONG[x.getMonth()] + ' ' + x.getFullYear(); }

    function datesHtml(c) {
        return '<ul class="prio-dates">' + c.dates.map(function (d, i) {
            return '<li>' + (c.dates.length > 1 ? '<span class="muted">Gang ' + (i + 1) + ':</span> ' : '') + esc(A.fmtDate(d.date, true)) +
                (d.start ? ', ' + esc(A.fmtTime(d)) : ', hele dagen') + '</li>';
        }).join('') + '</ul>';
    }

    function courseHtml(c, rank, locked) {
        var n = order.length;
        return '<li class="prio-item' + (rank === 1 ? ' is-primary' : '') + '" data-id="' + esc(c.poll_id) + '">' +
            (rank ? '<span class="prio-rank" title="' + (rank === 1 ? 'Primær (1. prioritet)' : rank + '. prioritet') + '">' + rank + '</span>' : '') +
            '<div class="prio-body"><div class="prio-title"><a href="poll?id=' + encodeURIComponent(c.poll_id) + '">' + esc(c.title) + '</a>' +
            (c.category ? ' <span class="cat-pill cat-' + esc(c.color) + '">' + esc(c.category) + '</span>' : '') +
            (rank === 1 ? ' <span class="badge badge-ok">Primær</span>' : '') +
            (c.assigned ? ' <span class="badge badge-ok">📌 Du er tildelt</span>' : '') + '</div>' +
            (c.sessions > 1 ? '<div class="muted small">' + c.sessions + ' gange' + (c.same_instructor ? ' – samme instruktør på alle gange' : '') + '</div>' : '') +
            datesHtml(c) + (c.location ? '<div class="muted small">📍 ' + esc(c.location) + '</div>' : '') + '</div>' +
            (locked ? '' : '<div class="prio-tools">' + (rank
                ? '<button type="button" class="btn btn-tiny prio-up" aria-label="Højere prioritet" title="Højere prioritet"' + (rank === 1 ? ' disabled' : '') + '>↑</button>' +
                  '<button type="button" class="btn btn-tiny prio-down" aria-label="Lavere prioritet" title="Lavere prioritet"' + (rank === n ? ' disabled' : '') + '>↓</button>' +
                  '<button type="button" class="btn btn-tiny prio-remove" aria-label="Fjern" title="Kan ikke alligevel">✕</button>'
                : '<button type="button" class="btn btn-small prio-add">+ Kan tage</button>') + '</div>') +
            '</li>';
    }

    function render() {
        var s = data.schedule, locked = s.deadline_passed;
        var rest = data.courses.filter(function (c) { return order.indexOf(c.poll_id) < 0; });
        var h = '<section class="card"><h1>Prioritér vagter – ' + esc(s.name) + '</h1>' +
            '<div class="poll-facts"><span>🗂 ' + esc(A.fmtDate(s.start, true)) + ' – ' + esc(A.fmtDate(s.end, true)) + '</span>' +
            (s.deadline ? '<span class="' + (locked ? 'warn' : '') + '">⏰ Svarfrist ' + esc(A.fmtDateTime(s.deadline)) + (locked ? ' (overskredet)' : '') + '</span>' : '') +
            (s.assign_date ? '<span>📋 Vagter tildeles ' + esc(A.fmtDate(s.assign_date, true)) + '</span>' : '') + '</div>' +
            (locked ? '<p class="alert">Svarfristen er overskredet, så prioriteterne kan ikke længere ændres.</p>'
                : '<p>Vælg de kurser, du kan tage, og sæt dem i rækkefølge. <strong>1 er dit førstevalg (primær)</strong>, 2 dit næste osv. Kurser, du ikke vælger, regnes som "kan ikke".</p>' +
                  '<p class="muted small">Vagterne fordeles efter prioritet, så flest muligt får deres førstevalg, og alle får én vagt, før nogen får to. Som hovedregel får man højst én vagt pr. kalendermåned' +
                  (data.me.trainee ? '. Som føl tildeles du kun sammen med en instruktør' : '') + '.</p>') +
            '</section>';
        h += '<section class="card"><h2>Mine prioriteter <span class="muted">(' + order.length + ')</span></h2>' +
            (order.length ? '<ol class="prio-list mine">' + order.map(function (id, i) { return courseHtml(course(id), i + 1, locked); }).join('') + '</ol>'
                : '<p class="muted">' + (locked ? 'Du prioriterede ingen kurser.' : 'Du har ikke valgt nogen kurser endnu. Tryk <strong>+ Kan tage</strong> ved de kurser, du kan tage.') + '</p>');
        if (!locked) {
            h += '<div class="table-actions prio-save-bar"><span class="muted small prio-state">' + (dirty ? 'Du har ændringer, der ikke er gemt.' : (order.length ? 'Gemt.' : '')) + '</span>' +
                '<button type="button" class="btn btn-primary prio-save"' + (dirty ? '' : ' disabled') + '>Gem prioriteter</button></div>';
        }
        h += '</section>';
        if (rest.length) {
            var last = '';
            h += '<section class="card"><h2>' + (locked ? 'Øvrige kurser' : 'Kurser du kan vælge') + ' <span class="muted">(' + rest.length + ')</span></h2><ul class="prio-list rest">';
            rest.forEach(function (c) {
                var m = c.dates.length ? month(c.dates[0].date) : '';
                if (m !== last) { h += '<li class="prio-month">' + esc(m.replace(/^./, function (x) { return x.toUpperCase(); })) + '</li>'; last = m; }
                h += courseHtml(c, 0, locked);
            });
            h += '</ul></section>';
        } else if (!data.courses.length) {
            h += '<section class="card"><p class="muted">Der er ingen kurser i vagtplanen, som du kan tage.</p></section>';
        }
        $app.html(h);
    }

    function change(fn) { fn(); dirty = true; render(); }
    function idOf(el) { return String($(el).closest('.prio-item').data('id')); }

    $app.on('click', '.prio-add', function () { var id = idOf(this); change(function () { order.push(id); }); });
    $app.on('click', '.prio-remove', function () { var id = idOf(this); change(function () { order.splice(order.indexOf(id), 1); }); });
    $app.on('click', '.prio-up, .prio-down', function () {
        var id = idOf(this), i = order.indexOf(id), j = i + ($(this).hasClass('prio-up') ? -1 : 1);
        if (j < 0 || j >= order.length) return;
        change(function () { order[i] = order[j]; order[j] = id; });
        $app.find('.prio-item[data-id="' + id + '"] ' + ($(this).hasClass('prio-up') ? '.prio-up' : '.prio-down')).trigger('focus');
    });
    $app.on('click', '.prio-save', function () {
        var $b = $(this).prop('disabled', true);
        A.api('schedule_priorities_save', { schedule_id: sid, poll_ids: order })
            .done(function () { A.toast('Dine prioriteter er gemt', 'success'); load(); })
            .fail(function () { $b.prop('disabled', false); });
    });
    $(window).on('beforeunload', function () { if (dirty) return 'Dine prioriteter er ikke gemt.'; });

    load();
});
