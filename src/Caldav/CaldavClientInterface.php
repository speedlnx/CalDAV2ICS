<?php

declare(strict_types=1);

namespace App\Caldav;

/**
 * Contract for CalDAV client operations (allows deterministic unit testing without network).
 */
interface CaldavClientInterface
{
    public function testConnection(
        string $url,
        string $username,
        string $password,
        string $collection = ''
    ): CaldavTestResult;

    /**
     * Fetches raw VCALENDAR/ICS payloads for all VEVENT resources in the target calendar.
     *
     * @return list<string>
     */
    public function fetchEvents(
        string $url,
        string $username,
        string $password,
        string $collection = ''
    ): array;
}
