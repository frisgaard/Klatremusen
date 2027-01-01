/* Instruktørniveauer (hierarkiske) – alle ansatte kan se, kun administratorer kan rette */
$(function () {
    'use strict';
    var A = window.klatremusen, esc = A.esc;
    var $app = $('#levels-app');
    var data = null;

    function load() {
        return A.api('levels_list', {}).done(function (d) { data = d; render(); });
    }

    function levelById(id) { return data.levels.filter(function (l) { return l.id === +id; })[0]; }
    function names(ids) { return ids.map(function (id) { return levelById(id).name; }); }

    /** Er `id` niveauet selv eller et underniveau af `root`? */
    function isSelfOrBelow(id, root) {
        var l = levelById(id);
        return l.id === root || l.inherits.indexOf(root) >= 0;
    }

    /** <option>-liste over niveauer i træorden; `exclude` udelader et niveau og dets underniveauer */
    function parentOptions(selected, exclude) {
        return '<option value="">Intet – bundniveau</option>' + data.levels.filter(function (l) {
            return !exclude || !isSelfOrBelow(l.id, exclude);
        }).map(function (l) {
            return '<option value="' + l.id + '"' + (l.id === selected ? ' selected' : '') + '>' +
                new Array(l.depth + 1).join('\u00a0\u00a0\u00a0') + esc(l.name) + '</option>';
        }).join('');
    }

    function render() {
        $('#level-add [name=parent_id]').html(parentOptions(null, null));
        var h = '<section class="card"><h2>Niveauer <span class="muted">(' + data.levels.length + ')</span></h2>';
        if (!data.levels.length) {
            h += '<p class="muted">Der er ingen instruktørniveauer endnu. Så længe ingen kursuskategori kræver et niveau, kan alle se alle afstemninger.</p>';
        } else {
            h += '<div class="table-scroll"><table class="list levels-table"><thead><tr><th>Navn</th><th>Kan også (arver)</th><th>Brugere</th><th>Kræves af</th>' +
                (data.can_edit ? '<th></th>' : '') + '</tr></thead><tbody>';
            // Det niveau med flest underniveauer først, og under det de niveauer, det arver fra
            data.tree.forEach(function (r) {
                var l = levelById(r.id);
                var name = '<span class="level-tree" style="padding-left:' + (r.depth * 22) + 'px">' +
                    (r.depth ? '<span class="tree-mark" aria-hidden="true">└</span>' : '') +
                    '<span class="level-badge' + (r.repeat ? ' level-inherited' : '') + '">' + esc(l.name) + '</span>' +
                    (r.repeat ? ' <span class="muted small nowrap">– se ovenfor</span>' : '') + '</span>';
                if (r.repeat) {
                    h += '<tr class="level-repeat' + (r.depth ? '' : ' level-top') + '"><td>' + name + '</td><td colspan="' + (data.can_edit ? 4 : 3) + '"></td></tr>';
                    return;
                }
                h += '<tr data-id="' + l.id + '"' + (r.depth ? '' : ' class="level-top"') + '><td>' + name + '</td>' +
                    '<td>' + (l.inherits.length ? names(l.inherits).map(function (n) { return '<span class="level-badge level-inherited">' + esc(n) + '</span>'; }).join(' ')
                        : '<span class="muted">–</span>') + '</td>' +
                    '<td>' + l.users + '</td><td>' + (l.categories ? esc(l.categories) : '<span class="muted">Intet kursus</span>') + '</td>' +
                    (data.can_edit ? '<td><div class="actions"><button type="button" class="btn btn-tiny" data-act="edit">Rediger</button>' +
                        '<button type="button" class="btn btn-tiny btn-danger" data-act="delete">Slet</button></div></td>' : '') +
                    '</tr>';
            });
            h += '</tbody></table></div>';
        }
        $app.html(h + '</section>');
    }

    $('#level-add').on('submit', function (e) {
        e.preventDefault();
        var f = this;
        A.api('level_save', { name: f.name.value, parent_id: +f.parent_id.value || 0 })
            .done(function () { f.reset(); A.toast('Niveauet er oprettet', 'success'); load(); });
    });

    $app.on('click', '[data-act]', function () {
        var l = levelById($(this).closest('tr').data('id'));
        if ($(this).data('act') === 'edit') {
            var $m = A.modal('Rediger niveau', '<form class="stack">' +
                '<label class="field"><span>Navn</span><input type="text" name="name" maxlength="80" required></label>' +
                '<label class="field"><span>Arver fra</span><select name="parent_id">' + parentOptions(l.parent_id, l.id) + '</select></label>' +
                '<p class="muted small">Niveauet kan alt det valgte niveau kan, og alt det det selv arver. Et niveau kan ikke arve fra sine egne underniveauer.</p>' +
                '<div class="form-actions"><button type="button" class="btn modal-close">Annullér</button><button type="submit" class="btn btn-primary">Gem</button></div></form>');
            var f = $m.find('form')[0];
            f.name.value = l.name;
            $(f).on('submit', function (e) {
                e.preventDefault();
                A.api('level_save', { level_id: l.id, name: f.name.value, parent_id: +f.parent_id.value || 0 })
                    .done(function () { $m.close(); A.toast('Gemt', 'success'); load(); });
            });
        } else {
            var kids = data.levels.filter(function (x) { return x.parent_id === l.id; });
            var msg = 'Slet niveauet "' + l.name + '"?';
            if (l.users) msg += '\n\n' + l.users + (l.users === 1 ? ' bruger mister' : ' brugere mister') + ' niveauet.';
            if (l.categories) msg += '\n\nKravet fjernes fra: ' + l.categories + '.';
            if (kids.length) msg += '\n\n' + names(kids.map(function (k) { return k.id; })).join(', ') + ' arver herefter fra ' +
                (l.parent_id ? '"' + levelById(l.parent_id).name + '"' : 'intet niveau') + '.';
            A.confirm(msg, 'Slet', true).done(function () {
                A.api('level_delete', { level_id: l.id }).done(function () { A.toast('Niveauet er slettet', 'success'); load(); });
            });
        }
    });

    load();
});
