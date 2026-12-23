<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;

/** @phpstan-import-type ModelListing from ModelListingProviderInterface */
final class OpenAiCompatibleAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'https://api.openai.com/v1';
    private const DEFAULT_EDITS_PATH = '/images/edits';

    /** @var callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool} */
    private $http;

    private UrlGuard $urlGuard;

    /**
     * @param (callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool})|null $httpClient
     */
    public function __construct(?callable $httpClient = null, ?UrlGuard $urlGuard = null)
    {
        $this->http = $httpClient ?? HttpClient::request(...);
        $this->urlGuard = $urlGuard ?? new UrlGuard();
    }

    public function driver(): string
    {
        return 'openai_compatible';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);
        $providerId = (string) ($providerConfig['id'] ?? 'openai-compat');
        $baseUrl = $this->resolveBaseUrl($providerConfig);

        $apiKey = ApiKey::get();
        if ($this->isApiKeyRequired($baseUrl, $providerConfig) && $apiKey === null) {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'PHOTOBOOTH_AI_API_KEY is not set.');
        }

        $model = trim((string) ($providerConfig['model'] ?? ''));
        if ($model === '') {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'No model configured for this provider profile.');
        }

        if ($this->urlGuard->check($baseUrl) !== null) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Provider baseUrl is not allowed.');
        }

        $editsPath = $this->normalizeEditsPath((string) ($providerConfig['editsPath'] ?? self::DEFAULT_EDITS_PATH));
        if ($editsPath === null) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Provider editsPath is not allowed.');
        }

        $url = $baseUrl . $editsPath;
        if ($this->urlGuard->check($url) !== null || parse_url($url, PHP_URL_HOST) !== parse_url($baseUrl, PHP_URL_HOST)) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Provider endpoint URL is not allowed.');
        }

        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return $this->fail($providerId, $start, 'SOURCE_NOT_FOUND', 'Unframed source image is missing or unreadable.');
        }

        $size = filesize($job->sourceImagePath);
        if ($size === false || $size === 0) {
            return $this->fail($providerId, $start, 'READ_FAILED', 'Failed to read source image bytes.');
        }

        $timeout = max(5, (int) ($providerConfig['timeoutSeconds'] ?? $job->timeoutSeconds));
        $deadline = $start + ($timeout * 1_000_000_000);
        $mimeType = mime_content_type($job->sourceImagePath) ?: 'image/jpeg';

        $fields = [
            'model' => $model,
            'prompt' => $this->buildPrompt($job),
            'image' => new \CURLFile($job->sourceImagePath, $mimeType, basename($job->sourceImagePath)),
        ];

        $headers = $this->buildAuthHeaders($apiKey, $providerConfig);
        if ($headers === null) {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'Invalid authentication header configuration.');
        }

        $response = ($this->http)('POST', $url, $headers, $fields, $timeout);
        if ($response['error'] !== null) {
            return $this->fail(
                $providerId,
                $start,
                $response['timedOut'] ? 'PROVIDER_TIMEOUT' : 'PROVIDER_ERROR',
                $response['error'],
            );
        }

        $status = $response['status'];
        if ($status === 429 || $status === 503) {
            return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', sprintf('Provider returned HTTP %d.', $status));
        }
        if ($status < 200 || $status >= 300) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', sprintf('Provider returned HTTP %d.', $status));
        }

        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Invalid JSON: ' . $e->getMessage());
        }

        $item = is_array($decoded) && is_array($decoded['data'][0] ?? null) ? $decoded['data'][0] : null;
        if ($item === null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Response did not include data[0] image entry.');
        }

        $b64 = $item['b64_json'] ?? null;
        $imageUrl = $item['url'] ?? null;
        $imageBytes = null;
        $hint = '';

        if (is_string($b64) && $b64 !== '') {
            $decodedBytes = base64_decode($b64, true);
            if ($decodedBytes === false || $decodedBytes === '') {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Response contained invalid base64 image data.');
            }
            $imageBytes = $decodedBytes;
        } elseif (is_string($imageUrl) && trim($imageUrl) !== '') {
            $targetUrl = trim($imageUrl);
            $baseAllowsLoopback = $this->urlGuard->check($baseUrl, false) !== null;
            if ($this->urlGuard->check($targetUrl, $baseAllowsLoopback) !== null) {
                return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Returned image URL is not allowed.');
            }
            if (hrtime(true) >= $deadline) {
                return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'Image download deadline exceeded.');
            }

            $download = ($this->http)('GET', $targetUrl, [], null, AdapterHelper::remainingSeconds($deadline));
            if ($download['error'] !== null) {
                return $this->fail(
                    $providerId,
                    $start,
                    $download['timedOut'] ? 'PROVIDER_TIMEOUT' : 'PROVIDER_ERROR',
                    $download['error'],
                );
            }
            if ($download['status'] === 429 || $download['status'] === 503) {
                return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', sprintf('Image download returned HTTP %d.', $download['status']));
            }
            if ($download['status'] < 200 || $download['status'] >= 300 || $download['body'] === '') {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', sprintf('Image download failed (HTTP %d).', $download['status']));
            }

            $imageBytes = $download['body'];
            $hint = $targetUrl;
        } else {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Response did not include data[0].b64_json or data[0].url.');
        }

        [$outMime, $ext] = AdapterHelper::detectMimeAndExtension($imageBytes, $hint);
        $outputDir = AdapterHelper::explicitOutputDir($job, $providerConfig);
        if ($outputDir === '') {
            return new AiResult(
                ok: true,
                status: 'completed',
                mimeType: $outMime,
                usedProviderId: $providerId,
                durationMs: AdapterHelper::elapsedMs($start),
                outputImageBytes: $imageBytes,
            );
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to create AI output directory.');
        }

        $targetPath = AdapterHelper::buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }
        if (file_put_contents($targetPath, $imageBytes) === false) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to save output image.');
        }

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $outMime,
            usedProviderId: $providerId,
            durationMs: AdapterHelper::elapsedMs($start),
        );
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array
    {
        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'message' => 'Base URL blocked by SSRF policy.'];
        }

        $apiKey = ApiKey::get();
        if ($this->isApiKeyRequired($baseUrl, $providerConfig) && $apiKey === null) {
            return ['ok' => false, 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $headers = $this->buildAuthHeaders($apiKey, $providerConfig);
        if ($headers === null) {
            return ['ok' => false, 'message' => 'Invalid authentication header configuration.'];
        }

        $response = ($this->http)('GET', $baseUrl . '/models', $headers, null, 10);
        if ($response['error'] !== null) {
            return ['ok' => false, 'message' => 'Connection error: ' . $response['error']];
        }
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'message' => sprintf('OpenAI-compatible endpoint reachable (HTTP %d).', $response['status'])];
        }

        return ['ok' => false, 'message' => sprintf('Endpoint check failed (HTTP %d).', $response['status'])];
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return ModelListing
     */
    public function listModels(array $providerConfig): array
    {
        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Base URL blocked by SSRF policy.'];
        }

        $apiKey = ApiKey::get();
        if ($this->isApiKeyRequired($baseUrl, $providerConfig) && $apiKey === null) {
            return ['ok' => false, 'models' => [], 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $headers = $this->buildAuthHeaders($apiKey, $providerConfig);
        if ($headers === null) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid authentication header configuration.'];
        }

        $response = ($this->http)('GET', $baseUrl . '/models', $headers, null, 10);
        if ($response['error'] !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Connection error: ' . $response['error']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return ['ok' => false, 'models' => [], 'message' => sprintf('Model list failed (HTTP %d).', $response['status'])];
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid model list response.'];
        }

        $models = [];
        $modelDetails = [];
        foreach ($decoded['data'] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null)) {
                continue;
            }
            $id = trim($item['id']);
            if ($id !== '') {
                $models[] = $id;
                $details = AdapterHelper::modelDisplayName($item['display_name'] ?? null)
                    ?: AdapterHelper::modelDisplayName($item['displayName'] ?? null)
                    ?: AdapterHelper::modelDisplayName($item['name'] ?? null);
                if ($details !== []) {
                    $modelDetails[$id] = $details;
                }
            }
        }
        $models = array_values(array_unique($models));
        sort($models);

        return ['ok' => true, 'models' => $models, 'message' => sprintf('Loaded %d models.', count($models)), 'modelDetails' => $modelDetails];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveBaseUrl(array $providerConfig): string
    {
        return AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function isApiKeyRequired(string $baseUrl, array $providerConfig): bool
    {
        $host = strtolower((string) parse_url($baseUrl, PHP_URL_HOST));

        return (bool) ($providerConfig['requireApiKey'] ?? false) || $host === 'api.openai.com';
    }

    private function normalizeEditsPath(string $rawPath): ?string
    {
        $path = trim($rawPath);
        if ($path === '') {
            return self::DEFAULT_EDITS_PATH;
        }
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        if (
            str_contains($path, '://')
            || str_contains($path, '\\')
            || str_contains($path, '@')
            || str_contains($path, "\r")
            || str_contains($path, "\n")
            || str_contains($path, "\0")
        ) {
            return null;
        }

        return $path;
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return list<string>|null
     */
    private function buildAuthHeaders(?string $apiKey, array $providerConfig): ?array
    {
        if ($apiKey === null) {
            return [];
        }

        $headerName = trim((string) ($providerConfig['authHeader'] ?? 'Authorization'));
        $prefix = (string) ($providerConfig['authPrefix'] ?? 'Bearer ');
        if ($headerName === '') {
            $headerName = 'Authorization';
        }
        if (
            str_contains($headerName, "\r")
            || str_contains($headerName, "\n")
            || str_contains($headerName, ':')
            || str_contains($prefix, "\r")
            || str_contains($prefix, "\n")
        ) {
            return null;
        }

        return [$headerName . ': ' . $prefix . $apiKey];
    }

    private function buildPrompt(AiJob $job): string
    {
        $prompt = $job->prompt;
        if ($job->negativePrompt !== '') {
            $prompt .= ' Avoid: ' . $job->negativePrompt . '.';
        }

        return $prompt;
    }

    private function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return AdapterHelper::fail($providerId, $startNs, $code, $message);
    }
}
