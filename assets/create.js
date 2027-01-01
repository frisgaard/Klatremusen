/* Opret afstemning: forslag til datoer eller fast kursus i vagtplan */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $form = $('#create-form'), form = $form[0];
    var selected = {};                 // 'YYYY-MM-DD' -> [{start, end}]; [] = hele dagen (kun kursustyper uden standard)
    var conflicts = {};                // 'YYYY-MM-DD' -> [konflikter]  (forslag til datoer)
    var fixedConflicts = [];
    var fixedRows = [{ date: '', start: '', end: '', all_day: false }];   // én pr. gang
    var CATS = $form.data('categories') || [];    // [{id, name, color, start, end, min_hours, sessions, same_instructor}]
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
        return c && c.start ? '<span class="time-missing">⚠ Mangler tidsrum – ' + esc(c.name) + ' skal have et tidsrum</span>' : 'Hele dagen';
    }

    /** Forudfyldt tidsrum for en ny dato: kursustypens standard – ellers hele dagen */
    function defaultSlots() {
        var c = category();
        return c && c.start ? [{ start: c.start, end: c.end }] : [];
    }

    function sameSlots(slots, cat) {
        return cat && cat.start && slots.length === 1 && slots[0].start === cat.start && slots[0].end === cat.end;
    }

    function conflictText(c) {
        return '«' + esc(c.title) + '» ' + esc(A.fmtDate(c.date)) + ' ' + (c.start ? esc(c.start) + (c.end ? '–' + esc(c.end) : '') : 'hele dagen') +
            (c.schedule ? ' <span class="muted">(vagtplan ' + esc(c.schedule) + ')</span>' : '');
    }
    function conflictHtml(list) {
        if (!list || !list.length) return '';
        return '<div class="conflict-warn">⚠ Overlapper med ' + list.map(conflictText).join(', ') + '</div>';
    }

    /* ---------- Titel: "<kursustype> - <måned>" ----------
       Titlen følger kursustype og datoer, så længe arrangøren ikke selv har skrevet i feltet.
       Er den skrevet manuelt, spørges der, før den overskrives. */
    var lastAutoTitle = '', kept = null, titleTimer = null;

    function cap(s) { return s.charAt(0).toUpperCase() + s.slice(1); }
    function chosenDates() {
        return kind() === 'suggest' ? Object.keys(selected) : fixedRows.map(function (r) { return r.date; }).filter(Boolean);
    }
    /** "Marts 2027", "Marts–April 2027" eller "December 2027–Januar 2028" */
    function monthText(dates) {
        if (!dates.length) return '';
        dates = dates.slice().sort();
        var a = dates[0].split('-'), b = dates[dates.length - 1].split('-');
        var ma = cap(A.MONTHS_LONG[+a[1] - 1]), mb = cap(A.MONTHS_LONG[+b[1] - 1]);
        if (a[0] === b[0] && a[1] === b[1]) return ma + ' ' + a[0];
        return a[0] === b[0] ? ma + '–' + mb + ' ' + a[0] : ma + ' ' + a[0] + '–' + mb + ' ' + b[0];
    }
    function suggestedTitle() {
        var c = category();
        if (!c) return '';
        var m = monthText(chosenDates());
        return m ? c.name + ' - ' + m : c.name;
    }
    function titleSoon() { clearTimeout(titleTimer); titleTimer = setTimeout(autoTitle, 400); }
    function autoTitle() {
        var want = suggestedTitle(), cur = $.trim(form.title.value);
        if (!want || want === cur) { if (want) lastAutoTitle = want; return; }
        if (!cur || cur === lastAutoTitle) { form.title.value = want; lastAutoTitle = want; return; }
        // Skrevet manuelt: spørg – men ikke igen, hvis man har valgt at beholde den, før kursustypen skiftes
        if (kept && kept.title === cur && kept.cat === form.category_id.value) return;
        if ($('.title-ask').length || document.activeElement === form.title) return;
        var $m = A.modal('Overskriv titlen?', '<div class="title-ask">' +
            '<p>Du har selv skrevet titlen. Vil du beholde den eller bruge den foreslåede titel ud fra kursustype og måned?</p>' +
            '<p class="title-choice"><span class="muted small">Nu:</span> <strong class="title-cur"></strong></p>' +
            '<p class="title-choice"><span class="muted small">Forslag:</span> <strong class="title-new"></strong></p>' +
            '<div class="form-actions"><button type="button" class="btn title-keep">Behold min titel</button>' +
            '<button type="button" class="btn btn-primary title-use">Overskriv</button></div></div>');
        $m.find('.title-cur').text(cur); $m.find('.title-new').text(want);
        var keep = function () { kept = { title: cur, cat: form.category_id.value }; };
        $m.on('click', '.title-keep', function () { keep(); $m.close(); });
        $m.on('click', '.title-use', function () { form.title.value = want; lastAutoTitle = want; kept = null; $m.close(); });
        // Lukkes dialogen på anden måde, beholdes titlen
        $m.on('click', '.modal-close', keep);
        $m.find('.title-use').trigger('focus');
    }

    /* ---------- Type og kategori ---------- */
    function syncKind() {
        var k = kind();
        $form.find('.kind-suggest').toggleClass('hidden', k !== 'suggest');
        $form.find('.kind-fixed').toggleClass('hidden', k !== 'fixed');
        $form.find('.kind-card').each(function () { $(this).toggleClass('active', $(this).find('input').is(':checked')); });
        checkSoon();
        titleSoon();
    }
    $form.on('change', '[name=kind]', syncKind);

    var lastCat = null;
    $form.on('change', '[name=category_id]', function () {
        var c = category();
        $('#suggest-default').html(c ? 'Nye datoer får ' + (c.start ? '<strong>' + esc(c.start) + '–' + esc(c.end) + '</strong> (standard for ' + esc(c.name) + ')' : '<strong>hele dagen</strong>, som kan erstattes af et tidsrum') +
            (c.min_hours ? '. Kurset skal vare mindst <strong>' + esc(A.hoursText(c.min_hours)) + '</strong>' : '') + '.' : '');
        // Datoer med den gamle standard (eller hele dagen) følger den nye kursustype
        Object.keys(selected).forEach(function (k) {
            var s = selected[k];
            if (!s.length || sameSlots(s, lastCat)) selected[k] = defaultSlots();
        });
        renderDates();
        // Fast kursus: én række pr. gang. Tider følger standarden, så længe arrangøren ikke selv har ændret dem.
        var n = c ? Math.max(1, c.sessions || 1) : 1;
        fixedRows = fixedRows.slice(0, n);
        while (fixedRows.length < n) fixedRows.push({ date: '', start: '', end: '', all_day: false });
        fixedRows.forEach(function (r) {
            var untouched = r.all_day || (!r.start && !r.end) || (lastCat && r.start === lastCat.start && r.end === lastCat.end);
            if (!untouched) return;
            r.start = c && c.start ? c.start : '';
            r.end = c && c.end ? c.end : '';
            r.all_day = !!(c && !c.start);
        });
        lastCat = c;
        applyGap();
        renderFixed();
        checkSoon();
        titleSoon();
    });

    /* Fast interval mellem gangene: gang 2, 3 … beregnes ud fra gang 1, og tiderne følger gang 1,
       så længe arrangøren ikke selv har rettet dem på den enkelte gang */
    function gapDays() { var c = category(); return c && c.gap_days ? c.gap_days : 0; }
    function addDays(ymd, n) {
        var p = ymd.split('-');
        return A.ymd(new Date(+p[0], +p[1] - 1, +p[2] + n));
    }
    function applyGap() {
        var g = gapDays(), first = fixedRows[0];
        if (!g || !first) return;
        fixedRows.forEach(function (r, i) {
            if (!i) return;
            r.date = first.date ? addDays(first.date, i * g) : '';
            if (!r.ownTime) { r.start = first.start; r.end = first.end; r.all_day = first.all_day; }
        });
    }

    /* ---------- Fast kursus: én dato og ét tidsrum pr. gang ---------- */
    function dateBounds() {
        var s = schedule(), min = today;
        if (s && s.start > min) min = s.start;
        if (s && s.assign_date && s.assign_date > min) min = s.assign_date;   // kurset skal ligge efter tildelingen
        return { min: min, max: s ? s.end : '' };
    }

    function renderScheduleDeadlines() {
        var s = schedule(), $i = $('#fixed-deadlines');
        if (!s) { $i.html(''); return; }
        $i.html(!s.deadline ? '<span class="warn">⚠ Vagtplanen ' + esc(s.name) + ' har ingen svarfrist endnu. Sæt den under <a href="schedules">Vagtplaner</a>.</span>'
            : s.deadline_passed ? '<span class="warn">⚠ Svarfristen for ' + esc(s.name) + ' er overskredet (' + esc(A.fmtDateTime(s.deadline)) + '). Ryk fristen under <a href="schedules">Vagtplaner</a> for at tilføje kurser.</span>'
            : '⏰ Svarfrist <strong>' + esc(A.fmtDateTime(s.deadline)) + '</strong> og 📋 tildeling af vagter <strong>' + esc(A.fmtDate(s.assign_date, true)) + '</strong> – fristerne følger vagtplanen.');
    }

    function rowError(r, i) {
        if (!r.date) return '';
        var b = dateBounds();
        if (r.date < b.min || (b.max && r.date > b.max)) return 'Datoen ligger uden for vagtplanen.';
        if (fixedRows.some(function (o, j) { return j !== i && o.date === r.date; })) return 'Gangene skal ligge på forskellige datoer.';
        return A.courseTimeError(category(), r.all_day ? '' : r.start, r.all_day ? '' : r.end, r.all_day);
    }

    function renderFixed() {
        var $box = $('#fixed-sessions');
        if (!$box.length) return;
        var c = category(), n = fixedRows.length, b = dateBounds();
        var g = gapDays();
        $('#fixed-info').html(c ? (n > 1 ? '🔁 ' + esc(c.name) + ' holdes over <strong>' + n + ' gange</strong>' +
            (g ? ' <strong>' + esc(A.gapText(c.gap, c.gap_unit)) + '</strong> – vælg datoen for 1. gang, så beregnes de næste' : '') +
            (c.same_instructor ? ' – med <strong>samme instruktør på alle gange</strong>' : '') + '. ' : '') +
            (c.min_hours ? 'Hver gang skal vare mindst <strong>' + esc(A.hoursText(c.min_hours)) + '</strong>.' : '') : 'Vælg en kursuskategori i trin 2.');
        $box.html(fixedRows.map(function (r, i) {
            var err = rowError(r, i);
            return '<div class="fixed-session" data-i="' + i + '">' +
                (n > 1 ? '<strong class="session-no">Gang ' + (i + 1) + '</strong>' : '') +
                '<div class="field-row">' +
                '<label class="field"><span>Dato <em>*</em></span><input type="date" class="fs-date" value="' + esc(r.date) + '" min="' + b.min + '"' + (b.max ? ' max="' + b.max + '"' : '') +
                (g && i ? ' readonly tabindex="-1" title="Beregnes ud fra 1. gang"' : '') + '></label>' +
                '<label class="field"><span>Fra <em>*</em></span><input type="time" class="fs-start" value="' + esc(r.all_day ? '' : r.start) + '"' + (r.all_day ? ' disabled' : '') + '></label>' +
                '<label class="field"><span>Til <em>*</em></span><input type="time" class="fs-end" value="' + esc(r.all_day ? '' : r.end) + '"' + (r.all_day ? ' disabled' : '') + '></label>' +
                (c && !c.start ? '<label class="check fs-allday-wrap"><input type="checkbox" class="fs-allday"' + (r.all_day ? ' checked' : '') + '> Hele dagen</label>' : '') +
                '</div><div class="fs-error field-error">' + esc(err) + '</div><div class="fs-conflicts"></div></div>';
        }).join(''));
        showFixedConflicts();
    }

    function syncSchedule() { renderScheduleDeadlines(); renderFixed(); checkSoon(); }
    $form.on('change', '[name=schedule_id]', syncSchedule);

    $('#fixed-sessions')
        .on('input change', '.fs-date, .fs-start, .fs-end', function () {
            var $r = $(this).closest('.fixed-session'), i = $r.data('i'), r = fixedRows[i];
            r.date = $r.find('.fs-date').val(); r.start = $r.find('.fs-start').val(); r.end = $r.find('.fs-end').val();
            if (i && $(this).is('.fs-start, .fs-end')) r.ownTime = true;
            if (!i && gapDays()) {
                // Opdatér de beregnede gange uden at gentegne gang 1 (så fokus bliver i feltet)
                applyGap();
                fixedRows.forEach(function (o, j) {
                    if (!j) return;
                    var $o = $('.fixed-session[data-i="' + j + '"]');
                    $o.find('.fs-date').val(o.date);
                    if (!o.ownTime && !o.all_day) { $o.find('.fs-start').val(o.start); $o.find('.fs-end').val(o.end); }
                    $o.find('.fs-error').text(rowError(o, j));
                });
            }
            $r.find('.fs-error').text(rowError(r, i));
            checkSoon();
            if ($(this).is('.fs-date')) titleSoon();
        })
        .on('change', '.fs-allday', function () {
            var i = $(this).closest('.fixed-session').data('i'), r = fixedRows[i];
            r.all_day = this.checked;
            r.start = r.end = '';
            if (i) r.ownTime = true; else applyGap();
            renderFixed();
            if (!r.all_day) $('.fixed-session[data-i="' + i + '"] .fs-start').trigger('focus');
            checkSoon();
        });

    /* ---------- Overlap ---------- */
    var timer = null, seq = 0;
    function checkSoon() { clearTimeout(timer); timer = setTimeout(check, 300); }

    function suggestItems() {
        var items = [];
        Object.keys(selected).sort().forEach(function (k) {
            if (!selected[k].length) items.push({ date: k, all_day: true });
            selected[k].filter(function (s) { return s.start && s.end; })
                .forEach(function (s) { items.push({ date: k, start: s.start, end: s.end }); });
        });
        return items;
    }

    function fixedItems() {
        return fixedRows.map(function (r) {
            return r.date ? { date: r.date, start: r.all_day ? '' : r.start, end: r.all_day ? '' : r.end, all_day: r.all_day } : { date: '' };
        });
    }

    function check() {
        var k = kind(), mySeq = ++seq;
        var items = k === 'suggest' ? suggestItems() : fixedItems().filter(function (it) { return it.date; }).length ? fixedItems() : [];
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
            showFixedConflicts();
            var some = items.some(function (it) { return it.date; });
            $('#fixed-conflicts').html(list.length
                ? '<div class="alert alert-error">' + (fixedRows.length > 1 ? 'En eller flere gange er' : 'Tidspunktet er') + ' allerede booket: ' + list.map(conflictText).join(', ') + '</div>'
                : (some ? '<div class="alert alert-ok">' + (fixedRows.length > 1 ? 'Tidspunkterne er ledige.' : 'Tidspunktet er ledigt.') + '</div>' : ''));
        }
    }

    function showFixedConflicts() {
        $('#fixed-sessions .fixed-session').each(function () {
            var i = $(this).data('i');
            $(this).find('.fs-conflicts').html(conflictHtml(fixedConflicts.filter(function (c) { return c.index === i; })));
        });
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
            if (selected[d]) delete selected[d]; else selected[d] = defaultSlots();
            renderCalendar(); renderDates();
        });

    function slotHtml(s, i) {
        var err = A.courseTimeError(category(), s.start, s.end, false);
        return '<div class="slot" data-i="' + i + '">' +
            '<input type="time" class="slot-start" value="' + esc(s.start) + '" aria-label="Fra">' +
            '<span>–</span><input type="time" class="slot-end" value="' + esc(s.end) + '" aria-label="Til">' +
            '<button type="button" class="icon-btn slot-remove" aria-label="Fjern tidspunkt">×</button>' +
            '<span class="slot-error field-error">' + esc(err) + '</span></div>';
    }

    /** Fejl i datoerne (forslag til datoer) – tom liste = alt er i orden */
    function dateErrors() {
        var c = category(), out = [];
        Object.keys(selected).sort().forEach(function (k) {
            var slots = selected[k];
            if (!slots.length) {
                var e = A.courseTimeError(c, '', '', true);
                if (e) out.push(A.fmtDate(k) + ': ' + e);
            }
            slots.forEach(function (s) {
                var e = A.courseTimeError(c, s.start, s.end, false);
                if (e) out.push(A.fmtDate(k) + ': ' + e);
            });
        });
        return out;
    }

    function renderDates() {
        checkSoon();
        titleSoon();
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
                '<button type="button" class="link-btn slot-add">+ Tilføj tidsrum</button>' +
                (slots.length && category() && !category().start ? ' <button type="button" class="link-btn slot-allday">Hele dagen</button>' : '') +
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
            var last = slots[slots.length - 1], c = category();
            var len = c && c.min_hours ? Math.max(1, c.min_hours) * 60 : 60;
            slots.push(last ? nextSlot(last) : { start: '10:00', end: String(10 + Math.floor(len / 60)).padStart(2, '0') + ':' + (len % 60 ? '30' : '00') });
            renderDates();
            $('.date-item[data-date="' + k + '"] .slot-start').last().trigger('focus');
        })
        .on('click', '.slot-allday', function () {
            selected[$(this).closest('.date-item').data('date')] = [];
            renderDates();
        })
        .on('click', '.slot-remove', function () {
            var k = $(this).closest('.date-item').data('date');
            selected[k].splice($(this).closest('.slot').data('i'), 1);
            renderDates();
        })
        .on('input change', '.slot-start, .slot-end', function () {
            var k = $(this).closest('.date-item').data('date'), i = $(this).closest('.slot').data('i');
            selected[k][i][$(this).hasClass('slot-start') ? 'start' : 'end'] = $(this).val();
            var s = selected[k][i];
            $(this).closest('.slot').find('.slot-error').text(A.courseTimeError(category(), s.start, s.end, false));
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
        A.confirm('Fjern alle valgte datoer?', 'Fjern', true).done(function () { selected = {}; renderCalendar(); renderDates(); });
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
            if (!selected[k].length) out.push({ date: k, all_day: true });
            selected[k].forEach(function (s) { out.push({ date: k, start: s.start, end: s.end }); });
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
            var errs = dateErrors();
            if (errs.length) { A.toast(errs[0], 'error'); return; }
            var n = Object.keys(conflicts).length;
            if (n) {
                A.confirm(n + (n === 1 ? ' dato overlapper' : ' datoer overlapper') + ' med andre afstemninger. Opret alligevel?', 'Opret alligevel')
                    .done(function () { create(payload); });
                return;
            }
        } else {
            if (!form.schedule_id || !form.schedule_id.value) { A.toast('Vælg en vagtplan', 'error'); return; }
            var many = fixedRows.length > 1, bad = -1, msg = '';
            fixedRows.forEach(function (r, i) {
                if (bad >= 0) return;
                msg = !r.date ? 'Vælg en dato' : rowError(r, i);
                if (msg) bad = i;
            });
            if (bad >= 0) {
                A.toast((many ? 'Gang ' + (bad + 1) + ': ' : '') + msg, 'error');
                $('.fixed-session[data-i="' + bad + '"] ' + (fixedRows[bad].date ? '.fs-start' : '.fs-date')).trigger('focus');
                return;
            }
            if (fixedConflicts.length) { A.toast((many ? 'En gang' : 'Tidspunktet') + ' er allerede booket – vælg et andet', 'error'); return; }
            payload.schedule_id = form.schedule_id.value;
            payload.sessions = fixedItems();
        }
        create(payload);
    });

    function create(payload) {
        var $btn = $form.find('[type=submit]').prop('disabled', true).text('Opretter…');
        A.api('create_poll', payload).done(function (r) {
            location.href = 'poll?id=' + encodeURIComponent(r.id) + '&new=1';
        }).fail(function () {
            $btn.prop('disabled', false).text('Opret afstemning');
        });
    }

    renderCalendar();
    renderDates();
    syncKind();
    if (form.category_id.value) $(form.category_id).trigger('change'); else renderFixed();
    syncSchedule();
});
