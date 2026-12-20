<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;

final class ReplicateAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'https://api.replicate.com/v1';
    private const POLL_INTERVAL_US = 1_000_000;

    /** @var callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool} */
    private $http;

    private UrlGuard $urlGuard;

    /** @var callable(int): void */
    private $sleeper;

    /**
     * @param (callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool})|null $httpClient
     * @param (callable(int): void)|null $sleeper Receives microseconds to sleep between poll requests.
     */
    public function __construct(?callable $httpClient = null, ?UrlGuard $urlGuard = null, ?callable $sleeper = null)
    {
        $this->http = $httpClient ?? HttpClient::request(...);
        $this->urlGuard = $urlGuard ?? new UrlGuard();
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            if ($microseconds > 0) {
                usleep($microseconds);
            }
        };
    }

    public function driver(): string
    {
        return 'replicate';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);
        $providerId = (string) ($providerConfig['id'] ?? 'replicate-main');

        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'PHOTOBOOTH_AI_API_KEY is not set.');
        }

        $model = trim((string) ($providerConfig['model'] ?? ''));
        if ($model === '') {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'No model configured for this provider profile.');
        }

        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Provider baseUrl is not allowed.');
        }

        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return $this->fail($providerId, $start, 'SOURCE_NOT_FOUND', 'Unframed source image is missing or unreadable.');
        }

        $bytes = file_get_contents($job->sourceImagePath);
        if ($bytes === false || $bytes === '') {
            return $this->fail($providerId, $start, 'READ_FAILED', 'Failed to read source image bytes.');
        }

        $mimeType = mime_content_type($job->sourceImagePath) ?: 'image/jpeg';
        $input = [
            'image' => sprintf('data:%s;base64,%s', $mimeType, base64_encode($bytes)),
            'prompt' => $job->prompt,
        ];
        if ($job->negativePrompt !== '') {
            $input['negative_prompt'] = $job->negativePrompt;
        }

        $target = $this->resolvePredictionTarget($baseUrl, $model, $input);
        if ($target === null) {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'Invalid Replicate model or version identifier.');
        }

        try {
            $jsonBody = json_encode($target['payload'], JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PAYLOAD_ENCODE_ERROR', $e->getMessage());
        }

        $timeout = max(5, (int) ($providerConfig['timeoutSeconds'] ?? $job->timeoutSeconds));
        $deadline = $start + ($timeout * 1_000_000_000);
        $pollBudgetUs = $timeout * 1_000_000;
        $sleptUs = 0;

        $authHeader = 'Authorization: Bearer ' . $apiKey;
        $createRes = ($this->http)(
            'POST',
            $target['endpoint'],
            ['Content-Type: application/json', $authHeader],
            $jsonBody,
            $timeout,
        );

        $prediction = $this->decodePredictionResponse($createRes, $providerId, $start);
        if ($prediction instanceof AiResult) {
            return $prediction;
        }

        $predictionId = is_string($prediction['id'] ?? null) && $prediction['id'] !== '' ? $prediction['id'] : null;
        $status = strtolower((string) ($prediction['status'] ?? ''));

        while ($status !== 'succeeded' && $status !== 'failed' && $status !== 'canceled') {
            if (hrtime(true) >= $deadline || $sleptUs >= $pollBudgetUs) {
                return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'Replicate prediction timed out.');
            }

            $pollUrl = $this->resolvePollUrl($baseUrl, $prediction, $predictionId);
            if ($pollUrl === null) {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Replicate prediction did not include a poll URL or id.');
            }
            if (!$this->isSameOrigin($baseUrl, $pollUrl) || $this->urlGuard->check($pollUrl) !== null) {
                return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Replicate poll URL is not allowed.');
            }

            ($this->sleeper)(self::POLL_INTERVAL_US);
            $sleptUs += self::POLL_INTERVAL_US;

            $remaining = $this->remainingSeconds($deadline);
            $pollRes = ($this->http)('GET', $pollUrl, [$authHeader], null, $remaining);
            $decodedPoll = $this->decodePredictionResponse($pollRes, $providerId, $start);
            if ($decodedPoll instanceof AiResult) {
                return $decodedPoll;
            }

            $prediction = $decodedPoll;
            if (is_string($prediction['id'] ?? null) && $prediction['id'] !== '') {
                $predictionId = $prediction['id'];
            }
            $status = strtolower((string) ($prediction['status'] ?? ''));
        }

        if ($status === 'failed' || $status === 'canceled') {
            $detail = is_string($prediction['error'] ?? null) && $prediction['error'] !== ''
                ? $prediction['error']
                : sprintf('Replicate prediction %s.', $status);

            return $this->fail($providerId, $start, 'PROVIDER_ERROR', $detail);
        }

        $outputUrl = $this->extractOutputUrl($prediction);
        if ($outputUrl === null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Replicate prediction succeeded without an output URL.');
        }
        if ($this->urlGuard->check($outputUrl) !== null) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Replicate output URL is not allowed.');
        }

        $remaining = $this->remainingSeconds($deadline);
        $download = ($this->http)('GET', $outputUrl, [], null, $remaining);
        if ($download['error'] !== null) {
            return $this->fail(
                $providerId,
                $start,
                $download['timedOut'] ? 'PROVIDER_TIMEOUT' : 'PROVIDER_ERROR',
                $download['error'],
            );
        }
        if ($download['status'] === 429 || $download['status'] === 503) {
            return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', sprintf('Replicate output download returned HTTP %d.', $download['status']));
        }
        if ($download['status'] < 200 || $download['status'] >= 300 || $download['body'] === '') {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', sprintf('Replicate output download failed (HTTP %d).', $download['status']));
        }

        $outputDir = (string) ($job->providerOptions['aiOutputDir'] ?? $providerConfig['outputDir'] ?? '');
        if ($outputDir === '') {
            $outputDir = dirname($job->sourceImagePath);
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to create AI output directory.');
        }

        [$outMime, $ext] = $this->detectMimeAndExtension($download['body'], $outputUrl);
        $targetPath = $this->buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }
        if (file_put_contents($targetPath, $download['body']) === false) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to save Replicate output image.');
        }

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $outMime,
            usedProviderId: $providerId,
            durationMs: $this->elapsedMs($start),
            providerRequestId: $predictionId,
        );
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array
    {
        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return ['ok' => false, 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'message' => 'Base URL blocked by SSRF policy.'];
        }

        $response = ($this->http)('GET', $baseUrl . '/account', ['Authorization: Bearer ' . $apiKey], null, 10);
        if ($response['error'] !== null) {
            return ['ok' => false, 'message' => 'Connection error: ' . $response['error']];
        }
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'message' => sprintf('Replicate account reachable (HTTP %d).', $response['status'])];
        }

        return ['ok' => false, 'message' => sprintf('Replicate account check failed (HTTP %d).', $response['status'])];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveBaseUrl(array $providerConfig): string
    {
        $configured = trim((string) ($providerConfig['baseUrl'] ?? ''));

        return rtrim($configured !== '' ? $configured : self::DEFAULT_BASE_URL, '/');
    }

    /**
     * @param array<string, string> $input
     * @return array{endpoint: string, payload: array<string, mixed>}|null
     */
    private function resolvePredictionTarget(string $baseUrl, string $model, array $input): ?array
    {
        if (str_contains($model, '/') && !str_contains($model, ':')) {
            $segments = explode('/', $model);
            if (count($segments) !== 2) {
                return null;
            }
            $owner = trim($segments[0]);
            $name = trim($segments[1]);
            if ($owner === '' || $name === '') {
                return null;
            }

            return [
                'endpoint' => sprintf('%s/models/%s/%s/predictions', $baseUrl, rawurlencode($owner), rawurlencode($name)),
                'payload' => ['input' => $input],
            ];
        }

        if (str_contains($model, ':')) {
            $parts = explode(':', $model, 2);
            $version = trim($parts[1]);
            if ($version === '') {
                return null;
            }

            return [
                'endpoint' => $baseUrl . '/predictions',
                'payload' => ['version' => $version, 'input' => $input],
            ];
        }

        return [
            'endpoint' => $baseUrl . '/predictions',
            'payload' => ['version' => $model, 'input' => $input],
        ];
    }

    /**
     * @param array{status: int, body: string, error: ?string, timedOut: bool} $response
     * @return array<string, mixed>|AiResult
     */
    private function decodePredictionResponse(array $response, string $providerId, int $startNs): array|AiResult
    {
        if ($response['error'] !== null) {
            return $this->fail(
                $providerId,
                $startNs,
                $response['timedOut'] ? 'PROVIDER_TIMEOUT' : 'PROVIDER_ERROR',
                $response['error'],
            );
        }

        $status = $response['status'];
        if ($status === 429 || $status === 503) {
            return $this->fail($providerId, $startNs, 'PROVIDER_RATE_LIMIT', sprintf('Replicate API returned HTTP %d.', $status));
        }
        if ($status < 200 || $status >= 300) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', sprintf('Replicate API returned HTTP %d.', $status));
        }

        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', 'Invalid JSON: ' . $e->getMessage());
        }

        if (!is_array($decoded)) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', 'Unexpected Replicate response.');
        }

        return $decoded;
    }

    private function isSameOrigin(string $baseUrl, string $candidateUrl): bool
    {
        $base = parse_url($baseUrl);
        $candidate = parse_url($candidateUrl);
        if (!is_array($base) || !is_array($candidate)) {
            return false;
        }

        if (isset($candidate['user']) || isset($candidate['pass'])) {
            return false;
        }

        $baseScheme = strtolower((string) ($base['scheme'] ?? ''));
        $candidateScheme = strtolower((string) ($candidate['scheme'] ?? ''));
        if (($baseScheme !== 'http' && $baseScheme !== 'https') || $baseScheme !== $candidateScheme) {
            return false;
        }

        $baseHost = strtolower((string) ($base['host'] ?? ''));
        $candidateHost = strtolower((string) ($candidate['host'] ?? ''));
        if ($baseHost === '' || $baseHost !== $candidateHost) {
            return false;
        }

        $defaultPort = $baseScheme === 'https' ? 443 : 80;
        $basePort = (int) ($base['port'] ?? $defaultPort);
        $candidatePort = (int) ($candidate['port'] ?? $defaultPort);

        return $basePort === $candidatePort;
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

        $baseDir = rtrim($realOutputDir, '/\\');
        $targetPath = $baseDir . DIRECTORY_SEPARATOR . $filename;
        if (dirname($targetPath) !== $realOutputDir) {
            return null;
        }

        return $targetPath;
    }

    /**
     * @param array<string, mixed> $prediction
     */
    private function resolvePollUrl(string $baseUrl, array $prediction, ?string $predictionId): ?string
    {
        $urls = $prediction['urls'] ?? null;
        if (is_array($urls) && is_string($urls['get'] ?? null) && trim($urls['get']) !== '') {
            return trim($urls['get']);
        }
        if ($predictionId !== null && $predictionId !== '') {
            return sprintf('%s/predictions/%s', $baseUrl, rawurlencode($predictionId));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $prediction
     */
    private function extractOutputUrl(array $prediction): ?string
    {
        $output = $prediction['output'] ?? null;
        if (is_string($output) && trim($output) !== '') {
            return trim($output);
        }
        if (is_array($output)) {
            foreach ($output as $entry) {
                if (is_string($entry) && trim($entry) !== '') {
                    return trim($entry);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, models: list<string>, message: string}
     */
    public function listModels(array $providerConfig): array
    {
        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return ['ok' => false, 'models' => [], 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Provider baseUrl is not allowed.'];
        }

        $res = ($this->http)(
            'GET',
            $baseUrl . '/collections/image-generation',
            ['Authorization: Bearer ' . $apiKey],
            null,
            15,
        );

        if ($res['timedOut']) {
            return ['ok' => false, 'models' => [], 'message' => 'Replicate model listing timed out.'];
        }
        if ($res['error'] !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Replicate model listing error: ' . $res['error']];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'models' => [], 'message' => 'Replicate model listing returned HTTP ' . $res['status'] . '.'];
        }

        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid JSON from Replicate model listing.'];
        }

        $items = $decoded['models'] ?? ($decoded['results'] ?? []);
        if (!is_array($items)) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid model list structure from Replicate.'];
        }

        /** @var list<string> $models */
        $models = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $owner = is_string($item['owner'] ?? null) ? trim($item['owner']) : '';
            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if ($owner !== '' && $name !== '') {
                $slug = $owner . '/' . $name;
                if (!in_array($slug, $models, true)) {
                    $models[] = $slug;
                }
            }
        }
        sort($models);

        return [
            'ok' => true,
            'models' => $models,
            'message' => count($models) . ' models found.',
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function detectMimeAndExtension(string $bytes, string $hint): array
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

        $path = (string) parse_url($hint, PHP_URL_PATH);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'jpg', 'jpeg' => ['image/jpeg', 'jpg'],
            'webp' => ['image/webp', 'webp'],
            'gif' => ['image/gif', 'gif'],
            default => ['image/png', 'png'],
        };
    }

    private function remainingSeconds(int $deadlineNs): int
    {
        return max(1, (int) ceil(($deadlineNs - hrtime(true)) / 1_000_000_000));
    }

    private function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return new AiResult(
            ok: false,
            status: 'failed',
            usedProviderId: $providerId,
            durationMs: $this->elapsedMs($startNs),
            errorCode: $code,
            errorMessage: $message,
        );
    }

    private function elapsedMs(int $startNs): int
    {
        return (int) ((hrtime(true) - $startNs) / 1_000_000);
    }
}
