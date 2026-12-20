<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiJob;
use Photobooth\Ai\ApiKey;
use Photobooth\Ai\ComfyUiAdapter;
use Photobooth\Ai\OpenAiCompatibleAdapter;
use Photobooth\Ai\OpenAiImageAdapter;
use Photobooth\Ai\OpenRouterAdapter;
use Photobooth\Ai\ReplicateAdapter;
use Photobooth\Ai\UrlGuard;

class ProvidersContractTest extends TestCase
{
    private const PNG_BYTES = "\x89PNG\r\n\x1a\nfake-png";

    private string $dir;
    private string $source;
    private string|false $previousApiKey = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_providers_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/out', 0o775, true);
        $this->source = $this->dir . '/src.jpg';
        $img = imagecreatetruecolor(8, 8);
        imagejpeg($img, $this->source);
        $this->previousApiKey = getenv(ApiKey::ENV_NAME);
        putenv(ApiKey::ENV_NAME . '=test-secret-key');
    }

    protected function tearDown(): void
    {
        putenv($this->previousApiKey === false ? ApiKey::ENV_NAME : ApiKey::ENV_NAME . '=' . $this->previousApiKey);
        if (is_dir($this->dir)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->dir);
        }
    }

    private function job(string $prompt = 'Wild west saloon', string $negativePrompt = 'blurry'): AiJob
    {
        return new AiJob(
            jobId: 'ai_0123456789ab',
            clientRequestId: 'req-1',
            sourceImagePath: $this->source,
            themeId: 'western',
            prompt: $prompt,
            negativePrompt: $negativePrompt,
            providerOptions: ['aiOutputDir' => $this->dir . '/out'],
        );
    }

    private function publicGuard(): UrlGuard
    {
        return new UrlGuard(static function (string $host): array {
            return match ($host) {
                'api.openai.com' => ['104.18.7.192'],
                'api.replicate.com' => ['104.18.2.2'],
                'openrouter.ai' => ['104.18.2.3'],
                'cdn.openrouter.ai' => ['104.18.2.4'],
                'replicate.delivery' => ['104.18.3.3'],
                'custom.example.com' => ['93.184.216.34'],
                'cdn.example.com' => ['93.184.216.35'],
                'evil.example.com' => ['93.184.216.36'],
                default => [],
            };
        });
    }

    private function blockedGuard(): UrlGuard
    {
        return new UrlGuard(static fn (): array => ['10.0.0.5']);
    }

    /**
     * @return array{status: int, body: string, error: ?string, timedOut: bool}
     */
    private function okJson(array $data, int $status = 200): array
    {
        return [
            'status' => $status,
            'body' => json_encode($data, JSON_THROW_ON_ERROR),
            'error' => null,
            'timedOut' => false,
        ];
    }

    // -------------------------------------------------------------------------
    // OpenAiCompatibleAdapter
    // -------------------------------------------------------------------------

    public function testOpenAiCompatibleSuccessWithBase64(): void
    {
        $captured = [];
        $adapter = new OpenAiCompatibleAdapter(
            function (string $method, string $url, array $headers, array|string|null $body) use (&$captured): array {
                $captured[] = compact('method', 'url', 'headers', 'body');

                return $this->okJson(['data' => [['b64_json' => base64_encode(self::PNG_BYTES)]]]);
            },
            $this->publicGuard(),
        );

        $result = $adapter->transform($this->job(), [
            'id' => 'compat-1',
            'baseUrl' => 'https://custom.example.com/v1',
            'model' => 'img-edit-1',
            'authHeader' => 'X-API-Key',
            'authPrefix' => 'Key ',
        ]);

        $this->assertTrue($result->ok);
        $this->assertSame('completed', $result->status);
        $this->assertSame('image/png', $result->mimeType);
        $this->assertNotNull($result->outputImagePath);
        $this->assertSame(self::PNG_BYTES, file_get_contents($result->outputImagePath));
        $this->assertStringEndsWith('ai_0123456789ab_western.png', $result->outputImagePath);
        $this->assertSame('POST', $captured[0]['method']);
        $this->assertSame('https://custom.example.com/v1/images/edits', $captured[0]['url']);
        $this->assertContains('X-API-Key: Key test-secret-key', $captured[0]['headers']);
        $this->assertIsArray($captured[0]['body']);
        $this->assertInstanceOf(\CURLFile::class, $captured[0]['body']['image']);
        $this->assertSame('img-edit-1', $captured[0]['body']['model']);
    }

    public function testOpenAiCompatibleSuccessWithUrlDownloadWithoutLeakingAuth(): void
    {
        /** @var list<array{method: string, url: string, headers: list<string>}> $calls */
        $calls = [];
        $adapter = new OpenAiCompatibleAdapter(
            function (string $method, string $url, array $headers) use (&$calls): array {
                $calls[] = compact('method', 'url', 'headers');
                if ($method === 'POST') {
                    return $this->okJson(['data' => [['url' => 'https://cdn.example.com/result.webp']]]);
                }

                return ['status' => 200, 'body' => 'WEBPDATA', 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
        );

        $result = $adapter->transform($this->job(), [
            'id' => 'compat-2',
            'baseUrl' => 'https://custom.example.com/v1',
            'model' => 'img-edit-1',
        ]);

        $this->assertTrue($result->ok);
        $this->assertSame('image/webp', $result->mimeType);
        $this->assertNotNull($result->outputImagePath);
        $this->assertStringEndsWith('.webp', $result->outputImagePath);
        $this->assertSame('WEBPDATA', file_get_contents($result->outputImagePath));
        $this->assertCount(2, $calls);
        $this->assertSame('GET', $calls[1]['method']);
        $this->assertSame('https://cdn.example.com/result.webp', $calls[1]['url']);
        $this->assertSame([], $calls[1]['headers']);
    }

    public function testOpenAiCompatibleMissingModelAndKeyRules(): void
    {
        $adapter = new OpenAiCompatibleAdapter(
            fn (): array => $this->okJson(['data' => [['b64_json' => base64_encode(self::PNG_BYTES)]]]),
            $this->publicGuard(),
        );

        $this->assertSame(
            'NOT_CONFIGURED',
            $adapter->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => ''])->errorCode,
        );

        putenv(ApiKey::ENV_NAME . '=');
        // Key required when requireApiKey is true.
        $this->assertSame(
            'NOT_CONFIGURED',
            $adapter->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => 'm', 'requireApiKey' => true])->errorCode,
        );
        // Key not required on custom/local endpoint when requireApiKey is omitted/false.
        $localOk = $adapter->transform($this->job(), ['id' => 'c', 'baseUrl' => 'http://127.0.0.1:8080/v1', 'model' => 'm']);
        $this->assertTrue($localOk->ok);
    }

    public function testOpenAiCompatibleBlocksSsrfOnBaseUrlEditsPathAndReturnedUrl(): void
    {
        $blocked = new OpenAiCompatibleAdapter(
            fn (): array => $this->okJson([]),
            $this->blockedGuard(),
        );
        $this->assertSame(
            'SSRF_BLOCKED',
            $blocked->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://internal.local', 'model' => 'm'])->errorCode,
        );

        $badPath = new OpenAiCompatibleAdapter(
            fn (): array => $this->okJson([]),
            $this->publicGuard(),
        );
        $this->assertSame(
            'SSRF_BLOCKED',
            $badPath->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'editsPath' => '//evil.local/x', 'model' => 'm'])->errorCode,
        );
        $this->assertSame(
            'SSRF_BLOCKED',
            $badPath->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'editsPath' => 'https://evil.local/x', 'model' => 'm'])->errorCode,
        );

        $badReturnedUrl = new OpenAiCompatibleAdapter(
            fn (): array => $this->okJson(['data' => [['url' => 'http://169.254.169.254/latest/meta-data']]]),
            $this->publicGuard(),
        );
        $this->assertSame(
            'SSRF_BLOCKED',
            $badReturnedUrl->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => 'm'])->errorCode,
        );
    }

    public function testOpenAiCompatibleMapsRateLimitAndTimeout(): void
    {
        $rate = new OpenAiCompatibleAdapter(
            static fn (): array => ['status' => 429, 'body' => '', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame(
            'PROVIDER_RATE_LIMIT',
            $rate->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => 'm'])->errorCode,
        );

        $unavailable = new OpenAiCompatibleAdapter(
            static fn (): array => ['status' => 503, 'body' => '', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame(
            'PROVIDER_RATE_LIMIT',
            $unavailable->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => 'm'])->errorCode,
        );

        $timeout = new OpenAiCompatibleAdapter(
            static fn (): array => ['status' => 0, 'body' => '', 'error' => 'Timed out', 'timedOut' => true],
            $this->publicGuard(),
        );
        $this->assertSame(
            'PROVIDER_TIMEOUT',
            $timeout->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://custom.example.com/v1', 'model' => 'm'])->errorCode,
        );
    }

    public function testOpenAiCompatibleListModelsAndTestConnection(): void
    {
        $adapter = new OpenAiCompatibleAdapter(
            fn (string $method, string $url): array => str_ends_with($url, '/models')
                ? $this->okJson(['data' => [['id' => 'z-model'], ['id' => 'a-model'], ['id' => 'a-model']]])
                : ['status' => 404, 'body' => '', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );

        $list = $adapter->listModels(['baseUrl' => 'https://custom.example.com/v1']);
        $this->assertTrue($list['ok']);
        $this->assertSame(['a-model', 'z-model'], $list['models']);

        $conn = $adapter->testConnection(['baseUrl' => 'https://custom.example.com/v1']);
        $this->assertTrue($conn['ok']);

        $blockedConn = (new OpenAiCompatibleAdapter(null, $this->blockedGuard()))->testConnection(['baseUrl' => 'https://internal.local']);
        $this->assertFalse($blockedConn['ok']);
    }

    // -------------------------------------------------------------------------
    // OpenAiImageAdapter
    // -------------------------------------------------------------------------

    public function testOpenAiImageAdapterSuccessAndContract(): void
    {
        $seen = [];
        $adapter = new OpenAiImageAdapter(
            function (string $method, string $url, array $headers) use (&$seen): array {
                $seen[] = compact('method', 'url', 'headers');
                if ($method === 'GET') {
                    return $this->okJson(['data' => [['id' => 'gpt-image-1'], ['id' => 'dall-e-3']]]);
                }

                return $this->okJson(['data' => [['b64_json' => base64_encode(self::PNG_BYTES)]]]);
            },
            $this->publicGuard(),
        );

        $this->assertSame('openai', $adapter->driver());

        $result = $adapter->transform($this->job(), ['id' => 'oa1', 'model' => 'gpt-image-1', 'editsPath' => '/override-ignored']);
        $this->assertTrue($result->ok);
        $this->assertSame('https://api.openai.com/v1/images/edits', $seen[0]['url']);
        $this->assertContains('Authorization: Bearer test-secret-key', $seen[0]['headers']);

        $list = $adapter->listModels([]);
        $this->assertTrue($list['ok']);
        $this->assertSame(['dall-e-3', 'gpt-image-1'], $list['models']);

        $conn = $adapter->testConnection([]);
        $this->assertTrue($conn['ok']);
    }

    public function testOpenAiImageAdapterRequiresApiKey(): void
    {
        putenv(ApiKey::ENV_NAME . '=');
        $adapter = new OpenAiImageAdapter(
            fn (): array => $this->okJson([]),
            $this->publicGuard(),
        );

        $this->assertSame('NOT_CONFIGURED', $adapter->transform($this->job(), ['id' => 'oa1', 'model' => 'gpt-image-1'])->errorCode);
        $this->assertFalse($adapter->testConnection([])['ok']);
        $this->assertFalse($adapter->listModels([])['ok']);
    }

    // -------------------------------------------------------------------------
    // ReplicateAdapter
    // -------------------------------------------------------------------------

    public function testReplicateModelSlugCreatePollAndDownloadSuccess(): void
    {
        /** @var list<array{method: string, url: string, headers: list<string>, body: array<string, mixed>|string|null}> $calls */
        $calls = [];
        $sleeps = [];
        $adapter = new ReplicateAdapter(
            function (string $method, string $url, array $headers, array|string|null $body) use (&$calls): array {
                $calls[] = compact('method', 'url', 'headers', 'body');
                if ($method === 'POST') {
                    return $this->okJson([
                        'id' => 'pred-123',
                        'status' => 'starting',
                        'urls' => ['get' => 'https://api.replicate.com/v1/predictions/pred-123'],
                    ], 201);
                }
                if ($url === 'https://api.replicate.com/v1/predictions/pred-123') {
                    return $this->okJson([
                        'id' => 'pred-123',
                        'status' => 'succeeded',
                        'output' => ['https://replicate.delivery/out/result.png'],
                    ]);
                }

                return ['status' => 200, 'body' => self::PNG_BYTES, 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
            static function (int $us) use (&$sleeps): void {
                $sleeps[] = $us;
            },
        );

        $this->assertSame('replicate', $adapter->driver());

        $result = $adapter->transform($this->job(), ['id' => 'rep1', 'model' => 'black-forest-labs/flux-kontext']);
        $this->assertTrue($result->ok);
        $this->assertSame('completed', $result->status);
        $this->assertSame('pred-123', $result->providerRequestId);
        $this->assertSame('image/png', $result->mimeType);
        $this->assertNotNull($result->outputImagePath);
        $this->assertSame(self::PNG_BYTES, file_get_contents($result->outputImagePath));
        $this->assertSame([1_000_000], $sleeps);

        $this->assertSame('https://api.replicate.com/v1/models/black-forest-labs/flux-kontext/predictions', $calls[0]['url']);
        $this->assertIsString($calls[0]['body']);
        $decodedBody = json_decode($calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertStringStartsWith('data:image/', $decodedBody['input']['image']);
        $this->assertSame('Wild west saloon', $decodedBody['input']['prompt']);
        $this->assertSame('blurry', $decodedBody['input']['negative_prompt']);
        $this->assertArrayNotHasKey('version', $decodedBody);

        // Ensure Bearer token is NOT forwarded to output download CDN.
        $this->assertSame('GET', $calls[2]['method']);
        $this->assertSame('https://replicate.delivery/out/result.png', $calls[2]['url']);
        $this->assertSame([], $calls[2]['headers']);
    }

    public function testReplicateVersionIdAndStringOutputSuccess(): void
    {
        /** @var list<array{method: string, url: string, body: array<string, mixed>|string|null}> $calls */
        $calls = [];
        $adapter = new ReplicateAdapter(
            function (string $method, string $url, array $headers, array|string|null $body) use (&$calls): array {
                $calls[] = compact('method', 'url', 'body');
                if ($method === 'POST') {
                    return $this->okJson([
                        'id' => 'pred-ver',
                        'status' => 'succeeded',
                        'output' => 'https://replicate.delivery/out/single.jpg',
                    ], 201);
                }

                return ['status' => 200, 'body' => 'JPGDATA', 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
            static function (): void {
            },
        );

        $result = $adapter->transform($this->job(), ['id' => 'rep-ver', 'model' => 'owner/model:abc123version']);
        $this->assertTrue($result->ok);
        $this->assertSame('https://api.replicate.com/v1/predictions', $calls[0]['url']);
        $this->assertIsString($calls[0]['body']);
        $decodedBody = json_decode($calls[0]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('abc123version', $decodedBody['version']);
        $this->assertSame('image/jpeg', $result->mimeType);
    }

    public function testReplicateMissingKeyModelAndSsrfBlocks(): void
    {
        $adapter = new ReplicateAdapter(fn (): array => $this->okJson([]), $this->publicGuard(), static function (): void {
        });
        $this->assertSame('NOT_CONFIGURED', $adapter->transform($this->job(), ['id' => 'r', 'model' => ''])->errorCode);

        putenv(ApiKey::ENV_NAME . '=');
        $this->assertSame('NOT_CONFIGURED', $adapter->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);
        putenv(ApiKey::ENV_NAME . '=test-secret-key');

        $blockedBase = new ReplicateAdapter(fn (): array => $this->okJson([]), $this->blockedGuard(), static function (): void {
        });
        $this->assertSame(
            'SSRF_BLOCKED',
            $blockedBase->transform($this->job(), ['id' => 'r', 'model' => 'owner/name', 'baseUrl' => 'https://internal.local'])->errorCode,
        );

        $blockedPoll = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p1', 'status' => 'starting', 'urls' => ['get' => 'http://10.0.0.1/poll']], 201),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('SSRF_BLOCKED', $blockedPoll->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);

        $blockedOutput = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p1', 'status' => 'succeeded', 'output' => 'http://169.254.169.254/secret'], 201),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('SSRF_BLOCKED', $blockedOutput->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);
    }

    public function testReplicateBlocksCrossOriginPollUrlWithoutSendingAuthHeader(): void
    {
        $badPollUrls = [
            'https://evil.example.com/poll',
            'https://api.replicate.com:8443/v1/predictions/p1',
            'http://api.replicate.com/v1/predictions/p1',
            'https://user:pass@api.replicate.com/v1/predictions/p1',
        ];

        foreach ($badPollUrls as $badPollUrl) {
            /** @var list<string> $requestedUrls */
            $requestedUrls = [];
            $adapter = new ReplicateAdapter(
                function (string $method, string $url) use (&$requestedUrls, $badPollUrl): array {
                    $requestedUrls[] = $url;

                    return $this->okJson([
                        'id' => 'p1',
                        'status' => 'starting',
                        'urls' => ['get' => $badPollUrl],
                    ], 201);
                },
                $this->publicGuard(),
                static function (): void {
                },
            );

            $result = $adapter->transform($this->job(), ['id' => 'r', 'model' => 'owner/name']);
            $this->assertSame('SSRF_BLOCKED', $result->errorCode, 'Expected SSRF_BLOCKED for ' . $badPollUrl);
            $this->assertCount(1, $requestedUrls, 'No poll request should be sent for ' . $badPollUrl);
            $this->assertNotContains($badPollUrl, $requestedUrls);
        }
    }

    public function testReplicateRateLimitTimeoutFailedCanceledAndTestConnection(): void
    {
        $rate = new ReplicateAdapter(
            static fn (): array => ['status' => 429, 'body' => '', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_RATE_LIMIT', $rate->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);

        $timedOutHttp = new ReplicateAdapter(
            static fn (): array => ['status' => 0, 'body' => '', 'error' => 'Timed out', 'timedOut' => true],
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_TIMEOUT', $timedOutHttp->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);

        $pollTimeout = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p-loop', 'status' => 'processing'], 200),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame(
            'PROVIDER_TIMEOUT',
            $pollTimeout->transform($this->job(), ['id' => 'r', 'model' => 'owner/name', 'timeoutSeconds' => 5])->errorCode,
        );

        $failed = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p-fail', 'status' => 'failed', 'error' => 'boom'], 200),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_ERROR', $failed->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);

        $canceled = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p-cancel', 'status' => 'canceled'], 200),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_ERROR', $canceled->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);

        $seenUrl = '';
        $connAdapter = new ReplicateAdapter(
            function (string $method, string $url) use (&$seenUrl): array {
                $seenUrl = $url;

                return $this->okJson(['username' => 'photobooth']);
            },
            $this->publicGuard(),
        );
        $this->assertTrue($connAdapter->testConnection([])['ok']);
        $this->assertSame('https://api.replicate.com/v1/account', $seenUrl);
    }

    // -------------------------------------------------------------------------
    // ComfyUiAdapter
    // -------------------------------------------------------------------------

    public function testComfyUiUploadQueuePollViewSuccessWithJsonEscapedPrompt(): void
    {
        /** @var list<array{method: string, url: string, headers: list<string>, body: array<string, mixed>|string|null}> $calls */
        $calls = [];
        $historyCalls = 0;
        $sleeps = [];
        $prompt = "Retro \"saloon\" portrait\nwith \\backslash\\ and neon lights";
        $negative = 'blurry "text"';

        $adapter = new ComfyUiAdapter(
            function (string $method, string $url, array $headers, array|string|null $body) use (&$calls, &$historyCalls): array {
                $calls[] = compact('method', 'url', 'headers', 'body');
                if (str_ends_with($url, '/upload/image')) {
                    return $this->okJson(['name' => 'uploaded_src.jpg', 'subfolder' => '', 'type' => 'input']);
                }
                if (str_ends_with($url, '/prompt')) {
                    return $this->okJson(['prompt_id' => 'pid-99']);
                }
                if (str_ends_with($url, '/history/pid-99')) {
                    $historyCalls++;
                    if ($historyCalls === 1) {
                        return $this->okJson([]);
                    }

                    return $this->okJson([
                        'pid-99' => [
                            'outputs' => [
                                '8' => [
                                    'images' => [
                                        ['filename' => 'out_001.png', 'subfolder' => 'sub', 'type' => 'output'],
                                    ],
                                ],
                            ],
                        ],
                    ]);
                }
                if (str_contains($url, '/view?')) {
                    return ['status' => 200, 'body' => self::PNG_BYTES, 'error' => null, 'timedOut' => false];
                }

                return ['status' => 404, 'body' => '', 'error' => null, 'timedOut' => false];
            },
            new UrlGuard(),
            static function (int $us) use (&$sleeps): void {
                $sleeps[] = $us;
            },
        );

        $this->assertSame('comfyui', $adapter->driver());

        $result = $adapter->transform($this->job($prompt, $negative), ['id' => 'comfy-1']);
        $this->assertTrue($result->ok);
        $this->assertSame('completed', $result->status);
        $this->assertSame('pid-99', $result->providerRequestId);
        $this->assertSame('image/png', $result->mimeType);
        $this->assertNotNull($result->outputImagePath);
        $this->assertSame(self::PNG_BYTES, file_get_contents($result->outputImagePath));
        $this->assertSame([1_000_000], $sleeps);

        // Verify optional Bearer auth header sent when PHOTOBOOTH_AI_API_KEY is set.
        $this->assertContains('Authorization: Bearer test-secret-key', $calls[0]['headers']);
        $this->assertContains('Authorization: Bearer test-secret-key', $calls[1]['headers']);

        // Verify JSON escaping in queued workflow payload.
        $this->assertIsString($calls[1]['body']);
        $queued = json_decode($calls[1]['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('uploaded_src.jpg', $queued['prompt']['1']['inputs']['image']);
        $this->assertSame($prompt, $queued['prompt']['3']['inputs']['text']);
        $this->assertSame($negative, $queued['prompt']['4']['inputs']['text']);

        // Verify /view query string parameters.
        $this->assertStringContainsString('filename=out_001.png', $calls[4]['url']);
        $this->assertStringContainsString('subfolder=sub', $calls[4]['url']);
        $this->assertStringContainsString('type=output', $calls[4]['url']);
    }

    public function testComfyUiOmitsAuthHeaderWhenNoApiKey(): void
    {
        putenv(ApiKey::ENV_NAME . '=');
        $seenHeaders = null;
        $adapter = new ComfyUiAdapter(
            function (string $method, string $url, array $headers) use (&$seenHeaders): array {
                $seenHeaders = $headers;

                return $this->okJson(['system' => []]);
            },
            new UrlGuard(),
        );

        $conn = $adapter->testConnection([]);
        $this->assertTrue($conn['ok']);
        $this->assertSame([], $seenHeaders);
    }

    public function testComfyUiBlocksSsrfAndMissingOrTraversalWorkflow(): void
    {
        $blocked = new ComfyUiAdapter(fn (): array => $this->okJson([]), $this->blockedGuard());
        $this->assertSame(
            'SSRF_BLOCKED',
            $blocked->transform($this->job(), ['id' => 'c', 'baseUrl' => 'https://internal.local'])->errorCode,
        );
        $this->assertFalse($blocked->testConnection(['baseUrl' => 'https://internal.local'])['ok']);

        $adapter = new ComfyUiAdapter(fn (): array => $this->okJson([]), new UrlGuard());
        $this->assertSame(
            'WORKFLOW_MISSING',
            $adapter->transform($this->job(), ['id' => 'c', 'workflowTemplate' => '../../composer.json'])->errorCode,
        );
        $this->assertSame(
            'WORKFLOW_MISSING',
            $adapter->transform($this->job(), ['id' => 'c', 'workflowTemplate' => $this->dir . '/does-not-exist.json'])->errorCode,
        );

        $outsideWorkflow = $this->dir . '/outside-workflow.json';
        file_put_contents($outsideWorkflow, '{}');
        $this->assertSame(
            'WORKFLOW_MISSING',
            $adapter->transform($this->job(), ['id' => 'c', 'workflowTemplate' => $outsideWorkflow])->errorCode,
        );
    }

    public function testAdaptersSanitizeTraversalThemeIdWithinOutputDir(): void
    {
        $outDirReal = realpath($this->dir . '/out');
        $this->assertIsString($outDirReal);

        $traversalJob = new AiJob(
            jobId: '../../ai_0123456789ab',
            clientRequestId: 'req-traversal',
            sourceImagePath: $this->source,
            themeId: '../../../evil',
            prompt: 'test prompt',
            providerOptions: ['aiOutputDir' => $this->dir . '/out'],
        );

        $replicate = new ReplicateAdapter(
            function (string $method): array {
                if ($method === 'POST') {
                    return $this->okJson([
                        'id' => 'pred-safe',
                        'status' => 'succeeded',
                        'output' => 'https://replicate.delivery/out/safe.png',
                    ], 201);
                }

                return ['status' => 200, 'body' => self::PNG_BYTES, 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
            static function (): void {
            },
        );
        $repResult = $replicate->transform($traversalJob, ['id' => 'rep-safe', 'model' => 'owner/name']);
        $this->assertTrue($repResult->ok);
        $this->assertNotNull($repResult->outputImagePath);
        $this->assertSame($outDirReal, dirname($repResult->outputImagePath));
        $this->assertSame('ai_0123456789ab_evil.png', basename($repResult->outputImagePath));

        $comfy = new ComfyUiAdapter(
            function (string $method, string $url): array {
                if (str_ends_with($url, '/upload/image')) {
                    return $this->okJson(['name' => 'src.jpg']);
                }
                if (str_ends_with($url, '/prompt')) {
                    return $this->okJson(['prompt_id' => 'pid-safe']);
                }
                if (str_ends_with($url, '/history/pid-safe')) {
                    return $this->okJson([
                        'pid-safe' => [
                            'outputs' => [
                                '8' => ['images' => [['filename' => 'safe.png', 'subfolder' => '', 'type' => 'output']]],
                            ],
                        ],
                    ]);
                }

                return ['status' => 200, 'body' => self::PNG_BYTES, 'error' => null, 'timedOut' => false];
            },
            new UrlGuard(),
            static function (): void {
            },
        );
        $comfyResult = $comfy->transform($traversalJob, ['id' => 'comfy-safe']);
        $this->assertTrue($comfyResult->ok);
        $this->assertNotNull($comfyResult->outputImagePath);
        $this->assertSame($outDirReal, dirname($comfyResult->outputImagePath));
        $this->assertSame('ai_0123456789ab_evil.png', basename($comfyResult->outputImagePath));

        $openAiCompat = new OpenAiCompatibleAdapter(
            fn (): array => $this->okJson(['data' => [['b64_json' => base64_encode(self::PNG_BYTES)]]]),
            $this->publicGuard(),
        );
        $compatResult = $openAiCompat->transform($traversalJob, [
            'id' => 'compat-safe',
            'baseUrl' => 'https://custom.example.com/v1',
            'model' => 'img-edit-1',
        ]);
        $this->assertTrue($compatResult->ok);
        $this->assertNotNull($compatResult->outputImagePath);
        $this->assertSame($outDirReal, dirname($compatResult->outputImagePath));
        $this->assertSame('ai_0123456789ab_evil.png', basename($compatResult->outputImagePath));
    }

    public function testComfyUiMapsRateLimitTimeoutAndExecutionError(): void
    {
        $rate = new ComfyUiAdapter(
            static fn (): array => ['status' => 429, 'body' => '', 'error' => null, 'timedOut' => false],
            new UrlGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_RATE_LIMIT', $rate->transform($this->job(), ['id' => 'c'])->errorCode);

        $timeoutHttp = new ComfyUiAdapter(
            static fn (): array => ['status' => 0, 'body' => '', 'error' => 'Timed out', 'timedOut' => true],
            new UrlGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_TIMEOUT', $timeoutHttp->transform($this->job(), ['id' => 'c'])->errorCode);

        $pollTimeout = new ComfyUiAdapter(
            function (string $method, string $url): array {
                if (str_ends_with($url, '/upload/image')) {
                    return $this->okJson(['name' => 'src.jpg']);
                }
                if (str_ends_with($url, '/prompt')) {
                    return $this->okJson(['prompt_id' => 'pid-loop']);
                }

                return $this->okJson([]);
            },
            new UrlGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_TIMEOUT', $pollTimeout->transform($this->job(), ['id' => 'c', 'timeoutSeconds' => 5])->errorCode);

        $execError = new ComfyUiAdapter(
            function (string $method, string $url): array {
                if (str_ends_with($url, '/upload/image')) {
                    return $this->okJson(['name' => 'src.jpg']);
                }
                if (str_ends_with($url, '/prompt')) {
                    return $this->okJson(['prompt_id' => 'pid-err']);
                }

                return $this->okJson(['pid-err' => ['status' => ['status_str' => 'error']]]);
            },
            new UrlGuard(),
            static function (): void {
            },
        );
        $this->assertSame('PROVIDER_ERROR', $execError->transform($this->job(), ['id' => 'c'])->errorCode);
    }

    public function testReplicateListModelsFromImageCollectionAndErrors(): void
    {
        $seenUrl = '';
        $adapter = new ReplicateAdapter(
            function (string $method, string $url) use (&$seenUrl): array {
                $seenUrl = $method . ' ' . $url;

                return $this->okJson([
                    'models' => [
                        ['owner' => 'black-forest-labs', 'name' => 'flux-schnell'],
                        ['owner' => 'black-forest-labs', 'name' => 'flux-dev'],
                        ['owner' => 'black-forest-labs', 'name' => 'flux-schnell'],
                        ['owner' => '', 'name' => 'invalid'],
                    ],
                ]);
            },
            $this->publicGuard(),
        );
        $list = $adapter->listModels([]);
        $this->assertSame('GET https://api.replicate.com/v1/collections/image-generation', $seenUrl);
        $this->assertTrue($list['ok']);
        $this->assertSame(['black-forest-labs/flux-dev', 'black-forest-labs/flux-schnell'], $list['models']);

        $blocked = new ReplicateAdapter(fn (): array => $this->okJson([]), $this->blockedGuard());
        $this->assertFalse($blocked->listModels(['baseUrl' => 'https://internal.local'])['ok']);

        putenv(ApiKey::ENV_NAME . '=');
        $this->assertFalse($adapter->listModels([])['ok']);
    }

    public function testComfyUiListModelsDirectAndLegacyFallback(): void
    {
        $direct = new ComfyUiAdapter(
            function (string $method, string $url): array {
                $this->assertSame('GET', $method);
                $this->assertSame('http://127.0.0.1:8188/models/checkpoints', $url);

                return $this->okJson(['sd_xl_base_1.0.safetensors', 'flux1-schnell.safetensors', 'sd_xl_base_1.0.safetensors']);
            },
            new UrlGuard(),
        );
        $resDirect = $direct->listModels([]);
        $this->assertTrue($resDirect['ok']);
        $this->assertSame(['flux1-schnell.safetensors', 'sd_xl_base_1.0.safetensors'], $resDirect['models']);

        $calls = [];
        $legacy = new ComfyUiAdapter(
            function (string $method, string $url) use (&$calls): array {
                $calls[] = $method . ' ' . $url;
                if (str_ends_with($url, '/models/checkpoints')) {
                    return ['status' => 404, 'body' => 'Not found', 'error' => null, 'timedOut' => false];
                }

                return $this->okJson([
                    'CheckpointLoaderSimple' => [
                        'input' => [
                            'required' => [
                                'ckpt_name' => [['v1-5.safetensors', 'sdxl.safetensors'], []],
                            ],
                        ],
                    ],
                ]);
            },
            new UrlGuard(),
        );
        $resLegacy = $legacy->listModels([]);
        $this->assertTrue($resLegacy['ok']);
        $this->assertSame(['sdxl.safetensors', 'v1-5.safetensors'], $resLegacy['models']);
        $this->assertSame([
            'GET http://127.0.0.1:8188/models/checkpoints',
            'GET http://127.0.0.1:8188/object_info/CheckpointLoaderSimple',
        ], $calls);

        $blocked = new ComfyUiAdapter(fn (): array => $this->okJson([]), $this->blockedGuard());
        $this->assertFalse($blocked->listModels(['baseUrl' => 'https://internal.local'])['ok']);
    }

    public function testOpenRouterTransformB64AndUrlSuccess(): void
    {
        $seen = [];
        $b64Adapter = new OpenRouterAdapter(
            function (string $method, string $url, array $headers, mixed $body) use (&$seen): array {
                $seen = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];

                return $this->okJson([
                    'data' => [
                        ['b64_json' => base64_encode(self::PNG_BYTES)],
                    ],
                ]);
            },
            $this->publicGuard(),
        );
        $resB64 = $b64Adapter->transform($this->job(), ['id' => 'or-main', 'model' => 'bytedance-seed/seedream-4.5']);
        $this->assertTrue($resB64->ok);
        $this->assertSame('POST', $seen['method']);
        $this->assertSame('https://openrouter.ai/api/v1/images', $seen['url']);
        $this->assertIsString($seen['body']);
        $payload = json_decode($seen['body'], true);
        $this->assertIsArray($payload);
        $this->assertSame('bytedance-seed/seedream-4.5', $payload['model']);
        $this->assertSame('b64_json', $payload['response_format']);
        $this->assertIsArray($payload['input_references']);
        $this->assertStringStartsWith('data:image/', (string) $payload['input_references'][0]);
        $this->assertNotNull($resB64->outputImagePath);
        $this->assertSame(self::PNG_BYTES, file_get_contents($resB64->outputImagePath));

        $downloadHeaders = null;
        $urlAdapter = new OpenRouterAdapter(
            function (string $method, string $url, array $headers) use (&$downloadHeaders): array {
                if ($method === 'POST') {
                    return $this->okJson([
                        'data' => [
                            ['url' => 'https://cdn.openrouter.ai/out/result.png'],
                        ],
                    ]);
                }
                $downloadHeaders = $headers;

                return ['status' => 200, 'body' => self::PNG_BYTES, 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
        );
        $resUrl = $urlAdapter->transform($this->job(), ['id' => 'or-main', 'model' => 'google/gemini-2.5-flash-image']);
        $this->assertTrue($resUrl->ok);
        $this->assertSame([], $downloadHeaders);
    }

    public function testOpenRouterErrors402RateLimitSafetyAndSsrf(): void
    {
        $budget = new OpenRouterAdapter(
            fn (): array => ['status' => 402, 'body' => 'Payment required', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('BUDGET_EXCEEDED', $budget->transform($this->job(), ['model' => 'm'])->errorCode);

        $rate = new OpenRouterAdapter(
            fn (): array => ['status' => 429, 'body' => 'Rate limited', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('PROVIDER_RATE_LIMIT', $rate->transform($this->job(), ['model' => 'm'])->errorCode);

        $safety = new OpenRouterAdapter(
            fn (): array => ['status' => 400, 'body' => '{"error":"content moderation policy"}', 'error' => null, 'timedOut' => false],
            $this->publicGuard(),
        );
        $this->assertSame('SAFETY_BLOCKED', $safety->transform($this->job(), ['model' => 'm'])->errorCode);

        $blocked = new OpenRouterAdapter(fn (): array => $this->okJson([]), $this->blockedGuard());
        $this->assertSame('SSRF_BLOCKED', $blocked->transform($this->job(), ['model' => 'm', 'baseUrl' => 'https://internal.local'])->errorCode);

        putenv(ApiKey::ENV_NAME . '=');
        $this->assertSame('NOT_CONFIGURED', $budget->transform($this->job(), ['model' => 'm'])->errorCode);
    }

    public function testOpenRouterListModelsAndKeyBudget(): void
    {
        $adapter = new OpenRouterAdapter(
            function (string $method, string $url): array {
                if (str_ends_with($url, '/images/models')) {
                    return $this->okJson([
                        'data' => [
                            [
                                'id' => 'text/only-model',
                                'input_modalities' => [['type' => 'text']],
                            ],
                            [
                                'id' => 'bytedance-seed/seedream-4.5',
                                'input_modalities' => [['type' => 'text'], ['type' => 'image']],
                            ],
                            [
                                'id' => 'google/gemini-2.5-flash-image',
                                'input_modalities' => ['text', 'image'],
                            ],
                        ],
                    ]);
                }
                if (str_ends_with($url, '/key')) {
                    return $this->okJson([
                        'data' => [
                            'limit' => 5.0,
                            'limit_remaining' => 3.45,
                            'usage' => 1.55,
                        ],
                    ]);
                }

                return ['status' => 404, 'body' => '', 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
        );

        $list = $adapter->listModels([]);
        $this->assertTrue($list['ok']);
        $this->assertSame(['bytedance-seed/seedream-4.5', 'google/gemini-2.5-flash-image'], $list['models']);

        $budget = $adapter->getKeyBudget([]);
        $this->assertTrue($budget['ok']);
        $this->assertSame(5.0, $budget['limit']);
        $this->assertSame(3.45, $budget['limitRemaining']);
        $this->assertSame(1.55, $budget['usage']);
        $this->assertSame('Restbudget: $3.45 / $5.00', $budget['message']);

        $conn = $adapter->testConnection([]);
        $this->assertTrue($conn['ok']);
        $this->assertSame('Restbudget: $3.45 / $5.00', $conn['message']);
    }

    public function testComfyUiInjectsConfiguredModelAndFailsFastWhenCompletedWithoutImages(): void
    {
        $queuedBody = '';
        $historyCalls = 0;
        $adapter = new ComfyUiAdapter(
            function (string $method, string $url, array $headers, array|string|null $body) use (&$queuedBody, &$historyCalls): array {
                if (str_ends_with($url, '/upload/image')) {
                    return $this->okJson(['name' => 'in.jpg']);
                }
                if (str_ends_with($url, '/prompt')) {
                    $queuedBody = is_string($body) ? $body : '';

                    return $this->okJson(['prompt_id' => 'pid-noimg']);
                }
                if (str_contains($url, '/history/pid-noimg')) {
                    $historyCalls++;

                    return $this->okJson(['pid-noimg' => ['status' => ['completed' => true, 'status_str' => 'success'], 'outputs' => []]]);
                }

                return ['status' => 404, 'body' => '', 'error' => null, 'timedOut' => false];
            },
            new UrlGuard(),
            static function (): void {
            },
        );

        $res = $adapter->transform($this->job(), ['id' => 'c', 'model' => 'sdxl-custom.safetensors']);
        $this->assertFalse($res->ok);
        $this->assertSame('PROVIDER_ERROR', $res->errorCode);
        $this->assertSame(1, $historyCalls);
        $this->assertStringContainsString('sdxl-custom.safetensors', $queuedBody);
    }

    public function testCloudAdaptersBlockLoopbackDownloadUrlsAndMapDownloadRateLimit(): void
    {
        $openRouterLoopback = new OpenRouterAdapter(
            fn (): array => $this->okJson(['data' => [['url' => 'http://127.0.0.1:8080/api/settings.php']]]),
            $this->publicGuard(),
        );
        $this->assertSame('SSRF_BLOCKED', $openRouterLoopback->transform($this->job(), ['id' => 'or', 'model' => 'm'])->errorCode);

        $openRouterRate = new OpenRouterAdapter(
            function (string $method): array {
                if ($method === 'POST') {
                    return $this->okJson(['data' => [['url' => 'https://cdn.example.com/out.png']]]);
                }

                return ['status' => 429, 'body' => '', 'error' => null, 'timedOut' => false];
            },
            $this->publicGuard(),
        );
        $this->assertSame('PROVIDER_RATE_LIMIT', $openRouterRate->transform($this->job(), ['id' => 'or', 'model' => 'm'])->errorCode);

        $replicateLoopback = new ReplicateAdapter(
            fn (): array => $this->okJson(['id' => 'p1', 'status' => 'succeeded', 'output' => 'http://127.0.0.1:8080/secret'], 201),
            $this->publicGuard(),
            static function (): void {
            },
        );
        $this->assertSame('SSRF_BLOCKED', $replicateLoopback->transform($this->job(), ['id' => 'r', 'model' => 'owner/name'])->errorCode);
    }
}
