<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\ApiKey;
use Photobooth\Ai\PromptGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $this->assertStringContainsString('Event text: Lina’s Party', $sentText);
        $this->assertStringContainsString('Event icon symbol: fa-birthday-cake', $sentText);
        $this->assertStringContainsString('Start screen title: Lina’s', $sentText);
        $this->assertStringContainsString('Start screen subtitle: 18th Birthday', $sentText);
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

    /**
     * @param array<string, mixed> $providerResult
     * @param array<string, mixed> $expected
     */
    #[DataProvider('editorPromptCases')]
    public function testEditorReviewsTheDraftUsingOnlyTheThemeName(string $prompt, string $negativePrompt, array $providerResult, array $expected): void
    {
        $submitted = '';
        $generator = new PromptGenerator(
            static function (string $method, string $url, array $headers, array|string|null $body) use (&$submitted, $providerResult): array {
                self::assertIsString($body);
                $submitted = json_decode($body, true, flags: JSON_THROW_ON_ERROR)['messages'][0]['content'];

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'choices' => [['message' => ['content' => json_encode($providerResult, JSON_THROW_ON_ERROR)]]],
                    ], JSON_THROW_ON_ERROR),
                    'error' => null,
                    'timedOut' => false,
                ];
            },
            static fn (): ?string => null,
        );

        $result = $generator->generate([
            'ai' => ['provider' => 'openai', 'api_key' => 'k', 'text_model' => 'editor-model'],
            'event' => ['textLeft' => 'Unrelated Bunny Festival', 'symbol' => 'event-festival-icon'],
            'start_screen' => ['title' => 'Unrelated Easter Welcome', 'subtitle' => 'Easter subtitles'],
        ], 'Polar Aurora', $prompt, $negativePrompt);

        foreach (['Unrelated Bunny Festival', 'event-festival-icon', 'Unrelated Easter Welcome', 'Easter subtitles'] as $unrelated) {
            $this->assertStringNotContainsString($unrelated, $submitted);
        }
        $this->assertSame(1, preg_match('/^\{".*\}$/m', $submitted, $data));
        $this->assertSame(
            ['name' => 'Polar Aurora', 'prompt' => $prompt, 'negativePrompt' => $negativePrompt],
            json_decode($data[0] ?? '', true, flags: JSON_THROW_ON_ERROR),
        );
        foreach ($expected as $key => $value) {
            $this->assertSame($value, $result[$key] ?? null);
        }
        if ($expected['keptExisting'] ?? false) {
            $this->assertSame($expected, $result);
        }
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>, array<string, mixed>}>
     */
    public static function editorPromptCases(): iterable
    {
        $prompt = 'Keep the original subjects with copper lanterns under an aurora.';
        $negativePrompt = 'extra people, duplicates, harsh lighting';

        yield 'new prompt' => [
            '',
            '',
            ['keepExisting' => false, 'prompt' => $prompt, 'negativePrompt' => $negativePrompt],
            ['ok' => true, 'prompt' => $prompt, 'negativePrompt' => $negativePrompt],
        ];
        yield 'keep both' => [
            " {$prompt}\n",
            " {$negativePrompt}\n",
            ['keepExisting' => true],
            ['ok' => true, 'keptExisting' => true, 'model' => 'editor-model'],
        ];
        yield 'improve only positive' => [
            'Copper lanterns',
            " {$negativePrompt}\n",
            ['keepExisting' => false, 'prompt' => $prompt, 'negativePrompt' => null],
            ['ok' => true, 'prompt' => $prompt, 'negativePrompt' => " {$negativePrompt}\n"],
        ];
        yield 'improve only negative' => [
            " {$prompt}\n",
            'blurry',
            ['keepExisting' => false, 'prompt' => null, 'negativePrompt' => $negativePrompt],
            ['ok' => true, 'prompt' => " {$prompt}\n", 'negativePrompt' => $negativePrompt],
        ];
        yield 'generate positive with an existing negative' => [
            '',
            " {$negativePrompt}\n",
            ['keepExisting' => false, 'prompt' => $prompt, 'negativePrompt' => null],
            ['ok' => true, 'prompt' => $prompt, 'negativePrompt' => " {$negativePrompt}\n"],
        ];
        yield 'reject keep without positive' => [
            '',
            $negativePrompt,
            ['keepExisting' => true],
            ['ok' => false],
        ];
        yield 'reject keep without negative' => [
            $prompt,
            '',
            ['keepExisting' => true],
            ['ok' => false],
        ];
        yield 'reject retaining a blank field' => [
            'Copper lanterns',
            '',
            ['keepExisting' => false, 'prompt' => $prompt, 'negativePrompt' => null],
            ['ok' => false],
        ];
        yield 'reject an oversized replacement' => [
            $prompt,
            $negativePrompt,
            ['keepExisting' => false, 'prompt' => str_repeat('A', 1499) . '{a|b}', 'negativePrompt' => null],
            ['ok' => false],
        ];
    }
}
