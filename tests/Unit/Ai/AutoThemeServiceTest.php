<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\AiConfigStore;
use Photobooth\Ai\AiSchema;
use Photobooth\Ai\AutoThemeService;
use Photobooth\Ai\PromptGenerator;
use PHPUnit\Framework\TestCase;

final class AutoThemeServiceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_auto_theme_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/tpl', 0o775, true);
        file_put_contents($this->dir . '/profiles.json', json_encode(['profiles' => []]));
        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            [
                'id' => 'western',
                'slug' => 'western',
                'name' => 'Wilder Westen',
                'enabled' => true,
                'prompt' => 'Edit this photo into a Wild West scene.',
                'negativePrompt' => 'crowd',
                'profileIds' => [],
                'sortOrder' => 10,
            ],
        ]]));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    private function store(): AiConfigStore
    {
        return new AiConfigStore($this->dir, $this->dir . '/tpl');
    }

    private function fakePromptGenerator(string $name = 'Linas 18. Geburtstag', bool $ok = true): PromptGenerator
    {
        return new PromptGenerator(
            static function () use ($name, $ok): array {
                if (!$ok) {
                    return ['status' => 500, 'body' => '', 'error' => 'Boom', 'timedOut' => false];
                }

                return [
                    'status' => 200,
                    'body' => json_encode([
                        'candidates' => [
                            ['content' => ['parts' => [['text' => json_encode([
                                'name' => $name,
                                'slug' => 'event-auto',
                                'prompt' => 'Edit this photo into a {glam|neon|disco} party. No other people in the background.',
                                'negativePrompt' => 'extra people, overexposed',
                            ], JSON_THROW_ON_ERROR)]]]],
                        ],
                    ], JSON_THROW_ON_ERROR),
                    'error' => null,
                    'timedOut' => false,
                ];
            },
            static fn (): ?string => null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function baseConfig(string $title = 'Lina&rsquo;s'): array
    {
        return [
            'ui' => ['language' => 'de'],
            'event' => ['enabled' => false, 'textLeft' => '', 'textRight' => '', 'symbol' => 'fa-birthday-cake'],
            'start_screen' => ['title' => $title, 'subtitle' => '18th Birthday'],
            'ai' => ['enabled' => true, 'provider' => 'gemini', 'api_key' => 'k', 'text_model' => 'gemini-flash-lite-latest'],
        ];
    }

    public function testEnsureExistsAndProtection(): void
    {
        $store = $this->store();
        $service = new AutoThemeService($store, $this->fakePromptGenerator());

        $theme = $service->ensureExists();
        self::assertSame(AiSchema::AUTO_THEME_ID, $theme['id']);
        self::assertTrue($theme['system']);
        self::assertTrue($theme['enabled']);
        self::assertSame('idle', $theme['autoStatus']);

        $saveErrors = $store->saveTheme([
            'id' => AiSchema::AUTO_THEME_ID,
            'slug' => AiSchema::AUTO_THEME_ID,
            'name' => 'Hacked',
            'enabled' => true,
            'prompt' => 'Override',
        ]);
        self::assertSame(['id' => 'SYSTEM_THEME_READONLY'], $saveErrors);

        $store->deleteTheme(AiSchema::AUTO_THEME_ID);
        self::assertCount(2, $store->themes());

        self::assertNull($store->duplicateTheme(AiSchema::AUTO_THEME_ID));

        $importErrors = $store->importThemes(['themes' => [
            [
                'id' => AiSchema::AUTO_THEME_ID,
                'slug' => AiSchema::AUTO_THEME_ID,
                'name' => 'Imported Override',
                'enabled' => true,
                'prompt' => 'Override',
            ],
            [
                'id' => 'space',
                'slug' => 'space',
                'name' => 'Space',
                'enabled' => true,
                'prompt' => 'Space prompt',
            ],
        ]]);
        self::assertSame([], $importErrors);
        $ids = array_column($store->themes(), 'id');
        self::assertContains(AiSchema::AUTO_THEME_ID, $ids);
        self::assertContains('space', $ids);
        $auto = $service->ensureExists();
        self::assertSame(AutoThemeService::DEFAULT_NAME, $auto['name']);
    }

    public function testSourceHashChangesOnlyOnEventOrStartTexts(): void
    {
        $a = $this->baseConfig('Lina&rsquo;s');
        $b = $a;
        $b['ai']['timeout_seconds'] = 99;
        $c = $this->baseConfig('Max&rsquo;s');

        self::assertSame(AutoThemeService::sourceHash($a), AutoThemeService::sourceHash($b));
        self::assertNotSame(AutoThemeService::sourceHash($a), AutoThemeService::sourceHash($c));
    }

    public function testTriggerAndRegenerateLifecycle(): void
    {
        $store = $this->store();
        $launched = 0;
        $service = new AutoThemeService(
            store: $store,
            promptGenerator: $this->fakePromptGenerator('Linas 18. Geburtstag'),
            previewGenerator: static fn (): array => ['ok' => true, 'previewImage' => 'auto123.png'],
            launcher: static function () use (&$launched): void {
                $launched++;
            },
            lockFile: $this->dir . '/auto.lock',
        );

        $cfg = $this->baseConfig();
        // Not selected in ai.active_themes -> does not trigger.
        $cfgExcluded = $cfg;
        $cfgExcluded['ai']['active_themes'] = ['western'];
        self::assertFalse($service->triggerIfNeeded($cfgExcluded));
        self::assertSame(0, $launched);

        // Explicitly included in ai.active_themes -> triggers regeneration.
        $cfgIncluded = $cfg;
        $cfgIncluded['ai']['active_themes'] = ['western', AiSchema::AUTO_THEME_ID];
        self::assertTrue($service->triggerIfNeeded($cfgIncluded));
        self::assertSame(1, $launched);

        // Empty active_themes means all themes active -> also triggers regeneration.
        self::assertTrue($service->triggerIfNeeded($cfg));
        self::assertSame(2, $launched);

        $res = $service->regenerate($cfg);
        self::assertTrue($res['ok']);
        $updated = $service->ensureExists();
        self::assertSame('Linas 18. Geburtstag', $updated['name']);
        self::assertSame('auto123.png', $updated['previewImage']);
        self::assertSame(AutoThemeService::sourceHash($cfg), $updated['autoSourceHash']);
        self::assertSame('idle', $updated['autoStatus']);

        // Same config hash -> no re-trigger.
        self::assertFalse($service->triggerIfNeeded($cfg));

        // Changed event text -> triggers again.
        $changed = $this->baseConfig('Tims Party');
        self::assertTrue($service->triggerIfNeeded($changed));
        self::assertSame(3, $launched);
    }

    public function testRegenerateRecordsErrorStatusOnFailure(): void
    {
        $store = $this->store();
        $service = new AutoThemeService(
            store: $store,
            promptGenerator: $this->fakePromptGenerator('X', false),
            lockFile: $this->dir . '/auto.lock',
        );

        $res = $service->regenerate($this->baseConfig());
        self::assertFalse($res['ok']);
        $theme = $service->ensureExists();
        self::assertSame('error', $theme['autoStatus']);
        self::assertSame('Boom', $theme['autoError']);
    }

    public function testPreviewFailureDoesNotAdvanceSourceHash(): void
    {
        $store = $this->store();
        $service = new AutoThemeService(
            store: $store,
            promptGenerator: $this->fakePromptGenerator('Linas Party'),
            previewGenerator: static fn (): array => ['ok' => false, 'message' => 'Preview down'],
            lockFile: $this->dir . '/auto.lock',
        );

        $cfg = $this->baseConfig();
        $res = $service->regenerate($cfg);
        self::assertFalse($res['ok']);
        $theme = $service->ensureExists();
        self::assertSame('error', $theme['autoStatus']);
        self::assertSame('', $theme['autoSourceHash']);
        self::assertTrue($service->needsRegeneration($cfg));
    }
}
