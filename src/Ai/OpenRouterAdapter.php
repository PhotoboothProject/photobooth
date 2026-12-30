<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;

/** @phpstan-import-type ModelListing from ModelListingProviderInterface */
final class OpenRouterAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'https://openrouter.ai/api/v1';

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
        return 'openrouter';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);
        $providerId = (string) ($providerConfig['id'] ?? 'openrouter-main');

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
        $dataUrl = sprintf('data:%s;base64,%s', $mimeType, base64_encode($bytes));

        $prompt = trim($job->prompt);
        if (trim($job->negativePrompt) !== '') {
            $prompt .= "\nAvoid: " . trim($job->negativePrompt);
        }

        $payload = [
            'model' => $model,
            'prompt' => $prompt,
            'input_references' => [$dataUrl],
            'response_format' => 'b64_json',
        ];

        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PAYLOAD_ENCODE_ERROR', $e->getMessage());
        }

        $timeout = max(5, (int) ($providerConfig['timeoutSeconds'] ?? $job->timeoutSeconds));
        $deadline = $start + ($timeout * 1_000_000_000);
        $headers = [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
            'HTTP-Referer: https://photoboothproject.org',
            'X-Title: Photobooth',
        ];

        $res = ($this->http)('POST', $baseUrl . '/images', $headers, $jsonBody, $timeout);

        if ($res['timedOut']) {
            return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'OpenRouter request timed out.');
        }
        if ($res['error'] !== null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter transport error: ' . $res['error']);
        }
        if ($res['status'] === 402) {
            return $this->fail($providerId, $start, 'BUDGET_EXCEEDED', 'OpenRouter credit limit exceeded.');
        }
        if ($res['status'] === 429 || $res['status'] === 503) {
            return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', 'OpenRouter rate limit or unavailable.');
        }
        if (($res['status'] === 400 || $res['status'] === 403) && $this->looksLikeSafetyBlock($res['body'])) {
            return $this->fail($providerId, $start, 'SAFETY_BLOCKED', 'OpenRouter blocked this image due to safety policy.');
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter returned HTTP ' . $res['status'] . '.');
        }

        $decoded = json_decode($res['body'], true);
        $item = is_array($decoded) && is_array($decoded['data'][0] ?? null) ? $decoded['data'][0] : null;
        if ($item === null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter response did not contain image data.');
        }

        $imageBytes = null;
        $hint = 'result.png';
        if (is_string($item['b64_json'] ?? null) && $item['b64_json'] !== '') {
            $decodedBytes = base64_decode($item['b64_json'], true);
            if ($decodedBytes === false || $decodedBytes === '') {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter returned invalid base64 image data.');
            }
            $imageBytes = $decodedBytes;
        } elseif (is_string($item['url'] ?? null) && $item['url'] !== '') {
            $downloadUrl = $item['url'];
            if ($this->urlGuard->check($downloadUrl, false) !== null) {
                return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'OpenRouter output URL is not allowed.');
            }
            if (hrtime(true) >= $deadline) {
                return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'OpenRouter image download deadline exceeded.');
            }
            $hint = $downloadUrl;
            $downloadRes = ($this->http)('GET', $downloadUrl, [], null, AdapterHelper::remainingSeconds($deadline));
            if ($downloadRes['timedOut']) {
                return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'OpenRouter image download timed out.');
            }
            if ($downloadRes['status'] === 429 || $downloadRes['status'] === 503) {
                return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', 'OpenRouter image download rate limited.');
            }
            if ($downloadRes['error'] !== null || $downloadRes['status'] < 200 || $downloadRes['status'] >= 300 || $downloadRes['body'] === '') {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Failed to download OpenRouter output image.');
            }
            $imageBytes = $downloadRes['body'];
        }

        if ($imageBytes === null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter response contained neither b64_json nor url.');
        }

        [$outMime, $outExt] = AdapterHelper::detectMimeAndExtension($imageBytes, $hint);
        $outDir = AdapterHelper::explicitOutputDir($job, $providerConfig);
        if ($outDir === '') {
            return new AiResult(
                ok: true,
                status: 'completed',
                mimeType: $outMime,
                usedProviderId: $providerId,
                durationMs: AdapterHelper::elapsedMs($start),
                outputImageBytes: $imageBytes,
            );
        }
        if (!is_dir($outDir) && !mkdir($outDir, 0o775, true) && !is_dir($outDir)) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Failed to create AI output directory.');
        }

        $outputPath = AdapterHelper::buildOutputPath($outDir, $job->jobId, $job->themeId, $outExt);
        if ($outputPath === null) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }
        if (file_put_contents($outputPath, $imageBytes) === false) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to write AI output image.');
        }

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $outputPath,
            mimeType: $outMime,
            usedProviderId: $providerId,
            durationMs: AdapterHelper::elapsedMs($start),
        );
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

        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Provider baseUrl is not allowed.'];
        }

        $res = ($this->http)(
            'GET',
            $baseUrl . '/images/models',
            ['Authorization: Bearer ' . $apiKey],
            null,
            15,
        );

        if ($res['timedOut']) {
            return ['ok' => false, 'models' => [], 'message' => 'OpenRouter model listing timed out.'];
        }
        if ($res['error'] !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'OpenRouter model listing error: ' . $res['error']];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'models' => [], 'message' => 'OpenRouter model listing returned HTTP ' . $res['status'] . '.'];
        }

        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'models' => [], 'message' => 'Invalid JSON from OpenRouter model listing.'];
        }

        $items = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
        /** @var list<string> $imageInputModels */
        $imageInputModels = [];
        /** @var list<string> $allModels */
        $allModels = [];
        $modelDetails = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = is_string($item['id'] ?? null) ? trim($item['id']) : '';
            if ($id === '') {
                continue;
            }
            if (!in_array($id, $allModels, true)) {
                $allModels[] = $id;
                $details = AdapterHelper::modelDisplayName($item['name'] ?? null) + ['kind' => 'image'];
                $resolutions = $this->modelResolutions($item['supported_parameters']['resolution']['values'] ?? null);
                if ($resolutions !== []) {
                    $details['resolutions'] = $resolutions;
                }
                $modelDetails[$id] = $details;
            }
            if ($this->supportsImageInput($item['input_modalities'] ?? null) && !in_array($id, $imageInputModels, true)) {
                $imageInputModels[] = $id;
            }
        }

        $models = $imageInputModels !== [] ? $imageInputModels : $allModels;
        sort($models);

        return [
            'ok' => true,
            'models' => $models,
            'message' => count($models) . ' models found.',
            'modelDetails' => array_intersect_key($modelDetails, array_fill_keys($models, true)),
        ];
    }

    /** @return list<string> */
    private function modelResolutions(mixed $values): array
    {
        if (!is_array($values)) {
            return [];
        }
        $resolutions = [];
        foreach ($values as $value) {
            if (is_string($value)) {
                $value = trim($value);
                if ($value !== '' && mb_strlen($value) <= 24 && !in_array($value, $resolutions, true)) {
                    $resolutions[] = $value;
                    if (count($resolutions) === 16) {
                        break;
                    }
                }
            }
        }

        return $resolutions;
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, limit: ?float, limitRemaining: ?float, usage: ?float, message: string}
     */
    public function getKeyBudget(array $providerConfig): array
    {
        $apiKey = ApiKey::get();
        if ($apiKey === null) {
            return ['ok' => false, 'limit' => null, 'limitRemaining' => null, 'usage' => null, 'message' => 'PHOTOBOOTH_AI_API_KEY is not set.'];
        }

        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'limit' => null, 'limitRemaining' => null, 'usage' => null, 'message' => 'Provider baseUrl is not allowed.'];
        }

        $res = ($this->http)(
            'GET',
            $baseUrl . '/key',
            ['Authorization: Bearer ' . $apiKey],
            null,
            10,
        );

        if ($res['timedOut']) {
            return ['ok' => false, 'limit' => null, 'limitRemaining' => null, 'usage' => null, 'message' => 'OpenRouter key check timed out.'];
        }
        if ($res['error'] !== null) {
            return ['ok' => false, 'limit' => null, 'limitRemaining' => null, 'usage' => null, 'message' => 'OpenRouter key check error: ' . $res['error']];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'limit' => null, 'limitRemaining' => null, 'usage' => null, 'message' => 'OpenRouter key check returned HTTP ' . $res['status'] . '.'];
        }

        $decoded = json_decode($res['body'], true);
        $data = is_array($decoded) && is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $limit = is_numeric($data['limit'] ?? null) ? (float) $data['limit'] : null;
        $limitRemaining = is_numeric($data['limit_remaining'] ?? null) ? (float) $data['limit_remaining'] : null;
        $usage = is_numeric($data['usage'] ?? null) ? (float) $data['usage'] : null;

        if ($limitRemaining !== null && $limit !== null) {
            $message = sprintf('Restbudget: $%.2f / $%.2f', $limitRemaining, $limit);
        } elseif ($usage !== null) {
            $message = sprintf('Verbrauch: $%.2f (ohne Limit)', $usage);
        } else {
            $message = 'OK';
        }

        return [
            'ok' => true,
            'limit' => $limit,
            'limitRemaining' => $limitRemaining,
            'usage' => $usage,
            'message' => $message,
        ];
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return array{ok: bool, message: string}
     */
    public function testConnection(array $providerConfig): array
    {
        $budget = $this->getKeyBudget($providerConfig);

        return ['ok' => $budget['ok'], 'message' => $budget['message']];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveBaseUrl(array $providerConfig): string
    {
        return AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
    }

    private function supportsImageInput(mixed $modalities): bool
    {
        if (!is_array($modalities)) {
            return false;
        }
        foreach ($modalities as $entry) {
            if ($entry === 'image') {
                return true;
            }
            if (is_array($entry) && ($entry['type'] ?? null) === 'image') {
                return true;
            }
        }

        return false;
    }

    private function looksLikeSafetyBlock(string $body): bool
    {
        $lower = strtolower($body);

        return str_contains($lower, 'safety')
            || str_contains($lower, 'moderation')
            || str_contains($lower, 'policy');
    }

    private function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return AdapterHelper::fail($providerId, $startNs, $code, $message);
    }
}
