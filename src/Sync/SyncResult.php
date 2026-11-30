<?php

declare(strict_types=1);

namespace App\Sync;

/**
 * Outcome DTO for a single connection synchronization run.
 */
final class SyncResult
{
    public readonly bool $ok;
    public readonly int $eventCount;
    public readonly int $durationMs;
    public readonly string $message;

    public function __construct(bool $ok, int $eventCount, int $durationMs, string $message)
    {
        $this->ok = $ok;
        $this->eventCount = $eventCount;
        $this->durationMs = $durationMs;
        $this->message = $message;
    }
}
