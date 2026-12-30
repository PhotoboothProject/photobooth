<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use Photobooth\Service\LoggerService;

/** @phpstan-import-type ModelListing from ModelListingProviderInterface */
final class GeminiImageAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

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
        return 'gemini';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);
        $providerId = (string) ($providerConfig['id'] ?? 'gemini-primary');

        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'PHOTOBOOTH_AI_API_KEY is not set.');
        }

        $model = trim((string) ($providerConfig['model'] ?? ''));
        if ($model === '') {
            return $this->fail($providerId, $start, 'NOT_CONFIGURED', 'No model configured for this provider profile.');
        }

        $baseUrl = AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return AdapterHelper::fail($providerId, $start, 'SSRF_BLOCKED', 'Provider baseUrl is not allowed.');
        }

        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return $this->fail($providerId, $start, 'SOURCE_NOT_FOUND', 'Unframed source image is missing or unreadable.');
        }

        $bytes = file_get_contents($job->sourceImagePath);
        if ($bytes === false || $bytes === '') {
            return $this->fail($providerId, $start, 'READ_FAILED', 'Failed to read source image bytes.');
        }

        $mimeType = mime_content_type($job->sourceImagePath) ?: 'image/jpeg';
        $timeout = max(5, (int) ($providerConfig['timeoutSeconds'] ?? $job->timeoutSeconds));

        $payload = [
            'contents' => [
                [
                    'parts' => [
                        ['text' => $this->buildPrompt($job)],
                        [
                            'inlineData' => [
                                'mimeType' => $mimeType,
                                'data' => base64_encode($bytes),
                            ],
                        ],
                    ],
                ],
            ],
            'generationConfig' => [
                'responseModalities' => ['TEXT', 'IMAGE'],
            ],
        ];

        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PAYLOAD_ENCODE_ERROR', $e->getMessage());
        }

        $endpoint = sprintf('%s/models/%s:generateContent', $baseUrl, rawurlencode($model));
        $response = ($this->http)(
            'POST',
            $endpoint,
            ['Content-Type: application/json', 'x-goog-api-key: ' . $apiKey],
            $jsonBody,
            $timeout,
        );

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
            return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', sprintf('Gemini API returned HTTP %d.', $status));
        }
        if ($status < 200 || $status >= 300) {
            $this->logDebug('Gemini API HTTP error', [
                'model' => $model,
                'status' => $status,
                'bodySnippet' => mb_substr($response['body'], 0, 300),
            ]);

            return $this->fail($providerId, $start, 'PROVIDER_ERROR', sprintf('Gemini API returned HTTP %d.', $status));
        }

        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Invalid JSON: ' . $e->getMessage());
        }

        if (!is_array($decoded)) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Unexpected Gemini response.');
        }

        if ($this->isSafetyBlocked($decoded)) {
            return $this->fail($providerId, $start, 'SAFETY_BLOCKED', 'Gemini blocked generation for safety reasons.');
        }

        [$outMime, $outBase64] = $this->extractInlineImage($decoded);
        if ($outBase64 === null) {
            $candidate = is_array($decoded['candidates'][0] ?? null) ? $decoded['candidates'][0] : [];
            $textSnippet = '';
            $partTypes = [];
            foreach (is_array($candidate['content']['parts'] ?? null) ? $candidate['content']['parts'] : [] as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $partTypes = array_merge($partTypes, array_keys($part));
                if ($textSnippet === '' && isset($part['text']) && is_string($part['text'])) {
                    $textSnippet = mb_substr($part['text'], 0, 300);
                }
            }
            $this->logDebug('Gemini response contained no inline image', [
                'model' => $model,
                'finishReason' => $candidate['finishReason'] ?? null,
                'partTypes' => array_values(array_unique($partTypes)),
                'textSnippet' => $textSnippet,
            ]);

            $msg = 'Gemini response did not contain an inline image.';
            if ($textSnippet !== '') {
                $msg .= ' ' . $textSnippet;
            }

            return $this->fail($providerId, $start, 'PROVIDER_ERROR', $msg);
        }

        $decodedBytes = base64_decode($outBase64, true);
        if ($decodedBytes === false || $decodedBytes === '') {
            return AdapterHelper::fail($providerId, $start, 'PROVIDER_ERROR', 'Gemini returned invalid base64 image data.');
        }
        [$resolvedMime, $ext] = AdapterHelper::detectMimeAndExtension($decodedBytes, $outMime ?? 'image/jpeg');
        $outputDir = AdapterHelper::explicitOutputDir($job, $providerConfig);
        if ($outputDir === '') {
            $durationMs = AdapterHelper::elapsedMs($start);
            $this->logDebug('Gemini image generated', [
                'model' => $model,
                'mimeType' => $resolvedMime,
                'bytes' => strlen($decodedBytes),
                'durationMs' => $durationMs,
            ]);

            return new AiResult(
                ok: true,
                status: 'completed',
                mimeType: $resolvedMime,
                usedProviderId: $providerId,
                durationMs: $durationMs,
                providerRequestId: isset($decoded['responseId']) ? (string) $decoded['responseId'] : null,
                text: $this->extractResponseText($decoded),
                outputImageBytes: $decodedBytes,
            );
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return AdapterHelper::fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to create AI output directory.');
        }
        $targetPath = AdapterHelper::buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return AdapterHelper::fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }
        if (file_put_contents($targetPath, $decodedBytes) === false) {
            return AdapterHelper::fail($providerId, $start, 'WRITE_FAILED', 'Failed to save Gemini output image.');
        }

        $durationMs = AdapterHelper::elapsedMs($start);
        $this->logDebug('Gemini image generated', [
            'model' => $model,
            'mimeType' => $resolvedMime,
            'bytes' => strlen($decodedBytes),
            'durationMs' => $durationMs,
        ]);

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $resolvedMime,
            usedProviderId: $providerId,
            durationMs: $durationMs,
            providerRequestId: isset($decoded['responseId']) ? (string) $decoded['responseId'] : null,
            text: $this->extractResponseText($decoded),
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

        $model = trim((string) ($providerConfig['model'] ?? ''));
        if ($model === '') {
            return ['ok' => false, 'message' => 'No model configured.'];
        }

        $baseUrl = AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'message' => 'Base URL blocked by SSRF policy.'];
        }

        $url = sprintf('%s/models/%s', $baseUrl, rawurlencode($model));
        $response = ($this->http)('GET', $url, ['x-goog-api-key: ' . $apiKey], null, 10);
        if ($response['error'] !== null) {
            return ['ok' => false, 'message' => 'Connection error: ' . $response['error']];
        }

        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'message' => sprintf('Gemini model %s reachable (HTTP %d).', $model, $response['status'])];
        }

        return ['ok' => false, 'message' => sprintf('Gemini model check failed (HTTP %d).', $response['status'])];
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return ModelListing
     */
    public function listModels(array $providerConfig): array
    {
        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return ['ok' => false, 'models' => [], 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $baseUrl = AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Base URL blocked by SSRF policy.'];
        }

        $response = ($this->http)('GET', $baseUrl . '/models?pageSize=1000', ['x-goog-api-key: ' . $apiKey], null, 10);
        if ($response['error'] !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Connection error: ' . $response['error']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            return ['ok' => false, 'models' => [], 'message' => sprintf('Model list failed (HTTP %d).', $response['status'])];
        }

        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || !is_array($decoded['models'] ?? null)) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid model list response.'];
        }

        $models = [];
        $modelDetails = [];
        foreach ($decoded['models'] as $item) {
            if (!is_array($item) || !is_string($item['name'] ?? null)) {
                continue;
            }
            $name = preg_replace('#^models/#', '', $item['name']) ?? $item['name'];
            if ($name !== '') {
                $models[] = $name;
                $details = AdapterHelper::modelDisplayName($item['displayName'] ?? null);
                $kind = $this->modelKind($item);
                if ($kind !== null) {
                    $details['kind'] = $kind;
                }
                if ($details !== []) {
                    $modelDetails[$name] = $details;
                }
            }
        }
        sort($models);

        return ['ok' => true, 'models' => $models, 'message' => sprintf('Loaded %d models.', count($models)), 'modelDetails' => $modelDetails];
    }

    /**
     * @param array<string, mixed> $model
     * @return 'image'|'text'|'other'|null
     */
    private function modelKind(array $model): ?string
    {
        $description = is_string($model['description'] ?? null) ? $model['description'] : '';
        $displayName = is_string($model['displayName'] ?? null) ? $model['displayName'] : '';
        $methods = is_array($model['supportedGenerationMethods'] ?? null) ? array_filter($model['supportedGenerationMethods'], 'is_string') : [];
        $imageOutput = '/\b(?:text[- ]to[- ]image|image (?:generation|editing|output|synthesis)|(?:generat(?:e|es|ing)|outputs?) (?:images|imagery))\b/i';
        // Gemini uses the same generation method for text and images. Its list sometimes gives only the official image family name.
        if (preg_match($imageOutput, $description) === 1
            || preg_match('/\bimage\b/i', $displayName) === 1
            || preg_match('/\bnano[\s-]+banana\b/i', $displayName . ' ' . $description) === 1) {
            return 'image';
        }
        if (array_intersect($methods, ['embedContent', 'batchEmbedContents', 'predictLongRunning']) !== []
            || preg_match('/\b(?:text[- ]to[- ]speech|(?:audio|video|speech|music) generation)\b/i', $description) === 1) {
            return 'other';
        }

        return in_array('generateContent', $methods, true) ? 'text' : null;
    }

    private function buildPrompt(AiJob $job): string
    {
        $parts = [$job->prompt];
        if ($job->aspectRatio !== '') {
            $parts[] = 'Aspect ratio: ' . $job->aspectRatio . '.';
        }
        if ($job->negativePrompt !== '') {
            $parts[] = 'Avoid: ' . $job->negativePrompt . '.';
        }

        return implode(' ', $parts);
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function isSafetyBlocked(array $decoded): bool
    {
        $blockReason = $decoded['promptFeedback']['blockReason'] ?? null;
        if (is_string($blockReason) && $blockReason !== '') {
            return true;
        }
        $candidates = $decoded['candidates'] ?? null;
        if (!is_array($candidates)) {
            return false;
        }
        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $finish = strtoupper((string) ($candidate['finishReason'] ?? ''));
            if ($finish === 'SAFETY' || $finish === 'FINISH_REASON_SAFETY') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $decoded
     * @return array{0: ?string, 1: ?string}
     */
    private function extractInlineImage(array $decoded): array
    {
        $candidates = $decoded['candidates'] ?? null;
        if (!is_array($candidates)) {
            return [null, null];
        }

        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $parts = $candidate['content']['parts'] ?? null;
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $part) {
                if (!is_array($part)) {
                    continue;
                }
                $inline = $part['inlineData'] ?? $part['inline_data'] ?? null;
                if (is_array($inline) && isset($inline['data']) && is_string($inline['data']) && $inline['data'] !== '') {
                    $mime = (string) ($inline['mimeType'] ?? $inline['mime_type'] ?? 'image/jpeg');

                    return [$mime, $inline['data']];
                }
            }
        }

        return [null, null];
    }

    private function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return AdapterHelper::fail($providerId, $startNs, $code, $message);
    }

    /**
     * @param array<string, mixed> $decoded
     */
    private function extractResponseText(array $decoded): ?string
    {
        $candidates = $decoded['candidates'] ?? null;
        if (!is_array($candidates)) {
            return null;
        }
        $texts = [];
        foreach ($candidates as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            $parts = $candidate['content']['parts'] ?? null;
            if (!is_array($parts)) {
                continue;
            }
            foreach ($parts as $part) {
                if (is_array($part) && empty($part['thought']) && isset($part['text']) && is_string($part['text']) && trim($part['text']) !== '') {
                    $texts[] = trim($part['text']);
                }
            }
        }

        return $texts !== [] ? implode(' ', $texts) : null;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function logDebug(string $message, array $context): void
    {
        if (!class_exists(LoggerService::class)) {
            return;
        }
        try {
            LoggerService::getInstance()->getLogger('main')->debug($message, $context);
        } catch (\Throwable) {
            // Logging must never break image generation.
        }
    }
}
