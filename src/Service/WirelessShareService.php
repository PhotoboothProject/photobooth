<?php

namespace Photobooth\Service;

use InvalidArgumentException;

final class WirelessShareService
{
    public const DEFAULT_DAEMON_URL = 'http://127.0.0.1:8788';

    /** @var array<string, array{0: 'GET'|'POST', 1: string, 2: int}> */
    public const ROUTES = [
        'health'          => ['GET',  '/api/health',          5],
        'state'           => ['GET',  '/api/state',           5],
        'discovery_start' => ['POST', '/api/discovery/start', 10],
        'discovery_stop'  => ['POST', '/api/discovery/stop',  5],
        'transfer_clear'  => ['POST', '/api/transfer/clear',  5],
        'mode'            => ['POST', '/api/mode',            5],
        'send'            => ['POST', '/api/send',            10],
        'cancel'          => ['POST', '/api/cancel',          5],
        'airdrop_scan'    => ['POST', '/api/airdrop/scan',    25],
        'airdrop_send'    => ['POST', '/api/airdrop/send',    10],
    ];

    /**
     * @return array{0: 'GET'|'POST', 1: string, 2: int}|null
     */
    public static function getRoute(string $action): ?array
    {
        return self::ROUTES[$action] ?? null;
    }

    /**
     * @param array<string, mixed> $wsConfig
     */
    public static function getDaemonBaseUrl(array $wsConfig): string
    {
        $rawDaemonUrl = trim((string) ($wsConfig['daemon_url'] ?? ''));
        if ($rawDaemonUrl === '') {
            return self::DEFAULT_DAEMON_URL;
        }

        $parsed = parse_url($rawDaemonUrl);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
            return self::DEFAULT_DAEMON_URL;
        }

        $scheme = strtolower($parsed['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return self::DEFAULT_DAEMON_URL;
        }

        $baseUrl = $scheme . '://' . $parsed['host'];
        if (isset($parsed['port'])) {
            $baseUrl .= ':' . (int) $parsed['port'];
        }
        if (isset($parsed['path']) && $parsed['path'] !== '') {
            $baseUrl .= rtrim($parsed['path'], '/');
        }

        return $baseUrl;
    }

    public static function sanitizeFilename(string $file): ?string
    {
        $base = basename($file);
        if ($base === '' || $base !== $file || preg_match('/^[A-Za-z0-9._-]+$/', $base) !== 1) {
            return null;
        }

        return $base;
    }

    public static function sanitizeDeviceName(string $name): string
    {
        $cleaned = preg_replace('/[\x00-\x1F\x7F]/u', '', $name);
        $trimmed = trim($cleaned ?? $name);

        return $trimmed !== '' ? $trimmed : 'Photobooth';
    }

    /**
     * @param array<string, mixed> $wsConfig
     */
    public static function checkAccess(string $action, array $wsConfig): ?string
    {
        $enabled = array_key_exists('enabled', $wsConfig) ? (bool) $wsConfig['enabled'] : false;
        if (!$enabled) {
            return 'Wireless share is disabled in Admin settings.';
        }

        if ($action === 'discovery_start' || $action === 'send') {
            $qsEnabled = array_key_exists('quickshare_enabled', $wsConfig) ? (bool) $wsConfig['quickshare_enabled'] : true;
            if (!$qsEnabled) {
                return 'Quick Share is disabled in Admin settings.';
            }
        }

        if ($action === 'airdrop_scan' || $action === 'airdrop_send') {
            $adEnabled = array_key_exists('airdrop_enabled', $wsConfig) ? (bool) $wsConfig['airdrop_enabled'] : true;
            if (!$adEnabled) {
                return 'AirDrop is disabled in Admin settings.';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $decoded
     * @param array<string, mixed> $wsConfig
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public static function preparePayload(string $action, array $decoded, array $wsConfig, array $query = []): array
    {
        if ($action === 'send' || $action === 'airdrop_send') {
            $base = self::sanitizeFilename((string) ($decoded['file'] ?? ''));
            if ($base === null) {
                throw new InvalidArgumentException('Invalid filename');
            }
            $decoded['file'] = $base;
        }

        $deviceName = self::sanitizeDeviceName((string) ($wsConfig['device_name'] ?? ''));
        $preferBle = array_key_exists('prefer_ble', $wsConfig) ? (bool) $wsConfig['prefer_ble'] : true;

        if ($action === 'discovery_start') {
            if (!empty($query['force'])) {
                $decoded['force'] = true;
            }
            $decoded['device_name'] = $deviceName;
        }

        if ($action === 'airdrop_scan' || $action === 'airdrop_send') {
            $decoded['device_name'] = $deviceName;
            $decoded['prefer_ble'] = $preferBle;
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $wsConfig
     * @return array{status: int, body: string}
     */
    public static function proxyRequest(string $action, array $payload, array $wsConfig): array
    {
        $route = self::getRoute($action);
        if ($route === null) {
            return [
                'status' => 400,
                'body'   => '{"ok":false,"error":"Invalid action"}',
            ];
        }

        [$upstreamMethod, $upstreamPath, $timeoutSecs] = $route;
        $forwardBody = '';
        $headers = "Accept: application/json\r\n";

        if ($upstreamMethod === 'POST') {
            $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $forwardBody = $encoded !== false ? $encoded : '{}';
            $headers .= "Content-Type: application/json\r\nContent-Length: " . strlen($forwardBody) . "\r\n";
        }

        $context = stream_context_create([
            'http' => [
                'method'           => $upstreamMethod,
                'header'           => $headers,
                'content'          => $forwardBody,
                'timeout'          => $timeoutSecs,
                'ignore_errors'    => true,
                'protocol_version' => 1.1,
            ],
        ]);

        $daemonBase = self::getDaemonBaseUrl($wsConfig);
        $response = @file_get_contents($daemonBase . $upstreamPath, false, $context);

        if ($response === false) {
            $errBody = json_encode([
                'ok'    => false,
                'error' => 'Wireless share service is not running at ' . $daemonBase,
            ]);

            return [
                'status' => 503,
                'body'   => $errBody !== false ? $errBody : '{"ok":false,"error":"Service unavailable"}',
            ];
        }

        $statusCode = 200;
        $responseHeaders = http_get_last_response_headers();
        if (is_array($responseHeaders)) {
            foreach ($responseHeaders as $hdrLine) {
                if (preg_match('/^HTTP\/\d+\.\d+\s+(\d{3})/', $hdrLine, $matches) === 1) {
                    $statusCode = (int) $matches[1];
                    break;
                }
            }
        }

        return [
            'status' => $statusCode,
            'body'   => $response,
        ];
    }
}
