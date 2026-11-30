<?php

declare(strict_types=1);

namespace App\Ics;

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Component\VTimeZone;
use Sabre\VObject\Node;
use Sabre\VObject\Reader;
use Throwable;

/**
 * Generates a single RFC 5545 compliant read-only VCALENDAR feed from CalDAV event payloads.
 */
final class IcsGenerator
{
    private const PRODID = '-//CalDAV2ICS Bridge//CalDAV to ICS Publisher//EN';

    /**
     * @param list<string> $rawCalendarPayloads
     */
    public function generate(
        string $calendarName,
        array $rawCalendarPayloads,
        int $refreshMinutes = 15
    ): IcsGenerationResult {
        $refreshMinutes = max(5, min(1440, $refreshMinutes));
        $cleanName = $this->sanitizeCalendarName($calendarName);
        $duration = sprintf('PT%dM', $refreshMinutes);

        $target = new VCalendar([
            'VERSION' => '2.0',
            'PRODID' => self::PRODID,
            'CALSCALE' => 'GREGORIAN',
            'METHOD' => 'PUBLISH',
            'X-WR-CALNAME' => $cleanName,
            'NAME' => $cleanName,
            'REFRESH-INTERVAL' => $duration,
            'X-PUBLISHED-TTL' => $duration,
        ]);

        // Set VALUE=DURATION parameter on REFRESH-INTERVAL per RFC 7986.
        if (isset($target->{'REFRESH-INTERVAL'})) {
            $target->{'REFRESH-INTERVAL'}['VALUE'] = 'DURATION';
        }

        /** @var array<string, VTimeZone> $timezones */
        $timezones = [];
        /** @var array<string, array{event: VEvent, rank: string}> $events */
        $events = [];
        $warnings = [];

        foreach ($rawCalendarPayloads as $index => $raw) {
            if (trim($raw) === '') {
                continue;
            }

            try {
                $doc = Reader::read($raw, Reader::OPTION_FORGIVING);
            } catch (Throwable $e) {
                $warnings[] = sprintf('Payload #%d ignorato: %s', $index + 1, $e->getMessage());
                continue;
            }

            if (!$doc instanceof VCalendar) {
                $warnings[] = sprintf('Payload #%d ignorato: non è un VCALENDAR valido.', $index + 1);
                continue;
            }

            foreach ($doc->select('VTIMEZONE') as $tz) {
                if (!$tz instanceof VTimeZone) {
                    continue;
                }
                $tzid = isset($tz->TZID) ? trim((string) $tz->TZID) : '';
                if ($tzid !== '' && !isset($timezones[$tzid])) {
                    $timezones[$tzid] = clone $tz;
                }
            }

            foreach ($doc->select('VEVENT') as $ev) {
                if (!$ev instanceof VEvent) {
                    continue;
                }
                $cloned = clone $ev;
                if (!isset($cloned->UID) || trim((string) $cloned->UID) === '') {
                    $cloned->UID = bin2hex(random_bytes(16)) . '@caldav2ics.local';
                }
                if (!isset($cloned->DTSTAMP)) {
                    $cloned->DTSTAMP = gmdate('Ymd\THis\Z');
                }

                $uid = (string) $cloned->UID;
                $recurrenceId = isset($cloned->{'RECURRENCE-ID'}) ? (string) $cloned->{'RECURRENCE-ID'} : '';
                $dedupKey = $uid . '|' . $recurrenceId;

                $rank = $this->eventRank($cloned);
                if (!isset($events[$dedupKey]) || strcmp($rank, $events[$dedupKey]['rank']) >= 0) {
                    $events[$dedupKey] = ['event' => $cloned, 'rank' => $rank];
                }
            }
        }

        foreach ($timezones as $tz) {
            $target->add($tz);
        }

        foreach ($events as $entry) {
            $target->add($entry['event']);
        }

        $target->validate(Node::REPAIR);
        $icsContent = $target->serialize();
        $etag = hash('sha256', $icsContent);

        return new IcsGenerationResult($icsContent, count($events), $etag, $warnings);
    }

    public function generateEmpty(string $calendarName, int $refreshMinutes = 15): IcsGenerationResult
    {
        return $this->generate($calendarName, [], $refreshMinutes);
    }

    private function sanitizeCalendarName(string $name): string
    {
        $clean = trim((string) preg_replace('/[\r\n]+/', ' ', $name));
        return $clean !== '' ? $clean : 'Calendario CalDAV';
    }

    private function eventRank(VEvent $event): string
    {
        $seq = isset($event->SEQUENCE) ? str_pad((string) ((int) (string) $event->SEQUENCE), 10, '0', STR_PAD_LEFT) : '0000000000';
        $lastMod = isset($event->{'LAST-MODIFIED'}) ? (string) $event->{'LAST-MODIFIED'} : '';
        return $seq . '|' . $lastMod;
    }
}
