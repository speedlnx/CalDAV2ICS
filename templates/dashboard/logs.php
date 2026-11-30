<?php

use App\Support\View;

/** @var array<string, mixed> $connection */
/** @var list<array<string, mixed>> $logs */
?>
<div class="page-header">
    <div>
        <h1>Log sincronizzazioni: <?= View::e((string) $connection['name']) ?></h1>
        <p class="subtitle">Ultimi <?= count($logs) ?> tentativi di sincronizzazione (nessuna credenziale registrata).</p>
    </div>
    <a href="/dashboard" class="btn btn-secondary">&larr; Torna alla dashboard</a>
</div>

<section class="card">
    <?php if ($logs === []): ?>
        <p class="text-muted">Nessun log disponibile per questa connessione.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="data-table">
                <thead>
                <tr>
                    <th>Data/Ora (UTC)</th>
                    <th>Trigger</th>
                    <th>Esito</th>
                    <th>Eventi</th>
                    <th>Durata</th>
                    <th>Dettagli</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($logs as $log): ?>
                    <tr>
                        <td><?= View::e((string) $log['synced_at']) ?></td>
                        <td><code><?= View::e((string) $log['trigger_type']) ?></code></td>
                        <td>
                            <span class="badge <?= $log['status'] === 'success' ? 'badge-success' : 'badge-error' ?>">
                                <?= $log['status'] === 'success' ? 'OK' : 'Errore' ?>
                            </span>
                        </td>
                        <td><?= (int) $log['event_count'] ?></td>
                        <td><?= (int) $log['duration_ms'] ?> ms</td>
                        <td><?= View::e((string) ($log['message'] ?? '')) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
