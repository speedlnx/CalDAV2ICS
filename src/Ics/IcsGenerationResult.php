<?php

declare(strict_types=1);

namespace App\Ics;

/**
 * Result of generating a consolidated RFC 5545 ICS feed.
 */
final class IcsGenerationResult
{
    public readonly string $content;
    public readonly int $eventCount;
    public readonly string $etag;
    /** @var list<string> */
    public readonly array $warnings;

    /**
     * @param list<string> $warnings
     */
    public function __construct(string $content, int $eventCount, string $etag, array $warnings = [])
    {
        $this->content = $content;
        $this->eventCount = $eventCount;
        $this->etag = $etag;
        $this->warnings = $warnings;
    }
}
