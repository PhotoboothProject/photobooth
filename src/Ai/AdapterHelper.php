<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Shared helpers for AI provider adapters (URL normalization, safe output paths, MIME detection, error results).
 */
final class AdapterHelper
{
    /**
     * @param array<string, mixed> $providerConfig
     */
    public static function resolveBaseUrl(array $providerConfig, string $default): string
    {
        $configured = trim((string) ($providerConfig['baseUrl'] ?? ''));

        return rtrim($configured !== '' ? $configured : $default, '/');
    }

    /**
     * @return array{name?: string}
     */
    public static function modelDisplayName(mixed $name): array
    {
        return is_string($name) && trim($name) !== '' ? ['name' => mb_substr(trim($name), 0, 200)] : [];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public static function explicitOutputDir(AiJob $job, array $providerConfig): string
    {
        return trim((string) ($job->providerOptions['aiOutputDir'] ?? $providerConfig['outputDir'] ?? ''));
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public static function resolveOutputDir(AiJob $job, array $providerConfig): string
    {
        $outputDir = (string) ($job->providerOptions['aiOutputDir'] ?? $providerConfig['outputDir'] ?? '');

        return $outputDir !== '' ? $outputDir : dirname($job->sourceImagePath);
    }

    public static function buildOutputPath(string $outputDir, string $jobId, string $themeId, string $ext): ?string
    {
        $realOutputDir = realpath($outputDir);
        if ($realOutputDir === false) {
            return null;
        }

        $safeJobId = basename(str_replace(['/', '\\', "\0"], DIRECTORY_SEPARATOR, $jobId));
        $safeJobId = preg_replace('/[^A-Za-z0-9_-]/', '', $safeJobId) ?? '';
        if ($safeJobId === '') {
            $safeJobId = 'job';
        }

        $safeTheme = preg_replace('/[^a-z0-9_-]/', '', strtolower($themeId)) ?? '';
        if ($safeTheme === '') {
            $safeTheme = 'theme';
        }

        $filename = sprintf('%s_%s.%s', $safeJobId, $safeTheme, $ext);
        if ($filename !== basename($filename) || str_contains($filename, '/') || str_contains($filename, '\\') || str_contains($filename, "\0")) {
            return null;
        }

        $targetPath = rtrim($realOutputDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        if (dirname($targetPath) !== $realOutputDir) {
            return null;
        }

        return $targetPath;
    }

    /**
     * @return array{0: string, 1: string} [mimeType, fileExtension]
     */
    public static function detectMimeAndExtension(string $bytes, string $hint = ''): array
    {
        if (str_starts_with($bytes, "\x89PNG\r\n\x1a\n")) {
            return ['image/png', 'png'];
        }
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return ['image/jpeg', 'jpg'];
        }
        if (strlen($bytes) >= 12 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return ['image/webp', 'webp'];
        }
        if (str_starts_with($bytes, 'GIF8')) {
            return ['image/gif', 'gif'];
        }

        $normalizedHint = strtolower(trim(explode(';', $hint)[0]));
        if ($normalizedHint === 'image/jpeg' || $normalizedHint === 'image/jpg') {
            return ['image/jpeg', 'jpg'];
        }
        if ($normalizedHint === 'image/png') {
            return ['image/png', 'png'];
        }
        if ($normalizedHint === 'image/webp') {
            return ['image/webp', 'webp'];
        }
        if ($normalizedHint === 'image/gif') {
            return ['image/gif', 'gif'];
        }

        $path = (string) parse_url($hint, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => ['image/jpeg', 'jpg'],
            'webp' => ['image/webp', 'webp'],
            'gif' => ['image/gif', 'gif'],
            default => ['image/png', 'png'],
        };
    }

    public static function remainingSeconds(int $deadlineNs): int
    {
        return max(1, (int) ceil(($deadlineNs - hrtime(true)) / 1_000_000_000));
    }

    public static function elapsedMs(int $startNs): int
    {
        return (int) ((hrtime(true) - $startNs) / 1_000_000);
    }

    public static function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return new AiResult(
            ok: false,
            status: 'failed',
            usedProviderId: $providerId,
            durationMs: self::elapsedMs($startNs),
            errorCode: $code,
            errorMessage: $message,
        );
    }
}
