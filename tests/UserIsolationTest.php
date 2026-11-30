<?php

declare(strict_types=1);

namespace Tests;

use App\Auth\AuthService;
use App\Auth\UserRepository;
use App\Caldav\CaldavClientInterface;
use App\Caldav\CaldavTestResult;
use App\Connection\ConnectionRepository;
use App\Connection\ConnectionService;
use App\Ics\IcsGenerator;
use App\Ics\IcsStorage;
use App\Support\Crypto;
use App\Support\UrlValidator;
use App\Sync\SyncLogRepository;
use App\Sync\SyncService;
use PHPUnit\Framework\TestCase;

final class UserIsolationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/caldav2ics_iso_' . bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0750, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->tempDir . '/*') ?: []);
        @rmdir($this->tempDir);
    }

    public function testUsersAreCompletelyIsolatedAndTokenRevocationInvalidatesOldUrl(): void
    {
        $pdo = TestDatabase::createPdo();
        $usersRepo = new UserRepository($pdo);
        $auth = new AuthService($usersRepo);

        $regA = $auth->register('alice@example.com', 'SuperSecretPass1!', 'SuperSecretPass1!');
        $regB = $auth->register('bob@example.com', 'AnotherStrongPass2!', 'AnotherStrongPass2!');
        self::assertTrue($regA['ok']);
        self::assertTrue($regB['ok']);
        $aliceId = (int) $regA['user_id'];
        $bobId = (int) $regB['user_id'];

        $connRepo = new ConnectionRepository($pdo);
        $crypto = new Crypto(Crypto::generateKey());
        $validator = new UrlValidator(false, false);
        $storage = new IcsStorage($this->tempDir);
        $connService = new ConnectionService($connRepo, $crypto, $validator, $storage);
        $syncLogRepo = new SyncLogRepository($pdo);

        $dummyClient = new class implements CaldavClientInterface {
            public function testConnection(string $url, string $username, string $password, string $collection = ''): CaldavTestResult
            {
                return new CaldavTestResult(true, 'OK');
            }

            public function fetchEvents(string $url, string $username, string $password, string $collection = ''): array
            {
                return [];
            }
        };

        $syncService = new SyncService(
            $connRepo,
            $connService,
            $dummyClient,
            new IcsGenerator(),
            $storage,
            $syncLogRepo
        );

        $aliceCreate = $connService->createForUser($aliceId, [
            'name' => 'Tweppy Alice',
            'caldav_url' => 'https://caldav.example.com/alice/',
            'calendar_collection' => 'default',
            'username' => 'alice_cal',
            'password' => 'alice_cal_pass',
            'refresh_interval_minutes' => '15',
        ]);
        self::assertTrue($aliceCreate['ok']);
        $aliceConnId = (int) $aliceCreate['connection_id'];

        $bobCreate = $connService->createForUser($bobId, [
            'name' => 'Tweppy Bob',
            'caldav_url' => 'https://caldav.example.com/bob/',
            'calendar_collection' => 'work',
            'username' => 'bob_cal',
            'password' => 'bob_cal_pass',
            'refresh_interval_minutes' => '15',
        ]);
        self::assertTrue($bobCreate['ok']);
        $bobConnId = (int) $bobCreate['connection_id'];

        // Sync Alice's connection to generate logs
        $syncRes = $syncService->syncConnectionForUser($aliceConnId, $aliceId);
        self::assertNotNull($syncRes);
        self::assertTrue($syncRes->ok);

        // User B cannot see, fetch, modify, toggle, regenerate token, sync, delete, or read logs of User A
        $bobList = $connService->listForUser($bobId);
        self::assertCount(1, $bobList);
        self::assertSame($bobConnId, (int) $bobList[0]['id']);

        self::assertNull($connService->getForUser($aliceConnId, $bobId));

        $updateAttempt = $connService->updateForUser($aliceConnId, $bobId, [
            'name' => 'Hacked',
            'caldav_url' => 'https://evil.example.com/',
            'calendar_collection' => '',
            'username' => 'x',
            'password' => 'y',
            'refresh_interval_minutes' => '15',
        ]);
        self::assertFalse($updateAttempt['ok']);

        self::assertFalse($connService->setActiveForUser($aliceConnId, $bobId, false));
        self::assertNull($connService->regenerateTokenForUser($aliceConnId, $bobId));
        self::assertNull($syncService->syncConnectionForUser($aliceConnId, $bobId));
        self::assertFalse($connService->deleteForUser($aliceConnId, $bobId));
        self::assertSame([], $syncLogRepo->findRecentByConnectionForUser($aliceConnId, $bobId));

        // Verify Alice's connection is still intact and owned by Alice
        $aliceConn = $connService->getForUser($aliceConnId, $aliceId);
        self::assertNotNull($aliceConn);
        self::assertSame('Tweppy Alice', $aliceConn['name']);
        $oldToken = (string) $aliceConn['feed_token'];
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $oldToken);
        self::assertNotNull($connRepo->findActiveByFeedToken($oldToken));

        // Regenerate token as Alice -> old token stops resolving immediately
        $newToken = $connService->regenerateTokenForUser($aliceConnId, $aliceId);
        self::assertNotNull($newToken);
        self::assertNotSame($oldToken, $newToken);
        self::assertNull($connRepo->findActiveByFeedToken($oldToken));
        self::assertNotNull($connRepo->findActiveByFeedToken($newToken));
    }
}
