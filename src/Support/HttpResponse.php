<?php

declare(strict_types=1);

namespace App\Support;

/**
 * HTTP response value object for clean controller testing and emission.
 */
final class HttpResponse
{
    public readonly int $status;
    /** @var array<string, string> */
    public readonly array $headers;
    public readonly string $body;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(int $status = 200, array $headers = [], string $body = '')
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        return new self($status, array_merge([
            'Content-Type' => 'text/html; charset=utf-8',
        ], $headers), $html);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function redirect(string $location, int $status = 302, array $headers = []): self
    {
        return new self($status, array_merge([
            'Location' => $location,
        ], $headers), '');
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        echo $this->body;
    }
}
