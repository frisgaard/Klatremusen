<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_staff();
page_header('Vagtplaner', 'page-schedules');
?>
<div class="page-tabs" role="tablist" aria-label="Vagtplaner">
    <button type="button" role="tab" id="tab-plan" data-tab="plan" aria-controls="panel-plan" aria-selected="true" class="active">Fast vagtplan</button>
    <button type="button" role="tab" id="tab-single" data-tab="single" aria-controls="panel-single" aria-selected="false" tabindex="-1">Enkeltkurser</button>
</div>
<div id="panel-plan" role="tabpanel" aria-labelledby="tab-plan">
<section class="card">
    <h1>Fast vagtplan</h1>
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
</div>
<div id="panel-single" role="tabpanel" aria-labelledby="tab-single" hidden>
    <section class="card">
        <h1>Enkeltkurser</h1>
        <p class="muted">Kurser, hvor instruktørerne svarer på <strong>forslag til datoer</strong>. Når svarfristen er overskredet, finder
            <strong>🎯 Find bedste dato</strong> de datoer, der kan bemandes bedst, og fordeler vagterne.</p>
        <p class="muted small"><em>Ja</em> tæller som 1. prioritet (primær) og <em>Hvis nødvendigt</em> som 2. Der vælges lige så mange datoer,
            som kursustypen har gange. Reglerne er de samme som i den faste vagtplan: flest muligt får deres primære ønske, alle får én vagt,
            før nogen får to, og som hovedregel får ingen mere end én vagt pr. kalendermåned.</p>
        <a class="btn btn-small btn-primary" href="new?kind=suggest">+ Nyt enkeltkursus</a>
    </section>
    <div id="single-app"><div class="loading">Indlæser…</div></div>
</div>
<?php
page_footer(['schedules.js', 'single.js']);
