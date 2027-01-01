<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_login();
if (!can_create_polls($user) && can_elevate_further($user)) {
    elevation_required($user);
}
if (!can_create_polls($user)) {
    http_response_code(403);
    page_header('Ingen adgang');
    echo '<section class="card empty-state"><h1>Ingen adgang</h1><p>Kun administratorer og koordinatorer kan oprette afstemninger.</p><a class="btn btn-primary" href="./">Til forsiden</a></section>';
    page_footer();
    exit;
}

$kind = ($_GET['kind'] ?? '') === 'fixed' ? 'fixed' : 'suggest';
$scheduleId = (int)($_GET['schedule'] ?? 0);
$schedules = schedules_open();

page_header('Ny afstemning', 'page-create');
?>
<section class="hero">
    <h1>Ny afstemning</h1>
    <p>Foreslå datoer til et kursus, eller opret et fast kursus i en vagtplan.</p>
</section>

<form id="create-form" class="card" novalidate
      data-categories="<?= h(json_encode(categories_public(), JSON_UNESCAPED_UNICODE)) ?>"
      data-schedules="<?= h(json_encode($schedules, JSON_UNESCAPED_UNICODE)) ?>"
      data-schedule="<?= $scheduleId ?>">
    <div class="step">
        <h2><span class="step-no">1</span> Type</h2>
        <div class="kind-choice" role="radiogroup">
            <label class="kind-card"><input type="radio" name="kind" value="suggest"<?= $kind === 'suggest' ? ' checked' : '' ?>>
                <strong>📅 Forslag til datoer</strong>
                <span class="muted small">Vælg flere mulige datoer og tidspunkter. Deltagerne svarer, hvornår de kan.</span></label>
            <label class="kind-card"><input type="radio" name="kind" value="fixed"<?= $kind === 'fixed' ? ' checked' : '' ?>>
                <strong>📌 Fast kursus i vagtplan</strong>
                <span class="muted small">Én dato og ét tidsrum pr. gang i en vagtplan (kursustypen bestemmer antal gange). Tidspunkterne må ikke være booket i forvejen.</span></label>
        </div>
    </div>

    <div class="step">
        <h2><span class="step-no">2</span> Kursus</h2>
        <div class="field-row">
            <label class="field">
                <span>Titel <em>*</em></span>
                <input type="text" name="title" maxlength="200" placeholder="Udfyldes med kursustype og måned, fx K1 - Marts 2027" required>
            </label>
            <label class="field">
                <span>Kursuskategori <em>*</em></span>
                <select name="category_id" required>
                    <option value="">Vælg…</option>
                    <?php foreach (categories_all() as $c): ?><option value="<?= $c['id'] ?>"><?= h($c['name']) ?></option><?php endforeach; ?>
                </select>
            </label>
        </div>
        <label class="field">
            <span>Beskrivelse</span>
            <textarea name="description" rows="3" maxlength="5000" placeholder="Hvad handler det om? (valgfrit)"></textarea>
        </label>
        <div class="field-row">
            <label class="field">
                <span>Sted</span>
                <input type="text" name="location" maxlength="300" placeholder="Fx Klatrehallen">
            </label>
            <label class="field">
                <span>Arrangør</span>
                <input type="text" name="author_name" maxlength="80" value="<?= h($user['name']) ?>">
            </label>
        </div>
    </div>

    <div class="step">
        <h2><span class="step-no">3</span> <span class="kind-suggest">Datoer</span><span class="kind-fixed">Vagtplan, datoer og tidsrum</span></h2>

        <div class="pane kind-suggest">
            <p class="hint">Klik på de datoer, der kan komme på tale. Hver dato skal have et tidsrum – eller hele dagen, hvis kursustypen ikke har et standardtidsrum.
                <span id="suggest-default"></span> Overlapper en dato med en anden afstemning, får du en advarsel.</p>
            <div class="date-picker">
                <div id="calendar" class="calendar"></div>
                <div class="date-list-wrap">
                    <div id="date-list" class="date-list"></div>
                    <div class="date-tools hidden">
                        <button type="button" class="btn btn-small btn-ghost" id="copy-times">Kopiér tidspunkter fra første dato til alle</button>
                        <button type="button" class="btn btn-small btn-ghost" id="clear-dates">Ryd alle</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="pane kind-fixed">
            <?php if (!$schedules): ?>
                <div class="alert">Der er ingen aktive vagtplaner. <a href="schedules">Opret en vagtplan</a> først.</div>
            <?php else: ?>
            <div class="field-row">
                <label class="field"><span>Vagtplan <em>*</em></span>
                    <select name="schedule_id">
                        <option value="">Vælg…</option>
                        <?php foreach ($schedules as $sch): ?>
                            <option value="<?= $sch['id'] ?>"<?= $sch['id'] === $scheduleId ? ' selected' : '' ?>><?= h($sch['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </div>
            <p class="hint" id="fixed-deadlines"></p>
            <p class="hint" id="fixed-info"></p>
            <div id="fixed-sessions" class="fixed-sessions"></div>
            <p class="hint">Hver gang skal have et tidsrum (forudfyldt med kursustypens standard) – eller hele dagen, hvis kursustypen ikke har et standardtidsrum. Tidspunkterne må ikke overlappe andre kurser eller afstemninger.</p>
            <div id="fixed-conflicts"></div>
            <?php endif; ?>
        </div>
    </div>

    <div class="step">
        <h2><span class="step-no">4</span> Frister og indstillinger</h2>
        <div class="field-row kind-suggest">
            <label class="field"><span>Sidste svarfrist <em>*</em></span><input type="datetime-local" name="deadline" required></label>
            <label class="field"><span>Tildeling af vagter <em>*</em></span><input type="date" name="assign_date" required></label>
        </div>
        <p class="hint kind-fixed">Svarfrist og tildeling af vagter følger vagtplanen. Instruktørerne svarer ved at prioritere vagtplanens kurser (1 = primær).</p>
        <label class="check kind-suggest"><input type="checkbox" name="allow_maybe" checked> Tillad svaret <strong>"Hvis nødvendigt"</strong></label>
        <label class="check"><input type="checkbox" name="hide_results"> Skjul svar for deltagerne (kun du kan se resultatet)</label>
        <label class="check kind-suggest"><input type="checkbox" id="use-limit"> Begræns antal "ja" pr. mulighed
            <input type="number" name="limit_per_option" min="1" max="10000" value="1" class="input-small" disabled>
        </label>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary btn-large">Opret afstemning</button>
    </div>
</form>
<?php
page_footer(['create.js']);
