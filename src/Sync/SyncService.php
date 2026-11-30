<?php

declare(strict_types=1);

namespace App\Sync;

use App\Caldav\CaldavClientInterface;
use App\Connection\ConnectionRepository;
use App\Connection\ConnectionService;
use App\Ics\IcsGenerator;
use App\Ics\IcsStorage;
use App\Support\LogSanitizer;
use Throwable;

/**
 * Orchestrates CalDAV fetch -> RFC 5545 ICS generation -> atomic storage -> sanitized audit logs.
 */
final class SyncService
{
    private ConnectionRepository $connections;
    private ConnectionService $connectionService;
    private CaldavClientInterface $caldavClient;
    private IcsGenerator $icsGenerator;
    private IcsStorage $icsStorage;
    private SyncLogRepository $syncLogs;
    private int $logRetentionPerConn;

    public function __construct(
        ConnectionRepository $connections,
        ConnectionService $connectionService,
        CaldavClientInterface $caldavClient,
        IcsGenerator $icsGenerator,
        IcsStorage $icsStorage,
        SyncLogRepository $syncLogs,
        int $logRetentionPerConn = 100
    ) {
        $this->connections = $connections;
        $this->connectionService = $connectionService;
        $this->caldavClient = $caldavClient;
        $this->icsGenerator = $icsGenerator;
        $this->icsStorage = $icsStorage;
        $this->syncLogs = $syncLogs;
        $this->logRetentionPerConn = max(10, $logRetentionPerConn);
    }

    /**
     * @param array<string, mixed> $connection
     */
    public function syncConnection(array $connection, string $triggerType = 'cron'): SyncResult
    {
        $startedAt = microtime(true);
        $nowDb = gmdate('Y-m-d H:i:s');
        $connId = (int) $connection['id'];
        $userId = (int) $connection['user_id'];

        $username = '';
        $password = '';

        try {
            $creds = $this->connectionService->decryptCredentials($connection);
            $username = $creds['username'];
            $password = $creds['password'];

            $rawPayloads = $this->caldavClient->fetchEvents(
                (string) $connection['caldav_url'],
                $username,
                $password,
                (string) ($connection['calendar_collection'] ?? '')
            );

            $generated = $this->icsGenerator->generate(
                (string) $connection['name'],
                $rawPayloads,
                (int) ($connection['refresh_interval_minutes'] ?? 15)
            );

            $this->icsStorage->write($connId, $generated->content);

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $message = sprintf('Sincronizzati %d eventi.', $generated->eventCount);
            if ($generated->warnings !== []) {
                $message .= ' Avvisi: ' . LogSanitizer::sanitize(implode('; ', $generated->warnings), [$username, $password]);
            }

            $this->connections->updateSyncStatus(
                $connId,
                'success',
                $message,
                $generated->eventCount,
                $generated->etag,
                $nowDb
            );

            $this->syncLogs->record(
                $connId,
                $userId,
                $triggerType,
                'success',
                $generated->eventCount,
                $durationMs,
                $message,
                $nowDb
            );

            $this->syncLogs->pruneOldForConnection($connId, $this->logRetentionPerConn);

            return new SyncResult(true, $generated->eventCount, $durationMs, $message);
        } catch (Throwable $e) {
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $safeMessage = LogSanitizer::sanitize($e->getMessage(), [$username, $password]);
            if ($safeMessage === '') {
                $safeMessage = 'Errore sconosciuto durante la sincronizzazione CalDAV.';
            }

            // Preserve previous valid ICS file on disk; only update status and logs.
            $previousCount = (int) ($connection['last_event_count'] ?? 0);
            $this->connections->updateSyncStatus(
                $connId,
                'error',
                $safeMessage,
                $previousCount,
                null,
                $nowDb
            );

            $this->syncLogs->record(
                $connId,
                $userId,
                $triggerType,
                'error',
                $previousCount,
                $durationMs,
                $safeMessage,
                $nowDb
            );

            $this->syncLogs->pruneOldForConnection($connId, $this->logRetentionPerConn);

            return new SyncResult(false, $previousCount, $durationMs, $safeMessage);
        }
    }

    public function syncConnectionForUser(int $connectionId, int $userId): ?SyncResult
    {
        $connection = $this->connections->findByIdForUser($connectionId, $userId);
        if ($connection === null) {
            return null;
        }

        return $this->syncConnection($connection, 'manual');
    }

    /**
     * @return array<int, SyncResult> keyed by connection ID
     */
    public function syncAllActive(): array
    {
        $results = [];
        foreach ($this->connections->findAllActive() as $connection) {
            $connId = (int) $connection['id'];
            $results[$connId] = $this->syncConnection($connection, 'cron');
        }
        return $results;
    }
}
