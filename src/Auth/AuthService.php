<?php

declare(strict_types=1);

namespace App\Auth;

use PDOException;

/**
 * Handles user registration and authentication with Argon2id/Bcrypt and anti-enumeration defenses.
 */
final class AuthService
{
    private UserRepository $users;
    private string $dummyHash;

    public function __construct(UserRepository $users)
    {
        $this->users = $users;
        // Precompute a valid hash for constant-time verification when an email is unknown.
        $this->dummyHash = $this->hashPassword('dummy-timing-protection-password');
    }

    public function hashPassword(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID);
        }
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
    }

    private function preferredAlgorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email), 'UTF-8');
    }

    /**
     * @return array{ok: bool, user_id?: int, error?: string}
     */
    public function register(string $email, string $password, string $passwordConfirm): array
    {
        $normalizedEmail = $this->normalizeEmail($email);

        if ($normalizedEmail === '' || strlen($normalizedEmail) > 255 || filter_var($normalizedEmail, FILTER_VALIDATE_EMAIL) === false) {
            return ['ok' => false, 'error' => 'Inserisci un indirizzo email valido.'];
        }

        if (mb_strlen($password, 'UTF-8') < 10 || strlen($password) > 256) {
            return ['ok' => false, 'error' => 'La password deve contenere almeno 10 caratteri.'];
        }

        if (!hash_equals($password, $passwordConfirm)) {
            return ['ok' => false, 'error' => 'Le password non coincidono.'];
        }

        // Perform hashing before existence check to avoid timing side-channel.
        $hash = $this->hashPassword($password);

        if ($this->users->findByEmail($normalizedEmail) !== null) {
            return [
                'ok' => false,
                'error' => 'Impossibile completare la registrazione con i dati forniti. Se hai già un account, effettua il login.',
            ];
        }

        try {
            $userId = $this->users->create($normalizedEmail, $hash);
            return ['ok' => true, 'user_id' => $userId];
        } catch (PDOException $e) {
            // Handle concurrent duplicate race without leaking email existence.
            return [
                'ok' => false,
                'error' => 'Impossibile completare la registrazione con i dati forniti. Se hai già un account, effettua il login.',
            ];
        }
    }

    /**
     * @return array{ok: bool, user?: array{id: int, email: string}, error?: string}
     */
    public function authenticate(string $email, string $password): array
    {
        $normalizedEmail = $this->normalizeEmail($email);
        $user = $normalizedEmail !== '' ? $this->users->findByEmail($normalizedEmail) : null;

        $hashToVerify = $user !== null ? $user['password_hash'] : $this->dummyHash;
        $valid = password_verify($password, $hashToVerify);

        if ($user === null || !$valid) {
            return ['ok' => false, 'error' => 'Credenziali non valide.'];
        }

        if (password_needs_rehash($user['password_hash'], $this->preferredAlgorithm())) {
            $this->users->updatePasswordHash($user['id'], $this->hashPassword($password));
        }

        return [
            'ok' => true,
            'user' => [
                'id' => $user['id'],
                'email' => $user['email'],
            ],
        ];
    }
}
