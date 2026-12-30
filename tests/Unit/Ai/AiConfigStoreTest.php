<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiConfigStore;
use Photobooth\Ai\UrlGuard;

class AiConfigStoreTest extends TestCase
{
    private string $dir;
    private AiConfigStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_cfg_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/data', 0o775, true);
        mkdir($this->dir . '/tpl', 0o775, true);
        file_put_contents($this->dir . '/tpl/ai-providers.example.json', json_encode(['providers' => []]));
        file_put_contents($this->dir . '/tpl/ai-themes.example.json', json_encode(['themes' => []]));
        $guard = new UrlGuard(static fn (string $host): array => $host === 'api.example.com' ? ['93.184.216.34'] : []);
        $this->store = new AiConfigStore($this->dir . '/data', $this->dir . '/tpl', $guard);
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testProfileCrudAndValidation(): void
    {
        $this->assertNotEmpty($this->store->saveProfile(['id' => 'Bad Id', 'driver' => 'gemini', 'label' => '']));
        $this->assertSame([], $this->store->saveProfile([
            'id' => 'g1',
            'driver' => 'gemini',
            'label' => 'Gemini 1',
            'model' => 'custom-model',
            'enabled' => true,
            'timeoutSeconds' => 30,
            'priority' => 1,
        ]));
        $this->assertSame([], $this->store->saveProfile([
            'id' => 'd1',
            'driver' => 'dry_run',
            'label' => 'Dry Run',
            'enabled' => true,
        ]));
        $this->assertCount(2, $this->store->profiles());

        $this->assertSame([], $this->store->saveTheme([
            'slug' => 'western',
            'name' => 'Western',
            'prompt' => 'Saloon',
            'enabled' => true,
            'profileIds' => ['g1', 'd1'],
        ]));

        $this->store->deleteProfile('g1');
        $this->assertCount(1, $this->store->profiles());
        $this->assertSame(['d1'], $this->store->themes()[0]['profileIds']);
    }

    public function testSaveProfilePreservesOptionalDriverFields(): void
    {
        $this->assertSame([], $this->store->saveProfile([
            'id' => 'custom-1',
            'driver' => 'openai_compatible',
            'label' => 'Custom OpenAI',
            'model' => 'img-edit',
            'baseUrl' => 'https://api.example.com/v1',
            'editsPath' => '/custom/edits',
            'authHeader' => 'X-Custom-Auth',
            'authPrefix' => 'Token ',
            'workflowTemplate' => 'portrait.json',
            'enabled' => true,
        ]));

        $profiles = $this->store->profiles();
        $this->assertCount(1, $profiles);
        $this->assertSame('/custom/edits', $profiles[0]['editsPath']);
        $this->assertSame('X-Custom-Auth', $profiles[0]['authHeader']);
        $this->assertSame('Token ', $profiles[0]['authPrefix']);
        $this->assertSame('portrait.json', $profiles[0]['workflowTemplate']);
    }

    public function testOnlyAnExplicitIdCanUpdateAnExistingTheme(): void
    {
        $theme = ['slug' => 'space', 'name' => 'Space', 'prompt' => 'Stars'];
        $this->assertSame([], $this->store->saveTheme($theme));
        $new = ['id' => '', 'prompt' => 'Planets'] + $theme;
        $this->assertSame(['slug' => 'SLUG_NOT_UNIQUE'], $this->store->saveTheme($new));
        $this->assertSame('Stars', $this->store->themes()[0]['prompt']);

        $edited = ['id' => 'space', 'slug' => 'space-2'] + $theme;
        $this->assertSame([], $this->store->saveTheme($edited));
        $this->assertSame(['slug' => 'SLUG_NOT_UNIQUE'], $this->store->saveTheme($theme));
        $this->assertSame(['space-2'], array_column($this->store->themes(), 'slug'));
    }

    public function testDuplicateSkipsIdsOfRenamedThemes(): void
    {
        $theme = ['slug' => 'space', 'name' => 'Space', 'prompt' => 'Stars'];
        $this->assertSame([], $this->store->saveTheme($theme));
        $this->assertSame([], $this->store->saveTheme(['id' => 'space-2', 'slug' => 'moon'] + $theme));
        $this->assertSame('space-3', $this->store->duplicateTheme('space'));
        $this->assertSame(['space', 'moon', 'space-3'], array_column($this->store->themes(), 'slug'));
    }

    public function testThemeCrudDuplicateReorderAndImportExport(): void
    {
        $this->assertSame([], $this->store->saveProfile([
            'id' => 'd1',
            'driver' => 'dry_run',
            'label' => 'Dry Run',
            'enabled' => true,
        ]));
        $this->assertSame([], $this->store->saveTheme([
            'slug' => 'space',
            'name' => 'Space',
            'prompt' => 'Space station',
            'enabled' => true,
            'profileIds' => ['d1'],
        ]));
        $this->assertSame([], $this->store->saveTheme([
            'slug' => 'western',
            'name' => 'Western',
            'prompt' => 'Wild west',
            'enabled' => true,
            'profileIds' => ['d1'],
        ]));

        // Duplicate slug rejected for a different theme id
        $errors = $this->store->saveTheme([
            'id' => 'other',
            'slug' => 'space',
            'name' => 'Other',
            'prompt' => 'Prompt',
        ]);
        $this->assertSame('SLUG_NOT_UNIQUE', $errors['slug']);

        // Unknown profile rejected
        $profErrors = $this->store->saveTheme([
            'slug' => 'bad',
            'name' => 'Bad',
            'prompt' => 'Prompt',
            'profileIds' => ['missing'],
        ]);
        $this->assertSame('UNKNOWN_PROFILE', $profErrors['profileIds']);

        $dupId = $this->store->duplicateTheme('space');
        $this->assertSame('space-2', $dupId);
        $this->assertCount(3, $this->store->themes());

        $previousOrder = array_column($this->store->themes(), 'id');
        $this->assertTrue($this->store->reorderThemes(['western', 'space-2', 'space'], $previousOrder));
        $this->assertFalse($this->store->reorderThemes(['space-2', 'space', 'western'], $previousOrder));
        $slugs = array_map(static fn (array $t): string => (string) $t['slug'], $this->store->themes());
        $this->assertSame(['western', 'space-2', 'space'], $slugs);

        $exported = $this->store->exportThemes();
        $this->assertCount(3, $exported['themes']);

        $this->assertNotEmpty($this->store->importThemes(['themes' => [['slug' => 'BAD', 'name' => '', 'prompt' => '']]]));
        // Failed import leaves existing themes untouched
        $this->assertCount(3, $this->store->themes());

        $unknownProfileImport = $this->store->importThemes(['themes' => [
            ['slug' => 'neon', 'name' => 'Neon', 'prompt' => 'Cyberpunk neon', 'profileIds' => ['does-not-exist']],
        ]]);
        $this->assertSame(['neon' => ['profileIds' => 'UNKNOWN_PROFILE']], $unknownProfileImport);
        $this->assertCount(3, $this->store->themes());

        $duplicateIdImport = $this->store->importThemes(['themes' => [
            ['id' => 'space', 'slug' => 'moon', 'name' => 'Moon', 'prompt' => 'Moonlight'],
            ['slug' => 'space', 'name' => 'Space', 'prompt' => 'Stars'],
        ]]);
        $this->assertSame(['space' => ['id' => 'ID_NOT_UNIQUE']], $duplicateIdImport);
        $this->assertSame($exported, $this->store->exportThemes());

        $this->assertSame([], $this->store->importThemes(['themes' => [
            ['slug' => 'neon', 'name' => 'Neon', 'prompt' => 'Cyberpunk neon', 'enabled' => true],
        ]]));
        $this->assertCount(1, $this->store->themes());
        $this->assertSame('neon', $this->store->themes()[0]['slug']);

        $this->store->deleteTheme('neon');
        $this->assertSame([], $this->store->themes());

        // Reserved auto-theme slug cannot be hijacked via a different id
        $reservedErrors = $this->store->saveTheme([
            'id' => 'sneaky-id',
            'slug' => 'event-auto',
            'name' => 'Sneaky',
            'prompt' => 'Prompt',
        ]);
        $this->assertSame('SYSTEM_THEME_READONLY', $reservedErrors['id']);
    }

    public function testPinnedMetadataAndTogglePinIncludingAutoTheme(): void
    {
        $this->assertSame([], $this->store->saveTheme([
            'slug' => 'space',
            'name' => 'Space',
            'prompt' => 'Stars',
            'enabled' => true,
            'pinned' => true,
        ]));
        $this->assertTrue($this->store->themes()[0]['pinned'] ?? false);

        // Omitting pinned during edit preserves existing pinned state
        $this->assertSame([], $this->store->saveTheme([
            'id' => 'space',
            'slug' => 'space',
            'name' => 'Space Updated',
            'prompt' => 'Galaxies',
            'enabled' => true,
        ]));
        $this->assertTrue($this->store->themes()[0]['pinned'] ?? false);

        // Explicit pinned => false clears the key
        $this->assertSame([], $this->store->saveTheme([
            'id' => 'space',
            'slug' => 'space',
            'name' => 'Space Updated',
            'prompt' => 'Galaxies',
            'enabled' => true,
            'pinned' => false,
        ]));
        $this->assertArrayNotHasKey('pinned', $this->store->themes()[0]);

        // Duplicate starts unpinned
        $this->assertTrue($this->store->togglePin('space', true));
        $dupSlug = $this->store->duplicateTheme('space');
        $this->assertSame('space-2', $dupSlug);
        $byId = array_column($this->store->themes(), null, 'id');
        $this->assertTrue($byId['space']['pinned'] ?? false);
        $this->assertArrayNotHasKey('pinned', $byId['space-2']);

        // Import preserves pinned => true
        $this->assertSame([], $this->store->importThemes(['themes' => [
            ['slug' => 'retro', 'name' => 'Retro', 'prompt' => 'Film grain', 'enabled' => true, 'pinned' => true],
        ]]));
        $this->assertTrue($this->store->themes()[0]['pinned'] ?? false);

        // togglePin works on system auto-theme and returns false for unknown id
        $this->assertSame([], $this->store->saveTheme([
            'id' => 'event-auto',
            'slug' => 'event-auto',
            'name' => 'Auto',
            'prompt' => 'Auto prompt',
            'enabled' => true,
            'system' => true,
        ], true));
        $this->assertTrue($this->store->togglePin('event-auto', true));
        $byId = array_column($this->store->themes(), null, 'id');
        $this->assertTrue($byId['event-auto']['pinned'] ?? false);
        $this->assertTrue($this->store->togglePin('event-auto', false));
        $byId = array_column($this->store->themes(), null, 'id');
        $this->assertArrayNotHasKey('pinned', $byId['event-auto']);
        $this->assertFalse($this->store->togglePin('does-not-exist', true));
    }

    public function testReorderVisualBaselineValidationAndRestoreSortOrders(): void
    {
        foreach (['a', 'b', 'c'] as $id) {
            $this->assertSame([], $this->store->saveTheme([
                'slug' => $id,
                'name' => strtoupper($id),
                'prompt' => 'Prompt ' . $id,
                'enabled' => true,
            ]));
        }

        // Strict mode rejects visual permutation
        $this->assertFalse($this->store->reorderThemes(['c', 'a', 'b'], ['b', 'a', 'c'], false));
        // Visual baseline accepts exact permutation of current IDs
        $this->assertTrue($this->store->reorderThemes(['c', 'a', 'b'], ['b', 'a', 'c'], true));
        $this->assertSame(['c', 'a', 'b'], array_column($this->store->themes(), 'id'));

        // Rejects duplicate, missing, or unknown IDs
        $this->assertFalse($this->store->reorderThemes(['c', 'c', 'b'], ['c', 'a', 'b'], true));
        $this->assertFalse($this->store->reorderThemes(['c', 'a'], ['c', 'a', 'b'], true));
        $this->assertFalse($this->store->reorderThemes(['c', 'a', 'x'], ['c', 'a', 'b'], true));
        $this->assertFalse($this->store->reorderThemes(['c', 'a', 'b'], ['c', 'c', 'b'], true));
        $this->assertFalse($this->store->reorderThemes(['c', 'a', 'b'], ['c', 'a'], true));
        $this->assertFalse($this->store->reorderThemes(['c', 'a', 'b'], ['c', 'a', 'x'], true));

        // restoreSortOrders reverts sortOrder without touching concurrent pinned change
        $this->assertTrue($this->store->togglePin('b', true));
        $this->store->restoreSortOrders(['a' => 10, 'b' => 20, 'c' => 30]);
        $themes = $this->store->themes();
        $this->assertSame(['a', 'b', 'c'], array_column($themes, 'id'));
        $byId = array_column($themes, null, 'id');
        $this->assertTrue($byId['b']['pinned'] ?? false);
    }
}
