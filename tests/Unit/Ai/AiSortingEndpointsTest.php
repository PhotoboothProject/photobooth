<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiConfigStore;
use Photobooth\Ai\AiJobStore;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;

final class AiSortingEndpointsTest extends TestCase
{
    private string $root;
    private string $routerPath;
    private string $baseUrl;
    /** @var resource|null */
    private $server = null;
    private string $cookie = '';
    private string $csrf = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/pb_sort_ep_' . bin2hex(random_bytes(5));
        foreach (['config', 'data/images', 'private/ai', 'var/ai-jobs', 'resources/lang'] as $dir) {
            mkdir($this->root . '/' . $dir, 0o775, true);
        }
        copy(dirname(__DIR__, 3) . '/package.json', $this->root . '/package.json');
        copy(dirname(__DIR__, 3) . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');

        $oldRoot = PathUtility::$rootPathCache;
        $oldConfig = $GLOBALS[ConfigurationService::class] ?? null;
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        unset($GLOBALS[ConfigurationService::class]);
        try {
            $configService = new ConfigurationService();
            $cfg = $configService->getProcessedConfiguration();
            $cfg['ai']['enabled'] = true;
            $cfg['ai']['provider'] = 'dry_run';
            $cfg['ai']['sort_mode'] = 'manual';
            $cfg['ai']['active_themes'] = ['event-auto', 'beta', 'alpha'];
            $configService->update($cfg, $configService->getConfigurationRevision());

            file_put_contents($this->root . '/private/ai/themes.json', json_encode(['themes' => []], JSON_THROW_ON_ERROR));
            $configStore = new AiConfigStore($this->root . '/private/ai', dirname(__DIR__, 3) . '/config');
            $configStore->saveTheme([
                'id' => 'event-auto',
                'slug' => 'event-auto',
                'name' => 'Auto Event',
                'prompt' => 'Auto prompt',
                'enabled' => true,
                'system' => true,
                'sortOrder' => 0,
            ], true);
            $configStore->saveTheme([
                'id' => 'beta',
                'slug' => 'beta',
                'name' => 'Beta',
                'prompt' => 'Beta prompt',
                'enabled' => true,
                'sortOrder' => 10,
            ]);
            $configStore->saveTheme([
                'id' => 'alpha',
                'slug' => 'alpha',
                'name' => 'Alpha',
                'prompt' => 'Alpha prompt',
                'enabled' => true,
                'sortOrder' => 20,
            ]);
            $configStore->saveTheme([
                'id' => 'hidden',
                'slug' => 'hidden',
                'name' => 'Hidden',
                'prompt' => 'Hidden prompt',
                'enabled' => true,
                'sortOrder' => 5,
            ]);

            $jobStore = new AiJobStore($this->root . '/var/ai-jobs');
            $jobStore->reserveUsage(0);
            $jobStore->recordThemeUsage('beta', 1700000100);
            $jobStore->recordThemeUsage('alpha', 1700000500);
            $jobStore->recordThemeUsage('alpha', 1700000600);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if ($oldConfig === null) {
                unset($GLOBALS[ConfigurationService::class]);
            } else {
                $GLOBALS[ConfigurationService::class] = $oldConfig;
            }
        }

        $repoRoot = dirname(__DIR__, 3);
        $this->routerPath = $this->root . '/router.php';
        $router = sprintf(
            <<<'PHP'
                <?php
                declare(strict_types=1);
                $repoRoot = %s;
                $testRoot = %s;
                require_once $repoRoot . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = rtrim($testRoot, '/\\') . DIRECTORY_SEPARATOR;
                $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
                $allowed = ['/api/csrf.php', '/api/ai/themes.php', '/api/ai/admin.php', '/api/admin.php', '/admin/ai/index.php'];
                if (!in_array($path, $allowed, true)) {
                    http_response_code(404);
                    echo 'Not found';
                    exit;
                }
                $target = $repoRoot . $path;
                chdir(dirname($target));
                require $target;
                PHP,
            var_export($repoRoot, true),
            var_export($this->root, true),
        );
        file_put_contents($this->routerPath, $router);

        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            self::markTestSkipped('Could not bind local port: ' . $errstr);
        }
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($address, (int) strrpos($address, ':') + 1);
        $this->baseUrl = 'http://127.0.0.1:' . $port;

        $cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, $this->routerPath];
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
            2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        ];
        $proc = proc_open($cmd, $descriptors, $pipes, $repoRoot, null, ['bypass_shell' => true]);
        if (!is_resource($proc)) {
            self::fail('Could not start PHP built-in server.');
        }
        fclose($pipes[0]);
        $this->server = $proc;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $res = $this->httpRequest('GET', '/api/csrf.php');
            if ($res['status'] === 200) {
                $this->csrf = (string) ($res['json']['token'] ?? '');
                $this->cookie = $res['cookie'];
                self::assertNotSame('', $this->csrf, 'Empty CSRF from csrf.php: ' . $res['raw']);
                self::assertNotSame('', $this->cookie, 'Missing session cookie from csrf.php');

                return;
            }
            usleep(50_000);
        }
        self::fail('PHP built-in server did not become ready.');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testAdminAiPageDisplaysRecordedUsageCountsInsteadOfGalleryFilenames(): void
    {
        // Create gallery files that deliberately disagree with usage.json counts.
        file_put_contents($this->root . '/data/images/20261229_120000_ai_beta.jpg', 'stub');
        file_put_contents($this->root . '/data/images/20261229_120001_ai_beta.jpg', 'stub');
        file_put_contents($this->root . '/data/images/20261229_120002_ai_hidden.jpg', 'stub');

        // Also test a theme whose id differs from its slug (usage is recorded by themeId).
        $oldRoot = PathUtility::$rootPathCache;
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        try {
            $configStore = new AiConfigStore($this->root . '/private/ai', dirname(__DIR__, 3) . '/config');
            $configStore->saveTheme([
                'id' => 'custom-id',
                'slug' => 'custom-slug',
                'name' => 'Custom ID Theme',
                'prompt' => 'Custom prompt',
                'enabled' => true,
                'sortOrder' => 30,
            ]);
            file_put_contents($this->root . '/data/images/20261229_120003_ai_custom-slug.jpg', 'stub');
            $jobStore = new AiJobStore($this->root . '/var/ai-jobs');
            $jobStore->recordThemeUsage('custom-id', 1700000700);
            $jobStore->recordThemeUsage('custom-id', 1700000800);
            $jobStore->recordThemeUsage('custom-id', 1700000900);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
        }

        // Link admin templates needed when rendering admin/ai/index.php from the temp root.
        $repoRoot = dirname(__DIR__, 3);
        $createdLinks = [];
        try {
            $dest = $this->root . '/admin';
            if (!file_exists($dest) && !is_link($dest)) {
                if (!@symlink($repoRoot . '/admin', $dest)) {
                    self::markTestSkipped('Could not create symlink for admin');
                }
                $createdLinks[] = $dest;
            }

            $res = $this->httpRequest('GET', '/admin/ai/index.php');
            self::assertSame(200, $res['status'], 'Expected HTTP 200 from admin/ai/index.php, got: ' . substr($res['raw'], 0, 500));
            self::assertStringContainsString('>Uses</th>', $res['raw']);

            $counts = [];
            $matched = preg_match_all(
                '/<tr[^>]*data-theme-id="([^"]+)"[^>]*>.*?<td class="py-3 pr-3 text-right tabular-nums">(\d+)<\/td>/s',
                $res['raw'],
                $matches,
                PREG_SET_ORDER
            );
            self::assertGreaterThan(0, $matched, 'Could not parse theme rows from admin/ai/index.php output.');
            foreach ($matches as $m) {
                $counts[$m[1]] = (int) $m[2];
            }

            self::assertSame(2, $counts['alpha'] ?? null);
            self::assertSame(1, $counts['beta'] ?? null);
            self::assertSame(0, $counts['hidden'] ?? null);
            self::assertSame(3, $counts['custom-id'] ?? null);
        } finally {
            foreach (array_reverse($createdLinks) as $link) {
                if (is_link($link)) {
                    @unlink($link) || @rmdir($link);
                }
            }
        }
    }

    public function testThemesEndpointAdminSortModePinReorderAndReset(): void
    {
        // Initial manual order (only enabled & active_themes)
        $res = $this->httpRequest('GET', '/api/ai/themes.php');
        self::assertSame(200, $res['status'], $res['raw']);
        self::assertSame('manual', $res['json']['sortMode'] ?? null, $res['raw']);
        self::assertSame(['event-auto', 'beta', 'alpha'], array_column($res['json']['themes'], 'id'));

        $rev = $this->currentConfigRevision();

        // Stale revision rejected
        $conflict = $this->postJson('/api/ai/admin.php', [
            'action' => 'set_sort_mode',
            'sortMode' => 'name',
            'configurationRevision' => 'stale-rev',
        ]);
        self::assertSame(409, $conflict['status'], 'csrf=' . substr($this->csrf, 0, 8) . ' cookie=' . $this->cookie . ' raw=' . $conflict['raw']);
        self::assertSame('CONFIG_CONFLICT', $conflict['json']['errorCode']);

        // set_sort_mode saves clean diff without addDefaults leakage
        $setName = $this->postJson('/api/ai/admin.php', [
            'action' => 'set_sort_mode',
            'sortMode' => 'name',
            'configurationRevision' => $rev,
        ]);
        self::assertSame(200, $setName['status']);
        self::assertSame('name', $setName['json']['sortMode']);
        self::assertSame(['alpha', 'event-auto', 'beta', 'hidden'], $setName['json']['orderedIds']);
        $rev = (string) $setName['json']['configurationRevision'];
        $rawConfig = (string) file_get_contents($this->root . '/config/my.config.inc.php');
        self::assertStringNotContainsString('GreatVibes-Regular.ttf', $rawConfig);

        // api/ai/themes.php follows name sort mode
        $byName = $this->httpRequest('GET', '/api/ai/themes.php');
        self::assertSame('name', $byName['json']['sortMode']);
        self::assertSame(['alpha', 'event-auto', 'beta'], array_column($byName['json']['themes'], 'id'));

        // most_used & last_used sort modes
        $setMost = $this->postJson('/api/ai/admin.php', [
            'action' => 'set_sort_mode',
            'sortMode' => 'most_used',
            'configurationRevision' => $rev,
        ]);
        self::assertSame(200, $setMost['status']);
        $rev = (string) $setMost['json']['configurationRevision'];
        self::assertSame(['alpha', 'beta', 'event-auto'], array_column($this->httpRequest('GET', '/api/ai/themes.php')['json']['themes'], 'id'));

        // reorder_themes from non-manual mode rejects stale revision BEFORE touching themes.json
        $staleReorder = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => ['hidden', 'alpha', 'beta', 'event-auto'],
            'previousIds' => ['alpha', 'beta', 'event-auto', 'hidden'],
            'configurationRevision' => 'stale-rev',
        ]);
        self::assertSame(409, $staleReorder['status']);
        self::assertSame('CONFIG_CONFLICT', $staleReorder['json']['errorCode']);
        $store = new AiConfigStore($this->root . '/private/ai', dirname(__DIR__, 3) . '/config');
        self::assertSame(['event-auto', 'hidden', 'beta', 'alpha'], array_column($store->themes(), 'id'));

        // reorder_themes from non-manual mode persists visual baseline and switches sort_mode to manual
        $switched = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => ['beta', 'alpha', 'event-auto', 'hidden'],
            'previousIds' => ['alpha', 'beta', 'event-auto', 'hidden'],
            'configurationRevision' => $rev,
        ]);
        self::assertSame(200, $switched['status']);
        self::assertSame('manual', $switched['json']['sortMode']);
        self::assertSame('most_used', $switched['json']['switchedFrom']);
        $rev = (string) $switched['json']['configurationRevision'];
        self::assertSame(['beta', 'alpha', 'event-auto', 'hidden'], array_column($store->themes(), 'id'));
        self::assertSame('manual', $this->httpRequest('GET', '/api/ai/themes.php')['json']['sortMode']);
        self::assertSame(['beta', 'alpha', 'event-auto'], array_column($this->httpRequest('GET', '/api/ai/themes.php')['json']['themes'], 'id'));

        // reorder_themes in manual mode stays compatible without configurationRevision
        $manualReorder = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => ['alpha', 'beta', 'event-auto', 'hidden'],
            'previousIds' => ['beta', 'alpha', 'event-auto', 'hidden'],
        ]);
        self::assertSame(200, $manualReorder['status']);
        self::assertSame('manual', $manualReorder['json']['sortMode']);
        $manualStale = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => ['beta', 'alpha', 'event-auto', 'hidden'],
            'previousIds' => ['beta', 'alpha', 'event-auto', 'hidden'],
        ]);
        self::assertSame(409, $manualStale['status']);
        self::assertSame('STALE_ORDER', $manualStale['json']['errorCode']);

        // toggle_pin works on regular and system auto-theme and keeps pinned first in every sort mode
        self::assertSame(404, $this->postJson('/api/ai/admin.php', ['action' => 'toggle_pin', 'themeId' => 'missing', 'pinned' => true])['status']);
        $setMostAgain = $this->postJson('/api/ai/admin.php', [
            'action' => 'set_sort_mode',
            'sortMode' => 'most_used',
            'configurationRevision' => $rev,
        ]);
        self::assertSame(200, $setMostAgain['status']);
        $pinAuto = $this->postJson('/api/ai/admin.php', ['action' => 'toggle_pin', 'themeId' => 'event-auto', 'pinned' => true]);
        self::assertSame(200, $pinAuto['status']);
        self::assertTrue($pinAuto['json']['pinned']);
        self::assertSame(['event-auto', 'alpha', 'beta', 'hidden'], $pinAuto['json']['orderedIds']);
        self::assertSame(['event-auto', 'alpha', 'beta'], array_column($this->httpRequest('GET', '/api/ai/themes.php')['json']['themes'], 'id'));

        // Blocker 2 & 3 regression: manual reorder after pinning a lower-ranked style works
        // without 409 STALE_ORDER and returns effective orderedIds with pinned still first.
        $rev = (string) $this->postJson('/api/ai/admin.php', [
            'action' => 'set_sort_mode',
            'sortMode' => 'manual',
            'configurationRevision' => $this->currentConfigRevision(),
        ])['json']['configurationRevision'];
        // Unpin event-auto, pin alpha (which has highest sortOrder=20).
        self::assertSame(200, $this->postJson('/api/ai/admin.php', ['action' => 'toggle_pin', 'themeId' => 'event-auto', 'pinned' => false])['status']);
        $pinAlpha = $this->postJson('/api/ai/admin.php', ['action' => 'toggle_pin', 'themeId' => 'alpha', 'pinned' => true]);
        self::assertSame(200, $pinAlpha['status']);
        $visualOrder = array_values($pinAlpha['json']['orderedIds']);
        self::assertSame('alpha', $visualOrder[0]);

        // Reorder two unpinned themes using the visual (pinned-first) previousIds.
        $swappedUnpinned = $visualOrder;
        [$swappedUnpinned[1], $swappedUnpinned[2]] = [$swappedUnpinned[2], $swappedUnpinned[1]];
        $reorderOk = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => $swappedUnpinned,
            'previousIds' => $visualOrder,
        ]);
        self::assertSame(200, $reorderOk['status'], $reorderOk['raw']);
        self::assertSame($swappedUnpinned, $reorderOk['json']['orderedIds']);

        // Attempt to drag an unpinned theme above pinned alpha: effective orderedIds keep alpha first.
        $crossed = $swappedUnpinned;
        [$crossed[0], $crossed[1]] = [$crossed[1], $crossed[0]];
        $reorderCross = $this->postJson('/api/ai/admin.php', [
            'action' => 'reorder_themes',
            'orderedIds' => $crossed,
            'previousIds' => $swappedUnpinned,
        ]);
        self::assertSame(200, $reorderCross['status'], $reorderCross['raw']);
        self::assertSame('alpha', $reorderCross['json']['orderedIds'][0]);

        // api/admin.php reset[remove_ai_usage] resets day/event counters while preserving themeUsage
        $usageStore = new AiJobStore($this->root . '/var/ai-jobs');
        $usageStore->reserveUsage(0);
        $reset = $this->httpRequest(
            'POST',
            '/api/admin.php',
            http_build_query([
                'csrf' => $this->csrf,
                'type' => 'reset',
                'reset' => ['remove_ai_usage' => 'true'],
            ]),
            'application/x-www-form-urlencoded',
        );
        self::assertSame(200, $reset['status']);
        self::assertSame(0, $usageStore->readUsage()['dayCount']);
        self::assertSame(0, $usageStore->readUsage()['eventCount']);
        self::assertNotSame([], $usageStore->readThemeUsage());

        // api/admin.php reset[remove_ai_theme_usage] clears themeUsage while preserving non-zero counters
        $usageStore->reserveUsage(0);
        $usageStore->recordThemeUsage('alpha', 1700000700);
        $resetThemesKeepCounters = $this->httpRequest(
            'POST',
            '/api/admin.php',
            http_build_query([
                'csrf' => $this->csrf,
                'type' => 'reset',
                'reset' => ['remove_ai_theme_usage' => 'true'],
            ]),
            'application/x-www-form-urlencoded',
        );
        self::assertSame(200, $resetThemesKeepCounters['status']);
        self::assertSame(1, $usageStore->readUsage()['dayCount']);
        self::assertSame(1, $usageStore->readUsage()['eventCount']);
        self::assertSame([], $usageStore->readThemeUsage());
        self::assertFileExists($this->root . '/var/ai-jobs/usage.json');

        // api/admin.php reset[remove_ai_usage] resets day/event counters and removes usage.json when themeUsage is empty
        $resetEmpty = $this->httpRequest(
            'POST',
            '/api/admin.php',
            http_build_query([
                'csrf' => $this->csrf,
                'type' => 'reset',
                'reset' => ['remove_ai_usage' => 'true'],
            ]),
            'application/x-www-form-urlencoded',
        );
        self::assertSame(200, $resetEmpty['status']);
        self::assertSame(0, $usageStore->readUsage()['dayCount']);
        self::assertSame(0, $usageStore->readUsage()['eventCount']);
        self::assertSame([], $usageStore->readThemeUsage());
        self::assertFileDoesNotExist($this->root . '/var/ai-jobs/usage.json');
    }

    private function currentConfigRevision(): string
    {
        $path = $this->root . '/config/my.config.inc.php';
        clearstatcache(true, $path);

        return (string) hash_file('sha256', $path);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{status: int, json: array<string, mixed>, cookie: string, raw: string}
     */
    private function postJson(string $path, array $payload): array
    {
        return $this->httpRequest('POST', $path, json_encode($payload, JSON_THROW_ON_ERROR), 'application/json');
    }

    /**
     * @return array{status: int, json: array<string, mixed>, cookie: string, raw: string}
     */
    private function httpRequest(string $method, string $path, string $body = '', string $contentType = ''): array
    {
        $headers = ['Connection: close'];
        if ($this->cookie !== '') {
            $headers[] = 'Cookie: ' . $this->cookie;
        }
        if ($this->csrf !== '') {
            $headers[] = 'X-CSRF-Token: ' . $this->csrf;
        }
        if ($contentType !== '') {
            $headers[] = 'Content-Type: ' . $contentType;
            $headers[] = 'Content-Length: ' . strlen($body);
        }
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $body,
                'ignore_errors' => true,
                'timeout' => 5,
            ],
        ]);
        $raw = @file_get_contents($this->baseUrl . $path, false, $context);
        $responseHeaders = http_get_last_response_headers() ?? [];
        $status = 0;
        $cookie = $this->cookie;
        foreach ($responseHeaders as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $m) === 1) {
                $status = (int) $m[1];
            } elseif (stripos($line, 'Set-Cookie:') === 0 && preg_match('/Set-Cookie:\s*([^;\r\n]+)/i', $line, $m) === 1) {
                $cookie = $m[1];
            }
        }
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return [
            'status' => $status,
            'json' => is_array($decoded) ? $decoded : [],
            'cookie' => $cookie,
            'raw' => is_string($raw) ? $raw : '',
        ];
    }
}
