<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_staff();
page_header('Vagtplaner', 'page-schedules');
?>
<section class="card">
    <h1>Vagtplaner</h1>
    <p class="muted">En vagtplan dækker en måned eller et halvår og får navn efter perioden, fx <em>Marts 2027</em> eller <em>1. halvår 2027</em>.
        Kurser tilknyttes ved at oprette en afstemning af typen <strong>Fast kursus i vagtplan</strong>.</p>
    <p class="muted small">Svarfristen og datoen for tildeling sættes på vagtplanen og gælder alle dens kurser. Instruktørerne prioriterer kurserne
        (1 = primær), og efter svarfristen fordeler du vagterne med <strong>🎯 Fordel vagter</strong>: flest muligt forskellige får deres
        primære kursus, alle får én vagt, før nogen får to, og som hovedregel får ingen mere end én vagt pr. kalendermåned.</p>
    <form id="schedule-add" class="inline-form">
        <label class="field"><span>Periode</span>
            <select name="period_type">
                <option value="month">Måned</option>
                <option value="half">Halvår</option>
            </select>
        </label>
        <label class="field period-month"><span>Måned</span>
            <select name="month">
                <?php foreach (MONTH_NAMES as $i => $m): ?><option value="<?= $i + 1 ?>"><?= h(ucfirst($m)) ?></option><?php endforeach; ?>
            </select>
        </label>
        <label class="field period-half hidden"><span>Halvår</span>
            <select name="half"><option value="1">1. halvår (jan–jun)</option><option value="2">2. halvår (jul–dec)</option></select>
        </label>
        <label class="field"><span>År</span>
            <select name="year">
                <?php for ($y = (int)date('Y') - 1; $y <= (int)date('Y') + 3; $y++): ?>
                    <option value="<?= $y ?>"<?= $y === (int)date('Y') ? ' selected' : '' ?>><?= $y ?></option>
                <?php endfor; ?>
            </select>
        </label>
        <label class="field"><span>Svarfrist</span><input type="datetime-local" name="deadline" required></label>
        <label class="field"><span>Vagter tildeles</span><input type="date" name="assign_date" required></label>
        <button type="submit" class="btn btn-primary">Opret vagtplan</button>
    </form>
    <p class="muted small" id="schedule-name-preview"></p>
</section>
<div id="schedules-app"><div class="loading">Indlæser…</div></div>
<?php
page_footer(['schedules.js']);
