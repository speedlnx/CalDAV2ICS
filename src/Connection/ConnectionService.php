<?php

declare(strict_types=1);

namespace App\Connection;

use App\Ics\IcsStorage;
use App\Support\Crypto;
use App\Support\UrlValidator;

/**
 * Business logic for creating, updating, isolating, and managing CalDAV connections.
 */
final class ConnectionService
{
    private ConnectionRepository $connections;
    private Crypto $crypto;
    private UrlValidator $urlValidator;
    private IcsStorage $icsStorage;
    private int $defaultRefreshMinutes;

    public function __construct(
        ConnectionRepository $connections,
        Crypto $crypto,
        UrlValidator $urlValidator,
        IcsStorage $icsStorage,
        int $defaultRefreshMinutes = 15
    ) {
        $this->connections = $connections;
        $this->crypto = $crypto;
        $this->urlValidator = $urlValidator;
        $this->icsStorage = $icsStorage;
        $this->defaultRefreshMinutes = max(5, min(1440, $defaultRefreshMinutes));
    }

    public function generateFeedToken(): string
    {
        return bin2hex(random_bytes(32)); // 64 hex chars = 256 bits of CSPRNG entropy
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listForUser(int $userId): array
    {
        return $this->connections->findAllByUser($userId);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getForUser(int $id, int $userId): ?array
    {
        return $this->connections->findByIdForUser($id, $userId);
    }

    /**
     * @param array<string, string> $input
     * @return array{ok: bool, connection_id?: int, errors?: list<string>, sanitized?: array<string, mixed>}
     */
    public function createForUser(int $userId, array $input): array
    {
        $validated = $this->validateInput($input, true);
        if (!$validated['ok']) {
            return ['ok' => false, 'errors' => $validated['errors']];
        }

        $data = $validated['data'];
        $id = $this->connections->create($userId, [
            'name' => $data['name'],
            'caldav_url' => $data['caldav_url'],
            'calendar_collection' => $data['calendar_collection'],
            'username_enc' => $this->crypto->encrypt($data['username']),
            'password_enc' => $this->crypto->encrypt($data['password']),
            'feed_token' => $this->generateFeedToken(),
            'feed_active' => 1,
            'refresh_interval_minutes' => $data['refresh_interval_minutes'],
        ]);

        return ['ok' => true, 'connection_id' => $id];
    }

    /**
     * @param array<string, string> $input
     * @return array{ok: bool, errors?: list<string>}
     */
    public function updateForUser(int $id, int $userId, array $input): array
    {
        $existing = $this->connections->findByIdForUser($id, $userId);
        if ($existing === null) {
            return ['ok' => false, 'errors' => ['Connessione non trovata.']];
        }

        $validated = $this->validateInput($input, false);
        if (!$validated['ok']) {
            return ['ok' => false, 'errors' => $validated['errors']];
        }

        $data = $validated['data'];
        $payload = [
            'name' => $data['name'],
            'caldav_url' => $data['caldav_url'],
            'calendar_collection' => $data['calendar_collection'],
            'username_enc' => $this->crypto->encrypt($data['username']),
            'refresh_interval_minutes' => $data['refresh_interval_minutes'],
        ];

        if ($data['password'] !== '') {
            $payload['password_enc'] = $this->crypto->encrypt($data['password']);
        }

        $this->connections->updateForUser($id, $userId, $payload);
        return ['ok' => true];
    }

    public function setActiveForUser(int $id, int $userId, bool $active): bool
    {
        return $this->connections->setActiveForUser($id, $userId, $active);
    }

    public function regenerateTokenForUser(int $id, int $userId): ?string
    {
        $newToken = $this->generateFeedToken();
        $updated = $this->connections->regenerateTokenForUser($id, $userId, $newToken);
        return $updated ? $newToken : null;
    }

    public function deleteForUser(int $id, int $userId): bool
    {
        $deleted = $this->connections->deleteForUser($id, $userId);
        if ($deleted) {
            $this->icsStorage->delete($id);
        }
        return $deleted;
    }

    /**
     * @param array<string, mixed> $connection
     * @return array{username: string, password: string}
     */
    public function decryptCredentials(array $connection): array
    {
        return [
            'username' => $this->crypto->decrypt((string) $connection['username_enc']),
            'password' => $this->crypto->decrypt((string) $connection['password_enc']),
        ];
    }

    /**
     * @param array<string, string> $input
     * @return array{ok: bool, errors: list<string>, data: array{name: string, caldav_url: string, calendar_collection: string, username: string, password: string, refresh_interval_minutes: int}}
     */
    public function validateInput(array $input, bool $requirePassword): array
    {
        $errors = [];

        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || mb_strlen($name, 'UTF-8') > 150) {
            $errors[] = 'Inserisci un nome per la connessione (1-150 caratteri).';
        }

        $urlResult = $this->urlValidator->validateCaldavUrl((string) ($input['caldav_url'] ?? ''));
        if (!$urlResult['ok']) {
            $errors[] = (string) $urlResult['error'];
            $caldavUrl = '';
        } else {
            $caldavUrl = (string) $urlResult['url'];
        }

        $collection = trim((string) ($input['calendar_collection'] ?? ''));
        if (mb_strlen($collection, 'UTF-8') > 255) {
            $errors[] = 'Il nome della collection non può superare 255 caratteri.';
        }

        $username = trim((string) ($input['username'] ?? ''));
        if ($username === '' || mb_strlen($username, 'UTF-8') > 255) {
            $errors[] = 'Inserisci lo username CalDAV.';
        }

        $password = (string) ($input['password'] ?? '');
        if ($requirePassword && $password === '') {
            $errors[] = 'Inserisci la password o app-password CalDAV.';
        }
        if (strlen($password) > 512) {
            $errors[] = 'La password supera la lunghezza massima consentita.';
        }

        $rawInterval = trim((string) ($input['refresh_interval_minutes'] ?? ''));
        $interval = $rawInterval === '' ? $this->defaultRefreshMinutes : (int) $rawInterval;
        if ($interval < 5 || $interval > 1440) {
            $errors[] = 'L\'intervallo di aggiornamento deve essere compreso tra 5 e 1440 minuti.';
        }

        return [
            'ok' => $errors === [],
            'errors' => $errors,
            'data' => [
                'name' => $name,
                'caldav_url' => $caldavUrl,
                'calendar_collection' => $collection,
                'username' => $username,
                'password' => $password,
                'refresh_interval_minutes' => $interval,
            ],
        ];
    }
}
