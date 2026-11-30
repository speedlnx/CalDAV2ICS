<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Strips credentials, authorization headers, and secret strings from logs and error messages.
 */
final class LogSanitizer
{
    /**
     * @param list<string> $secrets
     */
    public static function sanitize(string $message, array $secrets = []): string
    {
        $clean = $message;

        // Strip user:pass@ from URLs
        $clean = (string) preg_replace('#(https?://)[^/@\s]+:[^/@\s]+@#i', '$1[REDACTED]@', $clean);
        $clean = (string) preg_replace('#(https?://)[^/@\s]+@#i', '$1[REDACTED]@', $clean);

        // Strip Authorization / Cookie headers if echoed in exception traces
        $clean = (string) preg_replace('/(Authorization|Cookie|Set-Cookie|X-Auth-Token)\s*:\s*[^\r\n]+/i', '$1: [REDACTED]', $clean);

        // Strip explicit secrets (longest first to avoid partial leftovers)
        $filtered = array_values(array_filter(array_unique($secrets), static fn (string $s): bool => $s !== '' && strlen($s) >= 2));
        usort($filtered, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($filtered as $secret) {
            $clean = str_replace($secret, '[REDACTED]', $clean);
            $urlEncoded = rawurlencode($secret);
            if ($urlEncoded !== $secret) {
                $clean = str_replace($urlEncoded, '[REDACTED]', $clean);
            }
        }

        // Normalize whitespace and cap length
        $clean = trim((string) preg_replace('/[\r\n\t]+/', ' ', $clean));
        if (mb_strlen($clean) > 1000) {
            $clean = mb_substr($clean, 0, 997) . '...';
        }

        return $clean;
    }
}
