<?php

declare(strict_types=1);

namespace App\Caldav;

/**
 * Result of a CalDAV connection & collection discovery test.
 */
final class CaldavTestResult
{
    public readonly bool $ok;
    public readonly string $message;
    public readonly ?string $resolvedUrl;
    public readonly ?string $calendarName;
    public readonly int $eventCount;
    /** @var list<array{name: string, url: string}> */
    public readonly array $discoveredCalendars;

    /**
     * @param list<array{name: string, url: string}> $discoveredCalendars
     */
    public function __construct(
        bool $ok,
        string $message,
        ?string $resolvedUrl = null,
        ?string $calendarName = null,
        int $eventCount = 0,
        array $discoveredCalendars = []
    ) {
        $this->ok = $ok;
        $this->message = $message;
        $this->resolvedUrl = $resolvedUrl;
        $this->calendarName = $calendarName;
        $this->eventCount = $eventCount;
        $this->discoveredCalendars = $discoveredCalendars;
    }
}
