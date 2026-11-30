<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Immutable HTTP request representation.
 */
final class HttpRequest
{
    public readonly string $method;
    public readonly string $path;
    /** @var array<string, string> */
    public readonly array $query;
    /** @var array<string, string> */
    public readonly array $post;
    /** @var array<string, string> */
    public readonly array $headers;
    public readonly string $clientIp;
    public readonly bool $isHttps;

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, string> $headers
     */
    public function __construct(
        string $method,
        string $path,
        array $query = [],
        array $post = [],
        array $headers = [],
        string $clientIp = '127.0.0.1',
        bool $isHttps = false
    ) {
        $this->method = strtoupper($method);
        $this->path = $path === '' ? '/' : $path;
        $this->query = self::stringifyMap($query);
        $this->post = self::stringifyMap($post);
        $normalized = [];
        foreach ($headers as $k => $v) {
            $normalized[strtolower((string) $k)] = (string) $v;
        }
        $this->headers = $normalized;
        $this->clientIp = $clientIp !== '' ? $clientIp : '127.0.0.1';
        $this->isHttps = $isHttps;
    }

    public static function fromGlobals(bool $trustProxyHeaders = true): self
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            }
        }

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);

        if ($trustProxyHeaders && isset($headers['x-forwarded-proto'])) {
            $proto = strtolower(trim(explode(',', $headers['x-forwarded-proto'])[0]));
            if ($proto === 'https') {
                $https = true;
            }
        }

        $clientIp = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        if ($trustProxyHeaders && !empty($headers['x-forwarded-for'])) {
            $first = trim(explode(',', $headers['x-forwarded-for'])[0]);
            if (filter_var($first, FILTER_VALIDATE_IP) !== false) {
                $clientIp = $first;
            }
        } elseif ($trustProxyHeaders && !empty($headers['x-real-ip']) && filter_var($headers['x-real-ip'], FILTER_VALIDATE_IP) !== false) {
            $clientIp = $headers['x-real-ip'];
        }

        return new self($method, $path, $_GET, $_POST, $headers, $clientIp, $https);
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function post(string $key, string $default = ''): string
    {
        return $this->post[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $map
     * @return array<string, string>
     */
    private static function stringifyMap(array $map): array
    {
        $out = [];
        foreach ($map as $k => $v) {
            if (is_string($k) && is_scalar($v)) {
                $out[$k] = (string) $v;
            }
        }
        return $out;
    }
}
