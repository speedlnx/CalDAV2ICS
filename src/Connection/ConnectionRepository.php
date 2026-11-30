<?php

declare(strict_types=1);

namespace App\Connection;

use PDO;

/**
 * PDO repository for CalDAV connections. Every user-facing query enforces user_id scoping.
 */
final class ConnectionRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findAllByUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, name, caldav_url, calendar_collection, username_enc, password_enc,
                    feed_token, feed_active, refresh_interval_minutes, last_sync_at,
                    last_sync_status, last_sync_message, last_event_count, last_ics_etag,
                    created_at, updated_at
             FROM caldav_connections
             WHERE user_id = :user_id
             ORDER BY id DESC'
        );
        $stmt->execute([':user_id' => $userId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByIdForUser(int $id, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, name, caldav_url, calendar_collection, username_enc, password_enc,
                    feed_token, feed_active, refresh_interval_minutes, last_sync_at,
                    last_sync_status, last_sync_message, last_event_count, last_ics_etag,
                    created_at, updated_at
             FROM caldav_connections
             WHERE id = :id AND user_id = :user_id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * Public ICS endpoint lookup: returns only active feeds matching exact token.
     *
     * @return array<string, mixed>|null
     */
    public function findActiveByFeedToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, user_id, name, feed_token, feed_active, refresh_interval_minutes,
                    last_sync_at, last_sync_status, last_event_count, last_ics_etag, updated_at
             FROM caldav_connections
             WHERE feed_token = :token AND feed_active = 1
             LIMIT 1'
        );
        $stmt->execute([':token' => $token]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row !== false ? $row : null;
    }

    /**
     * CLI cron lookup: returns all active connections.
     *
     * @return list<array<string, mixed>>
     */
    public function findAllActive(): array
    {
        $stmt = $this->pdo->query(
            'SELECT id, user_id, name, caldav_url, calendar_collection, username_enc, password_enc,
                    feed_token, feed_active, refresh_interval_minutes, last_sync_at,
                    last_sync_status, last_sync_message, last_event_count, last_ics_etag
             FROM caldav_connections
             WHERE feed_active = 1
             ORDER BY id ASC'
        );
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array{
     *   name: string,
     *   caldav_url: string,
     *   calendar_collection: string,
     *   username_enc: string,
     *   password_enc: string,
     *   feed_token: string,
     *   feed_active: int,
     *   refresh_interval_minutes: int
     * } $data
     */
    public function create(int $userId, array $data): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO caldav_connections (
                user_id, name, caldav_url, calendar_collection,
                username_enc, password_enc, feed_token, feed_active,
                refresh_interval_minutes, created_at, updated_at
            ) VALUES (
                :user_id, :name, :caldav_url, :calendar_collection,
                :username_enc, :password_enc, :feed_token, :feed_active,
                :refresh_interval_minutes, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            )'
        );
        $stmt->execute([
            ':user_id' => $userId,
            ':name' => $data['name'],
            ':caldav_url' => $data['caldav_url'],
            ':calendar_collection' => $data['calendar_collection'],
            ':username_enc' => $data['username_enc'],
            ':password_enc' => $data['password_enc'],
            ':feed_token' => $data['feed_token'],
            ':feed_active' => $data['feed_active'],
            ':refresh_interval_minutes' => $data['refresh_interval_minutes'],
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array{
     *   name: string,
     *   caldav_url: string,
     *   calendar_collection: string,
     *   username_enc: string,
     *   password_enc?: string,
     *   refresh_interval_minutes: int
     * } $data
     */
    public function updateForUser(int $id, int $userId, array $data): bool
    {
        $fields = [
            'name = :name',
            'caldav_url = :caldav_url',
            'calendar_collection = :calendar_collection',
            'username_enc = :username_enc',
            'refresh_interval_minutes = :refresh_interval_minutes',
            'updated_at = CURRENT_TIMESTAMP',
        ];

        $params = [
            ':id' => $id,
            ':user_id' => $userId,
            ':name' => $data['name'],
            ':caldav_url' => $data['caldav_url'],
            ':calendar_collection' => $data['calendar_collection'],
            ':username_enc' => $data['username_enc'],
            ':refresh_interval_minutes' => $data['refresh_interval_minutes'],
        ];

        if (isset($data['password_enc'])) {
            $fields[] = 'password_enc = :password_enc';
            $params[':password_enc'] = $data['password_enc'];
        }

        $sql = sprintf(
            'UPDATE caldav_connections SET %s WHERE id = :id AND user_id = :user_id',
            implode(', ', $fields)
        );

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function setActiveForUser(int $id, int $userId, bool $active): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE caldav_connections
             SET feed_active = :active, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            ':active' => $active ? 1 : 0,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function regenerateTokenForUser(int $id, int $userId, string $newToken): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE caldav_connections
             SET feed_token = :token, updated_at = CURRENT_TIMESTAMP
             WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([
            ':token' => $newToken,
            ':id' => $id,
            ':user_id' => $userId,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function deleteForUser(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM caldav_connections WHERE id = :id AND user_id = :user_id'
        );
        $stmt->execute([':id' => $id, ':user_id' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function updateSyncStatus(
        int $id,
        string $status,
        ?string $message,
        int $eventCount,
        ?string $etag,
        string $syncedAt
    ): void {
        $stmt = $this->pdo->prepare(
            'UPDATE caldav_connections
             SET last_sync_at = :synced_at,
                 last_sync_status = :status,
                 last_sync_message = :message,
                 last_event_count = :event_count,
                 last_ics_etag = COALESCE(:etag, last_ics_etag),
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );
        $stmt->execute([
            ':synced_at' => $syncedAt,
            ':status' => $status,
            ':message' => $message,
            ':event_count' => $eventCount,
            ':etag' => $etag,
            ':id' => $id,
        ]);
    }
}
