<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiJob;
use Photobooth\Ai\AiProviderInterface;
use Photobooth\Ai\AiQueueService;
use Photobooth\Ai\AiResult;
use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\DryRunAdapter;
use Photobooth\Ai\ProviderRegistry;
use Photobooth\Ai\ThemeManager;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;

class AiQueueServiceTest extends TestCase
{
    private string $dir;
    private ?string $oldRoot;
    private ?ConfigurationService $oldConfig;
    /** @var list<string> */
    private array $launched = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_ai_' . bin2hex(random_bytes(4));
        foreach (['config', 'data/tmp', 'data/images', 'data/thumbs', 'template/collage/landscape'] as $folder) {
            mkdir($this->dir . '/' . $folder, 0o775, true);
        }
        file_put_contents($this->dir . '/template/collage/landscape/three.json', json_encode([
            'width' => 300,
            'height' => 100,
            'layout' => [['0', '0', '100', '100', '0'], ['100', '0', '100', '100', '0'], ['200', '0', '100', '100', '0']],
        ]));
        file_put_contents($this->dir . '/config/my.config.inc.php', "<?php return ['ai' => ['max_jobs_per_event' => 1], 'database' => ['enabled' => false], 'textoncollage' => ['enabled' => false], 'collage' => ['layout' => '2+2-2', 'limit' => 4]];");
        $this->oldRoot = PathUtility::$rootPathCache;
        $this->oldConfig = $GLOBALS[ConfigurationService::class] ?? null;
        PathUtility::$rootPathCache = $this->dir . DIRECTORY_SEPARATOR;
        unset($GLOBALS[ConfigurationService::class]);
        $image = imagecreatetruecolor(8, 8);
        imagejpeg($image, $this->dir . '/data/tmp/a.jpg');
        file_put_contents($this->dir . '/themes.json', json_encode(['themes' => [
            ['id' => 'western', 'name' => 'W', 'slug' => 'western', 'enabled' => true, 'prompt' => 'p', 'profileIds' => ['dry']],
            ['id' => 'off', 'name' => 'O', 'slug' => 'off', 'enabled' => false, 'prompt' => 'p'],
        ]]));
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->oldRoot;
        if ($this->oldConfig === null) {
            unset($GLOBALS[ConfigurationService::class]);
        } else {
            $GLOBALS[ConfigurationService::class] = $this->oldConfig;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    /**
     * @param array<string, mixed> $settings
     */
    private function service(array $settings = [], ?callable $transform = null, ?callable $sleeper = null): AiQueueService
    {
        $this->launched = [];
        $registry = new ProviderRegistry();
        if ($transform !== null) {
            $adapter = $this->createStub(AiProviderInterface::class);
            $adapter->method('driver')->willReturn('dry_run');
            $adapter->method('transform')->willReturnCallback($transform);
            $registry->register($adapter);
        }

        return new AiQueueService(
            store: AiRuntime::store(),
            sourceRootDir: $this->dir . '/data/tmp',
            providerConfigs: [['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true]],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            settings: $settings,
            sleeper: $sleeper,
            registry: $registry,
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
        $this->assertSame([], glob($this->dir . '/data/images/*.jpg'));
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

    public function testBudgetLimit(): void
    {
        $service = $this->service(['maxJobsPerEvent' => 1]);
        $this->assertSame('queued', $service->enqueue('o1', 'western', 'a.jpg', 'b1')['status']);
        $this->assertSame('BUDGET_EXCEEDED', $service->enqueue('o1', 'western', 'a.jpg', 'b2')['errorCode']);
    }

    public function testPreviewAndQueueShareTheEventBudget(): void
    {
        $profile = ['id' => 'dry', 'driver' => 'dry_run'];
        $preview = new AiJob('preview', 'test', $this->dir . '/data/tmp/a.jpg', 'western', 'p');
        $this->assertTrue(AiRuntime::transformPreview($preview, $profile)->ok);
        $this->assertSame('BUDGET_EXCEEDED', AiRuntime::transformPreview($preview, $profile)->errorCode);
        $this->assertSame('BUDGET_EXCEEDED', $this->service(['maxJobsPerEvent' => 1])->enqueue('o1', 'western', 'a.jpg', 'queue')['errorCode']);
        $this->assertSame(1, AiRuntime::usage()['eventCount']);
    }

    public function testDamagedUsageAllowsDisplayButRejectsReservations(): void
    {
        $store = AiRuntime::store();
        $this->assertTrue($store->reserveUsage(1));
        file_put_contents($store->dir() . '/usage.json', '{}');

        $this->assertNull(AiRuntime::usage()['eventCount']);
        $this->expectException(\RuntimeException::class);
        $store->reserveUsage(1);
    }

    public function testProcessCompletesWithDryRunAndKeepsOriginal(): void
    {
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'p1');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('completed', $done['status']);
        $this->assertSame('a_ai_western.jpg', $done['outputFile']);
        $this->assertFileExists($this->dir . '/data/images/' . $done['outputFile']);
        $this->assertFileExists($this->dir . '/data/thumbs/' . $done['outputFile']);
        $this->assertFileExists($this->dir . '/data/tmp/a.jpg');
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
        $this->assertSame([], glob($this->dir . '/data/images/*.jpg'));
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
        $store = AiRuntime::store();
        $state = $store->read($job['jobId']);
        $state['status'] = 'running';
        $state['updatedAt'] = time() - 1000;
        $store->write($state);
        $status = $service->status('o1', $job['jobId']);
        $this->assertIsArray($status);
        $this->assertSame('failed', $status['status']);
        $this->assertSame('JOB_TIMEOUT', $status['errorCode']);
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
            store: AiRuntime::store(),
            sourceRootDir: $this->dir . '/data/tmp',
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
        $slept = 0;
        $calls = 0;
        $service = $this->service(transform: static function (AiJob $job, array $profile) use (&$calls): AiResult {
            if (++$calls === 1) {
                return new AiResult(ok: false, status: 'failed', errorCode: 'PROVIDER_RATE_LIMIT');
            }

            return (new DryRunAdapter())->transform($job, $profile);
        }, sleeper: static function () use (&$slept): void {
            $slept++;
        });

        $job = $service->enqueue('o1', 'western', 'a.jpg', 'retry1');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('completed', $done['status']);
        $this->assertSame(2, $calls);
        $this->assertSame(1, $slept);
        $this->assertSame(1, AiRuntime::usage()['eventCount']);
    }

    public function testCleanupExpiredRemovesOnlyOldFinalJobs(): void
    {
        $store = AiRuntime::store();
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
        $store = AiRuntime::store();
        $waits = 0;
        $service = new AiQueueService(
            store: $store,
            sourceRootDir: $this->dir . '/data/tmp',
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
        $this->assertSame([], glob($this->dir . '/data/images/*.jpg'));
    }

    public static function styles(): array
    {
        return [['photo'], ['collage']];
    }

    #[DataProvider('styles')]
    public function testCancelDuringTransformSkipsPublicationAndFurtherFrames(string $style): void
    {
        $this->addFrames();
        $calls = 0;
        $cancel = $this->service();
        $service = $this->service(transform: static function (AiJob $job, array $profile) use ($cancel, &$calls): AiResult {
            $calls++;
            $cancel->cancel('o1', explode('_p', $job->jobId)[0]);

            return (new DryRunAdapter())->transform($job, $profile);
        });
        $queued = $service->enqueue('o1', 'western', 'a.jpg', 'cancel', false, $style, 'three');
        $result = $service->process($queued['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('canceled', $result['status']);
        $this->assertSame(1, $calls);
        $this->assertSame([], glob($this->dir . '/data/images/*.jpg'));
        $this->assertSame([], glob($this->dir . '/data/tmp/*_ai_*.jpg'));
    }

    #[DataProvider('styles')]
    public function testResetDuringTransformCannotRestoreStateOrPublish(string $style): void
    {
        $this->addFrames();
        $store = AiRuntime::store();
        $service = $this->service(transform: static function (AiJob $job, array $profile) use ($store): AiResult {
            $store->resetMedia(static function (): void {
            });

            return (new DryRunAdapter())->transform($job, $profile);
        });
        $queued = $service->enqueue('o1', 'western', 'a.jpg', 'reset', false, $style, 'three');
        $this->assertNull($service->process($queued['jobId']));
        $this->assertNull($store->read($queued['jobId']));
        $this->assertSame([], glob($this->dir . '/data/images/*.jpg'));
    }

    public function testMismatchedCollageFramesAreRejectedBeforeReservationAndRecheckedByWorker(): void
    {
        $this->addFrames();
        $service = $this->service();
        $extraFrame = $this->dir . '/data/tmp/a-3.jpg';
        copy($this->dir . '/data/tmp/a.jpg', $extraFrame);
        $rejected = $service->enqueue('o1', 'western', 'a.jpg', 'extra', false, 'collage', 'three');
        $this->assertSame('INVALID_SOURCE', $rejected['errorCode']);
        $this->assertSame(0, AiRuntime::usage()['eventCount']);
        unlink($extraFrame);

        $job = $service->enqueue('o1', 'western', 'a.jpg', 'missing', false, 'collage', 'three');
        unlink($this->dir . '/data/tmp/a-2.jpg');
        $result = $service->process($job['jobId']);
        $this->assertIsArray($result);
        $this->assertSame('failed', $result['status']);
        $this->assertSame('INVALID_SOURCE', $result['errorCode']);
        $this->assertSame(0, $result['attempts']);
    }

    public function testCollageUsesSelectedThreeShotLayoutAndPublishesRawFrames(): void
    {
        $this->addFrames();
        $service = $this->service();
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'col-multi-1', false, 'collage', 'three');
        $result = $service->process($job['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('completed', $result['status']);
        $this->assertSame(['completed' => 3, 'total' => 3], $result['progress']);
        $this->assertSame('a_ai_western.jpg', $result['outputFile']);
        $size = getimagesize($this->dir . '/data/images/' . $result['outputFile']);
        $this->assertIsArray($size);
        $this->assertSame(300, $size[0]);
        $this->assertCount(3, glob($this->dir . '/data/tmp/*_ai_western.jpg') ?: []);
        $this->assertSame(3, AiRuntime::usage()['eventCount']);
    }

    public function testCollageReservesNextFrameBeforeCompetingEnqueue(): void
    {
        $this->addFrames();
        $calls = 0;
        $competing = $this->service(['maxJobsPerEvent' => 2]);
        $service = $this->service(['maxJobsPerEvent' => 2], transform: static function (AiJob $job, array $profile) use (&$calls, $competing): AiResult {
            if (++$calls === 2) {
                $other = $competing->enqueue('o2', 'western', 'a.jpg', 'competing');
                self::assertSame('BUDGET_EXCEEDED', $other['errorCode']);
            }

            return (new DryRunAdapter())->transform($job, $profile);
        });
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'limited', false, 'collage', 'three');
        $result = $service->process($job['jobId']);

        $this->assertIsArray($result);
        $this->assertSame('BUDGET_EXCEEDED', $result['errorCode']);
        $this->assertSame(2, $calls);
        $this->assertSame(2, AiRuntime::usage()['eventCount']);
    }

    public function testThemeUsageTracksCompletedPhotoAndSingleCollageOnly(): void
    {
        $this->addFrames();
        $service = $this->service();

        $photo = $service->enqueue('o1', 'western', 'a.jpg', 'usage-photo');
        $donePhoto = $service->process($photo['jobId']);
        $this->assertIsArray($donePhoto);
        $this->assertSame('completed', $donePhoto['status']);
        $usage = AiRuntime::themeUsage();
        $this->assertSame(1, $usage['western']['count']);
        $this->assertGreaterThan(0, $usage['western']['lastUsed']);

        $collage = $service->enqueue('o1', 'western', 'a.jpg', 'usage-collage', false, 'collage', 'three');
        $doneCollage = $service->process($collage['jobId']);
        $this->assertIsArray($doneCollage);
        $this->assertSame('completed', $doneCollage['status']);
        $this->assertSame(2, AiRuntime::themeUsage()['western']['count']);
        $this->assertSame(4, AiRuntime::usage()['eventCount']);

        // Failed job does not increment theme usage
        $failing = $this->service(transform: static fn (): AiResult => new AiResult(ok: false, status: 'failed', errorCode: 'PROVIDER_ERROR'));
        $failedJob = $failing->enqueue('o1', 'western', 'a.jpg', 'usage-fail');
        $failedDone = $failing->process($failedJob['jobId']);
        $this->assertIsArray($failedDone);
        $this->assertSame('failed', $failedDone['status']);
        $this->assertSame(2, AiRuntime::themeUsage()['western']['count']);

        // Canceled job does not increment theme usage
        $cancel = $this->service();
        $cancelService = $this->service(transform: static function (AiJob $job, array $profile) use ($cancel): AiResult {
            $cancel->cancel('o1', $job->jobId);

            return (new DryRunAdapter())->transform($job, $profile);
        });
        $canceledJob = $cancelService->enqueue('o1', 'western', 'a.jpg', 'usage-cancel');
        $canceledDone = $cancelService->process($canceledJob['jobId']);
        $this->assertIsArray($canceledDone);
        $this->assertSame('canceled', $canceledDone['status']);
        $this->assertSame(2, AiRuntime::themeUsage()['western']['count']);

        // Budget exceeded does not increment theme usage
        $limited = $this->service(['maxJobsPerEvent' => 1]);
        $this->assertSame('BUDGET_EXCEEDED', $limited->enqueue('o1', 'western', 'a.jpg', 'usage-limit')['errorCode']);
        $this->assertSame(2, AiRuntime::themeUsage()['western']['count']);
    }

    public function testFallbackAndUsageWriteErrorBehavior(): void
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

        $fallbackService = new AiQueueService(
            store: AiRuntime::store(),
            sourceRootDir: $this->dir . '/data/tmp',
            providerConfigs: [
                ['id' => 'fail', 'driver' => 'fail_driver', 'label' => 'F', 'enabled' => true],
                ['id' => 'dry', 'driver' => 'dry_run', 'label' => 'D', 'enabled' => true],
            ],
            themeManager: new ThemeManager($this->dir . '/themes.json'),
            registry: $registry,
        );
        $fbJob = $fallbackService->enqueue('o1', 'western', 'a.jpg', 'usage-fb');
        $fbDone = $fallbackService->process($fbJob['jobId']);
        $this->assertIsArray($fbDone);
        $this->assertSame('fallback', $fbDone['status']);
        $this->assertSame([], AiRuntime::themeUsage());

        // Corrupt usage.json during transform must not fail completed job or remove published output
        $store = AiRuntime::store();
        $service = $this->service(transform: static function (AiJob $job, array $profile) use ($store): AiResult {
            file_put_contents($store->dir() . '/usage.json', '{corrupt');

            return (new DryRunAdapter())->transform($job, $profile);
        });
        $job = $service->enqueue('o1', 'western', 'a.jpg', 'usage-corrupt');
        $done = $service->process($job['jobId']);
        $this->assertIsArray($done);
        $this->assertSame('completed', $done['status']);
        $this->assertFileExists($this->dir . '/data/images/' . $done['outputFile']);
        $this->assertSame('{corrupt', file_get_contents($store->dir() . '/usage.json'));
    }

    private function addFrames(): void
    {
        for ($index = 0; $index < 3; $index++) {
            copy($this->dir . '/data/tmp/a.jpg', $this->dir . '/data/tmp/a-' . $index . '.jpg');
        }
    }
}
