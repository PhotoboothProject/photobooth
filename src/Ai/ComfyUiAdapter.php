<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use Photobooth\Utility\PathUtility;

/** @phpstan-import-type ModelListing from ModelListingProviderInterface */
final class ComfyUiAdapter implements AiProviderInterface, ModelListingProviderInterface
{
    private const DEFAULT_BASE_URL = 'http://127.0.0.1:8188';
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
        return 'comfyui';
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    public function transform(AiJob $job, array $providerConfig): AiResult
    {
        $start = hrtime(true);
        $providerId = (string) ($providerConfig['id'] ?? 'comfyui-local');
        $baseUrl = $this->resolveBaseUrl($providerConfig);

        if ($this->urlGuard->check($baseUrl) !== null) {
            return $this->fail($providerId, $start, 'SSRF_BLOCKED', 'Provider baseUrl is not allowed.');
        }

        if (!is_file($job->sourceImagePath) || !is_readable($job->sourceImagePath)) {
            return $this->fail($providerId, $start, 'SOURCE_NOT_FOUND', 'Unframed source image is missing or unreadable.');
        }

        $size = filesize($job->sourceImagePath);
        if ($size === false || $size === 0) {
            return $this->fail($providerId, $start, 'READ_FAILED', 'Failed to read source image bytes.');
        }

        $workflowPath = $this->resolveWorkflowPath($providerConfig);
        if ($workflowPath === null) {
            return $this->fail($providerId, $start, 'WORKFLOW_MISSING', 'ComfyUI workflow JSON template not found.');
        }

        $rawWorkflow = file_get_contents($workflowPath);
        if ($rawWorkflow === false || trim($rawWorkflow) === '') {
            return $this->fail($providerId, $start, 'WORKFLOW_MISSING', 'ComfyUI workflow JSON template could not be read.');
        }

        try {
            $workflow = json_decode($rawWorkflow, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'Invalid workflow JSON: ' . $e->getMessage());
        }
        if (!is_array($workflow)) {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'ComfyUI workflow JSON must decode to an object.');
        }

        $missing = ['{{IMAGE}}', '{{PROMPT}}'];
        $inputs = array_filter(array_column($workflow, 'inputs'), 'is_array');
        array_walk_recursive($inputs, static function (mixed $value) use (&$missing): void {
            foreach ($missing as $key => $placeholder) {
                if (is_string($value) && str_contains($value, $placeholder)) {
                    unset($missing[$key]);
                }
            }
        });
        if ($missing !== []) {
            return $this->fail($providerId, $start, 'INVALID_WORKFLOW_TEMPLATE', 'Missing ComfyUI input placeholders: ' . implode(', ', $missing));
        }

        $timeout = max(5, (int) ($providerConfig['timeoutSeconds'] ?? $job->timeoutSeconds));
        $deadline = $start + ($timeout * 1_000_000_000);
        $pollBudgetUs = $timeout * 1_000_000;
        $sleptUs = 0;

        $authHeaders = $this->authHeaders();
        $mimeType = mime_content_type($job->sourceImagePath) ?: 'image/jpeg';

        // 1. Upload source image.
        $uploadRes = ($this->http)(
            'POST',
            $baseUrl . '/upload/image',
            $authHeaders,
            [
                'image' => new \CURLFile($job->sourceImagePath, $mimeType, basename($job->sourceImagePath)),
                'overwrite' => 'true',
            ],
            AdapterHelper::remainingSeconds($deadline),
        );
        $uploadData = $this->decodeJsonResponse($uploadRes, $providerId, $start, 'ComfyUI upload');
        if ($uploadData instanceof AiResult) {
            return $uploadData;
        }
        $uploadedName = is_string($uploadData['name'] ?? null) && $uploadData['name'] !== ''
            ? $uploadData['name']
            : basename($job->sourceImagePath);

        // 2. Replace placeholders safely within decoded JSON string values.
        $model = trim((string) ($providerConfig['model'] ?? ''));
        $replacements = [
            '{{IMAGE}}' => $uploadedName,
            '{{PROMPT}}' => $job->prompt,
            '{{NEGATIVE_PROMPT}}' => $job->negativePrompt,
        ];
        if ($model !== '') {
            $replacements['{{MODEL}}'] = $model;
        }
        $populatedWorkflow = $this->replacePlaceholders($workflow, $replacements);
        if ($model !== '' && is_array($populatedWorkflow) && !str_contains($rawWorkflow, '{{MODEL}}')) {
            $populatedWorkflow = $this->applyCheckpointModel($populatedWorkflow, $model);
        }

        try {
            $queueBody = json_encode(['prompt' => $populatedWorkflow], JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $start, 'PAYLOAD_ENCODE_ERROR', $e->getMessage());
        }

        // 3. Queue prompt.
        $queueRes = ($this->http)(
            'POST',
            $baseUrl . '/prompt',
            array_merge(['Content-Type: application/json'], $authHeaders),
            $queueBody,
            AdapterHelper::remainingSeconds($deadline),
        );
        $queueData = $this->decodeJsonResponse($queueRes, $providerId, $start, 'ComfyUI queue');
        if ($queueData instanceof AiResult) {
            return $queueData;
        }
        $promptId = is_string($queueData['prompt_id'] ?? null) ? trim($queueData['prompt_id']) : '';
        if ($promptId === '') {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'ComfyUI queue response did not include prompt_id.');
        }

        // 4. Poll history until an output image is available.
        $historyUrl = sprintf('%s/history/%s', $baseUrl, rawurlencode($promptId));
        $firstPoll = true;
        while (true) {
            if (!$firstPoll) {
                if (hrtime(true) >= $deadline || $sleptUs >= $pollBudgetUs) {
                    return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'ComfyUI generation timed out.');
                }
                $sleepUs = min(self::POLL_INTERVAL_US, max(0, (int) (($deadline - hrtime(true)) / 1000)));
                ($this->sleeper)($sleepUs);
                $sleptUs += self::POLL_INTERVAL_US;
                if (hrtime(true) >= $deadline) {
                    return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'ComfyUI generation timed out.');
                }
            }
            $firstPoll = false;

            $historyRes = ($this->http)('GET', $historyUrl, $authHeaders, null, AdapterHelper::remainingSeconds($deadline));
            $historyData = $this->decodeJsonResponse($historyRes, $providerId, $start, 'ComfyUI history');
            if ($historyData instanceof AiResult) {
                return $historyData;
            }

            $imageEntry = $this->extractOutputImage($historyData, $promptId);
            if ($imageEntry !== null) {
                break;
            }

            $item = $historyData[$promptId] ?? null;
            if (is_array($item)) {
                $statusStr = strtolower((string) ($item['status']['status_str'] ?? ''));
                if ($statusStr === 'error') {
                    return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'ComfyUI reported a workflow execution error.');
                }
                if (($item['status']['completed'] ?? false) === true || $statusStr === 'success') {
                    return $this->fail($providerId, $start, 'PROVIDER_ERROR', 'ComfyUI workflow completed without producing an output image.');
                }
            }
        }

        // 5. Download output image via /view.
        if (hrtime(true) >= $deadline) {
            return $this->fail($providerId, $start, 'PROVIDER_TIMEOUT', 'ComfyUI generation timed out.');
        }
        $viewQuery = http_build_query([
            'filename' => $imageEntry['filename'],
            'subfolder' => $imageEntry['subfolder'],
            'type' => $imageEntry['type'],
        ]);
        $viewRes = ($this->http)('GET', $baseUrl . '/view?' . $viewQuery, $authHeaders, null, AdapterHelper::remainingSeconds($deadline));
        if ($viewRes['error'] !== null) {
            return $this->fail(
                $providerId,
                $start,
                $viewRes['timedOut'] ? 'PROVIDER_TIMEOUT' : 'PROVIDER_ERROR',
                $viewRes['error'],
            );
        }
        if ($viewRes['status'] === 429 || $viewRes['status'] === 503) {
            return $this->fail($providerId, $start, 'PROVIDER_RATE_LIMIT', sprintf('ComfyUI view returned HTTP %d.', $viewRes['status']));
        }
        if ($viewRes['status'] < 200 || $viewRes['status'] >= 300 || $viewRes['body'] === '') {
            return $this->fail($providerId, $start, 'PROVIDER_ERROR', sprintf('ComfyUI view failed (HTTP %d).', $viewRes['status']));
        }

        [$outMime, $ext] = AdapterHelper::detectMimeAndExtension($viewRes['body'], $imageEntry['filename']);
        $outputDir = AdapterHelper::explicitOutputDir($job, $providerConfig);
        if ($outputDir === '') {
            return new AiResult(
                ok: true,
                status: 'completed',
                mimeType: $outMime,
                usedProviderId: $providerId,
                durationMs: AdapterHelper::elapsedMs($start),
                providerRequestId: $promptId,
                outputImageBytes: $viewRes['body'],
            );
        }
        if (!is_dir($outputDir) && !mkdir($outputDir, 0o775, true) && !is_dir($outputDir)) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to create AI output directory.');
        }

        $targetPath = AdapterHelper::buildOutputPath($outputDir, $job->jobId, $job->themeId, $ext);
        if ($targetPath === null) {
            return $this->fail($providerId, $start, 'OUTPUT_DIR_ERROR', 'Unable to resolve safe AI output path.');
        }
        if (file_put_contents($targetPath, $viewRes['body']) === false) {
            return $this->fail($providerId, $start, 'WRITE_FAILED', 'Failed to save ComfyUI output image.');
        }

        return new AiResult(
            ok: true,
            status: 'completed',
            outputImagePath: $targetPath,
            mimeType: $outMime,
            usedProviderId: $providerId,
            durationMs: AdapterHelper::elapsedMs($start),
            providerRequestId: $promptId,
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

        $response = ($this->http)('GET', $baseUrl . '/system_stats', $this->authHeaders(), null, 5);
        if ($response['error'] !== null) {
            return ['ok' => false, 'message' => 'ComfyUI unreachable at ' . $baseUrl . ': ' . $response['error']];
        }
        if ($response['status'] >= 200 && $response['status'] < 300) {
            return ['ok' => true, 'message' => 'ComfyUI reachable at ' . $baseUrl];
        }

        return ['ok' => false, 'message' => sprintf('ComfyUI check failed (HTTP %d).', $response['status'])];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveBaseUrl(array $providerConfig): string
    {
        return AdapterHelper::resolveBaseUrl($providerConfig, self::DEFAULT_BASE_URL);
    }

    /**
     * @return list<string>
     */
    private function authHeaders(): array
    {
        $apiKey = ApiKey::get();

        return $apiKey !== null ? ['Authorization: Bearer ' . $apiKey] : [];
    }

    /**
     * @param array<string, mixed> $providerConfig
     */
    private function resolveWorkflowPath(array $providerConfig): ?string
    {
        $configured = trim((string) ($providerConfig['workflowTemplate'] ?? ''));
        $workflowsDir = PathUtility::getAbsolutePath('config/ai-workflows');
        $baseReal = realpath($workflowsDir);
        if ($baseReal === false) {
            return null;
        }
        $basePrefix = rtrim($baseReal, '/\\') . DIRECTORY_SEPARATOR;

        if ($configured === '') {
            $defaultPath = realpath($baseReal . DIRECTORY_SEPARATOR . 'default.example.json');
            if ($defaultPath === false || !str_starts_with($defaultPath, $basePrefix)) {
                return null;
            }

            return is_file($defaultPath) && is_readable($defaultPath) ? $defaultPath : null;
        }

        if (str_contains($configured, "\0")) {
            return null;
        }

        $isAbsolute = str_starts_with($configured, '/')
            || str_starts_with($configured, '\\')
            || preg_match('#^[a-zA-Z]:[\\\\/]#', $configured) === 1;

        $candidateReal = realpath($isAbsolute ? $configured : $baseReal . DIRECTORY_SEPARATOR . $configured);
        if ($candidateReal === false || !is_file($candidateReal) || !is_readable($candidateReal)) {
            return null;
        }
        if (!str_starts_with($candidateReal, $basePrefix)) {
            return null;
        }

        return $candidateReal;
    }

    /**
     * @param array<mixed> $workflow
     * @return array<mixed>
     */
    private function applyCheckpointModel(array $workflow, string $model): array
    {
        foreach ($workflow as $nodeId => $node) {
            if (
                is_array($node)
                && ($node['class_type'] ?? null) === 'CheckpointLoaderSimple'
                && is_array($node['inputs'] ?? null)
                && array_key_exists('ckpt_name', $node['inputs'])
            ) {
                $workflow[$nodeId]['inputs']['ckpt_name'] = $model;
            }
        }

        return $workflow;
    }

    /**
     * @param array<string, string> $replacements
     */
    private function replacePlaceholders(mixed $node, array $replacements): mixed
    {
        if (is_string($node)) {
            return strtr($node, $replacements);
        }
        if (is_array($node)) {
            $result = [];
            foreach ($node as $key => $value) {
                $result[$key] = $this->replacePlaceholders($value, $replacements);
            }

            return $result;
        }

        return $node;
    }

    /**
     * @param array{status: int, body: string, error: ?string, timedOut: bool} $response
     * @return array<string, mixed>|AiResult
     */
    private function decodeJsonResponse(array $response, string $providerId, int $startNs, string $label): array|AiResult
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
            return $this->fail($providerId, $startNs, 'PROVIDER_RATE_LIMIT', sprintf('%s returned HTTP %d.', $label, $status));
        }
        if ($status < 200 || $status >= 300) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', sprintf('%s returned HTTP %d.', $label, $status));
        }

        try {
            $decoded = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', sprintf('%s invalid JSON: %s', $label, $e->getMessage()));
        }

        if (!is_array($decoded)) {
            return $this->fail($providerId, $startNs, 'PROVIDER_ERROR', sprintf('%s returned unexpected JSON.', $label));
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $historyData
     * @return array{filename: string, subfolder: string, type: string}|null
     */
    private function extractOutputImage(array $historyData, string $promptId): ?array
    {
        $item = $historyData[$promptId] ?? null;
        if (!is_array($item) || !is_array($item['outputs'] ?? null)) {
            return null;
        }

        foreach ($item['outputs'] as $nodeOutput) {
            if (!is_array($nodeOutput) || !is_array($nodeOutput['images'] ?? null)) {
                continue;
            }
            foreach ($nodeOutput['images'] as $image) {
                if (!is_array($image) || !is_string($image['filename'] ?? null) || trim($image['filename']) === '') {
                    continue;
                }

                return [
                    'filename' => trim($image['filename']),
                    'subfolder' => is_string($image['subfolder'] ?? null) ? $image['subfolder'] : '',
                    'type' => is_string($image['type'] ?? null) && $image['type'] !== '' ? $image['type'] : 'output',
                ];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $providerConfig
     * @return ModelListing
     */
    public function listModels(array $providerConfig): array
    {
        $baseUrl = $this->resolveBaseUrl($providerConfig);
        if ($this->urlGuard->check($baseUrl) !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'Provider baseUrl is not allowed.'];
        }

        $headers = $this->authHeaders();
        $res = ($this->http)('GET', $baseUrl . '/models/checkpoints', $headers, null, 15);
        if (!$res['timedOut'] && $res['error'] === null && $res['status'] >= 200 && $res['status'] < 300) {
            $decoded = json_decode($res['body'], true);
            if (is_array($decoded)) {
                $models = $this->normalizeModelNames($decoded);

                return [
                    'ok' => true,
                    'models' => $models,
                    'message' => count($models) . ' models found.',
                    'modelDetails' => array_fill_keys($models, ['kind' => 'image']),
                ];
            }

            return ['ok' => false, 'models' => [], 'message' => 'Invalid JSON from ComfyUI model listing.'];
        }

        if (!$res['timedOut'] && $res['error'] === null && $res['status'] === 404) {
            $fallbackRes = ($this->http)('GET', $baseUrl . '/object_info/CheckpointLoaderSimple', $headers, null, 15);
            if ($fallbackRes['timedOut']) {
                return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing timed out.'];
            }
            if ($fallbackRes['error'] !== null) {
                return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing error: ' . $fallbackRes['error']];
            }
            if ($fallbackRes['status'] < 200 || $fallbackRes['status'] >= 300) {
                return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing returned HTTP ' . $fallbackRes['status'] . '.'];
            }

            $decoded = json_decode($fallbackRes['body'], true);
            $choices = is_array($decoded) ? ($decoded['CheckpointLoaderSimple']['input']['required']['ckpt_name'][0] ?? null) : null;
            if (!is_array($choices)) {
                return ['ok' => false, 'models' => [], 'message' => 'Invalid checkpoint list structure from ComfyUI.'];
            }
            $models = $this->normalizeModelNames($choices);

            return [
                'ok' => true,
                'models' => $models,
                'message' => count($models) . ' models found.',
                'modelDetails' => array_fill_keys($models, ['kind' => 'image']),
            ];
        }

        if ($res['timedOut']) {
            return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing timed out.'];
        }
        if ($res['error'] !== null) {
            return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing error: ' . $res['error']];
        }

        return ['ok' => false, 'models' => [], 'message' => 'ComfyUI model listing returned HTTP ' . $res['status'] . '.'];
    }

    /**
     * @param array<mixed> $rawModels
     * @return list<string>
     */
    private function normalizeModelNames(array $rawModels): array
    {
        /** @var list<string> $models */
        $models = [];
        foreach ($rawModels as $item) {
            if (!is_string($item)) {
                continue;
            }
            $name = trim($item);
            if ($name !== '' && !in_array($name, $models, true)) {
                $models[] = $name;
            }
        }
        sort($models);

        return $models;
    }

    private function fail(string $providerId, int $startNs, string $code, string $message): AiResult
    {
        return AdapterHelper::fail($providerId, $startNs, $code, $message);
    }
}
