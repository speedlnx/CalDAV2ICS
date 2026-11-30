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
use Sabre\HTTP\ResponseInterface;
use Sabre\Uri;
use Sabre\Xml\Service as XmlService;
use Throwable;

/**
 * CalDAV client built on sabre/dav supporting RFC 4791 calendar discovery,
 * same-host redirect handling, connection testing, and VEVENT retrieval.
 */
final class CaldavClient implements CaldavClientInterface
{
    private const CALDAV_NS = 'urn:ietf:params:xml:ns:caldav';
    private const CONNECT_TIMEOUT = 10;
    private const REQUEST_TIMEOUT = 30;
    private const MAX_REDIRECTS = 3;

    /** @var (callable(DavClient, HttpRequest): ResponseInterface)|null */
    private $httpSender;

    private ?string $lastHttpErrorUrl = null;

    /**
     * @param (callable(DavClient, HttpRequest): ResponseInterface)|null $httpSender
     */
    public function __construct(?callable $httpSender = null)
    {
        $this->httpSender = $httpSender;
    }

    public function testConnection(
        string $url,
        string $username,
        string $password,
        string $collection = ''
    ): CaldavTestResult {
        $this->lastHttpErrorUrl = null;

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
        $this->lastHttpErrorUrl = null;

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

        // 1. Try direct candidate URLs first (including collection suffix & trailing slash variants).
        $candidates = [];
        if ($cleanCollection !== '') {
            $path = (string) (parse_url($cleanUrl, PHP_URL_PATH) ?? '');
            $trimmedPath = trim($path, '/');
            $lastSegment = $trimmedPath !== '' ? rawurldecode(basename($trimmedPath)) : '';

            if (strcasecmp($lastSegment, $cleanCollection) === 0) {
                $candidates[] = $cleanUrl;
            } else {
                $encodedSegments = array_map(
                    'rawurlencode',
                    array_filter(explode('/', trim($cleanCollection, '/')), static fn (string $s): bool => $s !== '')
                );
                if ($encodedSegments !== []) {
                    $candidates[] = rtrim($cleanUrl, '/') . '/' . implode('/', $encodedSegments) . '/';
                    $candidates[] = rtrim($cleanUrl, '/') . '/' . implode('/', $encodedSegments);
                }
                $candidates[] = $cleanUrl;
            }
        } else {
            $candidates[] = $cleanUrl;
            if (!str_ends_with($cleanUrl, '/')) {
                $candidates[] = $cleanUrl . '/';
            }
        }

        foreach (array_unique($candidates) as $candidateUrl) {
            $info = $this->inspectCalendarResource($candidateUrl, $username, $password);
            if ($info !== null && $info['is_calendar']) {
                return [
                    'status' => 'ok',
                    'url' => $info['resolved_url'],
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
     * @return array{is_calendar: bool, displayname: string, resolved_url: string}|null
     */
    private function inspectCalendarResource(string $url, string $username, string $password): ?array
    {
        $client = $this->createDavClient($url, $username, $password);

        try {
            $result = $this->propFind($client, $url, [
                '{DAV:}resourcetype',
                '{DAV:}displayname',
            ], 0);
        } catch (ClientHttpException $e) {
            $status = $e->getHttpStatus();
            if ($status === 401 || $status === 403) {
                throw $e;
            }
            return null;
        } catch (Throwable $e) {
            if ($this->isNetworkOrTlsException($e)) {
                throw $e;
            }
            return null;
        }

        $props = $result['data'];
        $isCalendar = $this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null);
        $displayName = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';

        return [
            'is_calendar' => $isCalendar,
            'displayname' => $displayName,
            'resolved_url' => $result['finalUrl'],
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
            $path = trim((string) (parse_url($normalized, PHP_URL_PATH) ?? ''), '/');
            $fallbackName = $path !== '' ? rawurldecode(basename($path)) : 'Calendario';
            $calendars[] = [
                'name' => $name !== '' ? $name : $fallbackName,
                'url' => $normalized,
            ];
        };

        $client = $this->createDavClient($baseUrl, $username, $password);

        // 1. Try Depth 1 directly on the supplied URL (in case it is already a calendar-home-set).
        try {
            $childrenResult = $this->propFind($client, $baseUrl, ['{DAV:}resourcetype', '{DAV:}displayname'], 1);
            $effectiveBase = $childrenResult['finalUrl'];
            foreach ($childrenResult['data'] as $href => $props) {
                if ($this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null)) {
                    $abs = Uri\resolve($effectiveBase, (string) $href);
                    $name = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';
                    $addCalendar($abs, $name);
                }
            }
        } catch (ClientHttpException $e) {
            if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                throw $e;
            }
        } catch (Throwable $e) {
            if ($this->isNetworkOrTlsException($e)) {
                throw $e;
            }
        }

        if ($calendars !== []) {
            return $calendars;
        }

        // 2. Try RFC 4791 principal -> calendar-home-set discovery (starting at supplied URL, then /.well-known/caldav).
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
            $probeClient = $this->createDavClient($probeUrl, $username, $password);

            try {
                $rootRes = $this->propFind($probeClient, $probeUrl, [
                    '{DAV:}current-user-principal',
                    '{' . self::CALDAV_NS . '}calendar-home-set',
                ], 0);
            } catch (ClientHttpException $e) {
                if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                    throw $e;
                }
                continue;
            } catch (Throwable $e) {
                if ($this->isNetworkOrTlsException($e)) {
                    throw $e;
                }
                continue;
            }

            $effectiveProbeUrl = $rootRes['finalUrl'];
            $rootProps = $rootRes['data'];

            // Collect calendar-home-set URLs either directly on the probed resource or via current-user-principal.
            $homeHrefs = $this->extractHrefValues($rootProps['{' . self::CALDAV_NS . '}calendar-home-set'] ?? null);
            $homeBaseUrl = $effectiveProbeUrl;

            if ($homeHrefs === []) {
                $principalHrefs = $this->extractHrefValues($rootProps['{DAV:}current-user-principal'] ?? null);
                foreach ($principalHrefs as $principalHref) {
                    $principalUrl = Uri\resolve($effectiveProbeUrl, $principalHref);
                    try {
                        $principalRes = $this->propFind(
                            $probeClient,
                            $principalUrl,
                            ['{' . self::CALDAV_NS . '}calendar-home-set'],
                            0
                        );
                        $foundHomes = $this->extractHrefValues(
                            $principalRes['data']['{' . self::CALDAV_NS . '}calendar-home-set'] ?? null
                        );
                        if ($foundHomes !== []) {
                            $homeHrefs = $foundHomes;
                            $homeBaseUrl = $principalRes['finalUrl'];
                            break;
                        }
                    } catch (ClientHttpException $e) {
                        if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                            throw $e;
                        }
                    } catch (Throwable $e) {
                        if ($this->isNetworkOrTlsException($e)) {
                            throw $e;
                        }
                    }
                }
            }

            foreach ($homeHrefs as $homeHref) {
                $homeUrl = Uri\resolve($homeBaseUrl, $homeHref);
                try {
                    $homeRes = $this->propFind($probeClient, $homeUrl, ['{DAV:}resourcetype', '{DAV:}displayname'], 1);
                } catch (ClientHttpException $e) {
                    if ($e->getHttpStatus() === 401 || $e->getHttpStatus() === 403) {
                        throw $e;
                    }
                    continue;
                } catch (Throwable $e) {
                    if ($this->isNetworkOrTlsException($e)) {
                        throw $e;
                    }
                    continue;
                }

                $effectiveHomeUrl = $homeRes['finalUrl'];
                foreach ($homeRes['data'] as $href => $props) {
                    if ($this->hasCalendarResourceType($props['{DAV:}resourcetype'] ?? null)) {
                        $abs = Uri\resolve($effectiveHomeUrl, (string) $href);
                        $name = is_string($props['{DAV:}displayname'] ?? null) ? trim($props['{DAV:}displayname']) : '';
                        $addCalendar($abs, $name);
                    }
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

        $sent = $this->sendWithSameHostRedirects($client, new HttpRequest('REPORT', $calendarUrl, [
            'Depth' => '1',
            'Content-Type' => 'application/xml; charset=utf-8',
            'Accept' => 'application/xml, text/xml',
        ], $reportBody));

        $response = $sent['response'];
        $effectiveUrl = $sent['finalUrl'];
        $status = (int) $response->getStatus();

        if ($status === 404 && !str_ends_with($effectiveUrl, '/')) {
            $sent = $this->sendWithSameHostRedirects($client, new HttpRequest('REPORT', $effectiveUrl . '/', [
                'Depth' => '1',
                'Content-Type' => 'application/xml; charset=utf-8',
                'Accept' => 'application/xml, text/xml',
            ], $reportBody));
            $response = $sent['response'];
            $effectiveUrl = $sent['finalUrl'];
            $status = (int) $response->getStatus();
        }

        if ($status >= 400) {
            if ($status === 405 || $status === 501) {
                return $this->fetchEventsViaPropFindFallback($client, $effectiveUrl);
            }
            $this->lastHttpErrorUrl = $effectiveUrl;
            throw new ClientHttpException($response);
        }

        $body = $response->getBodyAsString();
        $events = $this->extractCalendarDataFromXml($body);

        if ($events === [] && trim($body) !== '') {
            // Some servers omit calendar-data in REPORT and return hrefs only.
            $hrefs = $this->extractIcsHrefsFromXml($body);
            if ($hrefs !== []) {
                return $this->fetchByHrefs($client, $effectiveUrl, $hrefs);
            }
        }

        return $events;
    }

    /**
     * @return list<string>
     */
    private function fetchEventsViaPropFindFallback(DavClient $client, string $calendarUrl): array
    {
        $propResult = $this->propFind($client, $calendarUrl, ['{DAV:}getetag', '{DAV:}getcontenttype'], 1);
        $items = $propResult['data'];
        $effectiveUrl = $propResult['finalUrl'];
        $hrefs = [];
        $basePath = rtrim((string) (parse_url($effectiveUrl, PHP_URL_PATH) ?? ''), '/');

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

        return $this->fetchByHrefs($client, $effectiveUrl, $hrefs);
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
            $sent = $this->sendWithSameHostRedirects($client, new HttpRequest('GET', $absUrl, [
                'Accept' => 'text/calendar, */*;q=0.8',
            ]));
            $res = $sent['response'];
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
     * Executes a WebDAV PROPFIND with same-host redirect support and returns parsed 200 properties.
     *
     * @param list<string> $properties
     * @return array{data: array<string, mixed>, finalUrl: string}
     */
    private function propFind(DavClient $client, string $url, array $properties, int $depth = 0): array
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->formatOutput = true;
        $root = $dom->createElementNS('DAV:', 'd:propfind');
        $prop = $dom->createElement('d:prop');

        foreach ($properties as $property) {
            [$namespace, $elementName] = XmlService::parseClarkNotation($property);
            if ($namespace === 'DAV:') {
                $element = $dom->createElement('d:' . $elementName);
            } else {
                $element = $dom->createElementNS($namespace, 'x:' . $elementName);
            }
            $prop->appendChild($element);
        }

        $dom->appendChild($root)->appendChild($prop);
        $body = (string) $dom->saveXML();

        $sent = $this->sendWithSameHostRedirects($client, new HttpRequest('PROPFIND', $url, [
            'Depth' => (string) $depth,
            'Content-Type' => 'application/xml; charset=utf-8',
            'Accept' => 'application/xml, text/xml',
        ], $body));

        $response = $sent['response'];
        $finalUrl = $sent['finalUrl'];
        $status = (int) $response->getStatus();

        if ($status >= 400) {
            $this->lastHttpErrorUrl = $finalUrl;
            throw new ClientHttpException($response);
        }

        $responseBody = $response->getBodyAsString();
        if ($status !== 207 && !str_contains($responseBody, 'multistatus')) {
            throw new RuntimeException(sprintf('Risposta non WebDAV/CalDAV (HTTP %d).', $status));
        }

        $parsed = $client->parseMultiStatus($responseBody);

        if ($depth === 0) {
            if (count($parsed) === 1) {
                $first = reset($parsed);
                return [
                    'data' => is_array($first) && isset($first[200]) && is_array($first[200]) ? $first[200] : [],
                    'finalUrl' => $finalUrl,
                ];
            }

            $targetPath = rawurldecode(trim((string) (parse_url($finalUrl, PHP_URL_PATH) ?? ''), '/'));
            foreach ($parsed as $href => $statusList) {
                $hrefPath = rawurldecode(trim((string) (parse_url((string) $href, PHP_URL_PATH) ?? ''), '/'));
                if ($hrefPath === $targetPath) {
                    return [
                        'data' => is_array($statusList) && isset($statusList[200]) && is_array($statusList[200]) ? $statusList[200] : [],
                        'finalUrl' => $finalUrl,
                    ];
                }
            }

            return ['data' => [], 'finalUrl' => $finalUrl];
        }

        $result = [];
        foreach ($parsed as $href => $statusList) {
            $result[(string) $href] = isset($statusList[200]) && is_array($statusList[200]) ? $statusList[200] : [];
        }

        return [
            'data' => $result,
            'finalUrl' => $finalUrl,
        ];
    }

    /**
     * Sends an HTTP request and follows 301/302/307/308 redirects only on the same host
     * without downgrading HTTPS to HTTP.
     *
     * @return array{response: ResponseInterface, finalUrl: string}
     */
    private function sendWithSameHostRedirects(DavClient $client, HttpRequest $request): array
    {
        $currentRequest = $request;
        $currentUrl = (string) $request->getUrl();

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $response = $this->dispatchHttp($client, $currentRequest);
            $status = (int) $response->getStatus();

            if (!in_array($status, [301, 302, 307, 308], true)) {
                return ['response' => $response, 'finalUrl' => $currentUrl];
            }

            $location = $response->getHeader('Location');
            if (!is_string($location) || trim($location) === '') {
                return ['response' => $response, 'finalUrl' => $currentUrl];
            }

            $targetUrl = Uri\resolve($currentUrl, trim($location));
            if (!$this->isSafeSameHostRedirect($currentUrl, $targetUrl)) {
                return ['response' => $response, 'finalUrl' => $currentUrl];
            }

            $currentUrl = $targetUrl;
            $currentRequest = new HttpRequest(
                $currentRequest->getMethod(),
                $currentUrl,
                $currentRequest->getHeaders(),
                $currentRequest->getBodyAsString()
            );
        }

        return ['response' => $response, 'finalUrl' => $currentUrl];
    }

    private function dispatchHttp(DavClient $client, HttpRequest $request): ResponseInterface
    {
        if ($this->httpSender !== null) {
            return ($this->httpSender)($client, $request);
        }
        return $client->send($request);
    }

    private function isSafeSameHostRedirect(string $fromUrl, string $toUrl): bool
    {
        $fromParts = parse_url($fromUrl);
        $toParts = parse_url($toUrl);
        if (!is_array($fromParts) || !is_array($toParts)) {
            return false;
        }

        $fromHost = strtolower((string) ($fromParts['host'] ?? ''));
        $toHost = strtolower((string) ($toParts['host'] ?? ''));
        if ($fromHost === '' || $fromHost !== $toHost) {
            return false;
        }

        $fromScheme = strtolower((string) ($fromParts['scheme'] ?? ''));
        $toScheme = strtolower((string) ($toParts['scheme'] ?? ''));
        if ($fromScheme === 'https' && $toScheme !== 'https') {
            return false;
        }

        $fromPort = (int) ($fromParts['port'] ?? ($fromScheme === 'https' ? 443 : 80));
        $toPort = (int) ($toParts['port'] ?? ($toScheme === 'https' ? 443 : 80));

        return $fromPort === $toPort;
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

    private function createDavClient(string $baseUri, string $username, string $password): DavClient
    {
        $client = new DavClient([
            'baseUri' => $baseUri,
            'userName' => $username,
            'password' => $password,
            'authType' => DavClient::AUTH_BASIC | DavClient::AUTH_DIGEST,
            'encoding' => DavClient::ENCODING_ALL,
        ]);

        // Map principal and calendar-home-set properties so Sabre parses nested {DAV:}href cleanly.
        $client->xml->elementMap['{DAV:}current-user-principal'] = Href::class;
        $client->xml->elementMap['{' . self::CALDAV_NS . '}calendar-home-set'] = Href::class;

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

    /**
     * Extracts {DAV:}href values from either Sabre's Href object or raw XML node arrays.
     *
     * @return list<string>
     */
    private function extractHrefValues(mixed $value): array
    {
        if ($value instanceof Href) {
            $hrefs = [];
            foreach ($value->getHrefs() as $href) {
                $trimmed = trim((string) $href);
                if ($trimmed !== '') {
                    $hrefs[] = $trimmed;
                }
            }
            return $hrefs;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            return ($trimmed !== '' && !str_starts_with($trimmed, '{')) ? [$trimmed] : [];
        }

        if (is_array($value)) {
            // Raw Sabre\Xml node shape: ['name' => '{DAV:}href', 'value' => '/path/', 'attributes' => []]
            if (array_key_exists('name', $value) && array_key_exists('value', $value)) {
                if ($value['name'] === '{DAV:}href' && is_string($value['value'])) {
                    $trimmed = trim($value['value']);
                    return $trimmed !== '' ? [$trimmed] : [];
                }
                return [];
            }

            $collected = [];
            foreach ($value as $item) {
                foreach ($this->extractHrefValues($item) as $href) {
                    $collected[] = $href;
                }
            }
            return $collected;
        }

        return [];
    }

    private function isNetworkOrTlsException(Throwable $e): bool
    {
        if ($e instanceof HttpClientException) {
            return true;
        }
        return str_contains(strtolower($e->getMessage()), 'curl');
    }

    private function formatError(Throwable $e, string $username, string $password): string
    {
        if ($e instanceof ClientHttpException) {
            $status = $e->getHttpStatus();
            if ($status === 404) {
                $pathHint = '';
                if ($this->lastHttpErrorUrl !== null) {
                    $path = (string) (parse_url($this->lastHttpErrorUrl, PHP_URL_PATH) ?? '');
                    if ($path !== '') {
                        $pathHint = ' (' . LogSanitizer::sanitize($path, [$username, $password]) . ')';
                    }
                }
                return 'Risorsa CalDAV non trovata (HTTP 404' . $pathHint . '): controlla URL del server e nome della collection.';
            }

            return match (true) {
                $status === 401 => 'Autenticazione CalDAV fallita (HTTP 401): username o password/app-password non validi.',
                $status === 403 => 'Accesso negato dal server CalDAV (HTTP 403): verifica i permessi sul calendario.',
                $status === 405 || $status === 501 => 'Il server non supporta i metodi CalDAV richiesti (HTTP ' . $status . ').',
                $status >= 500 => 'Errore interno del server CalDAV remoto (HTTP ' . $status . ').',
                default => 'Errore HTTP dal server CalDAV (codice ' . $status . ').',
            };
        }

        $raw = $e->getMessage();
        if ($this->isNetworkOrTlsException($e)) {
            return 'Errore di rete o TLS durante la connessione al server CalDAV: ' . LogSanitizer::sanitize($raw, [$username, $password]);
        }

        return LogSanitizer::sanitize($raw, [$username, $password]);
    }
}
