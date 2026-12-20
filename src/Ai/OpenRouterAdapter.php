<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;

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
            if ($this->urlGuard->check($downloadUrl) !== null) {
                return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'OpenRouter output URL is not allowed.');
            }
            $hint = $downloadUrl;
            $downloadRes = ($this->http)('GET', $downloadUrl, [], null, $timeout);
            if ($downloadRes['timedOut']) {
                return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'OpenRouter image download timed out.');
            }
            if ($downloadRes['error'] !== null || $downloadRes['status'] < 200 || $downloadRes['status'] >= 300 || $downloadRes['body'] === '') {
                return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Failed to download OpenRouter output image.');
            }
            $imageBytes = $downloadRes['body'];
        }

        if ($imageBytes === null) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'OpenRouter response contained neither b64_json nor url.');
        }

        [$outMime, $outExt] = $this->detectMimeAndExtension($imageBytes, $hint);
        $outDir = is_string($job->providerOptions['aiOutputDir'] ?? null) && $job->providerOptions['aiOutputDir'] !== ''
            ? $job->providerOptions['aiOutputDir']
            : sys_get_temp_dir();
        if (!is_dir($outDir) && !mkdir($outDir, 0o775, true) && !is_dir($outDir)) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to create AI output directory.');
        }

        $safeJobId = basename(str_replace(['/', '\\', "\0"], DIRECTORY_SEPARATOR, $job->jobId));
        $safeJobId = preg_replace('/[^A-Za-z0-9_-]/', '', $safeJobId) ?? '';
        if ($safeJobId === '') {
            $safeJobId = 'job';
        }
        $safeThemeId = basename(str_replace(['/', '\\', "\0"], DIRECTORY_SEPARATOR, $job->themeId));
        $safeThemeId = preg_replace('/[^A-Za-z0-9_-]/', '', $safeThemeId) ?? '';
        if ($safeThemeId === '') {
            $safeThemeId = 'theme';
        }
        $outputPath = rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . $safeJobId . '_' . $safeThemeId . '.' . $outExt;
        if (file_put_contents($outputPath, $imageBytes) === false) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to write AI output image.');
        }

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $outputPath,
            mimeType: $outMime,
            usedProviderId: $providerId,
            durationMs: $this->elapsedMs($start),
        );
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
        ];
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
        $configured = trim((string) ($providerConfig['baseUrl'] ?? ''));

        return rtrim($configured !== '' ? $configured : self::DEFAULT_BASE_URL, '/');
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
