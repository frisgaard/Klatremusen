/* Forside: opret afstemning + "Dine afstemninger" */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $form = $('#create-form');
    var type = 'date';
    var selected = {};                 // 'YYYY-MM-DD' -> [{start, end}]
    var categories = {};               // 'YYYY-MM-DD' -> kursus-id som tekst ('' = intet kursus)
    var CATS = $form.data('categories') || [];   // [{id, name, color, start, end}]

    function catById(id) {
        return CATS.filter(function (c) { return String(c.id) === String(id); })[0] || null;
    }

    function noTimeText(k) {
        var c = catById(categories[k] || '');
        return c && c.start ? esc(c.start) + '–' + esc(c.end) + ' <span class="muted">(standard for ' + esc(c.name) + ')</span>' : 'Hele dagen';
    }

    function categorySelect(k) {
        var cur = categories[k] || '';
        return '<select class="date-cat" aria-label="Kursus for ' + esc(A.fmtDate(k, true)) + '">' +
            '<option value="">Intet kursus</option>' +
            CATS.map(function (c) {
                return '<option value="' + c.id + '"' + (String(c.id) === cur ? ' selected' : '') + '>' + esc(c.name) + '</option>';
            }).join('') + '</select>';
    }
    var today = A.ymd(new Date());
    var view = new Date(); view.setDate(1);

    /* ---------- Faneblade ---------- */
    $form.on('click', '.tab', function () {
        type = $(this).data('type');
        $form.find('.tab').removeClass('active');
        $(this).addClass('active');
        $form.find('.pane').addClass('hidden').filter('[data-pane="' + type + '"]').removeClass('hidden');
        if (type === 'text' && !$('#text-options .text-option').length) { addText(); addText(); }
    });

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
                '<span class="date-item-tools">' + categorySelect(k) +
                '<button type="button" class="icon-btn date-remove" aria-label="Fjern dato">×</button></span></div>' +
                (slots.length ? slots.map(slotHtml).join('') : '<div class="small no-time">' + noTimeText(k) + '</div>') +
                '<button type="button" class="link-btn slot-add">+ Tilføj tidspunkt</button></div>';
        }).join(''));
    }

    $('#date-list')
        .on('change', '.date-cat', function () {
            var k = $(this).closest('.date-item').data('date');
            categories[k] = $(this).val();
            $(this).closest('.date-item').find('.no-time').html(noTimeText(k));
        })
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
        if (confirm('Fjern alle valgte datoer?')) { selected = {}; categories = {}; renderCalendar(); renderDates(); }
    });

    /* ---------- Tekstvalg ---------- */
    function addText(val) {
        var n = $('#text-options .text-option').length + 1;
        $('<div class="text-option"><input type="text" maxlength="200"><button type="button" class="icon-btn text-remove" aria-label="Fjern">×</button></div>')
            .find('input').attr('placeholder', 'Mulighed ' + n).val(val || '').end()
            .appendTo('#text-options');
    }
    $('#add-text-option').on('click', function () { addText(); $('#text-options input').last().trigger('focus'); });
    $('#text-options')
        .on('click', '.text-remove', function () { $(this).closest('.text-option').remove(); })
        .on('keydown', 'input', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if ($(this).closest('.text-option').is(':last-child')) addText();
                $(this).closest('.text-option').next().find('input').trigger('focus');
            }
        });

    /* ---------- Indstillinger ---------- */
    $('#use-limit').on('change', function () { $form.find('[name=limit_per_option]').prop('disabled', !this.checked); });
    $('#use-deadline').on('change', function () {
        var $d = $form.find('[name=deadline]').prop('disabled', !this.checked);
        if (this.checked && !$d.val()) {
            var d = new Date(); d.setDate(d.getDate() + 7);
            $d.val(A.ymd(d) + 'T12:00');
        }
    });

    /* ---------- Opret ---------- */
    function collectOptions() {
        if (type === 'text') {
            return $('#text-options input').map(function () { return { label: $.trim($(this).val()) }; })
                .get().filter(function (o) { return o.label; });
        }
        var out = [];
        Object.keys(selected).sort().forEach(function (k) {
            var slots = selected[k].filter(function (s) { return s.start || s.end; });
            var cat = categories[k] || '';
            if (!slots.length) out.push({ date: k, category: cat });
            slots.forEach(function (s) { out.push({ date: k, start: s.start, end: s.end, category: cat }); });
        });
        return out;
    }

    $form.on('submit', function (e) {
        e.preventDefault();
        var f = this, title = $.trim(f.title.value), options = collectOptions();
        if (!title) { A.toast('Giv afstemningen en titel', 'error'); $(f.title).trigger('focus'); return; }
        if (!options.length) {
            A.toast(type === 'date' ? 'Vælg mindst én dato i kalenderen' : 'Skriv mindst én mulighed', 'error');
            return;
        }
        var payload = {
            title: title,
            description: f.description.value,
            location: f.location.value,
            author_name: f.author_name.value,
            type: type,
            options: options,
            allow_maybe: f.allow_maybe.checked,
            hide_results: f.hide_results.checked,
            limit_per_option: $('#use-limit').is(':checked') ? f.limit_per_option.value : '',
            deadline: $('#use-deadline').is(':checked') ? f.deadline.value : ''
        };
        var $btn = $form.find('[type=submit]').prop('disabled', true).text('Opretter…');
        A.api('create_poll', payload).done(function (r) {
            location.href = 'poll.php?id=' + encodeURIComponent(r.id) + '&new=1';
        }).fail(function () {
            $btn.prop('disabled', false).text('Opret afstemning');
        });
    });

    renderCalendar();
    renderDates();
});
