<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiJob;
use Photobooth\Ai\ApiKey;
use Photobooth\Ai\DryRunAdapter;
use Photobooth\Ai\GeminiImageAdapter;
use Photobooth\Ai\UrlGuard;

class GeminiAndDryRunTest extends TestCase
{
    private string $dir;
    private string $source;
    private string|false $previousApiKey = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_gemini_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/out', 0o775, true);
        $this->source = $this->dir . '/src.jpg';
        $img = imagecreatetruecolor(8, 8);
        imagejpeg($img, $this->source);
        $this->previousApiKey = getenv(ApiKey::ENV_NAME);
        putenv(ApiKey::ENV_NAME . '=test-key');
    }

    protected function tearDown(): void
    {
        putenv($this->previousApiKey === false ? ApiKey::ENV_NAME : ApiKey::ENV_NAME . '=' . $this->previousApiKey);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function job(): AiJob
    {
        return new AiJob(
            jobId: 'ai_0123456789ab',
            clientRequestId: 'req1',
            sourceImagePath: $this->source,
            themeId: 'western',
            prompt: 'Wild west saloon',
            providerOptions: ['aiOutputDir' => $this->dir . '/out'],
        );
    }

    private function publicGuard(): UrlGuard
    {
        return new UrlGuard(static fn (string $host): array => $host === 'generativelanguage.googleapis.com' ? ['142.250.1.1'] : []);
    }

    public function testGeminiSuccessExtractsInlineImage(): void
    {
        $payload = json_encode([
            'responseId' => 'resp-1',
            'candidates' => [[
                'content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode('PNGDATA')]]]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $adapter = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => $payload, 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $result = $adapter->transform($this->job(), ['id' => 'g1', 'model' => 'custom-img-model']);
        $this->assertTrue($result->ok);
        $this->assertSame('completed', $result->status);
        $this->assertSame('image/png', $result->mimeType);
        $this->assertSame('resp-1', $result->providerRequestId);
        $this->assertNotNull($result->outputImagePath);
        $this->assertSame('PNGDATA', file_get_contents($result->outputImagePath));
    }

    public function testGeminiModelListKeepsIdsAndClassifiesProviderMetadata(): void
    {
        $models = [
            ['name' => 'models/gemini-nano-banana-2.1', 'displayName' => 'Nano Banana 2.1', 'description' => 'Gemini Nano Banana 2.1.'],
            ['name' => 'models/gemini-nano-banana-3', 'displayName' => 'Nano Banana 3', 'description' => 'Gemini Nano Banana 3.'],
            ['name' => 'models/nano-banana-pro-preview', 'displayName' => 'Nano Banana Pro', 'description' => 'Gemini 3 Pro Image Preview'],
            ['name' => 'models/new-provider-id', 'displayName' => 'Studio+', 'description' => 'Model for image generation and editing.'],
            ['name' => 'models/chat-pro', 'displayName' => 'Chat Pro', 'description' => 'Generates text from image inputs.'],
        ];
        foreach ($models as &$model) {
            $model['supportedGenerationMethods'] = ['generateContent', 'countTokens', 'batchGenerateContent'];
        }
        unset($model);
        $models[] = ['name' => 'models/opaque-id'];
        $models[] = ['name' => 'models/vectors', 'supportedGenerationMethods' => ['embedContent']];

        $adapter = new GeminiImageAdapter(
            static fn (): array => [
                'status' => 200,
                'body' => json_encode(['models' => $models], JSON_THROW_ON_ERROR),
                'error' => null,
                'timedOut' => false,
            ],
            $this->publicGuard(),
        );

        $list = $adapter->listModels([]);
        $this->assertTrue($list['ok']);
        $this->assertSame(
            ['chat-pro', 'gemini-nano-banana-2.1', 'gemini-nano-banana-3', 'nano-banana-pro-preview', 'new-provider-id', 'opaque-id', 'vectors'],
            $list['models'],
        );
        $this->assertSame([
            'gemini-nano-banana-2.1' => ['name' => 'Nano Banana 2.1', 'kind' => 'image'],
            'gemini-nano-banana-3' => ['name' => 'Nano Banana 3', 'kind' => 'image'],
            'nano-banana-pro-preview' => ['name' => 'Nano Banana Pro', 'kind' => 'image'],
            'new-provider-id' => ['name' => 'Studio+', 'kind' => 'image'],
            'chat-pro' => ['name' => 'Chat Pro', 'kind' => 'text'],
            'vectors' => ['kind' => 'other'],
        ], $list['modelDetails'] ?? null);
    }

    public function testGeminiBlocksSsrfUrl(): void
    {
        $adapter = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => '{}', 'error' => null, 'timedOut' => false],
            new UrlGuard(static fn (): array => ['10.0.0.1']),
        );
        $result = $adapter->transform($this->job(), ['id' => 'g1', 'model' => 'm', 'baseUrl' => 'https://internal.local']);
        $this->assertSame('SSRF_BLOCKED', $result->errorCode);
    }

    public function testGeminiMapsRateLimitSafetyAndTimeout(): void
    {
        $rate = new GeminiImageAdapter(
            static fn (): array => ['status' => 429, 'body' => '', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('PROVIDER_RATE_LIMIT', $rate->transform($this->job(), ['id' => 'g1', 'model' => 'm'])->errorCode);

        $safety = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => '{"candidates":[{"finishReason":"SAFETY"}]}', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('SAFETY_BLOCKED', $safety->transform($this->job(), ['id' => 'g1', 'model' => 'm'])->errorCode);

        $timeout = new GeminiImageAdapter(
            static fn (): array => ['status' => 0, 'body' => '', 'error' => 'Timed out', 'timedOut' => true],
            $this->publicGuard(),
        );
        $this->assertSame('PROVIDER_TIMEOUT', $timeout->transform($this->job(), ['id' => 'g1', 'model' => 'm'])->errorCode);
    }

    public function testGeminiRejectsWhitespaceBase64AndSkipsThoughtTextAndHandlesEmptyBaseUrl(): void
    {
        $emptyB64Payload = json_encode([
            'candidates' => [[
                'content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => '   ']]]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $emptyAdapter = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => $emptyB64Payload, 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $emptyResult = $emptyAdapter->transform($this->job(), ['id' => 'g1', 'model' => 'm', 'baseUrl' => '']);
        $this->assertFalse($emptyResult->ok);
        $this->assertSame('PROVIDER_ERROR', $emptyResult->errorCode);

        $thoughtPayload = json_encode([
            'candidates' => [[
                'content' => ['parts' => [
                    ['thought' => true, 'text' => 'secret reasoning'],
                    ['text' => 'visible note'],
                    ['inlineData' => ['mimeType' => 'IMAGE/PNG', 'data' => base64_encode("\x89PNG\r\n\x1a\nDATA")]],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);
        $thoughtAdapter = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => $thoughtPayload, 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $okResult = $thoughtAdapter->transform($this->job(), ['id' => 'g1', 'model' => 'm', 'baseUrl' => '']);
        $this->assertTrue($okResult->ok);
        $this->assertSame('visible note', $okResult->text);
        $this->assertSame('image/png', $okResult->mimeType);
    }

    public function testGeminiAndDryRunSanitizeTraversalThemeIdWithinOutputDir(): void
    {
        $outDirReal = realpath($this->dir . '/out');
        $this->assertIsString($outDirReal);

        $traversalJob = new AiJob(
            jobId: '../../ai_0123456789ab',
            clientRequestId: 'req-traversal',
            sourceImagePath: $this->source,
            themeId: '../../../evil',
            prompt: 'Wild west saloon',
            providerOptions: ['aiOutputDir' => $this->dir . '/out'],
        );

        $payload = json_encode([
            'responseId' => 'resp-safe',
            'candidates' => [[
                'content' => ['parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode('PNGDATA')]]]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $gemini = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => $payload, 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $geminiResult = $gemini->transform($traversalJob, ['id' => 'g-safe', 'model' => 'custom-img-model']);
        $this->assertTrue($geminiResult->ok);
        $this->assertNotNull($geminiResult->outputImagePath);
        $this->assertSame($outDirReal, dirname($geminiResult->outputImagePath));
        $this->assertSame('ai_0123456789ab_evil.png', basename($geminiResult->outputImagePath));

        $dryRun = new DryRunAdapter();
        $dryResult = $dryRun->transform($traversalJob, ['id' => 'dry-safe']);
        $this->assertTrue($dryResult->ok);
        $this->assertNotNull($dryResult->outputImagePath);
        $this->assertSame($outDirReal, dirname($dryResult->outputImagePath));
        $this->assertSame('ai_0123456789ab_evil.jpg', basename($dryResult->outputImagePath));
    }
}
