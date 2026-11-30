<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * PDO factory for MySQL/MariaDB and wrapper for testing with injected PDO (e.g., SQLite).
 */
final class Database
{
    private ?PDO $pdo = null;
    private Config $config;

    public function __construct(Config $config, ?PDO $pdo = null)
    {
        $this->config = $config;
        $this->pdo = $pdo;
    }

    public function pdo(): PDO
    {
        if ($this->pdo instanceof PDO) {
            return $this->pdo;
        }

        $host = $this->config->get('DB_HOST', '127.0.0.1');
        $port = $this->config->get('DB_PORT', '3306');
        $db   = $this->config->get('DB_DATABASE', 'caldav2ics');
        $user = $this->config->get('DB_USERNAME', '');
        $pass = $this->config->get('DB_PASSWORD', '');

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $db);

        $this->pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        return $this->pdo;
    }
}
