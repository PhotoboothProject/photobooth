<?php

declare(strict_types=1);

namespace Photobooth\Ai;

final class DryRunAdapter implements AiProviderInterface
{
    public function driver(): string
    {
        return 'dry_run';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);

        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return new AiResult(
                ok: false,
                status: 'failed',
                usedProviderId: (string) ($providerConfig['id'] ?? 'dry-run-local'),
                durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
                errorCode: 'SOURCE_NOT_FOUND',
                errorMessage: 'Source image from tmp/ is missing or unreadable.',
            );
        }

        $outputDir = (string) ($job->providerOptions['aiOutputDir'] ?? $providerConfig['outputDir'] ?? '');
        if ($outputDir === '') {
            $outputDir = dirname($job->sourceImagePath);
        }

        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return new AiResult(
                ok: false,
                status: 'failed',
                usedProviderId: (string) ($providerConfig['id'] ?? 'dry-run-local'),
                durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
                errorCode: 'OUTPUT_DIR_ERROR',
                errorMessage: 'Unable to create AI output directory.',
            );
        }

        $ext = strtolower(pathinfo($job->sourceImagePath, PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?? '';
        if ($ext === '') {
            $ext = 'jpg';
        }
        $targetPath = $this->buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return new AiResult(
                ok: false,
                status: 'failed',
                usedProviderId: (string) ($providerConfig['id'] ?? 'dry-run-local'),
                durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
                errorCode: 'OUTPUT_DIR_ERROR',
                errorMessage: 'Unable to resolve safe AI output path.',
            );
        }

        if (!copy($job->sourceImagePath, $targetPath)) {
            return new AiResult(
                ok: false,
                status: 'failed',
                usedProviderId: (string) ($providerConfig['id'] ?? 'dry-run-local'),
                durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
                errorCode: 'COPY_FAILED',
                errorMessage: 'Failed to write dry-run AI output image.',
            );
        }

        $mime = mime_content_type($targetPath) ?: 'image/jpeg';

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $mime,
            usedProviderId: (string) ($providerConfig['id'] ?? 'dry-run-local'),
            durationMs: (int) ((hrtime(true) - $start) / 1_000_000),
            providerRequestId: 'dry-run-' . $job->jobId,
        );
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array
    {
        return [
            'ok' => true,
            'message' => 'DryRunAdapter ready (offline fixture mode).',
        ];
    }

    private function buildOutputPath(string $outputDir, string $jobId, string $themeId, string $ext): ?string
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
}
