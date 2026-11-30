<?php

declare(strict_types=1);

namespace Tests;

use App\Caldav\CaldavClient;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Client as DavClient;
use Sabre\HTTP\Request as HttpRequest;
use Sabre\HTTP\Response;

final class CaldavClientTest extends TestCase
{
    public function testRfc4791PrincipalDiscoveryAndEventFetch(): void
    {
        $requestedUrls = [];

        $client = new CaldavClient(static function (DavClient $dav, HttpRequest $req) use (&$requestedUrls): Response {
            $method = $req->getMethod();
            $url = (string) $req->getUrl();
            $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
            $requestedUrls[] = $method . ' ' . $path;

            // Regression check: {DAV:}href must never be resolved as a literal URL.
            if (str_contains($url, '%7BDAV:%7Dhref') || str_contains($url, '{DAV:}href')) {
                return new Response(404, [], 'Not Found');
            }

            if ($method === 'PROPFIND' && $path === '/dav/') {
                return new Response(207, ['Content-Type' => 'application/xml; charset=utf-8'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:">
  <d:response>
    <d:href>/dav/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/></d:resourcetype>
        <d:current-user-principal>
          <d:href>/dav/principals/users/francesco/</d:href>
        </d:current-user-principal>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'PROPFIND' && $path === '/dav/principals/users/francesco/') {
                return new Response(207, ['Content-Type' => 'application/xml; charset=utf-8'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/dav/principals/users/francesco/</d:href>
    <d:propstat>
      <d:prop>
        <c:calendar-home-set>
          <d:href>/dav/calendars/francesco/</d:href>
        </c:calendar-home-set>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'PROPFIND' && $path === '/dav/calendars/francesco/') {
                return new Response(207, ['Content-Type' => 'application/xml; charset=utf-8'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/dav/calendars/francesco/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/></d:resourcetype>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
  <d:response>
    <d:href>/dav/calendars/francesco/lavoro/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
        <d:displayname>Lavoro Tweppy</d:displayname>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'REPORT' && $path === '/dav/calendars/francesco/lavoro/') {
                return new Response(207, ['Content-Type' => 'application/xml; charset=utf-8'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/dav/calendars/francesco/lavoro/evt1.ics</d:href>
    <d:propstat>
      <d:prop>
        <d:getetag>"abc123"</d:getetag>
        <c:calendar-data>BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:evt1@tweppy.it
DTSTAMP:20261130T120000Z
DTSTART:20261201T090000Z
DTEND:20261201T100000Z
SUMMARY:Appuntamento Tweppy
END:VEVENT
END:VCALENDAR</c:calendar-data>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            return new Response(404, [], 'Not Found');
        });

        $testResult = $client->testConnection('https://caldav.tweppy.example/dav/', 'francesco', 'secret');
        self::assertTrue($testResult->ok, $testResult->message);
        self::assertSame('https://caldav.tweppy.example/dav/calendars/francesco/lavoro/', $testResult->resolvedUrl);
        self::assertSame('Lavoro Tweppy', $testResult->calendarName);
        self::assertSame(1, $testResult->eventCount);

        $events = $client->fetchEvents('https://caldav.tweppy.example/dav/', 'francesco', 'secret', 'Lavoro Tweppy');
        self::assertCount(1, $events);
        self::assertStringContainsString('Appuntamento Tweppy', $events[0]);
    }

    public function testFollowsWellKnownSameHostRedirectAfterHtmlRoot(): void
    {
        $client = new CaldavClient(static function (DavClient $dav, HttpRequest $req): Response {
            $method = $req->getMethod();
            $path = (string) (parse_url((string) $req->getUrl(), PHP_URL_PATH) ?? '/');

            // Root URL returns web HTML page (not WebDAV XML)
            if ($method === 'PROPFIND' && ($path === '/' || $path === '')) {
                return new Response(200, ['Content-Type' => 'text/html'], '<html><body>Login</body></html>');
            }

            if ($method === 'PROPFIND' && $path === '/.well-known/caldav') {
                return new Response(301, ['Location' => '/remote.php/dav/']);
            }

            if ($method === 'PROPFIND' && $path === '/remote.php/dav/') {
                return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/remote.php/dav/</d:href>
    <d:propstat>
      <d:prop>
        <c:calendar-home-set><d:href>/remote.php/dav/calendars/user/</d:href></c:calendar-home-set>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'PROPFIND' && $path === '/remote.php/dav/calendars/user/') {
                return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/remote.php/dav/calendars/user/personal/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
        <d:displayname>Personale</d:displayname>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'REPORT' && $path === '/remote.php/dav/calendars/user/personal/') {
                return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/remote.php/dav/calendars/user/personal/1.ics</d:href>
    <d:propstat>
      <d:prop>
        <c:calendar-data>BEGIN:VCALENDAR
VERSION:2.0
BEGIN:VEVENT
UID:wk-1@test
DTSTAMP:20261130T120000Z
DTSTART:20261202T100000Z
DTEND:20261202T110000Z
SUMMARY:Evento via well-known
END:VEVENT
END:VCALENDAR</c:calendar-data>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            return new Response(404, [], 'Not Found');
        });

        $result = $client->testConnection('https://caldav.example.com', 'user', 'pass');
        self::assertTrue($result->ok, $result->message);
        self::assertSame('Personale', $result->calendarName);
        self::assertSame(1, $result->eventCount);
    }

    public function testFollowsTrailingSlashRedirectOnDirectCalendarAndRejectsCrossHostRedirect(): void
    {
        $client = new CaldavClient(static function (DavClient $dav, HttpRequest $req): Response {
            $method = $req->getMethod();
            $url = (string) $req->getUrl();
            $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');

            if ($method === 'PROPFIND' && $path === '/cal/default') {
                return new Response(301, ['Location' => '/cal/default/']);
            }

            if ($method === 'PROPFIND' && $path === '/cal/default/') {
                return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/cal/default/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
        <d:displayname>Default</d:displayname>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }

            if ($method === 'REPORT' && $path === '/cal/default/') {
                return new Response(207, ['Content-Type' => 'application/xml'], '<d:multistatus xmlns:d="DAV:"/>');
            }

            if ($method === 'PROPFIND' && $path === '/evil-redirect') {
                return new Response(302, ['Location' => 'https://attacker.example/steal']);
            }

            return new Response(404, [], 'Not Found');
        });

        $directOk = $client->testConnection('https://caldav.example.com/cal/default', 'u', 'p');
        self::assertTrue($directOk->ok, $directOk->message);
        self::assertSame('https://caldav.example.com/cal/default/', $directOk->resolvedUrl);

        // Cross-host redirect must NOT be followed
        $crossHost = $client->testConnection('https://caldav.example.com/evil-redirect', 'u', 'p');
        self::assertFalse($crossHost->ok);
    }

    public function testReturnsDiscoveredCalendarsWhenMultipleFoundAndNoCollectionSpecified(): void
    {
        $client = new CaldavClient(static function (DavClient $dav, HttpRequest $req): Response {
            $path = (string) (parse_url((string) $req->getUrl(), PHP_URL_PATH) ?? '/');
            $depth = $req->getHeader('Depth') ?? '0';

            if ($req->getMethod() === 'PROPFIND' && $path === '/dav/calendars/user/') {
                if ($depth === '0') {
                    return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:">
  <d:response>
    <d:href>/dav/calendars/user/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/></d:resourcetype>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
                }

                return new Response(207, ['Content-Type' => 'application/xml'], <<<'XML'
<?xml version="1.0" encoding="utf-8"?>
<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:response>
    <d:href>/dav/calendars/user/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/></d:resourcetype>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
  <d:response>
    <d:href>/dav/calendars/user/work/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
        <d:displayname>Work</d:displayname>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
  <d:response>
    <d:href>/dav/calendars/user/home/</d:href>
    <d:propstat>
      <d:prop>
        <d:resourcetype><d:collection/><c:calendar/></d:resourcetype>
        <d:displayname>Home</d:displayname>
      </d:prop>
      <d:status>HTTP/1.1 200 OK</d:status>
    </d:propstat>
  </d:response>
</d:multistatus>
XML);
            }
            return new Response(404, [], 'Not Found');
        });

        $res = $client->testConnection('https://caldav.example.com/dav/calendars/user/', 'u', 'p');
        self::assertFalse($res->ok);
        self::assertCount(2, $res->discoveredCalendars);
        self::assertSame('Work', $res->discoveredCalendars[0]['name']);
        self::assertSame('Home', $res->discoveredCalendars[1]['name']);
    }
}
