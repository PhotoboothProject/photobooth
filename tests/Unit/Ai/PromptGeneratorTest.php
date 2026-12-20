<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\ApiKey;
use Photobooth\Ai\PromptGenerator;
use PHPUnit\Framework\TestCase;

final class PromptGeneratorTest extends TestCase
{
    private string|false $previousApiKey = false;

    protected function setUp(): void
    {
        $this->previousApiKey = getenv(ApiKey::ENV_NAME);
        putenv(ApiKey::ENV_NAME . '=');
    }

    protected function tearDown(): void
    {
        putenv($this->previousApiKey === false ? ApiKey::ENV_NAME : ApiKey::ENV_NAME . '=' . $this->previousApiKey);
    }
    public function testGeminiDecodesEntitiesParsesFencedJsonAndUsesTextModel(): void
    {
        $seen = [];
        $http = static function (string $method, string $url, array $headers, array|string|null $body, int $timeout) use (&$seen): array {
            $seen = compact('method', 'url', 'headers', 'body', 'timeout');
            $json = "```json\n" . json_encode([
                'name' => 'Lina 18th Neon Party Extra Long Name Over Forty Chars',
                'slug' => 'Lina 18th!!',
                'prompt' => 'Edit this photo into a {neon|disco|pastel} birthday party. No other people in the background.',
                'negativePrompt' => 'extra people, overexposed',
            ], JSON_THROW_ON_ERROR) . "\n```";

            return [
                'status' => 200,
                'body' => json_encode([
                    'candidates' => [
                        ['content' => ['parts' => [['text' => $json]]]],
                    ],
                ], JSON_THROW_ON_ERROR),
                'error' => null,
                'timedOut' => false,
            ];
        };

        $generator = new PromptGenerator($http, static fn (string $url): ?string => null);
        $result = $generator->generate([
            'ui' => ['language' => 'de'],
            'event' => ['textLeft' => 'Lina&rsquo;s', 'textRight' => 'Party', 'symbol' => 'fa-birthday-cake'],
            'start_screen' => ['title' => 'Lina&rsquo;s', 'subtitle' => '18th Birthday'],
            'ai' => [
                'provider' => 'gemini',
                'api_key' => 'test-key-123',
                'model' => 'gemini-3.1-flash-lite-image',
                'text_model' => 'gemini-2.5-flash',
                'timeout_seconds' => 30,
            ],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('gemini-2.5-flash', $result['model'] ?? null);
        $this->assertSame(40, mb_strlen((string) ($result['name'] ?? '')));
        $this->assertSame('lina-18th', $result['slug'] ?? null);
        $this->assertIsString($seen['url'] ?? null);
        $this->assertStringContainsString('gemini-2.5-flash:generateContent', $seen['url']);
        $this->assertIsArray($seen['headers'] ?? null);
        $this->assertContains('x-goog-api-key: test-key-123', $seen['headers']);
        $this->assertIsString($seen['body']);
        $decodedBody = json_decode($seen['body'], true);
        $this->assertIsArray($decodedBody);
        $sentText = (string) ($decodedBody['contents'][0]['parts'][0]['text'] ?? '');
        $this->assertStringContainsString('Lina’s', $sentText);
        $this->assertStringNotContainsString('&rsquo;', $sentText);
    }

    public function testOpenAiRequiresTextModelAndCallsChatCompletions(): void
    {
        $generator = new PromptGenerator(
            static fn (): array => ['status' => 500, 'body' => '', 'error' => 'should not be called', 'timedOut' => false],
            static fn (): ?string => null,
        );

        $missing = $generator->generate([
            'ai' => ['provider' => 'openai', 'api_key' => 'sk-test', 'model' => 'gpt-image-1', 'text_model' => ''],
        ]);
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('text_model', (string) ($missing['message'] ?? ''));

        $seenUrl = '';
        $okGen = new PromptGenerator(
            static function (string $m, string $u) use (&$seenUrl): array {
                $seenUrl = $u;

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'choices' => [
                            ['message' => ['content' => json_encode([
                                'name' => 'Gala',
                                'slug' => 'gala',
                                'prompt' => 'Edit this photo into a gala.',
                                'negativePrompt' => 'crowd',
                            ], JSON_THROW_ON_ERROR)]],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'error' => null,
                    'timedOut' => false,
                ];
            },
            static fn (): ?string => null,
        );

        $res = $okGen->generate([
            'ai' => ['provider' => 'openrouter', 'api_key' => 'or-test', 'model' => 'img-model', 'text_model' => 'openai/gpt-4o-mini'],
        ]);
        $this->assertTrue($res['ok']);
        $this->assertSame('https://openrouter.ai/api/v1/chat/completions', $seenUrl);
        $this->assertSame('gala', $res['slug'] ?? null);
    }

    public function testNonTextProviderReturnsError(): void
    {
        $generator = new PromptGenerator(
            static fn (): array => ['status' => 500, 'body' => '', 'error' => 'unused', 'timedOut' => false],
            static fn (): ?string => null,
        );
        $res = $generator->generate([
            'ai' => ['provider' => 'comfyui', 'api_key' => 'tok', 'model' => 'ckpt.safetensors'],
        ]);

        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('does not support text prompt generation', (string) ($res['message'] ?? ''));
    }

    public function testGeminiSkipsThoughtParts(): void
    {
        $http = static fn (): array => [
            'status' => 200,
            'body' => json_encode([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                ['thought' => true, 'text' => 'Let me think carefully...'],
                                ['text' => json_encode([
                                    'name' => 'Disco Night',
                                    'slug' => 'disco-night',
                                    'prompt' => 'Edit this photo into a {retro|neon|gold} disco night. No other people in the background.',
                                    'negativePrompt' => 'crowd, overexposed',
                                ], JSON_THROW_ON_ERROR)],
                            ],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
            'error' => null,
            'timedOut' => false,
        ];

        $generator = new PromptGenerator($http, static fn (): ?string => null);
        $result = $generator->generate([
            'ai' => ['provider' => 'gemini', 'api_key' => 'k', 'text_model' => 'gemini-flash-latest'],
        ]);

        $this->assertTrue($result['ok']);
        $this->assertSame('Disco Night', $result['name'] ?? null);
        $this->assertSame('disco-night', $result['slug'] ?? null);
    }

    public function testOpenAiCompatibleDoesNotDuplicateV1Path(): void
    {
        /** @var list<string> $seenUrls */
        $seenUrls = [];
        $http = static function (string $method, string $url) use (&$seenUrls): array {
            $seenUrls[] = $url;

            return [
                'status' => 200,
                'body' => json_encode([
                    'choices' => [['message' => ['content' => json_encode(['name' => 'Party', 'slug' => 'party', 'prompt' => 'Edit this photo...'])]]],
                ], JSON_THROW_ON_ERROR),
                'error' => null,
                'timedOut' => false,
            ];
        };

        $generator = new PromptGenerator($http, static fn (): ?string => null);
        $res1 = $generator->generate([
            'ai' => ['provider' => 'openai_compatible', 'api_key' => 'k', 'text_model' => 'gpt-4o-mini', 'base_url' => 'https://proxy.example.com/v1'],
        ]);
        $res2 = $generator->generate([
            'ai' => ['provider' => 'openai_compatible', 'api_key' => 'k', 'text_model' => 'gpt-4o-mini', 'base_url' => 'https://proxy.example.com'],
        ]);

        $this->assertTrue($res1['ok']);
        $this->assertTrue($res2['ok']);
        $this->assertSame('https://proxy.example.com/v1/chat/completions', $seenUrls[0]);
        $this->assertSame('https://proxy.example.com/v1/chat/completions', $seenUrls[1]);
    }
}
