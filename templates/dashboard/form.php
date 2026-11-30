<?php

use App\Caldav\CaldavTestResult;
use App\Support\View;

/** @var string $mode */
/** @var int|null $connectionId */
/** @var array<string, string> $form */
/** @var list<string> $errors */
/** @var CaldavTestResult|null $testResult */
/** @var string $csrfToken */

$isEdit = $mode === 'edit';
$saveAction = $isEdit ? '/connections/' . (int) $connectionId : '/connections';
?>
<div class="page-header">
    <div>
        <h1><?= $isEdit ? 'Modifica connessione CalDAV' : 'Nuova connessione CalDAV' ?></h1>
        <p class="subtitle">Inserisci i parametri CalDAV (es. Tweppy). Le credenziali sono cifrate con libsodium.</p>
    </div>
    <a href="/dashboard" class="btn btn-secondary">&larr; Torna alla dashboard</a>
</div>

<?php if ($errors !== []): ?>
    <div class="alert alert-error" role="alert">
        <ul>
            <?php foreach ($errors as $err): ?>
                <li><?= View::e($err) ?></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if ($testResult !== null): ?>
    <div class="alert <?= $testResult->ok ? 'alert-success' : 'alert-error' ?>" role="alert">
        <strong><?= $testResult->ok ? 'Test riuscito:' : 'Test fallito:' ?></strong>
        <?= View::e($testResult->message) ?>
        <?php if ($testResult->resolvedUrl): ?>
            <div class="test-detail">URL calendario risolto: <code><?= View::e($testResult->resolvedUrl) ?></code></div>
        <?php endif; ?>
        <?php if ($testResult->discoveredCalendars !== []): ?>
            <div class="test-detail">
                Calendari individuati sul server:
                <ul>
                    <?php foreach ($testResult->discoveredCalendars as $cal): ?>
                        <li>
                            <strong><?= View::e($cal['name']) ?></strong>
                            — <code><?= View::e($cal['url']) ?></code>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

<section class="card form-card">
    <form method="post" action="<?= View::e($saveAction) ?>" class="stack-form">
        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
        <?php if ($isEdit): ?>
            <input type="hidden" name="connection_id" value="<?= (int) $connectionId ?>">
        <?php endif; ?>

        <label class="field">
            <span>Nome visualizzato del calendario *</span>
            <input type="text" name="name" required maxlength="150"
                   placeholder="Es. Lavoro Tweppy"
                   value="<?= View::e($form['name'] ?? '') ?>">
            <small>Comparirà come <code>X-WR-CALNAME</code> nel feed ICS.</small>
        </label>

        <label class="field">
            <span>URL Server CalDAV (HTTPS) *</span>
            <input type="url" name="caldav_url" required maxlength="500"
                   placeholder="https://caldav.tweppy.example/dav/calendars/utente/"
                   value="<?= View::e($form['caldav_url'] ?? '') ?>">
            <small>Puoi inserire l'URL diretto del calendario o la root/principal CalDAV del servizio.</small>
        </label>

        <label class="field">
            <span>Nome calendario / Collection (opzionale)</span>
            <input type="text" name="calendar_collection" maxlength="255"
                   placeholder="Es. default oppure il display name del calendario"
                   value="<?= View::e($form['calendar_collection'] ?? '') ?>">
            <small>Necessario se il server ospita più calendari sullo stesso account.</small>
        </label>

        <div class="two-cols">
            <label class="field">
                <span>Username CalDAV *</span>
                <input type="text" name="username" required maxlength="255" autocomplete="off"
                       value="<?= View::e($form['username'] ?? '') ?>">
            </label>

            <label class="field">
                <span><?= $isEdit ? 'Nuova password (lascia vuoto per mantenere quella attuale)' : 'Password / App-password CalDAV *' ?></span>
                <input type="password" name="password" <?= $isEdit ? '' : 'required' ?> maxlength="512" autocomplete="new-password">
            </label>
        </div>

        <label class="field">
            <span>Intervallo REFRESH-INTERVAL suggerito (minuti)</span>
            <input type="number" name="refresh_interval_minutes" min="5" max="1440" required
                   value="<?= View::e($form['refresh_interval_minutes'] ?? '15') ?>">
            <small>Il cron di server aggiorna comunque ogni 15 minuti; Google Calendar effettua il polling autonomamente.</small>
        </label>

        <div class="form-actions">
            <button type="submit" formaction="/connections/test" formnovalidate class="btn btn-secondary">
                Testa connessione CalDAV
            </button>
            <button type="submit" class="btn btn-primary">
                <?= $isEdit ? 'Salva modifiche' : 'Salva e sincronizza' ?>
            </button>
        </div>
    </form>
</section>
