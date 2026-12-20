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

    public function testGeminiMissingKeyAndModelReturnNotConfigured(): void
    {
        $adapter = new GeminiImageAdapter(
            static fn (): array => ['status' => 200, 'body' => '{}', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('NOT_CONFIGURED', $adapter->transform($this->job(), ['id' => 'g1', 'model' => ''])->errorCode);

        putenv(ApiKey::ENV_NAME . '=');
        $this->assertSame('NOT_CONFIGURED', $adapter->transform($this->job(), ['id' => 'g1', 'model' => 'm'])->errorCode);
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

    public function testGeminiListModelsAndTestConnection(): void
    {
        $seenUrls = [];
        $adapter = new GeminiImageAdapter(
            static function (string $method, string $url) use (&$seenUrls): array {
                $seenUrls[] = $url;
                if (str_contains($url, '/models?')) {
                    return ['status' => 200, 'body' => '{"models":[{"name":"models/b"},{"name":"models/a"}]}', 'error' => null, 'timedOut' => false];
                }

                return ['status' => 200, 'body' => '{}', 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
        );
        $list = $adapter->listModels(['model' => 'a', 'baseUrl' => '']);
        $this->assertTrue($list['ok']);
        $this->assertSame(['a', 'b'], $list['models']);
        $this->assertStringContainsString('pageSize=1000', $seenUrls[0] ?? '');

        $conn = $adapter->testConnection(['model' => 'a', 'baseUrl' => '']);
        $this->assertTrue($conn['ok']);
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

    public function testDryRunCopiesFileAndKeepsOriginal(): void
    {
        $adapter = new DryRunAdapter();
        $result = $adapter->transform($this->job(), ['id' => 'dry']);
        $this->assertTrue($result->ok);
        $this->assertNotNull($result->outputImagePath);
        $this->assertFileExists($result->outputImagePath);
        $this->assertFileExists($this->source);

        $missing = new AiJob('ai_0123456789ab', 'r', $this->dir . '/missing.jpg', 'w', 'p');
        $this->assertSame('SOURCE_NOT_FOUND', $adapter->transform($missing, ['id' => 'dry'])->errorCode);
        $this->assertTrue($adapter->testConnection([])['ok']);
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
