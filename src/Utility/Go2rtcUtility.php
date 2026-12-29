<?php

namespace Photobooth\Utility;

use Photobooth\Environment;

class Go2rtcUtility
{
    /**
     * Build go2rtc API/preload URLs from a configured stream or frame URL.
     *
     * @return array{api: string, put: string, delete: string}|null
     */
    public static function parsePreloadUrls(string $previewUrl): ?array
    {
        $previewUrl = trim($previewUrl);
        if ($previewUrl === '' || preg_match('/[\r\n\0]/', $previewUrl) === 1) {
            return null;
        }

        $parts = parse_url($previewUrl);
        if (!is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        $path = (string) ($parts['path'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if (!str_contains($path, '/api/stream.') && !str_contains($path, '/api/frame.')) {
            return null;
        }

        parse_str((string) ($parts['query'] ?? ''), $query);
        $src = $query['src'] ?? '';
        if (!is_string($src) || trim($src) === '') {
            return null;
        }

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        $encodedSrc = rawurlencode(trim($src));

        return [
            'api' => $origin . '/api',
            'put' => $origin . '/api/preload?src=' . $encodedSrc . '&video',
            'delete' => $origin . '/api/preload?src=' . $encodedSrc,
        ];
    }

    /**
     * Warm a go2rtc stream in the background after capture and release it after $timeoutSeconds.
     */
    public static function schedulePreload(string $previewUrl, int $timeoutSeconds): bool
    {
        if ($timeoutSeconds <= 0 || !Environment::isLinux()) {
            return false;
        }

        $urls = self::parsePreloadUrls($previewUrl);
        if ($urls === null) {
            return false;
        }

        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'default';
        $tokenFile = sys_get_temp_dir() . '/pb-go2rtc-preload-' . $uid . '-' . sha1($urls['delete']);
        $token = bin2hex(random_bytes(8));

        if (@file_put_contents($tokenFile, $token, LOCK_EX) === false) {
            return false;
        }

        $script = 'api="$1"; put="$2"; del="$3"; ttl="$4"; file="$5"; tok="$6"; '
            . 'for _ in $(seq 1 50); do curl -sf --max-time 1 "$api" >/dev/null 2>&1 && break; sleep 0.1; done; '
            . '[ "$(cat "$file" 2>/dev/null)" = "$tok" ] || exit 0; '
            . 'curl -s --max-time 2 -X PUT "$put" >/dev/null 2>&1; '
            . 'sleep "$ttl"; '
            . 'if [ "$(cat "$file" 2>/dev/null)" = "$tok" ]; then '
            . 'curl -s --max-time 2 -X DELETE "$del" >/dev/null 2>&1; '
            . 'rm -f "$file"; '
            . 'fi';

        $cmd = 'nohup bash -c ' . escapeshellarg($script)
            . ' _ ' . escapeshellarg($urls['api'])
            . ' ' . escapeshellarg($urls['put'])
            . ' ' . escapeshellarg($urls['delete'])
            . ' ' . escapeshellarg((string) $timeoutSeconds)
            . ' ' . escapeshellarg($tokenFile)
            . ' ' . escapeshellarg($token)
            . ' >/dev/null 2>&1 &';

        exec($cmd);
        return true;
    }
}
