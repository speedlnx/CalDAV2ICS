<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Validates CalDAV server URLs and protects against basic SSRF / embedded credential mistakes.
 */
final class UrlValidator
{
    private bool $allowHttp;
    private bool $allowPrivateHosts;

    public function __construct(bool $allowHttp = false, bool $allowPrivateHosts = false)
    {
        $this->allowHttp = $allowHttp;
        $this->allowPrivateHosts = $allowPrivateHosts;
    }

    /**
     * @return array{ok: bool, url?: string, error?: string}
     */
    public function validateCaldavUrl(string $rawUrl): array
    {
        $url = trim($rawUrl);
        if ($url === '' || strlen($url) > 500) {
            return ['ok' => false, 'error' => 'Inserisci un URL CalDAV valido (massimo 500 caratteri).'];
        }

        if (preg_match('/[\r\n\0\s]/', $url)) {
            return ['ok' => false, 'error' => 'L\'URL CalDAV non deve contenere spazi o caratteri di controllo.'];
        }

        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return ['ok' => false, 'error' => 'Formato URL CalDAV non valido.'];
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'error' => 'Non inserire username o password direttamente nell\'URL: usa i campi dedicati.'];
        }

        $scheme = strtolower($parts['scheme']);
        $allowedSchemes = $this->allowHttp ? ['https', 'http'] : ['https'];
        if (!in_array($scheme, $allowedSchemes, true)) {
            return ['ok' => false, 'error' => 'L\'URL CalDAV deve usare HTTPS.'];
        }

        $host = strtolower(trim($parts['host'], '[]'));
        if ($host === '' || (!$this->allowPrivateHosts && in_array($host, ['localhost', 'localhost.localdomain'], true))) {
            return ['ok' => false, 'error' => 'Host CalDAV non consentito.'];
        }

        if (!$this->allowPrivateHosts) {
            if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
                if (!$this->isPublicIp($host)) {
                    return ['ok' => false, 'error' => 'Indirizzi IP privati o riservati non sono consentiti per CalDAV.'];
                }
            } else {
                $resolvedIps = $this->resolveHostIps($host);
                foreach ($resolvedIps as $ip) {
                    if (!$this->isPublicIp($ip)) {
                        return ['ok' => false, 'error' => 'L\'host CalDAV risolve verso un indirizzo IP privato o riservato non consentito.'];
                    }
                }
            }
        }

        return ['ok' => true, 'url' => $url];
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (!empty($rec['ip'])) {
                    $ips[] = (string) $rec['ip'];
                }
                if (!empty($rec['ipv6'])) {
                    $ips[] = (string) $rec['ipv6'];
                }
            }
        }
        return $ips;
    }
}
