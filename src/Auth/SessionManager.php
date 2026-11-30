<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * Hardened PHP session manager with strict cookie flags, idle/absolute timeouts, and flash messages.
 */
final class SessionManager
{
    private const IDLE_TIMEOUT_SECONDS = 3600;     // 60 minutes
    private const ABSOLUTE_TIMEOUT_SECONDS = 43200; // 12 hours

    private bool $isHttps;
    private bool $started = false;

    public function __construct(bool $isHttps)
    {
        $this->isHttps = $isHttps;
    }

    public function start(): void
    {
        if ($this->started || session_status() === PHP_SESSION_ACTIVE) {
            $this->started = true;
            $this->enforceTimeouts();
            return;
        }

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');

        $cookieName = $this->isHttps ? '__Host-CALDAV2ICS_SESSID' : 'CALDAV2ICS_SESSID';
        session_name($cookieName);

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $this->isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
        $this->started = true;

        $this->enforceTimeouts();
    }

    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function loginUser(int $userId, string $email): void
    {
        $this->start();
        $this->regenerate();
        $now = time();
        $_SESSION['user_id'] = $userId;
        $_SESSION['user_email'] = $email;
        $_SESSION['auth_time'] = $now;
        $_SESSION['last_activity'] = $now;
    }

    public function logout(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?: '/',
                    'domain' => $params['domain'] ?: '',
                    'secure' => (bool) $params['secure'],
                    'httponly' => (bool) $params['httponly'],
                    'samesite' => $params['samesite'] ?: 'Lax',
                ]
            );
        }

        session_destroy();
        $this->started = false;
    }

    public function userId(): ?int
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        return (int) $_SESSION['user_id'];
    }

    public function userEmail(): ?string
    {
        return isset($_SESSION['user_email']) && is_string($_SESSION['user_email'])
            ? $_SESSION['user_email']
            : null;
    }

    public function isAuthenticated(): bool
    {
        return $this->userId() !== null;
    }

    public function setFlash(string $type, string $message): void
    {
        if (!isset($_SESSION['_flashes']) || !is_array($_SESSION['_flashes'])) {
            $_SESSION['_flashes'] = [];
        }
        $_SESSION['_flashes'][] = ['type' => $type, 'message' => $message];
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public function consumeFlashes(): array
    {
        $flashes = $_SESSION['_flashes'] ?? [];
        unset($_SESSION['_flashes']);
        return is_array($flashes) ? array_values($flashes) : [];
    }

    private function enforceTimeouts(): void
    {
        if (empty($_SESSION['user_id'])) {
            return;
        }

        $now = time();
        $lastActivity = (int) ($_SESSION['last_activity'] ?? $now);
        $authTime = (int) ($_SESSION['auth_time'] ?? $now);

        if (($now - $lastActivity) > self::IDLE_TIMEOUT_SECONDS || ($now - $authTime) > self::ABSOLUTE_TIMEOUT_SECONDS) {
            $_SESSION = [];
            $this->regenerate();
            $this->setFlash('warning', 'Sessione scaduta. Effettua nuovamente il login.');
            return;
        }

        $_SESSION['last_activity'] = $now;
    }
}
