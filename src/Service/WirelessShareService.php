<?php

namespace Photobooth\Service;

use InvalidArgumentException;
use Photobooth\Enum\FolderEnum;

final class WirelessShareService
{
    public const DEFAULT_DAEMON_URL = 'http://127.0.0.1:8788';
    public const BLE_CACHE_DIR_NAME = 'photobooth-ws-cache';
    public const BLE_MAX_BYTES = 950000;
    private const MAX_SOURCE_PIXELS = 50_000_000;
    private const MAX_PROXY_RESPONSE_BYTES = 1_048_576;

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

    /** @var array<string, list<string>> */
    private const ALLOWED_PAYLOAD_KEYS = [
        'discovery_start' => ['force'],
        'send'            => ['file', 'endpoint_id', 'to', 'name'],
        'airdrop_send'    => ['file', 'endpoint_id', 'to', 'name'],
        'mode'            => ['mode'],
    ];

    /** @var list<string> */
    private const LOOPBACK_HOSTS = ['127.0.0.1', '::1', '[::1]', 'localhost'];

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

        $host = strtolower($parsed['host']);
        if (!in_array($host, self::LOOPBACK_HOSTS, true)) {
            return self::DEFAULT_DAEMON_URL;
        }

        $baseUrl = $scheme . '://' . $parsed['host'];
        if (isset($parsed['port'])) {
            $port = (int) $parsed['port'];
            if ($port < 1) {
                return self::DEFAULT_DAEMON_URL;
            }
            $baseUrl .= ':' . $port;
        }
        if (isset($parsed['path']) && $parsed['path'] !== '') {
            $baseUrl .= rtrim($parsed['path'], '/');
        }

        return $baseUrl;
    }

    public static function sanitizeFilename(string $file): ?string
    {
        $base = basename($file);
        if (
            $base === ''
            || $base === '.'
            || $base === '..'
            || $base !== $file
            || preg_match('/^[A-Za-z0-9._-]+$/', $base) !== 1
        ) {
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

    public static function getBleCacheDir(): string
    {
        return FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'run' . DIRECTORY_SEPARATOR . self::BLE_CACHE_DIR_NAME;
    }

    public static function compressImageForBle(string $sourcePath, string $destPath, int $maxBytes = self::BLE_MAX_BYTES): bool
    {
        if (!is_file($sourcePath) || is_link($sourcePath) || is_link($destPath)) {
            return false;
        }

        $origSize = filesize($sourcePath);
        if ($origSize !== false && $origSize <= $maxBytes) {
            return false;
        }

        $imageInfo = @getimagesize($sourcePath);
        if ($imageInfo === false) {
            return false;
        }

        $allowedTypes = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];
        if (!in_array($imageInfo[2], $allowedTypes, true)) {
            return false;
        }

        if ($imageInfo[0] < 1 || $imageInfo[1] < 1 || ($imageInfo[0] * $imageInfo[1]) > self::MAX_SOURCE_PIXELS) {
            return false;
        }

        $raw = @file_get_contents($sourcePath);
        if ($raw === false) {
            return false;
        }

        $srcImg = @imagecreatefromstring($raw);
        if ($srcImg === false) {
            return false;
        }

        if ($imageInfo[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($sourcePath);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            $rotated = match ($orientation) {
                3 => imagerotate($srcImg, 180, 0),
                6 => imagerotate($srcImg, -90, 0),
                8 => imagerotate($srcImg, 90, 0),
                default => false,
            };
            if ($rotated !== false) {
                $srcImg = $rotated;
            }
        }

        $origW = imagesx($srcImg);
        $origH = imagesy($srcImg);
        $maxSide = max(1, $origW, $origH);

        $destDir = dirname($destPath);
        if (!is_dir($destDir)) {
            if (!@mkdir($destDir, 0750, true)) {
                return false;
            }
            @chmod($destDir, 0750);
        }

        $lockHandle = @fopen($destDir . DIRECTORY_SEPARATOR . '.compress.lock', 'c');
        if ($lockHandle !== false) {
            @flock($lockHandle, LOCK_EX);
        }

        $srcMtime = @filemtime($sourcePath);
        $destMtime = @filemtime($destPath);
        $destSize = is_file($destPath) ? @filesize($destPath) : false;
        if (
            $srcMtime !== false
            && $destMtime !== false
            && $destMtime >= $srcMtime
            && $destSize !== false
            && $destSize <= $maxBytes
        ) {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
            return true;
        }

        $tmpPath = @tempnam($destDir, 'ws-');
        if ($tmpPath === false) {
            if ($lockHandle !== false) {
                @flock($lockHandle, LOCK_UN);
                @fclose($lockHandle);
            }
            return false;
        }

        $written = false;
        foreach ([1600, 1280, 1024, 800] as $maxEdge) {
            $scale = min(1.0, $maxEdge / $maxSide);
            $targetW = max(1, (int) round($origW * $scale));
            $targetH = max(1, (int) round($origH * $scale));

            if ($scale < 1.0) {
                $workImg = imagescale($srcImg, $targetW, $targetH);
                if ($workImg === false) {
                    continue;
                }
            } else {
                $workImg = $srcImg;
            }

            foreach ([82, 72, 62, 52, 42] as $quality) {
                if (@imagejpeg($workImg, $tmpPath, $quality)) {
                    clearstatcache(true, $tmpPath);
                    $newSize = filesize($tmpPath);
                    if ($newSize !== false && $newSize <= $maxBytes) {
                        @chmod($tmpPath, 0640);
                        $written = @rename($tmpPath, $destPath);
                        break;
                    }
                }
            }

            if ($workImg !== $srcImg) {
                unset($workImg);
            }

            if ($written) {
                break;
            }
        }

        if (!$written && is_file($tmpPath)) {
            @unlink($tmpPath);
        }
        if ($lockHandle !== false) {
            @flock($lockHandle, LOCK_UN);
            @fclose($lockHandle);
        }

        return $written;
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

        $qsEnabled = array_key_exists('quickshare_enabled', $wsConfig) ? (bool) $wsConfig['quickshare_enabled'] : true;
        $adEnabled = array_key_exists('airdrop_enabled', $wsConfig) ? (bool) $wsConfig['airdrop_enabled'] : true;
        if (!$qsEnabled && !$adEnabled) {
            return 'Wireless share is disabled in Admin settings.';
        }

        if ($action === 'discovery_start' || $action === 'send') {
            if (!$qsEnabled) {
                return 'Quick Share is disabled in Admin settings.';
            }
        }

        if ($action === 'airdrop_scan' || $action === 'airdrop_send') {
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
        $isBleFallback = !empty($decoded['ble_fallback']);
        unset($decoded['ble_fallback'], $decoded['use_ble_cache']);

        $payload = [];
        $allowedKeys = self::ALLOWED_PAYLOAD_KEYS[$action] ?? [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $decoded)) {
                $payload[$key] = $decoded[$key];
            }
        }

        $base = null;
        $resolvedSource = null;
        if ($action === 'send' || $action === 'airdrop_send') {
            $rawFile = $payload['file'] ?? null;
            $base = is_string($rawFile) ? self::sanitizeFilename($rawFile) : null;
            if ($base === null) {
                throw new InvalidArgumentException('Invalid filename');
            }
            $payload['file'] = $base;
            // Provide the canonical server-side image path; the daemon re-validates allowed roots.
            $allowedRoot = realpath(FolderEnum::IMAGES->absolute());
            $instancePath = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $base;
            $resolved = realpath($instancePath);
            if (
                $allowedRoot !== false
                && $resolved !== false
                && str_starts_with($resolved, $allowedRoot . DIRECTORY_SEPARATOR)
                && is_file($resolved)
                && !is_link($instancePath)
            ) {
                $resolvedSource = $resolved;
                $payload['source_path'] = $resolved;
            }
        }

        $rawCompress = $wsConfig['ble_compress'] ?? 'off';
        $bleCompressMode = is_bool($rawCompress)
            ? ($rawCompress ? 'always' : 'off')
            : (string) $rawCompress;

        $shouldCompress = $bleCompressMode === 'always' || ($bleCompressMode === 'on_demand' && $isBleFallback);

        if ($action === 'send' && $base !== null && $resolvedSource !== null && $shouldCompress) {
            $cacheDir = self::getBleCacheDir();
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0750, true);
                @chmod($cacheDir, 0750);
            }
            if (is_dir($cacheDir) && !is_link($cacheDir)) {
                $cachePath = $cacheDir . DIRECTORY_SEPARATOR . $base;
                if (self::compressImageForBle($resolvedSource, $cachePath)) {
                    $payload['use_ble_cache'] = true;
                }
            }
        }

        $deviceName = self::sanitizeDeviceName((string) ($wsConfig['device_name'] ?? ''));
        $preferBle = array_key_exists('prefer_ble', $wsConfig) ? (bool) $wsConfig['prefer_ble'] : true;

        if ($action === 'discovery_start') {
            if (!empty($query['force']) || !empty($payload['force'])) {
                $payload['force'] = true;
            }
            $payload['device_name'] = $deviceName;
        }

        if ($action === 'airdrop_scan' || $action === 'airdrop_send') {
            $payload['device_name'] = $deviceName;
            $payload['prefer_ble'] = $preferBle;
        }

        return $payload;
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
                'follow_location'  => 0,
                'ignore_errors'    => true,
                'protocol_version' => 1.1,
            ],
        ]);

        $daemonBase = self::getDaemonBaseUrl($wsConfig);
        $response = @file_get_contents($daemonBase . $upstreamPath, false, $context, 0, self::MAX_PROXY_RESPONSE_BYTES + 1);

        if ($response === false) {
            return [
                'status' => 503,
                'body'   => '{"ok":false,"error":"Wireless share service is not running."}',
            ];
        }

        if (strlen($response) > self::MAX_PROXY_RESPONSE_BYTES) {
            return [
                'status' => 502,
                'body'   => '{"ok":false,"error":"Wireless share response exceeded size limit."}',
            ];
        }

        $statusCode = 200;
        $responseHeaders = http_get_last_response_headers();
        if (is_array($responseHeaders)) {
            foreach ($responseHeaders as $hdrLine) {
                if (preg_match('/^HTTP\/\d+\.\d+\s+(\d{3})/', $hdrLine, $matches) === 1) {
                    $statusCode = (int) $matches[1];
                }
            }
        }

        return [
            'status' => $statusCode,
            'body'   => $response,
        ];
    }
}
