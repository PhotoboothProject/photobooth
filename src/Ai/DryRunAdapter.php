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

        $providerId = (string) ($providerConfig['id'] ?? 'dry-run-local');
        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return AdapterHelper::fail($providerId, $start, 'SOURCE_NOT_FOUND', 'Source image from tmp/ is missing or unreadable.');
        }

        $outputDir = AdapterHelper::explicitOutputDir($job, $providerConfig);
        if ($outputDir === '') {
            $bytes = @file_get_contents($job->sourceImagePath);
            if ($bytes === false || $bytes === '') {
                return AdapterHelper::fail($providerId, $start, 'COPY_FAILED', 'Failed to read dry-run AI output image.');
            }
            $mime = mime_content_type($job->sourceImagePath) ?: 'image/jpeg';

            return new AiResult(
                ok: true,
                status: 'completed',
                mimeType: $mime,
                usedProviderId: $providerId,
                durationMs: AdapterHelper::elapsedMs($start),
                providerRequestId: 'dry-run-' . $job->jobId,
                outputImageBytes: $bytes,
            );
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return AdapterHelper::fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to create AI output directory.');
        }

        $ext = strtolower(pathinfo($job->sourceImagePath, PATHINFO_EXTENSION));
        $ext = preg_replace('/[^a-z0-9]/', '', $ext) ?? '';
        if ($ext === '') {
            $ext = 'jpg';
        }
        $targetPath = AdapterHelper::buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return AdapterHelper::fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }

        if (!copy($job->sourceImagePath, $targetPath)) {
            return AdapterHelper::fail($providerId, $start, 'COPY_FAILED', 'Failed to write dry-run AI output image.');
        }

        $mime = mime_content_type($targetPath) ?: 'image/jpeg';

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $mime,
            usedProviderId: $providerId,
            durationMs: AdapterHelper::elapsedMs($start),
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
}
