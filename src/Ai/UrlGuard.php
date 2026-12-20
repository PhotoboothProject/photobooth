<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * SSRF guard for every configurable provider base URL.
 *
 * https is always allowed for public hosts. http is only allowed for loopback.
 * Hosts resolving to private, link-local, reserved or metadata addresses are blocked
 * (loopback stays allowed so local ComfyUI or Ollama style endpoints work).
 */
final class UrlGuard
{
    /** @var callable(string): list<string> */
    private $resolver;

    /**
     * @param (callable(string): list<string>)|null $resolver Returns IP addresses for a host (injectable for tests).
     */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver ?? static function (string $host): array {
            $ips = [];
            foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }

            return $ips;
        };
    }

    /**
     * @return string|null Error code (SSRF_BLOCKED, INVALID_URL) or null if the URL is allowed.
     */
    public function check(string $url, bool $allowLoopback = true): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return 'INVALID_URL';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'SSRF_BLOCKED';
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if ($scheme !== 'http' && $scheme !== 'https') {
            return 'SSRF_BLOCKED';
        }

        $isLoopbackName = $host === 'localhost';
        $ips = $isLoopbackName ? ['127.0.0.1'] : (filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : ($this->resolver)($host));
        if ($ips === []) {
            return 'SSRF_BLOCKED';
        }

        $allLoopback = true;
        foreach ($ips as $ip) {
            $ip = $this->normalizeIp($ip);
            if ($this->isLoopback($ip)) {
                if (!$allowLoopback) {
                    return 'SSRF_BLOCKED';
                }
                continue;
            }
            $allLoopback = false;
            if (!$this->isPublic($ip)) {
                return 'SSRF_BLOCKED';
            }
        }

        if ($scheme === 'http' && !$allLoopback) {
            return 'SSRF_BLOCKED';
        }

        return null;
    }

    public function isAllowed(string $url, bool $allowLoopback = true): bool
    {
        return $this->check($url, $allowLoopback) === null;
    }

    private function normalizeIp(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $isV4Mapped = str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff");
            $isNat64WellKnown = str_starts_with($packed, "\x00\x64\xff\x9b\x00\x00\x00\x00\x00\x00\x00\x00");
            $tail = substr($packed, 12, 4);
            $isV4Compatible = str_starts_with($packed, "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00")
                && $tail !== "\x00\x00\x00\x00"
                && $tail !== "\x00\x00\x00\x01";

            if ($isV4Mapped || $isNat64WellKnown || $isV4Compatible) {
                $ipv4 = inet_ntop($tail);
                if ($ipv4 !== false) {
                    return $ipv4;
                }
            }
        }

        return $ip;
    }

    private function isLoopback(string $ip): bool
    {
        return $ip === '::1' || str_starts_with($ip, '127.');
    }

    private function isPublic(string $ip): bool
    {
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, "\x00\x64\xff\x9b\x00\x01")) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (str_starts_with($ip, '169.254.')) {
            return false;
        }
        $long = ip2long($ip);
        if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
            return false;
        }

        return true;
    }
}
