<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Authenticated symmetric encryption at rest using libsodium secretbox (XSalsa20-Poly1305).
 */
final class Crypto
{
    private const VERSION_PREFIX = 'v1:';
    private string $key;

    public function __construct(string $encodedKey)
    {
        $this->key = self::parseKey($encodedKey);
    }

    public static function generateKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public static function parseKey(string $encodedKey): string
    {
        $trimmed = trim($encodedKey);
        if ($trimmed === '') {
            throw new RuntimeException('APP_ENCRYPTION_KEY non configurata.');
        }

        if (str_starts_with($trimmed, 'base64:')) {
            $trimmed = substr($trimmed, 7);
        }

        $decoded = base64_decode($trimmed, true);
        if ($decoded === false || strlen($decoded) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new RuntimeException(
                sprintf('APP_ENCRYPTION_KEY non valida: richiesti esattamente %d byte in base64.', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)
            );
        }

        return $decoded;
    }

    public function encrypt(string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = sodium_crypto_secretbox($plaintext, $nonce, $this->key);
        $payload = self::VERSION_PREFIX . base64_encode($nonce . $ciphertext);

        sodium_memzero($plaintext);
        return $payload;
    }

    public function decrypt(string $encoded): string
    {
        if (!str_starts_with($encoded, self::VERSION_PREFIX)) {
            throw new RuntimeException('Formato dato cifrato non supportato.');
        }

        $raw = base64_decode(substr($encoded, strlen(self::VERSION_PREFIX)), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('Payload cifrato corrotto o troncato.');
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $ciphertext = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        $plaintext = sodium_crypto_secretbox_open($ciphertext, $nonce, $this->key);
        if ($plaintext === false) {
            throw new RuntimeException('Decifratura fallita: chiave errata o dato alterato.');
        }

        return $plaintext;
    }
}
