<?php

namespace Photobooth\Tests\Unit\Service;

use JsonException;
use Photobooth\Ai\GalleryPublisher;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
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
        mkdir(FolderEnum::IMAGES->absolute(), 0700, true);
        mkdir(FolderEnum::THUMBS->absolute(), 0700, true);
        foreach ([ConfigurationService::class, DatabaseManagerService::class, ImageMetadataCacheService::class, LoggerService::class, RemoteStorageQueueService::class, RemoteStorageService::class] as $class) {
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
        $this->enqueuePhotos($first, 'photo.jpg');
        $first->enqueue(['photo.jpg']);

        $second = $this->open('event-b.test');
        self::assertNull($second->claimNext());
        self::assertTrue($second->getEntries()[0]['blocked']);

        $this->enqueuePhotos($second, 'second.jpg');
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

    #[DataProvider('finishedJobRemoval')]
    public function testDeletingRetiredUploadsUsesOriginalDestination(bool $expired): void
    {
        $first = $this->open('event-a.test');
        $this->enqueuePhotos($first, 'photo.jpg');
        $claim = $first->claimNext();
        self::assertNotNull($claim);
        self::assertTrue($first->markDone($claim));
        if ($expired) {
            $file = $this->root . '/var/run/remotestorage_queue.php';
            [$header, $contents] = explode("\n", (string) file_get_contents($file), 2);
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
            $data['entries'][$claim['id']]['updatedAt'] = time() - 86401;
            file_put_contents($file, $header . "\n" . json_encode($data, JSON_THROW_ON_ERROR));
            $first->recoverInterrupted();
        } else {
            self::assertSame(1, $first->clearFinished());
        }
        self::assertSame([], $first->getEntries());

        $second = $this->open('event-b.test');
        $second->delete(['photo.jpg'], true);
        self::assertNull($second->claimNext());

        $cleanup = $first->claimNext();
        self::assertNotNull($cleanup);
        self::assertSame('delete', $cleanup['operation']);
        self::assertSame('photo.jpg', $cleanup['file']);
    }

    public static function finishedJobRemoval(): iterable
    {
        yield 'admin clear' => [false];
        yield '24 hour retention' => [true];
    }

    public function testWorkerInterruptionAndSeparateGalleryRetry(): void
    {
        $worker = $this->open('event.test', true);
        $this->enqueuePhotos($worker, 'photo.jpg');
        self::assertTrue($worker->acquireDrainLock());
        $other = $this->open('event.test', true);
        try {
            self::assertFalse($other->acquireDrainLock());
            self::assertNotNull($worker->claimNext());
            $this->enqueuePhotos($other, 'latest.jpg');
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
            self::assertSame(1, $other->retryFailed());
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

    public function testOriginalAndProcessedUploadsAreIndependentAndCanBothBeDeleted(): void
    {
        $queue = $this->open('event.test');
        $file = 'photo.jpg';
        $temp = FolderEnum::TEMP->absolute();
        mkdir($temp, 0700, true);
        file_put_contents($temp . '/' . $file, 'camera bytes');
        file_put_contents(FolderEnum::IMAGES->absolute() . '/' . $file, 'with effects');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/' . $file, 'thumbnail');

        self::assertSame([$file], $queue->enqueue([$file], [$file]));
        $photo = $queue->claimNext([$file]);
        self::assertNotNull($photo);
        self::assertSame('upload', $photo['operation']);
        self::assertTrue($queue->markDone($photo));

        $original = $queue->claimNext();
        self::assertNotNull($original);
        self::assertSame($file, $original['file']);
        self::assertSame('original', $original['operation']);
        self::assertSame(hash('xxh3', 'camera bytes'), $original['revision']);
        self::assertSame(['status' => 'done'], $queue->getStatusForFiles([$file])[$file]);
        self::assertTrue($queue->markDone($original));

        $queue->delete([$file], true);
        self::assertSame(['delete'], array_column($queue->getEntries(), 'operation'));
    }

    public function testDeletingAPendingOriginalAlsoCleansUpAnUntrackedRemoteResult(): void
    {
        $queue = $this->open('event.test');
        mkdir(FolderEnum::TEMP->absolute(), 0700, true);
        file_put_contents(FolderEnum::TEMP->absolute() . '/photo_ai_theme.jpg', 'AI original');
        $queue->enqueue([], ['photo_ai_theme.jpg']);

        $queue->delete(['photo_ai_theme.jpg'], true);
        $cleanup = $queue->claimNext();
        self::assertNotNull($cleanup);
        self::assertSame('delete', $cleanup['operation']);
        self::assertSame('photo_ai_theme.jpg', $cleanup['file']);
    }

    public function testAnIndividualRetryRequeuesOnlyTheSelectedSuccessfulJob(): void
    {
        $queue = $this->open('event.test');
        $this->enqueuePhotos($queue, 'photo.jpg', 'other.jpg');
        $photo = $queue->claimNext(['photo.jpg']);
        self::assertNotNull($photo);
        self::assertTrue($queue->markDone($photo));

        $finished = $queue->getEntries()[0];
        self::assertTrue($finished['retryable']);
        self::assertSame(0, $queue->retryFailed());
        self::assertSame('done', $queue->getStatusForFiles(['photo.jpg'])['photo.jpg']['status']);
        self::assertTrue($queue->retryEntry($finished['id']));
        self::assertNull($queue->getEntries()[0]['uploadedAt']);

        $retry = $queue->claimNext(['other.jpg'], selector: $finished['id']);
        self::assertNotNull($retry);
        self::assertSame('photo.jpg', $retry['file']);
        self::assertSame(1, $retry['attempts']);
        self::assertFalse($queue->retryEntry($finished['id']));
        self::assertNull($queue->claimNext(selector: $finished['id']));
        self::assertTrue($queue->markDone($retry));

        $other = $this->open('different.test');
        self::assertFalse($other->getEntries()[0]['retryable']);
        self::assertFalse($other->retryEntry($finished['id']));

        $queue->delete(['photo.jpg'], true);
        self::assertFalse($queue->retryEntry($finished['id']));
        self::assertNull($queue->claimNext(selector: $finished['id']));
        self::assertSame('pending', $queue->getStatusForFiles(['other.jpg'])['other.jpg']['status']);
    }

    public function testRegeneratingAnOriginalReplacesItsDeleteOnlyAtTheActiveDestination(): void
    {
        $queue = $this->open('event.test');
        $other = $this->open('other.test');
        $file = 'collage-0_ai_theme.jpg';
        $temp = FolderEnum::TEMP->absolute();
        mkdir($temp, 0700, true);
        file_put_contents($temp . '/' . $file, 'first original');

        foreach ([$queue, $other] as $destination) {
            $destination->enqueue([], [$file]);
            $upload = $destination->claimNext();
            self::assertNotNull($upload);
            self::assertTrue($destination->markDone($upload));
        }
        $queue->delete([$file], true);
        $oldDelete = $queue->claimNext();
        self::assertNotNull($oldDelete);
        $queue->markFailed($oldDelete, 'Remote delete failed', true);
        $oldSelector = array_values(array_filter($queue->getEntries(), static fn (array $entry): bool => !$entry['blocked']))[0]['id'];

        file_put_contents($temp . '/' . $file, 'regenerated original');
        $queue->enqueue([], [$file]);

        self::assertFalse($queue->retryEntry($oldSelector));
        $otherDelete = $other->claimNext();
        self::assertNotNull($otherDelete);
        self::assertSame('delete', $otherDelete['operation']);
        $queue->delete([$file], true);
        $newDelete = $queue->claimNext();
        self::assertNotNull($newDelete);
        self::assertSame('delete', $newDelete['operation']);
    }

    public function testConnectionBackoffGrowsToTheConfiguredCapAndResetsAfterSuccess(): void
    {
        $settings = ['retry_max_delay_minutes' => 1];
        $queue = $this->open('event.test', ftpOverrides: $settings);
        $this->enqueuePhotos($queue, 'photo.jpg');
        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        $queue->markFailed($claim, 'Thumbnail write failed');

        foreach ([30, 60, 60] as $failure => $delay) {
            $claim = $queue->claimNext();
            self::assertNotNull($claim);
            self::assertSame(2, $claim['attempts']);

            $before = time();
            self::assertSame($failure === 0, $queue->pauseAfterConnectionFailure($claim, 'Connection refused'));
            $queue = $this->open('event.test', ftpOverrides: $settings);
            $retryAt = $queue->getConnectionRetry()['retryAt'] ?? null;
            self::assertIsInt($retryAt);
            self::assertTrue($retryAt >= $before + $delay && $retryAt <= time() + $delay);

            self::assertSame(0, $queue->retryFailed());
            self::assertSame(['retryAt' => 0], $queue->getConnectionRetry());
        }

        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertSame(2, $claim['attempts']);
        self::assertTrue($queue->markDone($claim));
        self::assertTrue($queue->markConnectionRestored());
        $queue = $this->open('event.test', ftpOverrides: $settings);
        self::assertNull($queue->getConnectionRetry());
        self::assertFalse($queue->markConnectionRestored());
    }

    public function testManualConnectionRetryHoldsOnlyTheAffectedDestinationUntilRequested(): void
    {
        $settings = ['retry_automatic' => false];
        $queue = $this->open('event.test', ftpOverrides: $settings);
        $this->enqueuePhotos($queue, 'photo.jpg');
        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertTrue($queue->pauseAfterConnectionFailure($claim, 'Connection refused'));

        $other = $this->open('other-event.test', ftpOverrides: $settings);
        self::assertNull($other->getConnectionRetry());

        $queue = $this->open('event.test', ftpOverrides: $settings);
        self::assertSame(['retryAt' => null], $queue->getConnectionRetry());
        self::assertSame(0, $queue->retryFailed());
        self::assertSame(['retryAt' => 0], $queue->getConnectionRetry());

        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertSame(1, $claim['attempts']);
        self::assertFalse($queue->pauseAfterConnectionFailure($claim, 'Connection still refused'));
        self::assertSame(['retryAt' => null], $queue->getConnectionRetry());
    }

    public function testResetClearsAllDestinationsAndCannotRequeueDeletedMedia(): void
    {
        $first = $this->open('event-a.test');
        $this->enqueuePhotos($first, 'done.jpg', 'failed.jpg', 'pending.jpg');
        $done = $first->claimNext();
        self::assertNotNull($done);
        self::assertTrue($first->markDone($done));
        $failed = $first->claimNext();
        self::assertNotNull($failed);
        $first->markFailed($failed, 'File rejected', true);
        $pending = $first->claimNext();
        self::assertNotNull($pending);
        self::assertTrue($first->pauseAfterConnectionFailure($pending, 'Connection refused'));

        $second = $this->open('event-b.test');
        $this->enqueuePhotos($second, 'other-event.jpg');
        $claim = $second->claimNext();
        self::assertNotNull($claim);
        self::assertTrue($second->pauseAfterConnectionFailure($claim, 'Connection refused'));
        self::assertCount(4, $second->getEntries());

        $image = FolderEnum::IMAGES->absolute() . '/pending.jpg';
        $thumb = FolderEnum::THUMBS->absolute() . '/pending.jpg';
        $preserved = FolderEnum::IMAGES->absolute() . '/preserved.jpg';
        file_put_contents($preserved, 'outside reset callback');
        $second->resetMedia(static function () use ($image, $thumb): void {
            unlink($image);
            unlink($thumb);
        });

        self::assertFalse(file_exists($image));
        self::assertFalse(file_exists($thumb));
        self::assertSame('outside reset callback', file_get_contents($preserved));
        self::assertSame([], $second->getEntries());
        self::assertNull($second->getConnectionRetry());
        $first = $this->open('event-a.test');
        self::assertNull($first->getConnectionRetry());
        self::assertSame([], $first->enqueue(['pending.jpg', 'preserved.jpg']));

        self::assertSame(['new.jpg'], $this->enqueuePhotos($first, 'new.jpg'));
        $new = $first->claimNext();
        self::assertNotNull($new);
        self::assertSame('new.jpg', $new['file']);
        self::assertTrue($first->pauseAfterConnectionFailure($new, 'New outage'));
    }

    public function testResetClearsMediaWhileDrainIsActiveAndIgnoresStaleResults(): void
    {
        $worker = $this->open('event.test');
        $this->enqueuePhotos($worker, 'photo.jpg');
        self::assertTrue($worker->acquireDrainLock());
        try {
            $claim = $worker->claimNext();
            self::assertNotNull($claim);
            $reset = $this->open('event.test');
            $image = FolderEnum::IMAGES->absolute() . '/photo.jpg';
            $thumb = FolderEnum::THUMBS->absolute() . '/photo.jpg';
            $reset->resetMedia(static function () use ($image, $thumb): void {
                unlink($image);
                unlink($thumb);
            });

            self::assertFalse(file_exists($image));
            self::assertSame([], $reset->getEntries());
            self::assertSame(['photo.jpg'], $this->enqueuePhotos($reset, 'photo.jpg'));
            self::assertFalse($worker->markDone($claim));
            self::assertFalse($worker->pauseAfterConnectionFailure($claim, 'Stale connection failure'));
            self::assertNull($reset->getConnectionRetry());
            self::assertSame(['status' => 'pending'], $reset->getStatusForFiles(['photo.jpg'])['photo.jpg']);
        } finally {
            $worker->releaseDrainLock();
        }
    }

    public function testAiPublisherQueuesGalleryAndRetainedOriginalForDeferredRemoteStorage(): void
    {
        $queue = $this->open('event.test');
        mkdir(FolderEnum::TEMP->absolute(), 0700, true);
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export([
            'ftp' => [
                'enabled' => true,
                'host' => 'event.test',
                'path' => 'photos/%title%',
                'title' => 'Event',
            ],
            'picture' => ['keep_original' => true, 'take_frame' => true, 'frame' => 'frame.png'],
        ], true) . ';');
        unset($GLOBALS[ConfigurationService::class], $GLOBALS[RemoteStorageService::class]);
        $frame = imagecreatetruecolor(64, 48);
        self::assertInstanceOf(\GdImage::class, $frame);
        imagefill($frame, 0, 0, 0xFF0000);
        self::assertTrue(imagepng($frame, $this->root . '/frame.png'));
        ConfigurationService::getInstance();
        $image = imagecreatetruecolor(64, 48);
        self::assertInstanceOf(\GdImage::class, $image);
        imagefill($image, 0, 0, 0x0000FF);
        ob_start();
        imagejpeg($image);
        $bytes = ob_get_clean();
        self::assertIsString($bytes);

        $name = GalleryPublisher::publishBytes($bytes, 'capture.jpg', ['slug' => 'theme'], true);

        self::assertSame('capture_ai_theme.jpg', $name);
        self::assertFileExists(FolderEnum::IMAGES->absolute() . '/' . $name);
        self::assertFileExists(FolderEnum::THUMBS->absolute() . '/' . $name);
        self::assertFileExists(FolderEnum::TEMP->absolute() . '/' . $name);
        $raw = imagecreatefromjpeg(FolderEnum::TEMP->absolute() . '/' . $name);
        $framed = imagecreatefromjpeg(FolderEnum::IMAGES->absolute() . '/' . $name);
        self::assertInstanceOf(\GdImage::class, $raw);
        self::assertInstanceOf(\GdImage::class, $framed);
        self::assertNotSame(imagecolorat($raw, 0, 0), imagecolorat($framed, 0, 0));
        $entries = $queue->getEntries();
        self::assertEqualsCanonicalizing(['upload', 'original'], array_column($entries, 'operation'));
        self::assertSame([$name, $name], array_column($entries, 'file'));

        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertSame('upload', $claim['operation']);
        $queue->delete([$name], true);
        self::assertSame(['delete'], array_column($queue->getEntries(), 'operation'));

        $collage = imagecreatetruecolor(64, 48);
        self::assertInstanceOf(\GdImage::class, $collage);
        $collageName = GalleryPublisher::publishGdImage($collage, 'collage.jpg', ['slug' => 'theme'], false, 'collage', [$bytes, $bytes]);
        self::assertSame('collage_ai_theme.jpg', $collageName);
        self::assertFileExists(FolderEnum::TEMP->absolute() . '/collage-0_ai_theme.jpg');
        self::assertFileExists(FolderEnum::TEMP->absolute() . '/collage-1_ai_theme.jpg');
        $entries = $queue->getEntries();
        self::assertEqualsCanonicalizing(['delete', 'upload', 'original', 'original'], array_column($entries, 'operation'));
        self::assertContains('collage-0_ai_theme.jpg', array_column($entries, 'file'));
        self::assertContains('collage-1_ai_theme.jpg', array_column($entries, 'file'));
    }

    public function testInvalidQueueCannotBeOverwrittenByEnqueue(): void
    {
        $queue = $this->open('event.test');
        $this->enqueuePhotos($queue, 'photo.jpg');
        $file = $this->root . '/var/run/remotestorage_queue.php';
        $existing = (string) file_get_contents($file);
        $invalid = substr($existing, 0, -1);
        file_put_contents($file, $invalid);

        $this->expectException(JsonException::class);
        try {
            $this->enqueuePhotos($queue, 'second.jpg');
        } finally {
            self::assertSame($invalid, file_get_contents($file));
        }
    }

    public function testGalleryDisabledDoesNotHideBlockedDestination(): void
    {
        $old = $this->open('old.example.test', gallery: true);
        $this->enqueuePhotos($old, 'photo.jpg');

        $current = $this->open('new.example.test', gallery: false);
        $gallery = array_values(array_filter(
            $current->getEntries(),
            static fn (array $entry): bool => $entry['operation'] === 'gallery'
        ));

        self::assertCount(1, $gallery);
        self::assertTrue($gallery[0]['blocked']);
        self::assertFalse($gallery[0]['galleryDisabled']);
    }

    public function testRegeneratedOriginalPreservesUploadingDeleteClaim(): void
    {
        $queue = $this->open('ftp.example.test');
        $this->enqueuePhotos($queue, 'ai.jpg');
        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertTrue($queue->markDone($claim));

        $queue->delete(['ai.jpg'], true);
        $deleteClaim = $queue->claimNext();
        self::assertNotNull($deleteClaim);
        self::assertSame('delete', $deleteClaim['operation']);

        $tempDir = FolderEnum::TEMP->absolute();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0700, true);
        }
        file_put_contents($tempDir . DIRECTORY_SEPARATOR . 'ai.jpg', 'new original');
        $queue->enqueue([], ['ai.jpg']);

        self::assertTrue($queue->markDone($deleteClaim));
        $entries = $queue->getEntries();
        $operations = array_column($entries, 'status', 'operation');
        self::assertSame(RemoteStorageQueueService::STATUS_DONE, $operations['delete'] ?? null);
        self::assertSame(RemoteStorageQueueService::STATUS_PENDING, $operations['original'] ?? null);
    }

    public function testEnqueueMissingQueuesOnlyAbsentFilesAndRequeuesDoneFilesRemovedRemotely(): void
    {
        $queue = $this->open('event.test');
        mkdir(FolderEnum::TEMP->absolute(), 0700, true);

        // Present remotely (must NOT be queued)
        file_put_contents(FolderEnum::IMAGES->absolute() . '/present.jpg', 'img1');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/present.jpg', 'th1');
        file_put_contents(FolderEnum::TEMP->absolute() . '/present.jpg', 'orig1');

        // Marked done earlier in queue, but removed from remote images/ (MUST be requeued)
        file_put_contents(FolderEnum::IMAGES->absolute() . '/removed.jpg', 'img2');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/removed.jpg', 'th2');
        $queue->enqueue(['removed.jpg']);
        $claim = $queue->claimNext();
        self::assertNotNull($claim);
        self::assertTrue($queue->markDone($claim));

        // Thumbnail missing remotely (MUST be queued)
        file_put_contents(FolderEnum::IMAGES->absolute() . '/no_thumb.jpg', 'img3');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/no_thumb.jpg', 'th3');

        // Rendered framed collage in tmp/ (MUST be skipped as original) + raw single shots (MUST be queued) + raw AI photo (MUST be queued)
        file_put_contents(FolderEnum::IMAGES->absolute() . '/collage.jpg', 'img-collage');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/collage.jpg', 'th-collage');
        file_put_contents(FolderEnum::TEMP->absolute() . '/collage.jpg', 'rendered-collage');
        file_put_contents(FolderEnum::TEMP->absolute() . '/collage-0.jpg', 'raw-0');
        file_put_contents(FolderEnum::TEMP->absolute() . '/collage-1.jpg', 'raw-1');
        file_put_contents(FolderEnum::IMAGES->absolute() . '/photo_ai_disco.jpg', 'ai-img');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/photo_ai_disco.jpg', 'ai-th');
        file_put_contents(FolderEnum::TEMP->absolute() . '/photo_ai_disco.jpg', 'ai-raw');

        // Orphaned original without valid image+thumb (MUST be skipped)
        file_put_contents(FolderEnum::TEMP->absolute() . '/orphan_ai_disco.jpg', 'orphan-raw');

        // Pending delete job with leftover tmp/ file (MUST be skipped and keep delete job!)
        file_put_contents(FolderEnum::TEMP->absolute() . '/deleting.jpg', 'del-orig');
        $queue->delete(['deleting.jpg'], true);

        // Already pending missing upload (MUST be counted in alreadyQueued, not requeued)
        file_put_contents(FolderEnum::IMAGES->absolute() . '/pending_img.jpg', 'p-img');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/pending_img.jpg', 'p-th');
        $queue->enqueue(['pending_img.jpg']);

        $remote = $this->createMock(RemoteStorageService::class);
        $remote->method('getStorageFolder')->willReturn('photos/event');
        $remote->method('listFileNames')->willReturnMap([
            ['photos/event/images', ['present.jpg' => true, 'no_thumb.jpg' => true, 'collage.jpg' => true, 'photo_ai_disco.jpg' => true]],
            ['photos/event/thumbs', ['present.jpg' => true, 'removed.jpg' => true, 'collage.jpg' => true, 'photo_ai_disco.jpg' => true]],
            ['photos/event/originals', ['present.jpg' => true]],
        ]);

        $counts = $queue->enqueueMissing($remote, true);
        self::assertSame(['uploads' => 2, 'originals' => 3, 'alreadyQueued' => 1], $counts);

        $pending = array_values(array_filter(
            $queue->getEntries(),
            static fn (array $e): bool => $e['status'] === RemoteStorageQueueService::STATUS_PENDING
        ));
        $uploads = array_column(array_filter($pending, static fn (array $e): bool => $e['operation'] === 'upload'), 'file');
        $originals = array_column(array_filter($pending, static fn (array $e): bool => $e['operation'] === 'original'), 'file');
        $deletes = array_column(array_filter($pending, static fn (array $e): bool => $e['operation'] === 'delete'), 'file');
        self::assertEqualsCanonicalizing(['removed.jpg', 'no_thumb.jpg', 'pending_img.jpg'], $uploads);
        self::assertEqualsCanonicalizing(['collage-0.jpg', 'collage-1.jpg', 'photo_ai_disco.jpg'], $originals);
        self::assertSame(['deleting.jpg'], $deletes);

        // When keepOriginal is false, no originals should be queried or queued
        $remoteNoOrig = $this->createMock(RemoteStorageService::class);
        $remoteNoOrig->method('getStorageFolder')->willReturn('photos/event');
        $remoteNoOrig->expects(self::exactly(2))->method('listFileNames')->willReturnMap([
            ['photos/event/images', ['present.jpg' => true, 'collage.jpg' => true, 'photo_ai_disco.jpg' => true]],
            ['photos/event/thumbs', ['present.jpg' => true, 'collage.jpg' => true, 'photo_ai_disco.jpg' => true]],
        ]);
        self::assertSame(['uploads' => 0, 'originals' => 0, 'alreadyQueued' => 3], $queue->enqueueMissing($remoteNoOrig, false));
    }

    public function testEnqueueMissingHandlesUploadingFailedGalleryAndConnectionRestore(): void
    {
        $queue = $this->open('event.test', true);
        $this->enqueuePhotos($queue, 'inflight.jpg', 'failed.jpg');

        $inflight = $queue->claimNext(['inflight.jpg']);
        self::assertNotNull($inflight);
        self::assertSame('inflight.jpg', $inflight['file']);

        $failed = $queue->claimNext(['failed.jpg']);
        self::assertNotNull($failed);
        self::assertSame('failed.jpg', $failed['file']);
        $queue->pauseAfterConnectionFailure($failed, 'temporary outage');
        self::assertNotNull($queue->getConnectionRetry());

        $failingRemote = $this->createMock(RemoteStorageService::class);
        $failingRemote->method('getStorageFolder')->willReturn('photos/event');
        $failingRemote->method('listFileNames')->willThrowException(new \RuntimeException('connection lost'));
        try {
            $queue->enqueueMissing($failingRemote, false);
            self::fail('Expected RuntimeException from failing remote listing');
        } catch (\RuntimeException) {
            self::assertNotNull($queue->getConnectionRetry());
        }

        // Re-claim and mark failed entry explicitly as STATUS_FAILED to verify requeue path
        $failed = $queue->claimNext(['failed.jpg']);
        self::assertNotNull($failed);
        $queue->markFailed($failed, 'perm error', true);
        file_put_contents(FolderEnum::IMAGES->absolute() . '/fresh.jpg', 'fresh-img');
        file_put_contents(FolderEnum::THUMBS->absolute() . '/fresh.jpg', 'fresh-th');

        $remote = $this->createMock(RemoteStorageService::class);
        $remote->method('getStorageFolder')->willReturn('photos/event');
        $remote->method('listFileNames')->willReturn([]);

        $counts = $queue->enqueueMissing($remote, false);
        self::assertSame(['uploads' => 2, 'originals' => 0, 'alreadyQueued' => 1], $counts);
        self::assertNull($queue->getConnectionRetry());

        $entriesByFile = [];
        foreach ($queue->getEntries() as $entry) {
            $entriesByFile[$entry['operation'] . ':' . $entry['file']] = $entry;
        }
        self::assertSame(RemoteStorageQueueService::STATUS_UPLOADING, $entriesByFile['upload:inflight.jpg']['status']);
        self::assertSame(RemoteStorageQueueService::STATUS_PENDING, $entriesByFile['upload:failed.jpg']['status']);
        self::assertSame(RemoteStorageQueueService::STATUS_PENDING, $entriesByFile['upload:fresh.jpg']['status']);
        self::assertArrayHasKey('gallery:', $entriesByFile);
    }

    /** @return list<string> */
    private function enqueuePhotos(RemoteStorageQueueService $queue, string ...$filenames): array
    {
        foreach ($filenames as $file) {
            file_put_contents(FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $file, 'photo ' . $file);
            file_put_contents(FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $file, 'thumbnail ' . $file);
        }

        return $queue->enqueue($filenames);
    }

    private function open(string $host, bool $gallery = false, array $ftpOverrides = []): RemoteStorageQueueService
    {
        $ftp = $ftpOverrides + [
            'enabled' => true,
            'host' => $host,
            'path' => 'photos/%title%',
            'title' => 'Event',
            'create_webpage' => $gallery,
        ];
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export(['ftp' => $ftp], true) . ';');
        $GLOBALS[ConfigurationService::class] = new ConfigurationService();
        $GLOBALS[RemoteStorageService::class] = new RemoteStorageService();

        return new RemoteStorageQueueService();
    }
}
