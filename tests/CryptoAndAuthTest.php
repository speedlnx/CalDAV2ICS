<?php

declare(strict_types=1);

namespace Tests;

use App\Auth\AuthService;
use App\Auth\UserRepository;
use App\Support\Crypto;
use App\Support\UrlValidator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CryptoAndAuthTest extends TestCase
{
    public function testLibsodiumEncryptDecryptRoundtripAndTamperRejection(): void
    {
        $crypto = new Crypto(Crypto::generateKey());

        $c1 = $crypto->encrypt('my-tweppy-app-password');
        $c2 = $crypto->encrypt('my-tweppy-app-password');

        // Distinct nonces produce distinct ciphertexts
        self::assertNotSame($c1, $c2);
        self::assertSame('my-tweppy-app-password', $crypto->decrypt($c1));
        self::assertSame('my-tweppy-app-password', $crypto->decrypt($c2));

        // Tampering last byte must fail authentication
        $tampered = substr($c1, 0, -1) . ($c1[-1] === 'A' ? 'B' : 'A');
        $this->expectException(RuntimeException::class);
        $crypto->decrypt($tampered);
    }

    public function testAuthUsesStrongHashAndPreventsEnumeration(): void
    {
        $pdo = TestDatabase::createPdo();
        $repo = new UserRepository($pdo);
        $auth = new AuthService($repo);

        $reg1 = $auth->register('User@Example.COM', 'MySecurePassword1', 'MySecurePassword1');
        self::assertTrue($reg1['ok']);

        $stored = $repo->findByEmail('user@example.com');
        self::assertNotNull($stored);
        $expectedPrefix = defined('PASSWORD_ARGON2ID') ? '$argon2id$' : '$2y$';
        self::assertStringStartsWith($expectedPrefix, $stored['password_hash']);

        // Duplicate registration gives generic message without confirming email existence
        $regDup = $auth->register('user@example.com', 'AnotherPassword123', 'AnotherPassword123');
        self::assertFalse($regDup['ok']);
        self::assertStringContainsString('Impossibile completare la registrazione', (string) $regDup['error']);

        // Valid login
        $loginOk = $auth->authenticate('USER@example.com', 'MySecurePassword1');
        self::assertTrue($loginOk['ok']);

        // Wrong password vs unknown email yield identical generic error
        $wrongPass = $auth->authenticate('user@example.com', 'WrongPass123');
        $unknownUser = $auth->authenticate('nobody@example.com', 'WrongPass123');
        self::assertFalse($wrongPass['ok']);
        self::assertFalse($unknownUser['ok']);
        self::assertSame($wrongPass['error'], $unknownUser['error']);
    }

    public function testUrlValidatorRejectsHttpAndPrivateIpsByDefault(): void
    {
        $validator = new UrlValidator(false, false);

        self::assertFalse($validator->validateCaldavUrl('http://caldav.example.com/')['ok']);
        self::assertFalse($validator->validateCaldavUrl('https://user:pass@caldav.example.com/')['ok']);
        self::assertFalse($validator->validateCaldavUrl('https://127.0.0.1/dav/')['ok']);
        self::assertFalse($validator->validateCaldavUrl('https://10.0.0.5/dav/')['ok']);
        self::assertFalse($validator->validateCaldavUrl('https://localhost/dav/')['ok']);
        self::assertTrue($validator->validateCaldavUrl('https://8.8.8.8/dav/')['ok']);
    }
}
