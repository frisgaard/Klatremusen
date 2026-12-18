<?php
declare(strict_types=1);
require __DIR__ . '/lib/bootstrap.php';
require __DIR__ . '/lib/layout.php';

$user = require_page_login();
if (!can_create_polls($user)) {
    http_response_code(403);
    page_header('Ingen adgang');
    echo '<section class="card empty-state"><h1>Ingen adgang</h1><p>Kun administratorer og koordinatorer kan oprette afstemninger.</p><a class="btn btn-primary" href="index.php">Til forsiden</a></section>';
    page_footer();
    exit;
}

page_header('Ny afstemning', 'page-create');
?>
<section class="hero">
    <h1>Ny afstemning</h1>
    <p>Vælg mulige tidspunkter, del linket, og se hvornår flest kan.</p>
</section>

<form id="create-form" class="card" novalidate data-categories="<?= h(json_encode(categories_public(), JSON_UNESCAPED_UNICODE)) ?>">
    <div class="step">
        <h2><span class="step-no">1</span> Hvad skal I aftale?</h2>
        <label class="field">
            <span>Titel <em>*</em></span>
            <input type="text" name="title" maxlength="200" placeholder="Fx Julefrokost i afdelingen" required>
        </label>
        <label class="field">
            <span>Beskrivelse</span>
            <textarea name="description" rows="3" maxlength="5000" placeholder="Hvad handler det om? (valgfrit)"></textarea>
        </label>
        <div class="field-row">
            <label class="field">
                <span>Sted</span>
                <input type="text" name="location" maxlength="300" placeholder="Fx Mødelokale 2 eller Teams">
            </label>
            <label class="field">
                <span>Arrangør</span>
                <input type="text" name="author_name" maxlength="80" value="<?= h($user['name']) ?>">
            </label>
        </div>
    </div>

    <div class="step">
        <h2><span class="step-no">2</span> Muligheder</h2>
        <div class="tabs" role="tablist">
            <button type="button" class="tab active" data-type="date" role="tab">📅 Datoer og tidspunkter</button>
            <button type="button" class="tab" data-type="text" role="tab">📝 Tekstvalg</button>
        </div>

        <div class="pane" data-pane="date">
            <p class="hint">Klik på de datoer der kan komme på tale. Tilføj tidspunkter, eller lad datoen stå som "hele dagen". Vælg kursus for hver dato.<?php
            $defaults = array_filter(categories_all(), fn($c) => $c['default_start']);
            if ($defaults): ?> Uden tidspunkt bruges <?= implode(', ', array_map(fn($c) => '<strong>' . h($c['name']) . '</strong> ' . h($c['default_start'] . '–' . $c['default_end']), $defaults)) ?>.<?php endif; ?></p>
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

        <div class="pane hidden" data-pane="text">
            <p class="hint">Fx restaurantforslag, menuer eller andre valgmuligheder.</p>
            <div id="text-options" class="text-options"></div>
            <button type="button" class="btn btn-small btn-ghost" id="add-text-option">+ Tilføj mulighed</button>
        </div>
    </div>

    <div class="step">
        <h2><span class="step-no">3</span> Indstillinger</h2>
        <label class="check"><input type="checkbox" name="allow_maybe" checked> Tillad svaret <strong>"Hvis nødvendigt"</strong></label>
        <label class="check"><input type="checkbox" name="hide_results"> Skjul svar for deltagerne (kun du kan se resultatet)</label>
        <label class="check"><input type="checkbox" id="use-limit"> Begræns antal "ja" pr. mulighed
            <input type="number" name="limit_per_option" min="1" max="10000" value="1" class="input-small" disabled>
        </label>
        <label class="check"><input type="checkbox" id="use-deadline"> Svarfrist
            <input type="datetime-local" name="deadline" class="input-medium" disabled>
        </label>
    </div>

    <div class="form-actions">
        <button type="submit" class="btn btn-primary btn-large">Opret afstemning</button>
    </div>
</form>
<?php
page_footer(['create.js']);
