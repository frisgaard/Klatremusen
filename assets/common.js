/* Fælles hjælpefunktioner for klatremusen */
window.klatremusen = (function ($) {
    'use strict';

    var csrf = $('meta[name="csrf-token"]').attr('content');
    var API = $('meta[name="api-url"]').attr('content') || 'api';   // fx support?api=1
    var DAYS = ['søn.', 'man.', 'tirs.', 'ons.', 'tors.', 'fre.', 'lør.'];
    var DAYS_LONG = ['søndag', 'mandag', 'tirsdag', 'onsdag', 'torsdag', 'fredag', 'lørdag'];
    var MONTHS = ['jan.', 'feb.', 'mar.', 'apr.', 'maj', 'jun.', 'jul.', 'aug.', 'sep.', 'okt.', 'nov.', 'dec.'];
    var MONTHS_LONG = ['januar', 'februar', 'marts', 'april', 'maj', 'juni', 'juli', 'august', 'september', 'oktober', 'november', 'december'];

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    /** Escaper tekst og gør links klikbare + bevarer linjeskift */
    function richText(s) {
        return esc(s)
            .replace(/(https?:\/\/[^\s<]+[^\s<.,;:!?)\]'"])/g, '<a href="$1" target="_blank" rel="noopener noreferrer">$1</a>')
            .replace(/\n/g, '<br>');
    }

    function parseDate(s) {           // 'YYYY-MM-DD' -> lokal Date
        var p = String(s).split('-');
        return new Date(+p[0], +p[1] - 1, +p[2]);
    }

    function ymd(d) {
        return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
    }

    function fmtDate(s, long) {
        var d = parseDate(s);
        return long
            ? DAYS_LONG[d.getDay()] + ' ' + d.getDate() + '. ' + MONTHS_LONG[d.getMonth()] + ' ' + d.getFullYear()
            : DAYS[d.getDay()] + ' ' + d.getDate() + '. ' + MONTHS[d.getMonth()];
    }

    function fmtTime(o) {
        if (!o.start) return 'Hele dagen';
        return o.start + (o.end ? '–' + o.end : '');
    }

    function fmtDateTime(s) {          // 'YYYY-MM-DD HH:MM:SS' eller 'YYYY-MM-DDTHH:MM'
        var m = String(s).match(/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2})/);
        if (!m) return esc(s);
        return fmtDate(m[1]) + ' ' + parseDate(m[1]).getFullYear() + ' kl. ' + m[2];
    }

    function optionLabel(o, type) {
        return type === 'date'
            ? fmtDate(o.date, true) + (o.start ? ', ' + fmtTime(o) : '') + (o.category_label ? ' – ' + o.category_label : '')
            : o.label;
    }

    function api(action, payload, method) {
        var req = method === 'GET'
            ? { url: API, method: 'GET', data: $.extend({ action: action }, payload), cache: false, dataType: 'json' }
            : {
                url: API + (API.indexOf('?') < 0 ? '?' : '&') + 'action=' + encodeURIComponent(action), method: 'POST', dataType: 'json',
                contentType: 'application/json; charset=utf-8', data: JSON.stringify(payload || {}),
                headers: { 'X-CSRF-Token': csrf }
            };
        // Med APP_DEBUG sender serveren detaljer om fejl og PHP-advarsler med – vis dem i konsollen
        function debug(r) {
            if (r && (r.debug || r.warnings || r.debug_output)) {
                console.warn('[klatremusen] ' + action, r.debug || '', r.warnings || '', r.debug_output || '');
            }
        }
        return $.ajax(req).then(function (r) {
            debug(r);
            return r;
        }, function (xhr) {
            debug(xhr.responseJSON);
            var msg = (xhr.responseJSON && xhr.responseJSON.error) || 'Kunne ikke kontakte serveren. Prøv igen.';
            toast(msg, 'error');
            if (xhr.status === 401) setTimeout(function () { location.reload(); }, 1500);
            return $.Deferred().reject(msg, xhr.status).promise();
        });
    }

    function toast(msg, kind) {
        var $wrap = $('.toasts');
        if (!$wrap.length) $wrap = $('<div class="toasts" aria-live="polite"></div>').appendTo('body');
        var $t = $('<div class="toast"></div>').addClass(kind || 'info').text(msg).appendTo($wrap);
        setTimeout(function () { $t.addClass('out'); setTimeout(function () { $t.remove(); }, 400); }, kind === 'error' ? 5000 : 2800);
    }

    var store = {
        get: function (k, def) {
            try { var v = JSON.parse(localStorage.getItem('klatremusen.' + k)); return v == null ? def : v; } catch (e) { return def; }
        },
        set: function (k, v) { try { localStorage.setItem('klatremusen.' + k, JSON.stringify(v)); } catch (e) { /* privat tilstand */ } },
        remove: function (k) { try { localStorage.removeItem('klatremusen.' + k); } catch (e) { /* ignore */ } }
    };

    /** Husk afstemninger brugeren har oprettet/deltaget i (vises på forsiden) */
    function rememberPoll(entry) {
        var list = store.get('polls', []).filter(function (p) { return p.id !== entry.id; });
        var old = store.get('polls', []).filter(function (p) { return p.id === entry.id; })[0] || {};
        list.unshift($.extend({}, old, entry, { seen: Date.now() }));
        store.set('polls', list.slice(0, 50));
    }

    function forgetPoll(id) {
        store.set('polls', store.get('polls', []).filter(function (p) { return p.id !== id; }));
        store.remove('p.' + id);
    }

    function copy(text) {
        if (navigator.clipboard && window.isSecureContext) {
            return navigator.clipboard.writeText(text).then(function () { toast('Kopieret til udklipsholderen'); });
        }
        var $ta = $('<textarea class="offscreen"></textarea>').val(text).appendTo('body');
        $ta[0].select();
        try { document.execCommand('copy'); toast('Kopieret til udklipsholderen'); } catch (e) { toast('Kunne ikke kopiere', 'error'); }
        $ta.remove();
        return $.Deferred().resolve().promise();
    }

    function modal(title, html) {
        $('.modal-backdrop').remove();
        var $m = $('<div class="modal-backdrop"><div class="modal" role="dialog" aria-modal="true">' +
            '<div class="modal-head"><h2></h2><button type="button" class="icon-btn modal-close" aria-label="Luk">×</button></div>' +
            '<div class="modal-body"></div></div></div>');
        $m.find('h2').text(title);
        $m.find('.modal-body').html(html);
        $m.appendTo('body');
        $m.on('click', function (e) { if (e.target === this) close(); });
        $m.on('click', '.modal-close', close);
        $(document).on('keydown.modal', function (e) { if (e.key === 'Escape') close(); });
        function close() { $m.remove(); $(document).off('keydown.modal'); }
        $m.close = close;
        // Fokus på første felt – men ikke hvis brugeren allerede er gået i gang i et andet felt
        setTimeout(function () { if (!$m[0].contains(document.activeElement)) $m.find('input, textarea, select').first().trigger('focus'); }, 30);
        return $m;
    }

    /**
     * Spørgsmål på selve siden i stedet for browserens confirm(), som nogle browsere (især på
     * telefoner og i apps) ikke viser – så svarer den nej uden at spørge. Kan ligge oven på en modal.
     * confirm('Slet?', 'Slet', true).done(ja).fail(nej)   – true = rød knap
     * noLabel: tekst på nej-knappen. fail får 'no' ved nej-knappen og 'dismiss' ved Escape/klik udenfor.
     */
    function confirmBox(text, okLabel, danger, noLabel) {
        var d = $.Deferred(), prev = document.activeElement, parts = String(text).split('\n\n');
        var $c = $('<div class="confirm-backdrop"><div class="confirm-box" role="alertdialog" aria-modal="true" aria-labelledby="confirm-title">' +
            '<h2 id="confirm-title"></h2><div class="confirm-text"></div><div class="form-actions">' +
            '<button type="button" class="btn confirm-no"></button><button type="button" class="btn confirm-yes"></button></div></div></div>');
        $c.find('h2').text(parts[0]);
        parts.slice(1).forEach(function (t) { $('<p></p>').text(t).appendTo($c.find('.confirm-text')); });
        $c.find('.confirm-no').text(noLabel || 'Annullér');
        $c.find('.confirm-yes').text(okLabel || 'OK').addClass(danger ? 'btn-danger' : 'btn-primary');
        function finish(ok, why) {
            document.removeEventListener('keydown', onKey, true);
            $c.remove();
            if (prev && document.contains(prev)) prev.focus();
            if (ok) d.resolve(); else d.reject(why);
        }
        // Fanges før en underliggende modal, så Escape kun lukker spørgsmålet, og Tab bliver i boksen
        function onKey(e) {
            if (e.key === 'Escape') { e.stopPropagation(); e.preventDefault(); finish(false, 'dismiss'); }
            if (e.key === 'Tab') {
                e.preventDefault();
                $c.find(document.activeElement === $c.find('.confirm-yes')[0] ? '.confirm-no' : '.confirm-yes').trigger('focus');
            }
        }
        $c.on('click', '.confirm-yes', function () { finish(true); });
        $c.on('click', '.confirm-no', function () { finish(false, 'no'); });
        $c.on('click', function (e) { if (e.target === this) finish(false, 'dismiss'); });
        document.addEventListener('keydown', onKey, true);
        $c.appendTo('body').find(danger ? '.confirm-no' : '.confirm-yes').trigger('focus');
        return d.promise();
    }

    /* ---------- FIDO2 / WebAuthn ---------- */
    function b64urlToBuf(s) {
        s = s.replace(/-/g, '+').replace(/_/g, '/');
        while (s.length % 4) s += '=';
        var bin = atob(s), buf = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) buf[i] = bin.charCodeAt(i);
        return buf.buffer;
    }
    function bufToB64url(buf) {
        var bytes = new Uint8Array(buf), bin = '';
        for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
        return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    }
    function webauthnSupported() {
        return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext);
    }
    function webauthnError(err) {
        if (!err) return 'Ukendt fejl';
        if (err.name === 'NotAllowedError') return 'Handlingen blev afbrudt eller fik timeout.';
        if (err.name === 'InvalidStateError') return 'Denne nøgle er allerede registreret.';
        if (err.name === 'SecurityError') return 'Sikkerhedsnøgler kræver HTTPS og den korrekte adresse.';
        return err.message || String(err);
    }
    /** Registrér ny nøgle: publicKey fra serveren -> svar til serveren */
    function webauthnCreate(pk) {
        pk.challenge = b64urlToBuf(pk.challenge);
        pk.user.id = b64urlToBuf(pk.user.id);
        (pk.excludeCredentials || []).forEach(function (c) { c.id = b64urlToBuf(c.id); });
        return navigator.credentials.create({ publicKey: pk }).then(function (cred) {
            return {
                clientDataJSON: bufToB64url(cred.response.clientDataJSON),
                attestationObject: bufToB64url(cred.response.attestationObject)
            };
        });
    }
    /** Log ind med nøgle */
    function webauthnGet(pk) {
        pk.challenge = b64urlToBuf(pk.challenge);
        (pk.allowCredentials || []).forEach(function (c) { c.id = b64urlToBuf(c.id); });
        return navigator.credentials.get({ publicKey: pk }).then(function (cred) {
            return {
                id: bufToB64url(cred.rawId),
                clientDataJSON: bufToB64url(cred.response.clientDataJSON),
                authenticatorData: bufToB64url(cred.response.authenticatorData),
                signature: bufToB64url(cred.response.signature),
                userHandle: cred.response.userHandle ? bufToB64url(cred.response.userHandle) : ''
            };
        });
    }

    /**
     * Talfelter, der kun tager hele tal fra 1 og opefter (class="num-from-1"). Alt andet end
     * cifre fjernes, mens der skrives, og et nul forrest fjernes. Tomt felt er tilladt.
     */
    function numField(name, value, placeholder) {
        return '<input type="text" class="num-from-1" name="' + name + '" inputmode="numeric" pattern="[1-9][0-9]?" maxlength="2" autocomplete="off"' +
            ' title="Et helt tal fra 1 til 99" value="' + (value != null ? esc(String(value)) : '') + '" placeholder="' + esc(placeholder || '') + '">';
    }
    $(document).on('input', 'input.num-from-1', function () {
        var v = this.value.replace(/\D+/g, '').replace(/^0+/, '').slice(0, 2);
        if (v !== this.value) this.value = v;
    });

    /** 2 -> "2 timer", 2.5 -> "2,5 timer", 1 -> "1 time" */
    /** "hver uge", "hver 2. uge", "hver 3. dag" */
    function gapText(n, unit) {
        var w = unit === 'week' ? 'uge' : 'dag';
        return n === 1 ? 'hver ' + w : 'hver ' + n + '. ' + w;
    }

    function hoursText(h) {
        return String(h).replace('.', ',') + (h === 1 ? ' time' : ' timer');
    }

    function hoursBetween(s, e) {
        var a = s.split(':'), b = e.split(':');
        return ((+b[0] * 60 + +b[1]) - (+a[0] * 60 + +a[1])) / 60;
    }

    /**
     * Tjek et kursus' tidsrum mod kursustypen (som serveren gør): tidsrum med både start og slut,
     * hele dagen kun for kursustyper uden standard, og mindst kursustypens minimum varighed.
     * Returnerer en fejltekst eller ''.
     */
    function courseTimeError(cat, start, end, allDay) {
        if (!start && !end) {
            if (!cat) return '';
            if (!allDay) return cat.start ? 'Angiv et tidsrum.' : 'Angiv et tidsrum eller vælg hele dagen.';
            return cat.start ? cat.name + ' har et standardtidsrum, så hele dagen kan ikke vælges.' : '';
        }
        if (!start || !end) return 'Angiv både start og slut.';
        if (end <= start) return 'Slut skal være efter start.';
        if (cat && cat.min_hours && hoursBetween(start, end) + 1e-9 < cat.min_hours) {
            return cat.name + ' skal vare mindst ' + hoursText(cat.min_hours) + '.';
        }
        return '';
    }

    /** "Marts 2027", "Marts–April 2027" eller "December 2027–Januar 2028" */
    function monthText(dates) {
        if (!dates.length) return '';
        dates = dates.slice().sort();
        var cap = function (s) { return s.charAt(0).toUpperCase() + s.slice(1); };
        var a = dates[0].split('-'), b = dates[dates.length - 1].split('-');
        var ma = cap(MONTHS_LONG[+a[1] - 1]), mb = cap(MONTHS_LONG[+b[1] - 1]);
        if (a[0] === b[0] && a[1] === b[1]) return ma + ' ' + a[0];
        return a[0] === b[0] ? ma + '–' + mb + ' ' + a[0] : ma + ' ' + a[0] + '–' + mb + ' ' + b[0];
    }

    /** Foreslået titel: "<kursuskategori> - <måned> <årstal>" */
    function courseTitle(name, dates) {
        var m = monthText(dates);
        return m ? name + ' - ' + m : name;
    }

    return {
        courseTitle: courseTitle, numField: numField, hoursText: hoursText, gapText: gapText, hoursBetween: hoursBetween, courseTimeError: courseTimeError,
        webauthnSupported: webauthnSupported, webauthnCreate: webauthnCreate, webauthnGet: webauthnGet,
        webauthnError: webauthnError,
        esc: esc, richText: richText, parseDate: parseDate, ymd: ymd, fmtDate: fmtDate, fmtTime: fmtTime,
        fmtDateTime: fmtDateTime, optionLabel: optionLabel, api: api, toast: toast, store: store,
        rememberPoll: rememberPoll, forgetPoll: forgetPoll, copy: copy, modal: modal, confirm: confirmBox,
        DAYS: DAYS, MONTHS: MONTHS, MONTHS_LONG: MONTHS_LONG
    };
})(jQuery);
