<?php

use App\Support\View;

/** @var list<array<string, mixed>> $connections */
/** @var string $csrfToken */
?>
<div class="page-header">
    <div>
        <h1>Connessioni CalDAV</h1>
        <p class="subtitle">Collega Tweppy o qualsiasi server CalDAV e importa l'URL ICS in Google Calendar (&ldquo;Da URL&rdquo;).</p>
    </div>
    <a href="/connections/new" class="btn btn-primary">+ Nuova connessione</a>
</div>

<?php if ($connections === []): ?>
    <div class="card empty-state">
        <h2>Nessuna connessione configurata</h2>
        <p>Aggiungi il tuo primo calendario CalDAV (es. Tweppy) per generare il feed ICS pubblico in sola lettura.</p>
        <a href="/connections/new" class="btn btn-primary">Configura connessione</a>
    </div>
<?php else: ?>
    <div class="connections-grid">
        <?php foreach ($connections as $conn): ?>
            <?php
            $id = (int) $conn['id'];
            $isActive = ((int) $conn['feed_active']) === 1;
            $status = (string) ($conn['last_sync_status'] ?? 'never');
            $badgeClass = match ($status) {
                'success' => 'badge-success',
                'error' => 'badge-error',
                default => 'badge-neutral',
            };
            $statusLabel = match ($status) {
                'success' => 'Sincronizzato',
                'error' => 'Errore',
                default => 'Mai sincronizzato',
            };
            ?>
            <article class="card connection-card">
                <div class="conn-head">
                    <div>
                        <h2><?= View::e((string) $conn['name']) ?></h2>
                        <div class="meta-line">
                            <span>Server: <code><?= View::e((string) $conn['caldav_url']) ?></code></span>
                            <?php if ((string) $conn['calendar_collection'] !== ''): ?>
                                <span>&middot; Collection: <code><?= View::e((string) $conn['calendar_collection']) ?></code></span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="badges">
                        <span class="badge <?= $isActive ? 'badge-active' : 'badge-inactive' ?>">
                            <?= $isActive ? 'Feed attivo' : 'Feed disattivato' ?>
                        </span>
                        <span class="badge <?= $badgeClass ?>"><?= View::e($statusLabel) ?></span>
                    </div>
                </div>

                <div class="sync-stats">
                    <div>
                        <span class="label">Ultima sync</span>
                        <strong><?= $conn['last_sync_at'] ? View::e((string) $conn['last_sync_at']) . ' UTC' : '—' ?></strong>
                    </div>
                    <div>
                        <span class="label">Eventi nel feed</span>
                        <strong><?= (int) ($conn['last_event_count'] ?? 0) ?></strong>
                    </div>
                    <div>
                        <span class="label">Intervallo (RFC)</span>
                        <strong><?= (int) $conn['refresh_interval_minutes'] ?> min</strong>
                    </div>
                </div>

                <?php if (!empty($conn['last_sync_message'])): ?>
                    <p class="sync-message <?= $status === 'error' ? 'text-error' : 'text-muted' ?>">
                        <?= View::e((string) $conn['last_sync_message']) ?>
                    </p>
                <?php endif; ?>

                <div class="feed-box">
                    <label class="label" for="feed-url-<?= $id ?>">URL Feed ICS (sola lettura — non condividere pubblicamente)</label>
                    <div class="copy-row">
                        <input id="feed-url-<?= $id ?>" type="text" readonly value="<?= View::e((string) $conn['feed_url']) ?>">
                        <button type="button" class="btn btn-secondary btn-copy" data-copy-target="feed-url-<?= $id ?>">Copia URL</button>
                    </div>
                </div>

                <div class="conn-actions">
                    <form method="post" action="/connections/<?= $id ?>/sync" class="inline-form">
                        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
                        <button type="submit" class="btn btn-primary btn-sm">Sincronizza ora</button>
                    </form>

                    <form method="post" action="/connections/<?= $id ?>/toggle" class="inline-form">
                        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
                        <button type="submit" class="btn btn-secondary btn-sm">
                            <?= $isActive ? 'Disattiva feed' : 'Attiva feed' ?>
                        </button>
                    </form>

                    <form method="post" action="/connections/<?= $id ?>/regenerate-token" class="inline-form"
                          data-confirm="Rigenerando il token il vecchio URL ICS smetterà immediatamente di funzionare e dovrai riaggiungere il calendario in Google Calendar. Continuare?">
                        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
                        <button type="submit" class="btn btn-warning btn-sm">Rigenera token</button>
                    </form>

                    <a href="/connections/<?= $id ?>/edit" class="btn btn-secondary btn-sm">Modifica</a>
                    <a href="/connections/<?= $id ?>/logs" class="btn btn-secondary btn-sm">Log</a>

                    <form method="post" action="/connections/<?= $id ?>/delete" class="inline-form"
                          data-confirm="Eliminare definitivamente questa connessione e il suo feed ICS?">
                        <input type="hidden" name="_csrf" value="<?= View::e($csrfToken) ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Elimina</button>
                    </form>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
