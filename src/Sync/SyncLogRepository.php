<?php

declare(strict_types=1);

namespace App\Sync;

use PDO;

/**
 * PDO repository for sanitized synchronization logs with per-user isolation.
 */
final class SyncLogRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function record(
        int $connectionId,
        int $userId,
        string $triggerType,
        string $status,
        int $eventCount,
        int $durationMs,
        ?string $message,
        string $syncedAt
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sync_logs (
                connection_id, user_id, trigger_type, status,
                event_count, duration_ms, message, synced_at
            ) VALUES (
                :connection_id, :user_id, :trigger_type, :status,
                :event_count, :duration_ms, :message, :synced_at
            )'
        );
        $stmt->execute([
            ':connection_id' => $connectionId,
            ':user_id' => $userId,
            ':trigger_type' => $triggerType,
            ':status' => $status,
            ':event_count' => $eventCount,
            ':duration_ms' => $durationMs,
            ':message' => $message,
            ':synced_at' => $syncedAt,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findRecentByConnectionForUser(int $connectionId, int $userId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            'SELECT id, connection_id, user_id, trigger_type, status, event_count, duration_ms, message, synced_at
             FROM sync_logs
             WHERE connection_id = :connection_id AND user_id = :user_id
             ORDER BY synced_at DESC, id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':connection_id', $connectionId, PDO::PARAM_INT);
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function pruneOldForConnection(int $connectionId, int $keep = 100): void
    {
        $keep = max(10, $keep);

        // Fetch the N-th newest ID so deletion works identically on MySQL and SQLite.
        $stmt = $this->pdo->prepare(
            'SELECT id FROM sync_logs
             WHERE connection_id = :connection_id
             ORDER BY id DESC
             LIMIT 1 OFFSET :offset'
        );
        $stmt->bindValue(':connection_id', $connectionId, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $keep, PDO::PARAM_INT);
        $stmt->execute();
        $cutoffId = $stmt->fetchColumn();

        if ($cutoffId === false) {
            return;
        }

        $del = $this->pdo->prepare(
            'DELETE FROM sync_logs WHERE connection_id = :connection_id AND id <= :cutoff_id'
        );
        $del->execute([
            ':connection_id' => $connectionId,
            ':cutoff_id' => (int) $cutoffId,
        ]);
    }
}
