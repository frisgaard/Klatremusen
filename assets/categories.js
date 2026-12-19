/* Kursuskategorier – alle ansatte kan se, kun administratorer kan rette */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#categories-app');
    var data = null;

    function load() {
        return A.api('categories_list', {}).done(function (d) { data = d; render(); });
    }

    function levelName(id) {
        var l = data.levels.filter(function (x) { return x.id === id; })[0];
        return l ? l.name : '?';
    }

    function render() {
        var h = '<section class="card"><h2>Kurser <span class="muted">(' + data.categories.length + ')</span></h2>';
        if (!data.categories.length) {
            h += '<p class="muted">Der er ingen kursuskategorier.</p>';
        } else {
            h += '<div class="table-scroll"><table class="list categories-table"><thead><tr><th>Navn</th><th>Standardtid</th><th>Bemanding</th><th>Kræver niveauer</th><th>Bruges i</th>' +
                (data.can_edit ? '<th></th>' : '') + '</tr></thead><tbody>';
            data.categories.forEach(function (c) {
                h += '<tr data-id="' + c.id + '"><td><span class="cat-pill cat-' + esc(c.color) + '">' + esc(c.name) + '</span></td>' +
                    '<td>' + (c.start ? esc(c.start) + '–' + esc(c.end) : '<span class="muted">Hele dagen</span>') + '</td>' +
                    '<td>' + staffing(c) + '</td>' +
                    '<td>' + (c.level_ids.length ? c.level_ids.map(function (id) { return '<span class="level-badge">' + esc(levelName(id)) + '</span>'; }).join(' ')
                        : '<span class="muted">Ingen – alle kan se</span>') + '</td>' +
                    '<td>' + c.polls + (c.polls === 1 ? ' afstemning' : ' afstemninger') + '</td>' +
                    (data.can_edit ? '<td><div class="actions"><button type="button" class="btn btn-tiny" data-act="edit">Rediger</button>' +
                        '<button type="button" class="btn btn-tiny btn-danger" data-act="delete">Slet</button></div></td>' : '') +
                    '</tr>';
            });
            h += '</tbody></table></div>';
        }
        $app.html(h + '</section>');
    }

    function staffing(c) {
        var p = [];
        p.push(c.instructors_wanted != null ? c.instructors_wanted + (c.instructors_wanted === 1 ? ' instruktør' : ' instruktører') : '<span class="muted">Antal ikke angivet</span>');
        p.push(c.trainees_max == null ? '<span class="muted">føl: ingen grænse</span>' : (c.trainees_max ? 'max ' + c.trainees_max + ' føl' : 'ingen føl'));
        if (c.helpers_allowed) p.push('hjælpere tilladt');
        return p.join(' · ');
    }

    function catById(id) { return data.categories.filter(function (c) { return c.id === +id; })[0]; }

    function edit(c) {
        var colors = Object.keys(data.colors).map(function (k) {
            return '<option value="' + esc(k) + '">' + esc(data.colors[k]) + '</option>';
        }).join('');
        var levels = data.levels.length
            ? '<select name="level_id"><option value="">Intet krav – alle kan se kurset</option>' + data.levels.map(function (l) {
                return '<option value="' + l.id + '">' + new Array(l.depth + 1).join('\u00a0\u00a0\u00a0\u00a0') + (l.depth ? '↳ ' : '') + esc(l.name) + '</option>';
            }).join('') + '</select>'
            : '<p class="muted small">Der er ingen instruktørniveauer endnu – opret dem under <a href="levels.php">Niveauer</a>.</p>';
        var several = c && c.level_ids.length > 1
            ? '<div class="alert">Kurset kræver i dag flere niveauer: <strong>' + c.level_ids.map(function (id) { return esc(levelName(id)); }).join(', ') +
              '</strong>. Et kursus kan nu kun kræve ét. Vælg det rigtige – de andre fjernes, når du gemmer.</div>' : '';
        var $m = A.modal(c ? 'Rediger ' + c.name : 'Ny kursuskategori', '<form class="stack">' +
            '<label class="field"><span>Navn</span><input type="text" name="name" maxlength="60" required></label>' +
            '<label class="field"><span>Farve</span><select name="color">' + colors + '</select></label>' +
            '<fieldset class="field"><legend>Standardtidsrum (hvis arrangøren ikke vælger et)</legend><div class="time-range">' +
            '<input type="time" name="start" aria-label="Start"> – <input type="time" name="end" aria-label="Slut"></div>' +
            '<span class="muted small">Lad begge felter være tomme for “hele dagen”.</span></fieldset>' +
            '<div class="field-row">' +
            '<label class="field"><span>Ønskede instruktører</span>' + A.numField('instructors_wanted', null, 'Ikke angivet') + '</label>' +
            '<label class="field"><span>Max antal føl</span>' + A.numField('trainees_max', null, 'Ingen grænse') + '</label></div>' +
            '<span class="muted small">Kun hele tal fra 1. Antallet af instruktører er et mål, der vises på hver dato. Max antal føl er et loft: når det er nået, kan flere føl ikke svare ja. Tomt felt = ikke angivet / ingen grænse. Begge kan overskrives for det enkelte kursus under <em>Bemanding</em> på afstemningen.</span>' +
            '<label class="check"><input type="checkbox" name="helpers_allowed"> Hjælpere med sikringskursus tilladt</label>' +
            '<span class="muted small">Mangler kurset instruktører få dage før, efterlyses hjælpere på klubbens Facebook-side. Ellers får administratorer og koordinatorer en advarsel på mail.</span>' +
            '<label class="field"><span>Kræver instruktørniveau</span>' + levels + '</label>' + several +
            '<span class="muted small">Kun brugere med niveauet – direkte eller gennem et højere niveau, der arver det – kan se afstemninger med kurset. Vælg derfor det laveste niveau, der kan undervise på kurset.</span>' +
            '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
        var f = $m.find('form')[0];
        if (c) {
            f.name.value = c.name; f.color.value = c.color;
            f.start.value = c.start || ''; f.end.value = c.end || '';
            f.instructors_wanted.value = c.instructors_wanted != null ? c.instructors_wanted : '';
            f.trainees_max.value = c.trainees_max != null ? c.trainees_max : '';
            f.helpers_allowed.checked = !!c.helpers_allowed;
            if (f.level_id) f.level_id.value = c.level_ids.length ? String(c.level_ids[0]) : '';
        }
        $(f).on('submit', function (e) {
            e.preventDefault();
            A.api('category_save', {
                category_id: c ? c.id : 0, name: f.name.value, color: f.color.value, start: f.start.value, end: f.end.value,
                instructors_wanted: f.instructors_wanted.value, trainees_max: f.trainees_max.value,
                helpers_allowed: f.helpers_allowed.checked,
                level_id: f.level_id ? f.level_id.value : ''
            }).done(function () { $m.close(); A.toast('Gemt', 'success'); load(); });
        });
    }

    $('#category-add').on('click', function () { edit(null); });

    $app.on('click', '[data-act]', function () {
        var c = catById($(this).closest('tr').data('id'));
        if ($(this).data('act') === 'edit') {
            edit(c);
        } else {
            var msg = 'Slet kursuskategorien "' + c.name + '"?';
            if (c.polls) msg += '\n\nDen bruges i ' + c.polls + (c.polls === 1 ? ' afstemning' : ' afstemninger') + '. Datoerne bliver stående uden kursus.';
            if (confirm(msg)) {
                A.api('category_delete', { category_id: c.id }).done(function () { A.toast('Kursuskategorien er slettet', 'success'); load(); });
            }
        }
    });

    load();
});
