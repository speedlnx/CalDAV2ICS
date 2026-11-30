<?php

declare(strict_types=1);

namespace Tests;

use App\Ics\IcsGenerator;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final class IcsGeneratorTest extends TestCase
{
    public function testConvertsCaldavEventsIntoValidRfc5545Feed(): void
    {
        $event1 = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VTIMEZONE
TZID:Europe/Rome
BEGIN:DAYLIGHT
TZOFFSETFROM:+0100
TZOFFSETTO:+0200
TZNAME:CEST
DTSTART:19700329T020000
RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU
END:DAYLIGHT
BEGIN:STANDARD
TZOFFSETFROM:+0200
TZOFFSETTO:+0100
TZNAME:CET
DTSTART:19701025T030000
RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU
END:STANDARD
END:VTIMEZONE
BEGIN:VEVENT
UID:tweppy-evt-1@example.com
DTSTAMP:20261130T100000Z
DTSTART;TZID=Europe/Rome:20261201T093000
DTEND;TZID=Europe/Rome:20261201T103000
SUMMARY:Riunione Tweppy — Sprint Planning 🚀
DESCRIPTION:Verifica attività settimanali e priorità
LOCATION:Sala A / Milano
SEQUENCE:1
END:VEVENT
END:VCALENDAR
ICS;

        // Same VTIMEZONE + duplicate UID with higher SEQUENCE (should keep newer version) + all-day event
        $event1Updated = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VTIMEZONE
TZID:Europe/Rome
BEGIN:STANDARD
TZOFFSETFROM:+0200
TZOFFSETTO:+0100
TZNAME:CET
DTSTART:19701025T030000
END:STANDARD
END:VTIMEZONE
BEGIN:VEVENT
UID:tweppy-evt-1@example.com
DTSTAMP:20261130T110000Z
DTSTART;TZID=Europe/Rome:20261201T100000
DTEND;TZID=Europe/Rome:20261201T110000
SUMMARY:Riunione Tweppy Aggiornata
SEQUENCE:2
END:VEVENT
END:VCALENDAR
ICS;

        $event2AllDay = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:tweppy-evt-2@example.com
DTSTAMP:20261130T100000Z
DTSTART;VALUE=DATE:20261208
DTEND;VALUE=DATE:20261209
SUMMARY:Festività aziendale
END:VEVENT
END:VCALENDAR
ICS;

        $event3RecurrenceOverride = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:tweppy-series@example.com
DTSTAMP:20261130T100000Z
DTSTART;TZID=Europe/Rome:20261202T150000
DTEND;TZID=Europe/Rome:20261202T160000
RRULE:FREQ=WEEKLY;COUNT=4
SUMMARY:Standup settimanale
END:VEVENT
BEGIN:VEVENT
UID:tweppy-series@example.com
RECURRENCE-ID;TZID=Europe/Rome:20261209T150000
DTSTAMP:20261130T100500Z
DTSTART;TZID=Europe/Rome:20261209T160000
DTEND;TZID=Europe/Rome:20261209T170000
SUMMARY:Standup settimanale (spostato)
END:VEVENT
END:VCALENDAR
ICS;

        $generator = new IcsGenerator();
        $result = $generator->generate('Lavoro Tweppy', [
            $event1,
            $event1Updated,
            $event2AllDay,
            $event3RecurrenceOverride,
        ], 15);

        self::assertSame(4, $result->eventCount);
        self::assertSame([], $result->warnings);
        self::assertSame(64, strlen($result->etag));

        // Parse back with Sabre\VObject\Reader and validate RFC 5545 compliance.
        $parsed = Reader::read($result->content);
        self::assertInstanceOf(VCalendar::class, $parsed);
        self::assertSame('2.0', (string) $parsed->VERSION);
        self::assertSame('PUBLISH', (string) $parsed->METHOD);
        self::assertSame('Lavoro Tweppy', (string) $parsed->{'X-WR-CALNAME'});
        self::assertSame('Lavoro Tweppy', (string) $parsed->NAME);
        self::assertSame('PT15M', (string) $parsed->{'REFRESH-INTERVAL'});
        self::assertSame('DURATION', (string) $parsed->{'REFRESH-INTERVAL'}['VALUE']);
        self::assertSame('PT15M', (string) $parsed->{'X-PUBLISHED-TTL'});

        // VTIMEZONE deduplicated to 1
        self::assertCount(1, $parsed->select('VTIMEZONE'));
        // VEVENT deduplicated: evt-1 (seq 2), evt-2, series base, series override = 4
        $vevents = $parsed->select('VEVENT');
        self::assertCount(4, $vevents);

        $summaries = array_map(static fn ($ev): string => (string) $ev->SUMMARY, $vevents);
        self::assertContains('Riunione Tweppy Aggiornata', $summaries);
        self::assertNotContains('Riunione Tweppy — Sprint Planning 🚀', $summaries);
        self::assertContains('Festività aziendale', $summaries);

        // No fatal validation errors (level 3 = error)
        $validationMessages = $parsed->validate();
        $fatalErrors = array_filter($validationMessages, static fn (array $m): bool => ($m['level'] ?? 0) >= 3);
        self::assertSame([], $fatalErrors);
    }

    public function testSkipsMalformedCaldavPayloadWithoutAbortingValidEvents(): void
    {
        $valid = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:valid-1@example.com
DTSTAMP:20261130T100000Z
DTSTART:20261205T100000Z
DTEND:20261205T110000Z
SUMMARY:Evento Valido
END:VEVENT
END:VCALENDAR
ICS;

        $generator = new IcsGenerator();
        $result = $generator->generate('Calendario Test', ['NOT_AN_ICS_PAYLOAD', $valid], 30);

        self::assertSame(1, $result->eventCount);
        self::assertCount(1, $result->warnings);
        self::assertStringContainsString('PT30M', $result->content);
        self::assertStringContainsString('Evento Valido', $result->content);
    }
}
