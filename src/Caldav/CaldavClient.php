<?php

declare(strict_types=1);

namespace App\Caldav;

use App\Support\LogSanitizer;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Sabre\DAV\Client as DavClient;
use Sabre\DAV\Xml\Property\Href;
use Sabre\DAV\Xml\Property\ResourceType;
use Sabre\HTTP\ClientException as HttpClientException;
use Sabre\HTTP\ClientHttpException;
use Sabre\HTTP\Request as HttpRequest;
use Sabre\Uri;
use Throwable;

/**
 * CalDAV client built on sabre/dav supporting RFC 4791 calendar discovery,
 * connection testing, and VEVENT retrieval via REPORT calendar-query / GET fallback.
 */
final class CaldavClient implements CaldavClientInterface
{
    private const CALDAV_NS = 'urn:ietf:params:xml:ns:caldav';
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 30;

    public function testConnection(
        string $url,
        string $username,
        string $password,
        string $collection = ''
    ): CaldavTestResult {
        try {
            $resolved = $this->resolveCalendar($url, $username, $password, $collection);

            if ($resolved['status'] === 'ambiguous') {
                return new CaldavTestResult(
                    false,
                    'Connessione riuscita, ma sono stati trovati più calendari. Specifica il nome della collection esatta.',
                    null,
                    null,
                    0,
                    $resolved['calendars']
                );
            }

            if ($resolved['status'] === 'not_found') {
                return new CaldavTestResult(
                    false,
                    $resolved['message'],
                    null,
                    null,
                    0,
                    $resolved['calendars']
                );
            }

            $calendarUrl = $resolved['url'];
            $calendarName = $resolved['name'];
            $events = $this->fetchEventsFromResolvedUrl($calendarUrl, $username, $password);

            return new CaldavTestResult(
                true,
                sprintf('Connessione riuscita! Calendario "%s" verificato (%d eventi trovati).', $calendarName, count($events)),
                $calendarUrl,
                $calendarName,
                count($events),
                $resolved['calendars']
            );
        } catch (Throwable $e) {
            return new CaldavTestResult(
                false,
                $this->formatError($e, $username, $password)
            );
        }
    }

    /**
     * @return list<string>
     */
    public function fetchEvents(
        string $url,
        string $username,
        string $password,
        string $collection = ''
    ): array {
        try {
            $resolved = $this->resolveCalendar($url, $username, $password, $collection);
            if ($resolved['status'] !== 'ok') {
                throw new RuntimeException($resolved['message']);
            }

            return $this->fetchEventsFromResolvedUrl($resolved['url'], $username, $password);
        } catch (Throwable $e) {
            throw new RuntimeException($this->formatError($e, $username, $password), 0, $e);
        }
    }

    /**
     * @return array{
     *   status: 'ok'|'ambiguous'|'not_found',
     *   url: string,
     *   name: string,
     *   message: string,
     *   calendars: list<array{name: string, url: string}>
     * }
     */
    private function resolveCalendar(string $url, string $username, string $password, string $collection): array
    {
        $cleanUrl = trim($url);
        $cleanCollection = trim($collection);

        // 1. If a collection slug is provided, try direct candidate URLs first.
        $candidates = [];
        if ($cleanCollection !== '') {
            $path = (string) (parse_url($cleanUrl, PHP_URL_PATH) ?? '');
            $trimmedPath = trim($path, '/');
            $lastSegment = $trimmedPath !== '' ? basename($trimmedPath) : '';

            if (strcasecmp($lastSegment, $cleanCollection) === 0) {
                $candidates[] = $cleanUrl;
            } else {
                $encodedSegments = array_map('rawurlencode', array_filter(explode('/', trim($cleanCollection, '/')), static fn (string $s): bool => $s !== ''));
                if ($encodedSegments !== []) {
                    $candidates[] = rtrim($cleanUrl, '/') . '/' . implode('/', $encodedSegments) . '/';
                }
                $candidates[] = $cleanUrl;
            }
        } else {
            $candidates[] = $cleanUrl;
        }

        foreach (array_unique($candidates) as $candidateUrl) {
            $info = $this->inspectCalendarResource($candidateUrl, $username, $password);
            if ($info !== null && $info['is_calendar']) {
                return [
                    'status' => 'ok',
                    'url' => $candidateUrl,
                    'name' => $info['displayname'] !== '' ? $info['displayname'] : ($cleanCollection !== '' ? $cleanCollection : 'Calendario'),
                    'message' => 'OK',
                    'calendars' => [],
                ];
            }
        }

        // 2. Discover calendars via Depth 1 PROPFIND or RFC 4791 principal -> calendar-home-set.
        $discovered = $this->discoverCalendars($cleanUrl, $username, $password);

        if ($discovered === []) {
            return [
                'status' => 'not_found',
                'url' => '',
                'name' => '',
                'message' => 'Nessun calendario CalDAV trovato all\'URL specificato. Verifica l\'URL del server o il nome della collection.',
                'calendars' => [],
            ];
        }

        if ($cleanCollection === '') {
            if (count($discovered) === 1) {
                return [
                    'status' => 'ok',
                    'url' => $discovered[0]['url'],
                    'name' => $discovered[0]['name'],
                    'message' => 'OK',
                    'calendars' => $discovered,
                ];
            }

            return [
                'status' => 'ambiguous',
                'url' => '',
                'name' => '',
                'message' => 'Trovati più calendari: specifica il nome della collection.',
                'calendars' => $discovered,
            ];
        }

        // Match collection against displayname or trailing URL path segment.
        foreach ($discovered as $cal) {
            $calPath = trim((string) (parse_url($cal['url'], PHP_URL_PATH) ?? ''), '/');
            $slug = $calPath !== '' ? rawurldecode(basename($calPath)) : '';
            if (strcasecmp($cal['name'], $cleanCollection) === 0 || strcasecmp($slug, $cleanCollection) === 0) {
                return [
                    'status' => 'ok',
                    'url' => $cal['url'],
                    'name' => $cal['name'],
                    'message' => 'OK',
                    'calendars' => $discovered,
                ];
            }
        }

        return [
            'status' => 'not_found',
            'url' => '',
            'name' => '',
            'message' => sprintf('Collection "%s" non trovata sul server CalDAV.', $cleanCollection),
            'calendars' => $discovered,
        ];
    }

    /**
     * @return array{is_calendar: bool, displayname: string}|null
     */
    private function inspectCalendarResource(string $url, string $username, string $password): ?array
    {
        $client = $this->createDavClient($url, $username, $password);

        try {
            $props = $client->propFind($url, [
                '{DAV:}resourcetype',
                '{DAV:}displayname',
            ], 0);
        } catch (ClientHttpException $e) {
            $status = $e->getHttpStatus();
            if ($status === 401 || $status === 403) {
                throw $e;
            }
            return null;
        }

        $isCalendar = $this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null);
        $displayName = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';

        return [
            'is_calendar' => $isCalendar,
            'displayname' => $displayName,
        ];
    }

    /**
     * @return list<array{name: string, url: string}>
     */
    private function discoverCalendars(string $baseUrl, string $username, string $password): array
    {
        $calendars = [];
        $seenUrls = [];

        $addCalendar = static function (string $calUrl, string $name) use (&$calendars, &$seenUrls): void {
            $normalized = rtrim($calUrl, '/') . '/';
            if (isset($seenUrls[$normalized])) {
                return;
            }
            $seenUrls[$normalized] = true;
            $calendars[] = [
                'name' => $name !== '' ? $name : basename(trim((string) parse_url($normalized, PHP_URL_PATH), '/')),
                'url' => $normalized,
            ];
        };

        $client = $this->createDavClient($baseUrl, $username, $password);

        // First try Depth 1 directly on the supplied URL (in case it is already a calendar-home-set).
        try {
            $children = $client->propFind($baseUrl, ['{DAV:}resourcetype', '{DAV:}displayname'], 1);
            foreach ($children as $href => $props) {
                if ($this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null)) {
                    $abs = Uri\resolve($baseUrl, (string) $href);
                    $name = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';
                    $addCalendar($abs, $name);
                }
            }
        } catch (ClientHttpException $e) {
            if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                throw $e;
            }
        }

        if ($calendars !== []) {
            return $calendars;
        }

        // Try RFC 4791 principal -> calendar-home-set discovery (starting at supplied URL or /.well-known/caldav).
        $probeUrls = [$baseUrl];
        $parts = parse_url($baseUrl);
        if (is_array($parts) && !empty($parts['scheme']) && !empty($parts['host'])) {
            $portPart = isset($parts['port']) ? ':' . $parts['port'] : '';
            $wellKnown = $parts['scheme'] . '://' . $parts['host'] . $portPart . '/.well-known/caldav';
            if ($wellKnown !== $baseUrl) {
                $probeUrls[] = $wellKnown;
            }
        }

        foreach ($probeUrls as $probeUrl) {
            $probeUrl = $this->resolveSameHostRedirect($probeUrl, $username, $password);
            $probeClient = $this->createDavClient($probeUrl, $username, $password);

            try {
                $rootProps = $probeClient->propFind($probeUrl, ['{DAV:}current-user-principal'], 0);
            } catch (ClientHttpException $e) {
                if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                    throw $e;
                }
                continue;
            }

            $principalHref = $this->extractHrefValue($rootProps['{DAV:}current-user-principal'] ?? null);
            if ($principalHref === null) {
                continue;
            }

            $principalUrl = Uri\resolve($probeUrl, $principalHref);
            $principalProps = $probeClient->propFind($principalUrl, ['{' . self::CALDAV_NS . '}calendar-home-set'], 0);
            $homeHref = $this->extractHrefValue($principalProps['{' . self::CALDAV_NS . '}calendar-home-set'] ?? null);
            if ($homeHref === null) {
                continue;
            }

            $homeUrl = Uri\resolve($principalUrl, $homeHref);
            $homeChildren = $probeClient->propFind($homeUrl, ['{DAV:}resourcetype', '{DAV:}displayname'], 1);
            foreach ($homeChildren as $href => $props) {
                if ($this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null)) {
                    $abs = Uri\resolve($homeUrl, (string) $href);
                    $name = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';
                    $addCalendar($abs, $name);
                }
            }

            if ($calendars !== []) {
                return $calendars;
            }
        }

        return $calendars;
    }

    /**
     * @return list<string>
     */
    private function fetchEventsFromResolvedUrl(string $calendarUrl, string $username, string $password): array
    {
        $client = $this->createDavClient($calendarUrl, $username, $password);

        $reportBody = <<<'XML'
<?xml version="1.0" encoding="utf-8" ?>
<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
  <d:prop>
    <d:getetag />
    <c:calendar-data />
  </d:prop>
  <c:filter>
    <c:comp-filter name="VCALENDAR">
      <c:comp-filter name="VEVENT" />
    </c:comp-filter>
  </c:filter>
</c:calendar-query>
XML;

        $response = $client->send(new HttpRequest('REPORT', $calendarUrl, [
            'Depth' => '1',
            'Content-Type' => 'application/xml; charset=utf-8',
            'Accept' => 'application/xml, text/xml',
        ], $reportBody));

        $status = (int) $response->getStatus();
        if ($status >= 400) {
            if ($status === 405 || $status === 501) {
                return $this->fetchEventsViaPropFindFallback($client, $calendarUrl);
            }
            throw new ClientHttpException($response);
        }

        $body = $response->getBodyAsString();
        $events = $this->extractCalendarDataFromXml($body);

        if ($events === [] && trim($body) !== '') {
            // Some servers omit calendar-data in REPORT and return hrefs only.
            $hrefs = $this->extractIcsHrefsFromXml($body);
            if ($hrefs !== []) {
                return $this->fetchByHrefs($client, $calendarUrl, $hrefs);
            }
        }

        return $events;
    }

    /**
     * @return list<string>
     */
    private function fetchEventsViaPropFindFallback(DavClient $client, string $calendarUrl): array
    {
        $items = $client->propFind($calendarUrl, ['{DAV:}getetag', '{DAV:}getcontenttype'], 1);
        $hrefs = [];
        $basePath = rtrim((string) (parse_url($calendarUrl, PHP_URL_PATH) ?? ''), '/');

        foreach ($items as $href => $props) {
            $hrefStr = (string) $href;
            $hrefPath = rtrim((string) (parse_url($hrefStr, PHP_URL_PATH) ?? ''), '/');
            if ($hrefPath === $basePath) {
                continue;
            }
            $contentType = is_string($props['{DAV:}getcontenttype'] ?? null) ? strtolower($props['{DAV:}getcontenttype']) : '';
            if (str_ends_with(strtolower($hrefPath), '.ics') || str_contains($contentType, 'text/calendar')) {
                $hrefs[] = $hrefStr;
            }
        }

        return $this->fetchByHrefs($client, $calendarUrl, $hrefs);
    }

    /**
     * @param list<string> $hrefs
     * @return list<string>
     */
    private function fetchByHrefs(DavClient $client, string $calendarUrl, array $hrefs): array
    {
        $events = [];
        foreach ($hrefs as $href) {
            $absUrl = Uri\resolve($calendarUrl, $href);
            $res = $client->send(new HttpRequest('GET', $absUrl, [
                'Accept' => 'text/calendar, */*;q=0.8',
            ]));
            $status = (int) $res->getStatus();
            if ($status >= 200 && $status < 300) {
                $payload = $res->getBodyAsString();
                if (str_contains($payload, 'BEGIN:VCALENDAR')) {
                    $events[] = $payload;
                }
            }
        }
        return $events;
    }

    /**
     * @return list<string>
     */
    private function extractCalendarDataFromXml(string $xml): array
    {
        $dom = $this->parseXmlSafely($xml);
        if ($dom === null) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query("//*[local-name()='calendar-data']");
        if ($nodes === false) {
            return [];
        }

        $events = [];
        foreach ($nodes as $node) {
            $text = trim((string) $node->textContent);
            if ($text !== '' && str_contains($text, 'BEGIN:VCALENDAR')) {
                $events[] = $text;
            }
        }

        return $events;
    }

    /**
     * @return list<string>
     */
    private function extractIcsHrefsFromXml(string $xml): array
    {
        $dom = $this->parseXmlSafely($xml);
        if ($dom === null) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query("//*[local-name()='response']/*[local-name()='href']");
        if ($nodes === false) {
            return [];
        }

        $hrefs = [];
        foreach ($nodes as $node) {
            $href = trim((string) $node->textContent);
            if ($href !== '' && str_ends_with(strtolower($href), '.ics')) {
                $hrefs[] = $href;
            }
        }
        return $hrefs;
    }

    private function parseXmlSafely(string $xml): ?DOMDocument
    {
        if (trim($xml) === '') {
            return null;
        }

        $prev = libxml_use_internal_errors(true);
        $dom = new DOMDocument();
        // LIBXML_NONET disables network access; LIBXML_NOENT is intentionally omitted to block XXE.
        $loaded = @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        return $loaded ? $dom : null;
    }

    private function resolveSameHostRedirect(string $url, string $username, string $password): string
    {
        $client = $this->createDavClient($url, $username, $password);
        try {
            $res = $client->send(new HttpRequest('PROPFIND', $url, [
                'Depth' => '0',
                'Content-Type' => 'application/xml',
            ], '<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:current-user-principal/></d:prop></d:propfind>'));

            $status = (int) $res->getStatus();
            if ($status >= 300 && $status < 400) {
                $loc = $res->getHeader('Location');
                if (is_string($loc) && $loc !== '') {
                    $resolved = Uri\resolve($url, $loc);
                    $origHost = strtolower((string) parse_url($url, PHP_URL_HOST));
                    $newHost = strtolower((string) parse_url($resolved, PHP_URL_HOST));
                    if ($origHost !== '' && $origHost === $newHost) {
                        return $resolved;
                    }
                }
            }
        } catch (Throwable) {
            // Ignore probe errors here; main discovery loop will handle.
        }
        return $url;
    }

    private function createDavClient(string $baseUri, string $username, string $password): DavClient
    {
        $client = new DavClient([
            'baseUri' => $baseUri,
            'userName' => $username,
            'password' => $password,
            'authType' => DavClient::AUTH_BASIC | DavClient::AUTH_DIGEST,
            'encoding' => DavClient::ENCODING_ALL,
        ]);

        $client->addCurlSetting(CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT);
        $client->addCurlSetting(CURLOPT_TIMEOUT, self::REQUEST_TIMEOUT);
        $client->addCurlSetting(CURLOPT_SSL_VERIFYPEER, true);
        $client->addCurlSetting(CURLOPT_SSL_VERIFYHOST, 2);
        $client->addCurlSetting(CURLOPT_FOLLOWLOCATION, false);

        return $client;
    }

    private function hasCalendarResourceType(mixed $value): bool
    {
        if ($value instanceof ResourceType) {
            return $value->is('{' . self::CALDAV_NS . '}calendar');
        }
        if (is_array($value)) {
            return in_array('{' . self::CALDAV_NS . '}calendar', $value, true);
        }
        return false;
    }

    private function extractHrefValue(mixed $value): ?string
    {
        if ($value instanceof Href) {
            return $value->getHref();
        }
        if (is_string($value) && trim($value) !== '') {
            return trim($value);
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $found = $this->extractHrefValue($item);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    private function formatError(Throwable $e, string $username, string $password): string
    {
        if ($e instanceof ClientHttpException) {
            $status = $e->getHttpStatus();
            return match (true) {
                $status === 401 => 'Autenticazione CalDAV fallita (HTTP 401): username o password/app-password non validi.',
                $status === 403 => 'Accesso negato dal server CalDAV (HTTP 403): verifica i permessi sul calendario.',
                $status === 404 => 'Risorsa CalDAV non trovata (HTTP 404): controlla URL del server e nome della collection.',
                $status === 405 || $status === 501 => 'Il server non supporta i metodi CalDAV richiesti (HTTP ' . $status . ').',
                $status >= 500 => 'Errore interno del server CalDAV remoto (HTTP ' . $status . ').',
                default => 'Errore HTTP dal server CalDAV (codice ' . $status . ').',
            };
        }

        $raw = $e->getMessage();
        if ($e instanceof HttpClientException || str_contains(strtolower($raw), 'curl')) {
            return 'Errore di rete o TLS durante la connessione al server CalDAV: ' . LogSanitizer::sanitize($raw, [$username, $password]);
        }

        return LogSanitizer::sanitize($raw, [$username, $password]);
    }
}
