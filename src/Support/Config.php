<?php

declare(strict_types=1);

namespace App\Support;

use Dotenv\Dotenv;

/**
 * Application configuration loader backed by environment variables and .env.
 */
final class Config
{
    private string $rootPath;

    /** @var array<string, string> */
    private array $values;

    /**
     * @param array<string, string> $overrides
     */
    public function __construct(string $rootPath, array $overrides = [], bool $loadDotenv = true)
    {
        $this->rootPath = rtrim($rootPath, '/\\');

        if ($loadDotenv && is_file($this->rootPath . '/.env')) {
            $dotenv = Dotenv::createImmutable($this->rootPath);
            $dotenv->safeLoad();
        }

        $merged = [];
        foreach ($_ENV as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $merged[$k] = (string) $v;
            }
        }
        foreach ($_SERVER as $k => $v) {
            if (is_string($k) && is_scalar($v) && !isset($merged[$k])) {
                $merged[$k] = (string) $v;
            }
        }
        foreach ($overrides as $k => $v) {
            $merged[$k] = (string) $v;
        }

        $this->values = $merged;
    }

    public function get(string $key, string $default = ''): string
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $env = getenv($key);
        return $env !== false ? (string) $env : $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $val = strtolower(trim($this->get($key, '')));
        if ($val === '') {
            return $default;
        }
        return in_array($val, ['1', 'true', 'yes', 'on'], true);
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = trim($this->get($key, ''));
        if ($val === '' || !is_numeric($val)) {
            return $default;
        }
        return (int) $val;
    }

    public function basePath(string $relative = ''): string
    {
        if ($relative === '') {
            return $this->rootPath;
        }
        return $this->rootPath . '/' . ltrim($relative, '/\\');
    }

    public function storagePath(string $relative = ''): string
    {
        $base = $this->basePath('storage');
        return $relative === '' ? $base : $base . '/' . ltrim($relative, '/\\');
    }

    public function appUrl(): string
    {
        return rtrim($this->get('APP_URL', 'https://localhost'), '/');
    }
}
