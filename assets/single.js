/* Enkeltkurser på vagtplansiden: find de bedste datoer og fordel vagterne */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#single-app'), loaded = false, courses = [];
    if (!$app.length) return;

    /* ---------- faner (adressen husker fanen: #enkeltkurser) ---------- */
    function show(name) {
        $('.page-tabs [role=tab]').each(function () {
            var on = $(this).data('tab') === name;
            $(this).attr('aria-selected', on ? 'true' : 'false').attr('tabindex', on ? 0 : -1).toggleClass('active', on);
            $('#' + $(this).attr('aria-controls')).prop('hidden', !on);
        });
        if (name === 'single' && !loaded) { loaded = true; load(); }
    }
    function fromHash() { show(location.hash.indexOf('#enkeltkurser') === 0 ? 'single' : 'plan'); }
    $('.page-tabs').on('click', '[role=tab]', function () {
        var name = $(this).data('tab');
        history.replaceState(null, '', name === 'single' ? '#enkeltkurser' : location.pathname + location.search);
        show(name);
    }).on('keydown', '[role=tab]', function (e) {
        if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
        $('.page-tabs [role=tab]').not(this).first().trigger('focus').trigger('click');
    });
    $(window).on('hashchange', fromHash);

    function load() { return A.api('single_list', {}).done(function (d) { courses = d.courses; render(); }); }

    function when(o) { return A.fmtDate(o.date, true) + (o.start ? ', ' + A.fmtTime(o) : ''); }
    function timesText(n) { return n + (n === 1 ? ' gang' : ' gange'); }

    function card(c) {
        var status = !c.published ? '<span class="badge badge-draft">Kladde</span>'
            : c.decided ? '<span class="badge badge-ok">Dato valgt</span>'
            : c.closed ? '<span class="badge badge-muted">Lukket uden dato</span>'
            : c.deadline_passed ? '<span class="badge badge-warn">Klar til fordeling</span>' : '<span class="badge">Afventer svar</span>';
        var ready = c.published && !c.closed && c.can_manage;
        return '<section class="card single" data-id="' + esc(c.id) + '"><div class="schedule-head"><div>' +
            '<h2><a href="poll?id=' + encodeURIComponent(c.id) + '">' + esc(c.title) + '</a> ' + status + '</h2>' +
            '<div class="small">' + (c.category ? '<span class="cat-pill cat-' + esc(c.color) + '">' + esc(c.category) + '</span> ' : '') +
            '<span>🔁 ' + timesText(c.sessions) + '</span> · <span>🙋 ' + c.answers + ' har svaret</span>' +
            (c.deadline ? ' · <span>⏰ Svarfrist ' + esc(A.fmtDateTime(c.deadline)) + (c.deadline_passed ? ' (overskredet)' : '') + '</span>' : '') +
            (c.owner ? ' · <span class="muted">' + esc(c.owner) + '</span>' : '') + '</div></div>' +
            (ready ? '<div class="actions"><button type="button" class="btn btn-small' + (c.deadline_passed ? ' btn-primary' : '') + ' single-allocate">🎯 Find bedste ' + (c.sessions > 1 ? 'datoer' : 'dato') + '</button></div>' : '') +
            '</div><p class="small"><strong>' + (c.decided ? (c.dates.length > 1 ? 'Datoer' : 'Dato') : 'Forslag') + ':</strong> ' + c.dates.map(function (d) { return esc(when(d)); }).join(' · ') + '</p>' +
            (c.assigned.length ? '<p class="small"><strong>Tildelt:</strong> ' + esc(c.assigned.join(', ')) + '</p>' : '') + '</section>';
    }

    function render() {
        $app.html(courses.length ? courses.map(card).join('') : '<section class="card"><p class="muted">Der er ingen kommende enkeltkurser.</p></section>');
    }

    /* ---------- forslag ---------- */
    function person(p, isNew) {
        var extra = p.why === 'extra';
        return '<span class="alloc-name' + (isNew ? ' is-new' : '') + (extra ? ' is-extra' : '') + '"' +
            (extra ? ' title="Undtagelse: har allerede en vagt i ' + esc(p.extra_months.map(function (m) { return A.MONTHS_LONG[+m.split('-')[1] - 1]; }).join(', ')) + '"' : '') + '>' +
            (isNew ? '+ ' : '') + esc(p.name) + (p.trainee ? ' <span class="badge badge-trainee">føl</span>' : '') +
            (p.priority ? ' <span class="prio-badge' + (p.priority === 1 ? ' p1' : '') + '" title="' + (p.priority === 1 ? 'Ja (primær)' : 'Hvis nødvendigt') + '">' + p.priority + '</span>' : '') +
            (extra ? ' ⚠' : '') + '</span>';
    }

    function suggestion(s, i, checked) {
        var S = s.summary;
        return '<label class="suggestion' + (checked ? ' is-chosen' : '') + '"><input type="radio" name="set" value="' + i + '"' + (checked ? ' checked' : '') + '>' +
            '<span class="suggestion-body"><span class="suggestion-head">' + (i === 0 ? '<span class="badge badge-ok">★ Bedst</span> ' : '') +
            (S.missing ? '<span class="badge badge-warn">mangler ' + S.missing + '</span>' : '<span class="badge badge-ok">fuldt bemandet</span>') +
            ' <span class="muted small">' + S.primary + ' får en dato, de har sagt ja til' + (S.extra ? ' · ' + S.extra + (S.extra === 1 ? ' undtagelse' : ' undtagelser') : '') + '</span></span>' +
            s.units.map(function (u) {
                return '<span class="suggestion-unit"><strong>' + u.options.map(function (o) { return esc(when(o)); }).join('<br>') + '</strong>' +
                    '<span class="muted small">' + u.yes + ' ja' + (u.maybe ? ' · ' + u.maybe + ' hvis nødvendigt' : '') + ' · ' + (u.existing.length + u.proposed.length) + '/' + u.wanted + ' bemandet</span>' +
                    '<span>' + (u.existing.map(function (p) { return person(p, false); }).concat(u.proposed.map(function (p) { return person(p, true); })).join('') || '<span class="muted">Ingen</span>') + '</span>' +
                    (u.no_instructor ? '<span class="warn small">⚠ Ingen instruktør</span>' : '') + '</span>';
            }).join('') +
            s.conflicts.map(function (c) { return '<span class="warn small">⚠ Overlapper med «' + esc(c.title) + '» ' + esc(A.fmtDate(c.date)) + '</span>'; }).join('') +
            '</span></label>';
    }

    $app.on('click', '.single-allocate', function () {
        var id = $(this).closest('.single').data('id'), c = courses.filter(function (x) { return x.id === id; })[0];
        var extra = true, res = null, chosen = 0;
        var $m = A.modal('Find bedste ' + (c.sessions > 1 ? 'datoer' : 'dato') + ' – ' + c.title, '<div class="alloc"><div class="loading">Beregner…</div></div>');
        $m.find('.modal').addClass('modal-wide');
        function staffed() { return res.suggestions[chosen] && res.suggestions[chosen].summary.staffed > 0; }
        function draw() {
            $m.find('.alloc').html(
                (res.deadline_passed ? '' : '<p class="alert">Svarfristen er ikke overskredet endnu, så dette er kun et foreløbigt forslag. Datoen kan vælges efter ' + esc(A.fmtDateTime(res.deadline)) + '.</p>') +
                '<p class="small">Kurset holdes over <strong>' + timesText(res.sessions) + '</strong>' + (res.same_instructor ? ' med samme instruktør på alle gange' : '') + '. Vælg et af forslagene:</p>' +
                (res.none ? '<p class="warn">' + esc(res.none) + '</p>' : res.suggestions.map(function (s, i) { return suggestion(s, i, i === chosen); }).join('')) +
                (res.skipped.length ? '<p class="small"><strong>Ikke medregnet (mangler niveau):</strong> ' + esc(res.skipped.join(', ')) + '</p>' : '') +
                '<label class="check"><input type="checkbox" name="allow_extra"' + (extra ? ' checked' : '') + '> Giv en 2. vagt i en måned, hvis en vagt ellers står ubesat</label>' +
                '<p class="muted small"><span class="prio-badge p1">1</span> = ja (primær), <span class="prio-badge">2</span> = hvis nødvendigt. ⚠ = undtagelse fra højst én vagt pr. måned. ' +
                'Allerede tildelte vagter bevares. Når du gemmer, lukkes afstemningen, og de nye vagter sendes på mail.</p>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Luk</button>' +
                '<button type="button" class="btn btn-primary single-apply"' + (res.deadline_passed && staffed() ? '' : ' disabled') + '>Vælg og tildel vagter</button></div>');
        }
        function preview() {
            A.api('single_allocate', { poll_id: id, allow_extra: extra }).done(function (r) { res = r; chosen = 0; draw(); }).fail(function () { $m.close(); load(); });
        }
        $m.on('change', '[name=allow_extra]', function () { extra = this.checked; preview(); });
        $m.on('change', '[name=set]', function () { chosen = +this.value; draw(); $m.find('[name=set]:checked').trigger('focus'); });
        $m.on('click', '.single-apply', function () {
            var $b = $(this), s = res.suggestions[chosen], n = s.summary.proposed;
            var dates = [].concat.apply([], s.units.map(function (u) { return u.options; })).map(when).join('\n\n');
            A.confirm('Vælg ' + (s.option_ids.length > 1 ? 'datoerne' : 'datoen') + ' og tildel vagterne?\n\n' + dates + '\n\n' +
                'Afstemningen lukkes' + (n ? ', og ' + n + (n === 1 ? ' ny vagt' : ' nye vagter') + ' sendes på mail' : '') + '.', 'Vælg og tildel').done(function () {
                $b.prop('disabled', true);
                A.api('single_allocate', { poll_id: id, allow_extra: extra, apply: true, option_ids: s.option_ids }).done(function (r) {
                    $m.close();
                    A.toast(r.proposed + (r.proposed === 1 ? ' vagt er tildelt' : ' vagter er tildelt') + ' – ' + r.mailed + (r.mailed === 1 ? ' person har' : ' personer har') + ' fået mail', 'success');
                    load();
                }).fail(function () { $b.prop('disabled', false); });
            });
        });
        preview();
    });

    fromHash();
});
