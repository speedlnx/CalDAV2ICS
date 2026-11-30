<?php

declare(strict_types=1);

namespace App\Ics;

use App\Connection\ConnectionRepository;
use App\Support\HttpRequest;
use App\Support\HttpResponse;
use App\Support\RateLimiter;

/**
 * Public read-only ICS endpoint controller (/ics/<token>.ics).
 * Rejects any non-GET/HEAD method and enforces rate limits + token validation.
 */
final class IcsController
{
    private ConnectionRepository $connections;
    private IcsStorage $storage;
    private IcsGenerator $generator;
    private RateLimiter $rateLimiter;
    private int $ipMax;
    private int $ipWindow;
    private int $tokenMax;
    private int $tokenWindow;

    public function __construct(
        ConnectionRepository $connections,
        IcsStorage $storage,
        IcsGenerator $generator,
        RateLimiter $rateLimiter,
        int $ipMax = 60,
        int $ipWindow = 600,
        int $tokenMax = 120,
        int $tokenWindow = 600
    ) {
        $this->connections = $connections;
        $this->storage = $storage;
        $this->generator = $generator;
        $this->rateLimiter = $rateLimiter;
        $this->ipMax = $ipMax;
        $this->ipWindow = $ipWindow;
        $this->tokenMax = $tokenMax;
        $this->tokenWindow = $tokenWindow;
    }

    public function handle(HttpRequest $request, string $token): HttpResponse
    {
        // Strict read-only enforcement.
        if ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return new HttpResponse(
                405,
                [
                    'Allow' => 'GET, HEAD',
                    'Content-Type' => 'text/plain; charset=utf-8',
                    'X-Content-Type-Options' => 'nosniff',
                ],
                "Method Not Allowed\n"
            );
        }

        // Rate limit by client IP before token lookup.
        $ipLimit = $this->rateLimiter->checkAndHit('ics_ip:' . $request->clientIp, $this->ipMax, $this->ipWindow);
        if (!$ipLimit['allowed']) {
            return new HttpResponse(
                429,
                [
                    'Retry-After' => (string) $ipLimit['retry_after'],
                    'Content-Type' => 'text/plain; charset=utf-8',
                ],
                "Too Many Requests\n"
            );
        }

        // Strict 64-char hex token format check.
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return $this->notFound();
        }

        // Rate limit per token hash.
        $tokenLimit = $this->rateLimiter->checkAndHit('ics_token:' . $token, $this->tokenMax, $this->tokenWindow);
        if (!$tokenLimit['allowed']) {
            return new HttpResponse(
                429,
                [
                    'Retry-After' => (string) $tokenLimit['retry_after'],
                    'Content-Type' => 'text/plain; charset=utf-8',
                ],
                "Too Many Requests\n"
            );
        }

        $connection = $this->connections->findActiveByFeedToken($token);
        if ($connection === null) {
            return $this->notFound();
        }

        $connId = (int) $connection['id'];
        $icsContent = $this->storage->read($connId);

        if ($icsContent === null) {
            $generated = $this->generator->generateEmpty(
                (string) $connection['name'],
                (int) $connection['refresh_interval_minutes']
            );
            $icsContent = $generated->content;
            $etagValue = $generated->etag;
            $lastModified = time();
        } else {
            $etagValue = !empty($connection['last_ics_etag'])
                ? (string) $connection['last_ics_etag']
                : hash('sha256', $icsContent);
            $lastModified = $this->storage->lastModified($connId) ?? time();
        }

        $etagHeader = '"' . $etagValue . '"';
        $headers = [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Content-Disposition' => 'inline; filename="calendar.ics"',
            'Cache-Control' => 'no-cache, must-revalidate',
            'ETag' => $etagHeader,
            'Last-Modified' => gmdate('D, d M Y H:i:s', $lastModified) . ' GMT',
            'X-Robots-Tag' => 'noindex, nofollow',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $ifNoneMatch = $request->header('If-None-Match');
        if ($ifNoneMatch !== null && trim($ifNoneMatch) === $etagHeader) {
            return new HttpResponse(304, $headers, '');
        }

        if ($request->method === 'HEAD') {
            $headers['Content-Length'] = (string) strlen($icsContent);
            return new HttpResponse(200, $headers, '');
        }

        return new HttpResponse(200, $headers, $icsContent);
    }

    private function notFound(): HttpResponse
    {
        return new HttpResponse(
            404,
            [
                'Content-Type' => 'text/plain; charset=utf-8',
                'X-Robots-Tag' => 'noindex, nofollow',
                'X-Content-Type-Options' => 'nosniff',
            ],
            "Feed not found\n"
        );
    }
}
