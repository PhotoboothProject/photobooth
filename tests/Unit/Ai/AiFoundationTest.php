<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiSchema;
use Photobooth\Ai\ApiKey;
use Photobooth\Ai\UrlGuard;
use Photobooth\Configuration\PhotoboothConfiguration;
use Symfony\Component\Config\Definition\Processor;

class AiFoundationTest extends TestCase
{
    private function guard(array $map = []): UrlGuard
    {
        return new UrlGuard(static fn (string $host): array => $map[$host] ?? []);
    }

    #[DataProvider('urlProvider')]
    public function testUrlGuard(string $url, ?string $expected): void
    {
        $guard = $this->guard([
            'api.example.com' => ['93.184.216.34'],
            'internal.example.com' => ['10.0.0.5'],
            'meta.example.com' => ['169.254.169.254'],
            'mixed.example.com' => ['93.184.216.34', '192.168.1.1'],
        ]);
        $this->assertSame($expected, $guard->check($url));
    }

    public static function urlProvider(): array
    {
        return [
            'public https' => ['https://api.example.com/v1', null],
            'public http blocked' => ['http://api.example.com/v1', 'SSRF_BLOCKED'],
            'loopback http' => ['http://127.0.0.1:8188', null],
            'localhost http' => ['http://localhost:8188', null],
            'ipv6 loopback' => ['http://[::1]:8188', null],
            'ipv4-mapped ipv6 loopback http' => ['http://[::ffff:127.0.0.1]:8188', null],
            'ipv4-mapped ipv6 hex loopback http' => ['http://[::ffff:7f00:1]:8188', null],
            'ipv4-mapped ipv6 metadata' => ['https://[::ffff:169.254.169.254]/latest', 'SSRF_BLOCKED'],
            'ipv4-mapped ipv6 private' => ['https://[::ffff:10.0.0.1]/api', 'SSRF_BLOCKED'],
            'nat64 metadata' => ['https://[64:ff9b::169.254.169.254]/latest', 'SSRF_BLOCKED'],
            'nat64 local prefix' => ['https://[64:ff9b:1::8.8.8.8]/api', 'SSRF_BLOCKED'],
            'ipv4-compatible ipv6 metadata' => ['https://[::169.254.169.254]/latest', 'SSRF_BLOCKED'],
            'ipv4-compatible ipv6 private' => ['https://[::10.0.0.1]/api', 'SSRF_BLOCKED'],
            'cgnat ip' => ['https://100.64.0.1/api', 'SSRF_BLOCKED'],
            'private ip' => ['https://192.168.1.10', 'SSRF_BLOCKED'],
            'private via dns' => ['https://internal.example.com', 'SSRF_BLOCKED'],
            'metadata' => ['https://meta.example.com', 'SSRF_BLOCKED'],
            'dns rebinding mixed' => ['https://mixed.example.com', 'SSRF_BLOCKED'],
            'unresolvable' => ['https://nope.example.com', 'SSRF_BLOCKED'],
            'credentials in url' => ['https://user:pw@api.example.com', 'SSRF_BLOCKED'],
            'file scheme' => ['file:///etc/passwd', 'INVALID_URL'],
            'garbage' => ['not a url', 'INVALID_URL'],
        ];
    }

    public function testUrlGuardBlocksLoopbackWhenDisallowed(): void
    {
        $guard = $this->guard();
        $this->assertSame('SSRF_BLOCKED', $guard->check('http://127.0.0.1:8080/api/settings.php', false));
        $this->assertSame('SSRF_BLOCKED', $guard->check('http://localhost:8080/api/settings.php', false));
        $this->assertSame('SSRF_BLOCKED', $guard->check('http://[::1]:8080/', false));
    }

    public function testUrlGuardResolveReturnsPinnedAddresses(): void
    {
        $guard = $this->guard([
            'api.example.com' => ['93.184.216.34', '93.184.216.34'],
            'internal.example.com' => ['10.0.0.5'],
        ]);

        $this->assertSame([
            'error' => null,
            'host' => 'api.example.com',
            'port' => 443,
            'ips' => ['93.184.216.34'],
        ], $guard->resolve('https://api.example.com/v1'));

        $this->assertSame([
            'error' => 'SSRF_BLOCKED',
            'host' => 'internal.example.com',
            'port' => 8443,
            'ips' => [],
        ], $guard->resolve('https://internal.example.com:8443/v1'));
    }

    public function testSettingsEndpointScrubsAiApiKey(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/api/settings.php');
        $this->assertStringContainsString("\$config['ai']['api_key'] = 'secret';", $source);
    }

    public function testApiKeyMissingAndSet(): void
    {
        $prev = getenv(ApiKey::ENV_NAME);
        try {
            putenv(ApiKey::ENV_NAME . '=');
            $this->assertNull(ApiKey::get());
            $this->assertFalse(ApiKey::isSet());
            putenv(ApiKey::ENV_NAME . '=secret');
            $this->assertSame('secret', ApiKey::get());
        } finally {
            putenv($prev === false ? ApiKey::ENV_NAME : ApiKey::ENV_NAME . '=' . $prev);
        }
    }

    public function testProfileValid(): void
    {
        $profile = ['id' => 'gemini-1', 'driver' => 'gemini', 'label' => 'Gemini', 'model' => 'any-model', 'timeoutSeconds' => 40];
        $this->assertSame([], AiSchema::validateProfile($profile));
    }

    public function testProfileInvalid(): void
    {
        $errors = AiSchema::validateProfile(['id' => 'Bad Id', 'driver' => 'x', 'label' => '', 'timeoutSeconds' => 99]);
        $this->assertSame('INVALID_ID', $errors['id']);
        $this->assertSame('INVALID_DRIVER', $errors['driver']);
        $this->assertSame('INVALID_LABEL', $errors['label']);
        $this->assertSame('INVALID_TIMEOUT', $errors['timeoutSeconds']);
    }

    public function testProfileRequiresModelExceptDryRun(): void
    {
        $this->assertArrayHasKey('model', AiSchema::validateProfile(['id' => 'a', 'driver' => 'gemini', 'label' => 'A']));
        $this->assertSame([], AiSchema::validateProfile(['id' => 'a', 'driver' => 'dry_run', 'label' => 'A']));
    }

    public function testCustomDriverBaseUrlIsGuarded(): void
    {
        $base = ['id' => 'c', 'driver' => 'openai_compatible', 'label' => 'C', 'model' => 'm'];
        $guard = $this->guard(['ok.example.com' => ['93.184.216.34']]);
        $this->assertSame([], AiSchema::validateProfile($base + ['baseUrl' => 'https://ok.example.com/v1'], $guard));
        $this->assertSame('INVALID_BASE_URL', AiSchema::validateProfile($base + ['baseUrl' => 'http://10.0.0.1'], $guard)['baseUrl']);
        $this->assertSame('INVALID_BASE_URL', AiSchema::validateProfile($base, $guard)['baseUrl']);
    }

    public function testThemeValidation(): void
    {
        $theme = ['slug' => 'western', 'name' => 'Western', 'prompt' => 'Cowboy town'];
        $this->assertSame([], AiSchema::validateTheme($theme));
        $this->assertSame('SLUG_NOT_UNIQUE', AiSchema::validateTheme($theme, ['western'])['slug']);
        $this->assertSame('INVALID_PROMPT', AiSchema::validateTheme(['prompt' => str_repeat('a', 1501)] + $theme)['prompt']);
        $this->assertSame('INVALID_NEGATIVE_PROMPT', AiSchema::validateTheme(['negativePrompt' => str_repeat('a', 501)] + $theme)['negativePrompt']);
        $this->assertSame('INVALID_PREVIEW', AiSchema::validateTheme(['previewImage' => '../x.png'] + $theme)['previewImage']);
        $this->assertSame('INVALID_PREVIEW', AiSchema::validateTheme(['previewImage' => 'a\\b.png'] + $theme)['previewImage']);
        $this->assertSame('INVALID_PREVIEW', AiSchema::validateTheme(['previewImage' => 'x.php'] + $theme)['previewImage']);
        $this->assertSame('INVALID_ID', AiSchema::validateTheme(['id' => '../../../evil'] + $theme)['id']);
        $this->assertSame('INVALID_MODEL_OVERRIDE', AiSchema::validateTheme(['modelOverride' => str_repeat('m', 201)] + $theme)['modelOverride']);
        $this->assertSame('INVALID_SLUG', AiSchema::validateTheme(['slug' => 'Bad Slug'] + $theme)['slug']);
    }

    public function testProfileOptionalFieldsValidation(): void
    {
        $base = ['id' => 'custom-1', 'driver' => 'openai_compatible', 'label' => 'C', 'model' => 'm', 'baseUrl' => 'http://127.0.0.1:8080'];
        $valid = $base + [
            'editsPath' => '/v1/images/edits',
            'authHeader' => 'X-Api-Key',
            'authPrefix' => 'Bearer ',
            'workflowTemplate' => 'default.json',
        ];
        $this->assertSame([], AiSchema::validateProfile($valid));
        $this->assertSame('INVALID_EDITS_PATH', AiSchema::validateProfile($base + ['editsPath' => 'v1/images/edits'])['editsPath']);
        $this->assertSame('INVALID_EDITS_PATH', AiSchema::validateProfile($base + ['editsPath' => '/https://evil'])['editsPath']);
        $this->assertSame('INVALID_EDITS_PATH', AiSchema::validateProfile($base + ['editsPath' => '/a\\b'])['editsPath']);
        $this->assertSame('INVALID_EDITS_PATH', AiSchema::validateProfile($base + ['editsPath' => "/a\r\nb"])['editsPath']);
        $this->assertSame('INVALID_AUTH_HEADER', AiSchema::validateProfile($base + ['authHeader' => "X-Key\r\nEvil"])['authHeader']);
        $this->assertSame('INVALID_AUTH_PREFIX', AiSchema::validateProfile($base + ['authPrefix' => "Bearer\r\n"])['authPrefix']);
        $this->assertSame('INVALID_WORKFLOW_TEMPLATE', AiSchema::validateProfile($base + ['workflowTemplate' => '../evil.json'])['workflowTemplate']);
        $this->assertSame('INVALID_WORKFLOW_TEMPLATE', AiSchema::validateProfile($base + ['workflowTemplate' => "wf.json\0.txt"])['workflowTemplate']);
    }

    public function testPhotoboothConfigurationRetainsAiSection(): void
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[
            'ai' => [
                'enabled' => true,
                'apply_frame_to_result' => true,
                'max_jobs_per_event' => 100,
            ],
        ]]);

        $this->assertArrayHasKey('ai', $config);
        $this->assertTrue($config['ai']['enabled']);
        $this->assertTrue($config['ai']['apply_frame_to_result']);
        $this->assertSame(100, $config['ai']['max_jobs_per_event']);
    }
}
