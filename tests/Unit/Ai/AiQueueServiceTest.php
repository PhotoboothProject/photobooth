<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiJob;
use Photobooth\Ai\AiJobStore;
use Photobooth\Ai\AiProviderInterface;
use Photobooth\Ai\AiQueueService;
use Photobooth\Ai\AiResult;
use Photobooth\Ai\ProviderRegistry;
use Photobooth\Ai\ThemeManager;

class AiQueueServiceTest extends TestCase
{
    private string $dir;
    /** @var list<string> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_ai_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/tmp', 0o775, true);
        $image = imagecreatetruecolor(8, 8);
        imagejpeg($image, $this->dir . '/tmp/a.jpg');
        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            ['id' => 'western', 'name' => 'W', 'slug' => 'western', 'enabled' => true, 'prompt' => 'p', 'profileIds' => ['dry']],
            ['id' => 'off', 'name' => 'O', 'slug' => 'off', 'enabled' => false, 'prompt' => 'p'],
        ]]));
    }

    protected function tearDown(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function service(array $settings = [], bool $profiles = true): AiQueueService
    {
        $this->launched = [];

        return new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: $profiles ? [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]] : [],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            settings: $settings,
            launcher: function (string $id): void {
                $this->launched[] = $id;
            },
        );
    }

    public function testEnqueueReturnsQueuedAndLaunchesWorkerWithoutRunningProvider(): void
    {
        $state = $this->service()->enqueue('o1', 'western', 'a.jpg', 'req1');
        $this->assertSame('queued', $state['status']);
        $this->assertSame([$state['jobId']], $this->launched);
        $this->assertDirectoryDoesNotExist($this->dir . '/out');
    }

    public function testIdempotencyKeyReturnsSameJob(): void
    {
        $service = $this->service();
        $first = $service->enqueue('o1', 'western', 'a.jpg', 'dup');
        $second = $service->enqueue('o1', 'western', 'a.jpg', 'dup');
        $this->assertSame($first['jobId'], $second['jobId']);
        $this->assertCount(1, $this->launched);
    }

    #[DataProvider('badSources')]
    public function testInvalidSourceIsRejected(string $source): void
    {
        $this->assertSame('INVALID_SOURCE', $this->service()->enqueue('o1', 'western', $source, 'x')['errorCode']);
    }

    public static function badSources(): array
    {
        return [['../a.jpg'], ['sub/a.jpg'], ['missing.jpg'], ['a.txt'], ['..\\a.jpg'], ['']];
    }

    public function testUnknownOrDisabledThemeAndMissingProfiles(): void
    {
        $this->assertSame('THEME_NOT_FOUND', $this->service()->enqueue('o1', 'nope', 'a.jpg', 'x')['errorCode']);
        $this->assertSame('THEME_NOT_FOUND', $this->service()->enqueue('o1', 'off', 'a.jpg', 'x')['errorCode']);
        $this->assertSame('NOT_CONFIGURED', $this->service([], false)->enqueue('o1', 'western', 'a.jpg', 'x')['errorCode']);
    }

    public function testRateLimitPerOwner(): void
    {
        $service = $this->service();
        for ($i = 0; $i < AiQueueService::MAX_JOBS_PER_MINUTE; $i++) {
            $this->assertSame('queued', $service->enqueue('o1', 'western', 'a.jpg', 'r' . $i)['status']);
        }
        $this->assertSame('RATE_LIMITED', $service->enqueue('o1', 'western', 'a.jpg', 'r-last')['errorCode']);
        $this->assertSame('queued', $service->enqueue('o2', 'western', 'a.jpg', 'r-other')['status']);
    }

    public function testBudgetLimit(): void
    {
        $service = $this->service(['maxJobsPerEvent' => 1]);
        $this->assertSame('queued', $service->enqueue('o1', 'western', 'a.jpg', 'b1')['status']);
        $this->assertSame('BUDGET_EXCEEDED', $service->enqueue('o1', 'western', 'a.jpg', 'b2')['errorCode']);
    }

    public function testProcessCompletesWithDryRunAndKeepsOriginal(): void
    {
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'p1');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('completed', $done['status']);
        $this->assertFileExists($this->dir . '/out/' . $done['outputFile']);
        $this->assertFileExists($this->dir . '/tmp/a.jpg');
        $status = $service->status('o1', $job['jobId']);
        $this->assertIsArray($status);
        $this->assertSame('completed', $status['status']);
    }

    public function testProcessIgnoresNonQueuedAndCanceledJobs(): void
    {
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'c1');
        $service->cancel('o1', $job['jobId']);
        $processed = $service->process($job['jobId']);
        $this->assertIsArray($processed);
        $this->assertSame('canceled', $processed['status']);
        $this->assertDirectoryDoesNotExist($this->dir . '/out');
    }

    public function testStatusAndCancelAreOwnerBound(): void
    {
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 's1');
        $this->assertNull($service->status('other', $job['jobId']));
        $this->assertNull($service->cancel('other', $job['jobId']));
        $this->assertNull($service->status('o1', 'not-an-id'));
    }

    public function testStaleRunningJobBecomesFailedTimeout(): void
    {
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 't1');
        $store = new AiJobStore($this->dir . '/jobs');
        $state = $store->read($job['jobId']);
        $state['status'] = 'running';
        $state['updatedAt'] = time() - 1000;
        $store->write($state);
        $status = $service->status('o1', $job['jobId']);
        $this->assertIsArray($status);
        $this->assertSame('failed', $status['status']);
        $this->assertSame('JOB_TIMEOUT', $status['errorCode']);
    }

    public function testPublicStateHidesInternals(): void
    {
        $public = AiQueueService::publicState(['jobId' => 'ai_x', 'owner' => 'secret', 'status' => 'queued', 'sourceFile' => 'a.jpg']);
        $this->assertSame(['jobId' => 'ai_x', 'status' => 'queued'], $public);
    }

    public function testFallbackChainRunsSecondProvider(): void
    {
        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            ['id' => 'western', 'name' => 'W', 'slug' => 'western', 'enabled' => true, 'prompt' => 'p', 'profileIds' => ['fail', 'dry']],
        ]]));

        $registry = new ProviderRegistry();
        $registry->register(new class () implements AiProviderInterface {
            public function driver(): string
            {
                return 'fail_driver';
            }

            public function transform(AiJob $job, array $providerConfig): AiResult
            {
                return new AiResult(ok: false, status: 'failed', errorCode: 'PROVIDER_ERROR');
            }

            public function testConnection(array $providerConfig): array
            {
                return ['ok' => false, 'message' => 'no'];
            }
        });

        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: [
                ['id' => 'fail', 'driver' => 'fail_driver', 'label' => 'F', 'enabled' => true],
                ['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true],
            ],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
        );

        $job = $service->enqueue('o1', 'western', 'a.jpg', 'fb1');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('fallback', $done['status']);
        $this->assertSame('dry', $done['profileId']);
        $this->assertSame(2, $done['attempts']);
    }

    public function testRateLimitRetriesOnceThenSucceeds(): void
    {
        $out = $this->dir . '/out';
        $slept = 0;
        $calls = 0;
        $registry = new ProviderRegistry();
        $registry->register(new class ($calls, $out) implements AiProviderInterface {
            public function __construct(private int &$calls, private string $out)
            {
            }

            public function driver(): string
            {
                return 'flaky';
            }

            public function transform(AiJob $job, array $providerConfig): AiResult
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return new AiResult(ok: false, status: 'failed', errorCode: 'PROVIDER_RATE_LIMIT');
                }
                if (!is_dir($this->out)) {
                    mkdir($this->out, 0o775, true);
                }
                $target = $this->out . '/ok.jpg';
                copy($job->sourceImagePath, $target);

                return new AiResult(ok: true, status: 'completed', outputImagePath: $target);
            }

            public function testConnection(array $providerConfig): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        });

        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            ['id' => 'western', 'name' => 'W', 'slug' => 'western', 'enabled' => true, 'prompt' => 'p', 'profileIds' => ['f1']],
        ]]));

        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $out,
            providerConfigs: [['id' => 'f1', 'driver' => 'flaky', 'label' => 'F', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
            sleeper: static function () use (&$slept): void {
                $slept++;
            },
        );

        $job = $service->enqueue('o1', 'western', 'a.jpg', 'retry1');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('completed', $done['status']);
        $this->assertSame(2, $calls);
        $this->assertSame(1, $slept);
    }

    public function testCleanupExpiredRemovesOnlyOldFinalJobs(): void
    {
        $store = new AiJobStore($this->dir . '/jobs');
        $service = $this->service();
        $old = $service->enqueue('o1', 'western', 'a.jpg', 'old');
        $fresh = $service->enqueue('o1', 'western', 'a.jpg', 'fresh');
        $running = $service->enqueue('o1', 'western', 'a.jpg', 'run');

        $oldState = $store->read($old['jobId']);
        $this->assertIsArray($oldState);
        $oldState['status'] = 'completed';
        $oldState['updatedAt'] = time() - 7200;
        $store->write($oldState);

        $freshState = $store->read($fresh['jobId']);
        $this->assertIsArray($freshState);
        $freshState['status'] = 'completed';
        $freshState['updatedAt'] = time();
        $store->write($freshState);

        $runState = $store->read($running['jobId']);
        $this->assertIsArray($runState);
        $runState['status'] = 'running';
        $runState['updatedAt'] = time() - 7200;
        $store->write($runState);

        $this->assertSame(1, $service->cleanupExpired(3600));
        $this->assertNull($store->read($old['jobId']));
        $this->assertNotNull($store->read($fresh['jobId']));
        $this->assertNotNull($store->read($running['jobId']));
    }

    public function testParallelLimitKeepsThirdJobQueuedAndTimesOutWithoutRunning(): void
    {
        $store = new AiJobStore($this->dir . '/jobs');
        $waits = 0;
        $service = new AiQueueService(
            store: $store,
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            sleeper: static function () use (&$waits): void {
                $waits++;
                usleep(200_000);
            },
            jobDeadlineSeconds: 1,
        );

        foreach (['j1', 'j2'] as $req) {
            $j = $service->enqueue('o1', 'western', 'a.jpg', $req);
            $s = $store->read($j['jobId']);
            $this->assertIsArray($s);
            $s['status'] = 'running';
            $s['updatedAt'] = time();
            $store->write($s);
        }

        $third = $service->enqueue('o1', 'western', 'a.jpg', 'j3');
        $this->assertSame('queued', $third['status']);

        $result = $service->process($third['jobId']);
        $this->assertIsArray($result);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('JOB_TIMEOUT', $result['errorCode']);
        $this->assertGreaterThan(0, $waits);
        $this->assertDirectoryDoesNotExist($this->dir . '/out');
    }

    public function testCancelDuringTransformKeepsCanceledAndSkipsPublisher(): void
    {
        $out = $this->dir . '/out';
        $published = false;
        $service = null;
        $registry = new ProviderRegistry();
        $registry->register(new class ($service, $out) implements AiProviderInterface {
            public function __construct(private ?AiQueueService &$service, private string $out)
            {
            }

            public function driver(): string
            {
                return 'cancel_mid_run';
            }

            public function transform(AiJob $job, array $providerConfig): AiResult
            {
                $this->service?->cancel('o1', $job->jobId);
                if (!is_dir($this->out)) {
                    mkdir($this->out, 0o775, true);
                }
                $target = $this->out . '/mid.jpg';
                copy($job->sourceImagePath, $target);

                return new AiResult(ok: true, status: 'completed', outputImagePath: $target);
            }

            public function testConnection(array $providerConfig): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        });

        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            ['id' => 'western', 'name' => 'W', 'slug' => 'western', 'enabled' => true, 'prompt' => 'p', 'profileIds' => ['c1']],
        ]]));

        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $out,
            providerConfigs: [['id' => 'c1', 'driver' => 'cancel_mid_run', 'label' => 'C', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
            publisher: static function () use (&$published): string {
                $published = true;

                return 'published.jpg';
            },
        );

        $job = $service->enqueue('o1', 'western', 'a.jpg', 'cm1');
        $result = $service->process($job['jobId']);
        $this->assertIsArray($result);
        $this->assertSame('canceled', $result['status']);
        $this->assertFalse($published);
        $this->assertFileDoesNotExist($out . '/mid.jpg');
        $status = $service->status('o1', $job['jobId']);
        $this->assertIsArray($status);
        $this->assertSame('canceled', $status['status']);
    }

    public function testEffectiveStatusRespectsCustomJobDeadline(): void
    {
        $store = new AiJobStore($this->dir . '/jobs');
        $service = new AiQueueService(
            store: $store,
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            jobDeadlineSeconds: 20,
        );

        $fresh = $service->enqueue('o1', 'western', 'a.jpg', 'dl-fresh');
        $freshState = $store->read($fresh['jobId']);
        $this->assertIsArray($freshState);
        $freshState['status'] = 'running';
        $freshState['updatedAt'] = time() - 25;
        $store->write($freshState);

        $stale = $service->enqueue('o1', 'western', 'a.jpg', 'dl-stale');
        $staleState = $store->read($stale['jobId']);
        $this->assertIsArray($staleState);
        $staleState['status'] = 'running';
        $staleState['updatedAt'] = time() - 35;
        $store->write($staleState);

        $freshStatus = $service->status('o1', $fresh['jobId']);
        $this->assertIsArray($freshStatus);
        $this->assertSame('running', $freshStatus['status']);

        $staleStatus = $service->status('o1', $stale['jobId']);
        $this->assertIsArray($staleStatus);
        $this->assertSame('failed', $staleStatus['status']);
        $this->assertSame('JOB_TIMEOUT', $staleStatus['errorCode']);
    }

    public function testEnqueuePassesSourceStyleToPublisher(): void
    {
        $seenStyles = [];
        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            publisher: static function (string $aiFile, string $sourceFile, array $theme, bool $applyFrame, string $sourceStyle) use (&$seenStyles): string {
                $seenStyles[] = $sourceStyle;

                return 'published_' . $sourceStyle . '.jpg';
            },
        );

        $collageJob = $service->enqueue('o1', 'western', 'a.jpg', 'style-collage', true, 'collage');
        $collageResult = $service->process($collageJob['jobId']);
        $this->assertIsArray($collageResult);
        $this->assertSame('completed', $collageResult['status']);

        $photoJob = $service->enqueue('o1', 'western', 'a.jpg', 'style-photo', true);
        $photoResult = $service->process($photoJob['jobId']);
        $this->assertIsArray($photoResult);
        $this->assertSame('completed', $photoResult['status']);

        $this->assertSame(['collage', 'photo'], $seenStyles);
    }

    public function testCollageTransformsAllSingleImagesAndAssembles(): void
    {
        foreach (['col.jpg', 'col-0.jpg', 'col-1.jpg', 'col-2.jpg'] as $fileName) {
            copy($this->dir . '/tmp/a.jpg', $this->dir . '/tmp/' . $fileName);
        }

        $assembledPaths = [];
        $assemblerApplyFrame = null;
        $publisherApplyFrame = null;
        $publisherSourceStyle = null;

        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $this->dir . '/out',
            providerConfigs: [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            publisher: static function (string $aiFile, string $sourceFile, array $theme, bool $applyFrame, string $sourceStyle) use (&$publisherApplyFrame, &$publisherSourceStyle): string {
                $publisherApplyFrame = $applyFrame;
                $publisherSourceStyle = $sourceStyle;

                return 'published_collage.jpg';
            },
            collageAssembler: static function (array $transformedPaths, string $destPath, bool $applyFrame) use (&$assembledPaths, &$assemblerApplyFrame): bool {
                $assembledPaths = $transformedPaths;
                $assemblerApplyFrame = $applyFrame;

                return copy($transformedPaths[0], $destPath);
            },
        );

        $job = $service->enqueue('o1', 'western', 'col.jpg', 'col-multi-1', true, 'collage');
        $result = $service->process($job['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('completed', $result['status']);
        $this->assertCount(3, $assembledPaths);
        $this->assertSame(3, count(array_unique($assembledPaths)));
        $this->assertTrue($assemblerApplyFrame);
        $this->assertFalse($publisherApplyFrame);
        $this->assertSame('collage', $publisherSourceStyle);
        $this->assertSame(['completed' => 3, 'total' => 3], $result['progress']);
        foreach ($assembledPaths as $transformedPath) {
            $this->assertFileDoesNotExist($transformedPath);
        }
        $usage = json_decode((string) file_get_contents($this->dir . '/jobs/usage.json'), true);
        $this->assertIsArray($usage);
        $this->assertSame(3, $usage['eventCount'] ?? null);
    }

    public function testCollageRotatesSpintaxPromptsAcrossFrames(): void
    {
        foreach (['spin.jpg', 'spin-0.jpg', 'spin-1.jpg', 'spin-2.jpg'] as $fileName) {
            copy($this->dir . '/tmp/a.jpg', $this->dir . '/tmp/' . $fileName);
        }
        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            [
                'id' => 'western',
                'name' => 'W',
                'slug' => 'western',
                'enabled' => true,
                'prompt' => 'Wild West scene at {saloon|canyon|ranch}',
                'negativePrompt' => 'no {crowd|bystanders|extra people}',
                'profileIds' => ['rec'],
            ],
        ]]));

        $out = $this->dir . '/out';
        $registry = new ProviderRegistry();
        $recorder = new class ($out) implements AiProviderInterface {
            /** @var list<string> */
            public array $seenPrompts = [];
            /** @var list<string> */
            public array $seenNegatives = [];

            public function __construct(
                private string $out,
            ) {
            }

            public function driver(): string
            {
                return 'recorder';
            }

            public function transform(AiJob $job, array $providerConfig): AiResult
            {
                $this->seenPrompts[] = $job->prompt;
                $this->seenNegatives[] = $job->negativePrompt;
                if (!is_dir($this->out)) {
                    mkdir($this->out, 0o775, true);
                }
                $target = $this->out . '/' . $job->jobId . '.jpg';
                copy($job->sourceImagePath, $target);

                return new AiResult(ok: true, status: 'completed', outputImagePath: $target);
            }

            public function testConnection(array $providerConfig): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        };
        $registry->register($recorder);

        $service = new AiQueueService(
            store: new AiJobStore($this->dir . '/jobs'),
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $out,
            providerConfigs: [['id' => 'rec', 'driver' => 'recorder', 'label' => 'R', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
            publisher: static fn (): string => 'published_spin.jpg',
            collageAssembler: static fn (array $transformedPaths, string $destPath, bool $applyFrame): bool => copy($transformedPaths[0], $destPath),
        );

        $job = $service->enqueue('o1', 'western', 'spin.jpg', 'spin-1', false, 'collage');
        $result = $service->process($job['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('completed', $result['status']);
        $this->assertCount(3, $recorder->seenPrompts);
        $this->assertCount(3, array_unique($recorder->seenPrompts));
        $this->assertCount(3, array_unique($recorder->seenNegatives));
        foreach ($recorder->seenPrompts as $prompt) {
            $this->assertStringNotContainsString('{', $prompt);
            $this->assertStringNotContainsString('|', $prompt);
        }
        foreach ($recorder->seenNegatives as $neg) {
            $this->assertStringNotContainsString('{', $neg);
            $this->assertStringNotContainsString('|', $neg);
        }
    }

    public function testCollageCancelDuringTransformIsNotOverwrittenByProgressUpdate(): void
    {
        copy($this->dir . '/tmp/a.jpg', $this->dir . '/tmp/colc.jpg');
        copy($this->dir . '/tmp/a.jpg', $this->dir . '/tmp/colc-0.jpg');
        copy($this->dir . '/tmp/a.jpg', $this->dir . '/tmp/colc-1.jpg');

        $out = $this->dir . '/ai-out';
        $store = new AiJobStore($this->dir . '/jobs');
        $registry = new ProviderRegistry();
        $cancelingProvider = new class ($out, $store) implements AiProviderInterface {
            public int $calls = 0;

            public function __construct(
                private readonly string $out,
                private readonly AiJobStore $store,
            ) {
            }

            public function driver(): string
            {
                return 'canceling';
            }

            public function transform(AiJob $job, array $providerConfig): AiResult
            {
                $this->calls++;
                if (!is_dir($this->out)) {
                    mkdir($this->out, 0o775, true);
                }
                $target = $this->out . '/' . $job->jobId . '.jpg';
                copy($job->sourceImagePath, $target);
                // Simulate user canceling the job while frame 0 is being transformed.
                $baseId = explode('_p', $job->jobId)[0];
                $current = $this->store->read($baseId);
                if ($current !== null) {
                    $current['status'] = 'canceled';
                    $current['errorCode'] = 'CANCELED';
                    $this->store->write($current);
                }

                return new AiResult(ok: true, status: 'completed', outputImagePath: $target);
            }

            public function testConnection(array $providerConfig): array
            {
                return ['ok' => true, 'message' => 'ok'];
            }
        };
        $registry->register($cancelingProvider);

        $published = false;
        $service = new AiQueueService(
            store: $store,
            sourceRootDir: $this->dir . '/tmp',
            aiOutputDir: $out,
            providerConfigs: [['id' => 'dry', 'driver' => 'canceling', 'label' => 'C', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
            publisher: static function () use (&$published): string {
                $published = true;

                return 'should_not_publish.jpg';
            },
            collageAssembler: static fn (array $transformedPaths, string $destPath): bool => copy($transformedPaths[0], $destPath),
        );

        $job = $service->enqueue('o1', 'western', 'colc.jpg', 'colc-1', false, 'collage');
        $result = $service->process($job['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('canceled', $result['status']);
        $this->assertSame(1, $cancelingProvider->calls);
        $this->assertFalse($published);
    }
}
