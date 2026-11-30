<?php

declare(strict_types=1);

namespace Tests;

use App\Auth\AuthService;
use App\Auth\UserRepository;
use App\Caldav\CaldavClientInterface;
use App\Caldav\CaldavTestResult;
use App\Connection\ConnectionRepository;
use App\Connection\ConnectionService;
use App\Ics\IcsController;
use App\Ics\IcsGenerator;
use App\Ics\IcsStorage;
use App\Support\Crypto;
use App\Support\HttpRequest;
use App\Support\RateLimiter;
use App\Support\UrlValidator;
use App\Sync\SyncLogRepository;
use App\Sync\SyncService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class SyncAndReadOnlyFeedTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/caldav2ics_sync_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tempDir . '/*') ?: []);
        @rmdir($this->tempDir);
    }

    public function testSyncLifecycleErrorSanitizationAndReadOnlyIcsEndpoint(): void
    {
        $pdo = TestDatabase::createPdo();
        $auth = new AuthService(new UserRepository($pdo));
        $reg = $auth->register('user@example.com', 'StrongPassword123', 'StrongPassword123');
        $userId = (int) $reg['user_id'];

        $connRepo = new ConnectionRepository($pdo);
        $crypto = new Crypto(Crypto::generateKey());
        $validator = new UrlValidator(false, false);
        $storage = new IcsStorage($this->tempDir);
        $connService = new ConnectionService($connRepo, $crypto, $validator, $storage);
        $syncLogs = new SyncLogRepository($pdo);
        $generator = new IcsGenerator();
        $rateLimiter = new RateLimiter($pdo);

        $mockClient = new class implements CaldavClientInterface {
            /** @var list<string> */
            public array $events = [];
            public ?string $throwMessage = null;

            public function testConnection(string $url, string $username, string $password, string $collection = ''): CaldavTestResult
            {
                return new CaldavTestResult(true, 'OK');
            }

            public function fetchEvents(string $url, string $username, string $password, string $collection = ''): array
            {
                if ($this->throwMessage !== null) {
                    throw new RuntimeException($this->throwMessage);
                }
                return $this->events;
            }
        };

        $mockClient->events = [
            <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:sync-1@tweppy.test
DTSTAMP:20261130T090000Z
DTSTART:20261210T090000Z
DTEND:20261210T100000Z
SUMMARY:Call iniziale Tweppy
END:VEVENT
END:VCALENDAR
ICS,
        ];

        $syncService = new SyncService($connRepo, $connService, $mockClient, $generator, $storage, $syncLogs);

        $created = $connService->createForUser($userId, [
            'name' => 'Tweppy Sync Test',
            'caldav_url' => 'https://caldav.tweppy.example/dav/',
            'calendar_collection' => 'default',
            'username' => 'tweppy_secret_user',
            'password' => 'S3cretTweppyPass!',
            'refresh_interval_minutes' => '15',
        ]);
        $connId = (int) $created['connection_id'];
        $conn = $connService->getForUser($connId, $userId);
        self::assertNotNull($conn);
        $token = (string) $conn['feed_token'];

        // 1. Initial sync
        $firstSync = $syncService->syncConnectionForUser($connId, $userId);
        self::assertNotNull($firstSync);
        self::assertTrue($firstSync->ok);
        self::assertSame(1, $firstSync->eventCount);

        $icsController = new IcsController($connRepo, $storage, $generator, $rateLimiter, 50, 600, 50, 600);

        // 2. Public GET returns text/calendar + valid content
        $res1 = $icsController->handle(new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(200, $res1->status);
        self::assertSame('text/calendar; charset=utf-8', $res1->headers['Content-Type']);
        self::assertStringContainsString('Call iniziale Tweppy', $res1->body);
        $etag1 = $res1->headers['ETag'];

        // Conditional GET with If-None-Match -> 304
        $res304 = $icsController->handle(
            new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], ['If-None-Match' => $etag1], '203.0.113.10', true),
            $token
        );
        self::assertSame(304, $res304->status);
        self::assertSame('', $res304->body);

        // HEAD returns 200 with empty body
        $resHead = $icsController->handle(new HttpRequest('HEAD', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(200, $resHead->status);
        self::assertSame('', $resHead->body);

        // Write HTTP methods rejected with 405 Method Not Allowed
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $writeMethod) {
            $resWrite = $icsController->handle(new HttpRequest($writeMethod, '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
            self::assertSame(405, $resWrite->status);
            self::assertSame('GET, HEAD', $resWrite->headers['Allow']);
        }

        // 3. Updated event on CalDAV appears after next sync
        $mockClient->events[] = <<<'ICS'
BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Tweppy//CalDAV//EN
BEGIN:VEVENT
UID:sync-2@tweppy.test
DTSTAMP:20261130T100000Z
DTSTART:20261211T140000Z
DTEND:20261211T150000Z
SUMMARY:Secondo evento aggiunto
END:VEVENT
END:VCALENDAR
ICS;

        $secondSync = $syncService->syncAllActive();
        self::assertTrue($secondSync[$connId]->ok);
        self::assertSame(2, $secondSync[$connId]->eventCount);

        $res2 = $icsController->handle(new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(200, $res2->status);
        self::assertNotSame($etag1, $res2->headers['ETag']);
        self::assertStringContainsString('Secondo evento aggiunto', $res2->body);

        // 4. CalDAV error strips credentials from logs & preserves last good ICS
        $mockClient->throwMessage = 'cURL failed for https://tweppy_secret_user:S3cretTweppyPass!@caldav.tweppy.example/dav/ Authorization: Basic dXNlcjpwYXNz';
        $errSync = $syncService->syncAllActive();
        self::assertFalse($errSync[$connId]->ok);
        self::assertStringNotContainsString('S3cretTweppyPass!', $errSync[$connId]->message);
        self::assertStringNotContainsString('tweppy_secret_user', $errSync[$connId]->message);
        self::assertStringNotContainsString('dXNlcjpwYXNz', $errSync[$connId]->message);

        $logs = $syncLogs->findRecentByConnectionForUser($connId, $userId);
        self::assertCount(3, $logs);
        self::assertSame('error', $logs[0]['status']);
        self::assertStringNotContainsString('S3cretTweppyPass!', (string) $logs[0]['message']);

        // Previous valid ICS still served while active
        $resStillGood = $icsController->handle(new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(200, $resStillGood->status);
        self::assertStringContainsString('Secondo evento aggiunto', $resStillGood->body);

        // 5. Deactivating feed or revoking token returns 404
        $connService->setActiveForUser($connId, $userId, false);
        $resDisabled = $icsController->handle(new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(404, $resDisabled->status);

        $connService->setActiveForUser($connId, $userId, true);
        $newToken = $connService->regenerateTokenForUser($connId, $userId);
        self::assertNotNull($newToken);

        $resOldToken = $icsController->handle(new HttpRequest('GET', '/ics/' . $token . '.ics', [], [], [], '203.0.113.10', true), $token);
        self::assertSame(404, $resOldToken->status);

        $resNewToken = $icsController->handle(new HttpRequest('GET', '/ics/' . $newToken . '.ics', [], [], [], '203.0.113.10', true), $newToken);
        self::assertSame(200, $resNewToken->status);

        // 6. Rate limiting on ICS endpoint returns 429
        $strictController = new IcsController($connRepo, $storage, $generator, $rateLimiter, 2, 600, 100, 600);
        $strictController->handle(new HttpRequest('GET', '/ics/' . $newToken . '.ics', [], [], [], '198.51.100.77', true), $newToken);
        $strictController->handle(new HttpRequest('GET', '/ics/' . $newToken . '.ics', [], [], [], '198.51.100.77', true), $newToken);
        $res429 = $strictController->handle(new HttpRequest('GET', '/ics/' . $newToken . '.ics', [], [], [], '198.51.100.77', true), $newToken);
        self::assertSame(429, $res429->status);
    }
}
