<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Minimal cURL wrapper without redirects so SSRF checks cannot be bypassed via 30x.
 */
final class HttpClient
{
    /**
     * @param list<string> $headers
     * @param array<string, mixed>|string|null $body String for raw/JSON body, array for multipart form data.
     * @return array{status: int, body: string, error: ?string, timedOut: bool}
     */
    public static function request(string $method, string $url, array $headers, array|string|null $body, int $timeout): array
    {
        $method = strtoupper($method);
        if ($method === '') {
            return ['status' => 0, 'body' => '', 'error' => 'HTTP method must not be empty.', 'timedOut' => false];
        }

        $resolved = (new UrlGuard())->resolve($url, true);
        if ($resolved['error'] !== null) {
            return ['status' => 0, 'body' => '', 'error' => 'Blocked URL (' . $resolved['error'] . ').', 'timedOut' => false];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL.', 'timedOut' => false];
        }

        $maxBytes = 50 * 1024 * 1024;
        $buffer = '';
        $overflow = false;
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_CONNECTTIMEOUT => min(10, max(1, $timeout)),
            CURLOPT_TIMEOUT => max(1, $timeout),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $ch, string $chunk) use (&$buffer, &$overflow, $maxBytes): int {
                if (strlen($buffer) + strlen($chunk) > $maxBytes) {
                    $overflow = true;

                    return 0;
                }
                $buffer .= $chunk;

                return strlen($chunk);
            },
        ];
        if (filter_var($resolved['host'], FILTER_VALIDATE_IP) === false && $resolved['ips'] !== []) {
            $formattedIps = array_map(
                static fn (string $ip): string => str_contains($ip, ':') ? '[' . $ip . ']' : $ip,
                $resolved['ips'],
            );
            $options[CURLOPT_RESOLVE] = [
                sprintf('%s:%d:%s', $resolved['host'], $resolved['port'], implode(',', $formattedIps)),
            ];
        }
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);

        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $error = curl_error($ch);

        if ($overflow) {
            return ['status' => $status, 'body' => '', 'error' => 'Response exceeded maximum allowed size.', 'timedOut' => false];
        }
        $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
        if ($ok === false || $error !== '') {
            return [
                'status' => $status,
                'body' => '',
                'error' => $error !== '' ? $error : 'Empty cURL response.',
                'timedOut' => $timedOut,
            ];
        }

        return ['status' => $status, 'body' => $buffer, 'error' => null, 'timedOut' => false];
    }
}
