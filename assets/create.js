/* Opret afstemning: forslag til datoer eller fast kursus i vagtplan */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $form = $('#create-form'), form = $form[0];
    var selected = {};                 // 'YYYY-MM-DD' -> [{start, end}]
    var conflicts = {};                // 'YYYY-MM-DD' -> [konflikter]  (forslag til datoer)
    var fixedConflicts = [];
    var CATS = $form.data('categories') || [];    // [{id, name, color, start, end}]
    var SCHEDULES = $form.data('schedules') || []; // [{id, name, start, end}]

    function kind() { return $form.find('[name=kind]:checked').val(); }
    function category() {
        return CATS.filter(function (c) { return String(c.id) === form.category_id.value; })[0] || null;
    }
    function schedule() {
        var el = form.schedule_id;
        return el ? SCHEDULES.filter(function (s) { return String(s.id) === el.value; })[0] || null : null;
    }

    function noTimeText() {
        var c = category();
        return c && c.start ? esc(c.start) + '–' + esc(c.end) + ' <span class="muted">(standard for ' + esc(c.name) + ')</span>' : 'Hele dagen';
    }

    function conflictText(c) {
        return '«' + esc(c.title) + '» ' + esc(A.fmtDate(c.date)) + ' ' + (c.start ? esc(c.start) + (c.end ? '–' + esc(c.end) : '') : 'hele dagen') +
            (c.schedule ? ' <span class="muted">(vagtplan ' + esc(c.schedule) + ')</span>' : '');
    }
    function conflictHtml(list) {
        if (!list || !list.length) return '';
        return '<div class="conflict-warn">⚠ Overlapper med ' + list.map(conflictText).join(', ') + '</div>';
    }

    /* ---------- Type og kategori ---------- */
    function syncKind() {
        var k = kind();
        $form.find('.kind-suggest').toggleClass('hidden', k !== 'suggest');
        $form.find('.kind-fixed').toggleClass('hidden', k !== 'fixed');
        $form.find('.kind-card').each(function () { $(this).toggleClass('active', $(this).find('input').is(':checked')); });
        checkSoon();
    }
    $form.on('change', '[name=kind]', syncKind);

    var lastCat = null;
    $form.on('change', '[name=category_id]', function () {
        var c = category();
        $('#suggest-default').html(c ? 'Uden tidspunkt bruges ' + (c.start ? '<strong>' + esc(c.start) + '–' + esc(c.end) + '</strong> (standard for ' + esc(c.name) + ')' : '<strong>hele dagen</strong>') + '.' : '');
        $('#date-list .no-time').html(noTimeText());
        // Fast kursus: følg kategoriens standardtid, så længe arrangøren ikke selv har ændret tiden
        if (form.start && (!form.start.value || (lastCat && form.start.value === lastCat.start && form.end.value === lastCat.end))) {
            form.start.value = c && c.start ? c.start : '';
            form.end.value = c && c.end ? c.end : '';
        }
        lastCat = c;
        checkSoon();
    });

    /* ---------- Fast kursus ---------- */
    function syncSchedule() {
        var s = schedule();
        if (!form.date) return;
        form.date.min = s ? (s.start > today ? s.start : today) : today;
        form.date.max = s ? s.end : '';
        if (s && form.date.value && (form.date.value < form.date.min || form.date.value > s.end)) form.date.value = '';
        checkSoon();
    }
    $form.on('change', '[name=schedule_id]', syncSchedule);
    $form.on('input change', '[name=date],[name=start],[name=end]', checkSoon);

    /* ---------- Overlap ---------- */
    var timer = null, seq = 0;
    function checkSoon() { clearTimeout(timer); timer = setTimeout(check, 300); }

    function suggestItems() {
        var items = [];
        Object.keys(selected).sort().forEach(function (k) {
            var slots = selected[k].filter(function (s) { return s.start; });
            if (!slots.length) items.push({ date: k });
            slots.forEach(function (s) { items.push({ date: k, start: s.start, end: s.end }); });
        });
        return items;
    }

    function check() {
        var k = kind(), mySeq = ++seq;
        var items = k === 'suggest' ? suggestItems() : (form.date && form.date.value ? [{ date: form.date.value, start: form.start.value, end: form.end.value }] : []);
        if (!items.length) { showConflicts(k, items, []); return; }
        A.api('check_conflicts', { items: items, category_id: form.category_id.value }).done(function (r) {
            if (mySeq === seq) showConflicts(k, items, r.conflicts);
        });
    }

    function showConflicts(k, items, list) {
        if (k === 'suggest') {
            conflicts = {};
            list.forEach(function (c) { var d = items[c.index].date; (conflicts[d] = conflicts[d] || []).push(c); });
            $('#date-list .date-item').each(function () {
                $(this).find('.date-conflicts').html(conflictHtml(conflicts[$(this).data('date')]));
            });
        } else {
            fixedConflicts = list;
            $('#fixed-conflicts').html(list.length
                ? '<div class="alert alert-error">Tidspunktet er allerede booket: ' + list.map(conflictText).join(', ') + '</div>'
                : (items.length ? '<div class="alert alert-ok">Tidspunktet er ledigt.</div>' : ''));
        }
    }

    var today = A.ymd(new Date());
    var view = new Date(); view.setDate(1);

    /* ---------- Kalender ---------- */
    function renderCalendar() {
        var y = view.getFullYear(), m = view.getMonth();
        var first = new Date(y, m, 1), offset = (first.getDay() + 6) % 7;
        var days = new Date(y, m + 1, 0).getDate();
        var thisMonth = new Date(); thisMonth.setDate(1); thisMonth.setHours(0, 0, 0, 0);
        var h = '<div class="cal-head">' +
            '<button type="button" class="icon-btn cal-prev" aria-label="Forrige måned"' + (first <= thisMonth ? ' disabled' : '') + '>‹</button>' +
            '<strong>' + A.MONTHS_LONG[m] + ' ' + y + '</strong>' +
            '<button type="button" class="icon-btn cal-next" aria-label="Næste måned">›</button></div>' +
            '<div class="cal-grid">';
        ['ma', 'ti', 'on', 'to', 'fr', 'lø', 'sø'].forEach(function (d) { h += '<span class="cal-dow">' + d + '</span>'; });
        for (var i = 0; i < offset; i++) h += '<span></span>';
        for (var d = 1; d <= days; d++) {
            var key = A.ymd(new Date(y, m, d));
            var cls = 'cal-day' + (selected[key] ? ' selected' : '') + (key === today ? ' today' : '');
            h += '<button type="button" class="' + cls + '" data-date="' + key + '"' + (key < today ? ' disabled' : '') + '>' + d + '</button>';
        }
        $('#calendar').html(h + '</div>');
    }

    $('#calendar')
        .on('click', '.cal-prev', function () { view.setMonth(view.getMonth() - 1); renderCalendar(); })
        .on('click', '.cal-next', function () { view.setMonth(view.getMonth() + 1); renderCalendar(); })
        .on('click', '.cal-day', function () {
            var d = $(this).data('date');
            if (selected[d]) delete selected[d]; else selected[d] = [];
            renderCalendar(); renderDates();
        });

    function slotHtml(s, i) {
        return '<div class="slot" data-i="' + i + '">' +
            '<input type="time" class="slot-start" value="' + esc(s.start) + '" aria-label="Fra">' +
            '<span>–</span><input type="time" class="slot-end" value="' + esc(s.end) + '" aria-label="Til">' +
            '<button type="button" class="icon-btn slot-remove" aria-label="Fjern tidspunkt">×</button></div>';
    }

    function renderDates() {
        checkSoon();
        var keys = Object.keys(selected).sort();
        $('.date-tools').toggleClass('hidden', keys.length === 0);
        $('#copy-times').toggle(keys.length > 1);
        if (!keys.length) {
            $('#date-list').html('<div class="empty">Ingen datoer valgt endnu.</div>');
            return;
        }
        $('#date-list').html(keys.map(function (k) {
            var slots = selected[k];
            return '<div class="date-item" data-date="' + k + '">' +
                '<div class="date-item-head"><strong>' + esc(A.fmtDate(k, true)) + '</strong>' +
                '<span class="date-item-tools">' +
                '<button type="button" class="icon-btn date-remove" aria-label="Fjern dato">×</button></span></div>' +
                (slots.length ? slots.map(slotHtml).join('') : '<div class="small no-time">' + noTimeText() + '</div>') +
                '<button type="button" class="link-btn slot-add">+ Tilføj tidspunkt</button>' +
                '<div class="date-conflicts">' + conflictHtml(conflicts[k]) + '</div></div>';
        }).join(''));
    }

    $('#date-list')
        .on('click', '.date-remove', function () {
            delete selected[$(this).closest('.date-item').data('date')];
            renderCalendar(); renderDates();
        })
        .on('click', '.slot-add', function () {
            var k = $(this).closest('.date-item').data('date'), slots = selected[k];
            var last = slots[slots.length - 1];
            slots.push(last ? nextSlot(last) : { start: '10:00', end: '11:00' });
            renderDates();
            $('.date-item[data-date="' + k + '"] .slot-start').last().trigger('focus');
        })
        .on('click', '.slot-remove', function () {
            var k = $(this).closest('.date-item').data('date');
            selected[k].splice($(this).closest('.slot').data('i'), 1);
            renderDates();
        })
        .on('input change', '.slot-start, .slot-end', function () {
            var k = $(this).closest('.date-item').data('date'), i = $(this).closest('.slot').data('i');
            selected[k][i][$(this).hasClass('slot-start') ? 'start' : 'end'] = $(this).val();
            checkSoon();
        });

    function nextSlot(s) {   // foreslå næste tidsrum med samme længde
        var toMin = function (t) { var p = (t || '').split(':'); return p.length === 2 ? (+p[0]) * 60 + (+p[1]) : null; };
        var toStr = function (m) { return String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'); };
        var a = toMin(s.start), b = toMin(s.end);
        if (a == null) return { start: '', end: '' };
        var len = b != null && b > a ? b - a : 60, start = b != null && b > a ? b : a + 60;
        if (start + len > 23 * 60 + 59) return { start: '', end: '' };
        return { start: toStr(start), end: toStr(start + len) };
    }

    $('#copy-times').on('click', function () {
        var keys = Object.keys(selected).sort(), src = selected[keys[0]];
        keys.slice(1).forEach(function (k) { selected[k] = src.map(function (s) { return { start: s.start, end: s.end }; }); });
        renderDates();
        A.toast('Tidspunkterne er kopieret');
    });
    $('#clear-dates').on('click', function () {
        if (confirm('Fjern alle valgte datoer?')) { selected = {}; renderCalendar(); renderDates(); }
    });

    /* ---------- Indstillinger ---------- */
    $('#use-limit').on('change', function () { $form.find('[name=limit_per_option]').prop('disabled', !this.checked); });
    (function () {
        var d = new Date(); d.setDate(d.getDate() + 7);
        form.deadline.value = A.ymd(d) + 'T12:00';
        form.deadline.min = today + 'T00:00';
        d.setDate(d.getDate() + 1);
        form.assign_date.value = A.ymd(d);
    })();
    $form.on('change', '[name=deadline]', function () {
        var d = form.deadline.value.slice(0, 10);
        form.assign_date.min = d;
        if (d && form.assign_date.value && form.assign_date.value < d) form.assign_date.value = d;
    });

    /* ---------- Opret ---------- */
    function collectOptions() {
        var out = [];
        Object.keys(selected).sort().forEach(function (k) {
            var slots = selected[k].filter(function (s) { return s.start || s.end; });
            if (!slots.length) out.push({ date: k });
            slots.forEach(function (s) { out.push({ date: k, start: s.start, end: s.end }); });
        });
        return out;
    }

    $form.on('submit', function (e) {
        e.preventDefault();
        var k = kind(), title = $.trim(form.title.value);
        if (!title) { A.toast('Giv afstemningen en titel', 'error'); $(form.title).trigger('focus'); return; }
        if (!form.category_id.value) { A.toast('Vælg en kursuskategori', 'error'); $(form.category_id).trigger('focus'); return; }
        var payload = {
            kind: k, title: title, category_id: form.category_id.value,
            description: form.description.value, location: form.location.value, author_name: form.author_name.value,
            allow_maybe: form.allow_maybe.checked, hide_results: form.hide_results.checked,
            limit_per_option: $('#use-limit').is(':checked') ? form.limit_per_option.value : '',
            deadline: form.deadline.value, assign_date: form.assign_date.value
        };
        if (k === 'suggest') {
            payload.options = collectOptions();
            if (!payload.options.length) { A.toast('Vælg mindst én dato i kalenderen', 'error'); return; }
            var n = Object.keys(conflicts).length;
            if (n && !confirm(n + (n === 1 ? ' dato overlapper' : ' datoer overlapper') + ' med andre afstemninger. Opret alligevel?')) return;
        } else {
            if (!form.schedule_id || !form.schedule_id.value) { A.toast('Vælg en vagtplan', 'error'); return; }
            if (!form.date.value) { A.toast('Vælg en dato', 'error'); $(form.date).trigger('focus'); return; }
            if (fixedConflicts.length) { A.toast('Tidspunktet er allerede booket – vælg et andet', 'error'); return; }
            payload.schedule_id = form.schedule_id.value;
            payload.date = form.date.value; payload.start = form.start.value; payload.end = form.end.value;
        }
        var $btn = $form.find('[type=submit]').prop('disabled', true).text('Opretter…');
        A.api('create_poll', payload).done(function (r) {
            location.href = 'poll.php?id=' + encodeURIComponent(r.id) + '&new=1';
        }).fail(function () {
            $btn.prop('disabled', false).text('Opret afstemning');
        });
    });

    renderCalendar();
    renderDates();
    syncKind();
    syncSchedule();
});
