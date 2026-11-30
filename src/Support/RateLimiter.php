<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * PDO-backed fixed-window rate limiter compatible with MySQL/MariaDB and SQLite.
 */
final class RateLimiter
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Records a hit on the bucket and reports whether the request is allowed.
     *
     * @return array{allowed: bool, retry_after: int, remaining: int}
     */
    public function checkAndHit(string $bucketKey, int $maxAttempts, int $windowSeconds, ?int $now = null): array
    {
        $now = $now ?? time();
        $normalizedKey = hash('sha256', $bucketKey);

        $startedTx = false;
        if (!$this->pdo->inTransaction()) {
            $this->pdo->beginTransaction();
            $startedTx = true;
        }

        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $sql = $driver === 'mysql'
                ? 'SELECT id, attempts, window_started_at FROM rate_limits WHERE bucket_key = :k LIMIT 1 FOR UPDATE'
                : 'SELECT id, attempts, window_started_at FROM rate_limits WHERE bucket_key = :k LIMIT 1';

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([':k' => $normalizedKey]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                $ins = $this->pdo->prepare(
                    'INSERT INTO rate_limits (bucket_key, attempts, window_started_at, blocked_until) VALUES (:k, 1, :w, NULL)'
                );
                $ins->execute([':k' => $normalizedKey, ':w' => $now]);
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return [
                    'allowed' => $maxAttempts >= 1,
                    'retry_after' => 0,
                    'remaining' => max(0, $maxAttempts - 1),
                ];
            }

            $windowStart = (int) $row['window_started_at'];
            $attempts = (int) $row['attempts'];

            if (($now - $windowStart) >= $windowSeconds) {
                $upd = $this->pdo->prepare(
                    'UPDATE rate_limits SET attempts = 1, window_started_at = :w, blocked_until = NULL WHERE id = :id'
                );
                $upd->execute([':w' => $now, ':id' => (int) $row['id']]);
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return [
                    'allowed' => $maxAttempts >= 1,
                    'retry_after' => 0,
                    'remaining' => max(0, $maxAttempts - 1),
                ];
            }

            $nextAttempts = $attempts + 1;
            $retryAfter = max(1, $windowSeconds - ($now - $windowStart));

            if ($nextAttempts > $maxAttempts) {
                $blockedUntil = $windowStart + $windowSeconds;
                $upd = $this->pdo->prepare(
                    'UPDATE rate_limits SET attempts = :a, blocked_until = :b WHERE id = :id'
                );
                $upd->execute([':a' => $nextAttempts, ':b' => $blockedUntil, ':id' => (int) $row['id']]);
                if ($startedTx) {
                    $this->pdo->commit();
                }
                return [
                    'allowed' => false,
                    'retry_after' => $retryAfter,
                    'remaining' => 0,
                ];
            }

            $upd = $this->pdo->prepare('UPDATE rate_limits SET attempts = :a WHERE id = :id');
            $upd->execute([':a' => $nextAttempts, ':id' => (int) $row['id']]);
            if ($startedTx) {
                $this->pdo->commit();
            }

            return [
                'allowed' => true,
                'retry_after' => 0,
                'remaining' => max(0, $maxAttempts - $nextAttempts),
            ];
        } catch (\Throwable $e) {
            if ($startedTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function reset(string $bucketKey): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM rate_limits WHERE bucket_key = :k');
        $stmt->execute([':k' => hash('sha256', $bucketKey)]);
    }

    public function pruneExpired(int $maxAgeSeconds = 86400): void
    {
        $cutoff = time() - $maxAgeSeconds;
        $stmt = $this->pdo->prepare('DELETE FROM rate_limits WHERE window_started_at < :cutoff');
        $stmt->execute([':cutoff' => $cutoff]);
    }
}
