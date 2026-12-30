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
        if (preg_match('/^url\(([\'"]?)(.+?)\1\)$/i', $previewUrl, $match) === 1) {
            $previewUrl = trim($match[2]);
        }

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

        $apiPrefix = null;
        if (preg_match('#^(.*?)/api/(?:stream|frame)\.#', $path, $pathMatch) === 1) {
            $apiPrefix = $pathMatch[1] . '/api';
        }
        if ($apiPrefix === null) {
            return null;
        }

        $src = self::firstQueryParam((string) ($parts['query'] ?? ''), 'src');
        if ($src === null || trim($src) === '') {
            return null;
        }

        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        $origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        $apiBase = $origin . $apiPrefix;
        $encodedSrc = rawurlencode(trim($src));

        return [
            'api' => $apiBase,
            'put' => $apiBase . '/preload?src=' . $encodedSrc . '&video&persist=false',
            'delete' => $apiBase . '/preload?src=' . $encodedSrc . '&persist=false',
        ];
    }

    /**
     * Warm a go2rtc stream in the background after capture and release it after $timeoutSeconds.
     */
    public static function schedulePreload(string $previewUrl, int $timeoutSeconds): bool
    {
        if ($timeoutSeconds <= 0 || !Environment::isLinux() || !self::hasRequiredTools()) {
            return false;
        }

        $urls = self::parsePreloadUrls($previewUrl);
        if ($urls === null) {
            return false;
        }

        $paths = self::statePaths($urls['delete']);
        if ($paths === null) {
            return false;
        }

        $token = bin2hex(random_bytes(8));
        if (!self::writeToken($paths['lock'], $paths['token'], $paths['pid'], $token)) {
            return false;
        }

        $script = 'api="$1"; put="$2"; del="$3"; ttl="$4"; file="$5"; lock="$6"; pidf="$7"; tok="$8"; '
            . '(flock -x 9; [ "$(cat "$file" 2>/dev/null)" = "$tok" ] && echo "$$" > "$pidf") 9>"$lock"; '
            . 'ready=0; i=0; '
            . 'while [ "$i" -lt 50 ]; do '
            . '[ "$(cat "$file" 2>/dev/null)" = "$tok" ] || exit 0; '
            . 'if curl -sf --max-time 1 "$api" >/dev/null 2>&1; then ready=1; break; fi; '
            . 'i=$((i + 1)); sleep 0.1; '
            . 'done; '
            . '[ "$ready" -eq 1 ] || { (flock -x 9; if [ "$(cat "$file" 2>/dev/null)" = "$tok" ]; then rm -f "$file" "$pidf"; fi) 9>"$lock"; exit 0; }; '
            . 'sp=\'\'; trap \'[ -n "$sp" ] && kill "$sp" 2>/dev/null; exit 0\' TERM INT; '
            . '(flock -x 9; '
            . 'if [ "$(cat "$file" 2>/dev/null)" = "$tok" ]; then '
            . 'curl -s --max-time 2 -X PUT "$put" >/dev/null 2>&1; '
            . 'exit 0; '
            . 'fi; exit 1) 9>"$lock" || exit 0; '
            . 'sleep "$ttl" & sp=$!; '
            . 'wait "$sp"; '
            . '(flock -x 9; '
            . 'if [ "$(cat "$file" 2>/dev/null)" = "$tok" ]; then '
            . 'curl -s --max-time 2 -X DELETE "$del" >/dev/null 2>&1; '
            . 'rm -f "$file" "$pidf"; '
            . 'fi) 9>"$lock"';

        $cmd = 'nohup sh -c ' . escapeshellarg($script)
            . ' _ ' . escapeshellarg($urls['api'])
            . ' ' . escapeshellarg($urls['put'])
            . ' ' . escapeshellarg($urls['delete'])
            . ' ' . escapeshellarg((string) $timeoutSeconds)
            . ' ' . escapeshellarg($paths['token'])
            . ' ' . escapeshellarg($paths['lock'])
            . ' ' . escapeshellarg($paths['pid'])
            . ' ' . escapeshellarg($token)
            . ' >/dev/null 2>&1 &';

        $output = [];
        $exitCode = 0;
        exec($cmd, $output, $exitCode);

        return $exitCode === 0;
    }

    /**
     * Cancel any pending preload timer and release the go2rtc preload immediately.
     */
    public static function cancelPreload(string $previewUrl): bool
    {
        if (!Environment::isLinux()) {
            return false;
        }

        $urls = self::parsePreloadUrls($previewUrl);
        if ($urls === null) {
            return false;
        }

        $paths = self::statePaths($urls['delete']);
        if ($paths !== null) {
            $lockFh = @fopen($paths['lock'], 'c');
            if ($lockFh !== false) {
                $locked = flock($lockFh, LOCK_EX);
                if ($locked) {
                    self::stopWorker($paths['pid']);
                    @unlink($paths['token']);
                    self::sendDelete($urls['delete']);
                    flock($lockFh, LOCK_UN);
                }
                fclose($lockFh);

                if ($locked) {
                    return true;
                }
            }
        }

        return self::sendDelete($urls['delete']);
    }

    private static function sendDelete(string $deleteUrl): bool
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($deleteUrl);
            if ($ch !== false) {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, 2);
                curl_exec($ch);
                $err = curl_errno($ch);

                return $err === 0;
            }
        }

        exec('curl -s --max-time 2 -X DELETE ' . escapeshellarg($deleteUrl) . ' >/dev/null 2>&1', $output, $exitCode);

        return $exitCode === 0;
    }

    private static function firstQueryParam(string $queryString, string $name): ?string
    {
        if ($queryString === '') {
            return null;
        }

        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eq = strpos($pair, '=');
            $key = urldecode($eq === false ? $pair : substr($pair, 0, $eq));
            if ($key === $name) {
                return urldecode($eq === false ? '' : substr($pair, $eq + 1));
            }
        }

        return null;
    }

    /**
     * @return array{token: string, lock: string, pid: string}|null
     */
    private static function statePaths(string $deleteUrl): ?array
    {
        $dir = PathUtility::getAbsolutePath('var/run') . '/go2rtc-preload';
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
                return null;
            }
            @chmod($dir, 0700);
        }

        if (is_link($dir) || !is_writable($dir)) {
            return null;
        }

        $key = sha1($deleteUrl);

        return [
            'token' => $dir . '/' . $key . '.token',
            'lock' => $dir . '/' . $key . '.lock',
            'pid' => $dir . '/' . $key . '.pid',
        ];
    }

    private static function writeToken(string $lockFile, string $tokenFile, string $pidFile, string $token): bool
    {
        $lockFh = @fopen($lockFile, 'c');
        if ($lockFh === false) {
            return false;
        }

        try {
            if (!flock($lockFh, LOCK_EX)) {
                return false;
            }

            self::stopWorker($pidFile);
            $ok = @file_put_contents($tokenFile, $token) !== false;
            flock($lockFh, LOCK_UN);

            return $ok;
        } finally {
            fclose($lockFh);
        }
    }

    private static function stopWorker(string $pidFile): void
    {
        if (!is_file($pidFile)) {
            return;
        }
        $pid = (int) trim((string) @file_get_contents($pidFile));
        if ($pid > 0 && function_exists('posix_kill')) {
            @posix_kill($pid, \defined('SIGTERM') ? \SIGTERM : 15);
        }
        @unlink($pidFile);
    }

    private static function hasRequiredTools(): bool
    {
        exec('command -v nohup >/dev/null 2>&1 && command -v curl >/dev/null 2>&1 && command -v flock >/dev/null 2>&1', $output, $exitCode);

        return $exitCode === 0;
    }
}
