<?php

namespace Photobooth\Tests\Unit\Service;

use JsonException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class RemoteStorageQueueServiceTest extends TestCase
{
    private string $root;
    private ?string $originalRoot;
    private array $services = [];

    protected function setUp(): void
    {
        $this->originalRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'photobooth-queue-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/config', 0700, true);
        mkdir($this->root . '/var/run', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([ConfigurationService::class, LoggerService::class, RemoteStorageService::class] as $class) {
            $this->services[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->services as $class => $service) {
            if ($service === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $service;
            }
        }
        PathUtility::$rootPathCache = $this->originalRoot;
        (new Filesystem())->remove($this->root);
    }

    public function testSwitchingHostsCannotSendOrDeletePhotosAtTheNewHost(): void
    {
        $first = $this->open('event-a.test');
        $first->enqueue(['photo.jpg' => 'original']);
        $first->enqueue(['photo.jpg' => 'original']);

        $second = $this->open('event-b.test');
        self::assertNull($second->claimNext());
        self::assertTrue($second->getEntries()[0]['blocked']);

        $second->enqueue(['second.jpg' => 'new photo']);
        $claimed = $second->claimNext(['photo.jpg']);
        self::assertNotNull($claimed);
        self::assertSame('second.jpg', $claimed['file']);
        self::assertTrue($second->markDone($claimed));

        $first = $this->open('event-a.test');
        $claimed = $first->claimNext();
        self::assertNotNull($claimed);
        self::assertSame('photo.jpg', $claimed['file']);
        self::assertSame(1, $claimed['attempts']);

        $second->delete(['photo.jpg'], true);
        self::assertFalse($first->markDone($claimed));
        self::assertNull($second->claimNext());
        $cleanup = $first->claimNext();
        self::assertNotNull($cleanup);
        self::assertSame('delete', $cleanup['operation']);
        self::assertSame('photo.jpg', $cleanup['file']);
    }

    public function testWorkerInterruptionAndSeparateGalleryRetry(): void
    {
        $worker = $this->open('event.test', true);
        $worker->enqueue(['photo.jpg' => 'first']);
        self::assertTrue($worker->acquireDrainLock());
        $other = $this->open('event.test', true);
        try {
            self::assertFalse($other->acquireDrainLock());
            self::assertNotNull($worker->claimNext());
            $other->enqueue(['latest.jpg' => 'second']);
        } finally {
            $worker->releaseDrainLock();
        }

        self::assertTrue($other->acquireDrainLock());
        try {
            $other->recoverInterrupted();
            $recovered = $other->claimNext();
            self::assertNotNull($recovered);
            self::assertSame('photo.jpg', $recovered['file']);
            self::assertSame(1, $recovered['attempts']);
            self::assertTrue($other->markDone($recovered));

            $gallery = $other->claimNext();
            self::assertNotNull($gallery);
            self::assertSame('gallery', $gallery['operation']);
            $other->markFailed($gallery, 'Template missing', true);
            $latest = $other->claimNext();
            self::assertNotNull($latest);
            $other->releaseClaim($latest, 'Connection refused');
            $other->pause();
            self::assertTrue($other->isPaused());
            self::assertSame(1, $other->retryFailed());
            self::assertFalse($other->isPaused());
            $gallery = $other->claimNext();
            self::assertNotNull($gallery);
            self::assertSame('gallery', $gallery['operation']);
            self::assertTrue($other->markDone($gallery));
            self::assertSame(['status' => 'done'], $other->getStatusForFiles(['photo.jpg'])['photo.jpg']);
            self::assertSame(1, $other->getCounts()[RemoteStorageQueueService::STATUS_PENDING]);
        } finally {
            $other->releaseDrainLock();
        }
    }

    public function testInvalidQueueCannotBeOverwrittenByEnqueue(): void
    {
        $queue = $this->open('event.test');
        $queue->enqueue(['photo.jpg' => 'original']);
        $file = $this->root . '/var/run/remotestorage_queue.php';
        $existing = (string) file_get_contents($file);
        $invalid = substr($existing, 0, -1);
        file_put_contents($file, $invalid);

        $this->expectException(JsonException::class);
        try {
            $queue->enqueue(['second.jpg' => 'new']);
        } finally {
            self::assertSame($invalid, file_get_contents($file));
        }
    }

    private function open(string $host, bool $gallery = false): RemoteStorageQueueService
    {
        $ftp = ['enabled' => true, 'baseURL' => $host, 'folder' => 'photos', 'title' => 'Event', 'create_webpage' => $gallery];
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export(['ftp' => $ftp], true) . ';');
        $GLOBALS[ConfigurationService::class] = new ConfigurationService();
        $GLOBALS[RemoteStorageService::class] = new RemoteStorageService();

        return new RemoteStorageQueueService();
    }
}
