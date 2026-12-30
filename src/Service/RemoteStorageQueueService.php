<?php

namespace Photobooth\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Utility\PathUtility;

class RemoteStorageQueueService
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_UPLOADING = 'uploading';
    public const STATUS_DONE = 'done';
    public const STATUS_FAILED = 'failed';

    private const MAX_ATTEMPTS = 3;
    private const DONE_RETENTION_SECONDS = 86400;
    private const FIRST_RETRY_SECONDS = 30;
    private const FILE_HEADER = "<?php http_response_code(404); exit; __halt_compiler();\n";

    private string $queueFile;
    private string $legacyQueueFile;
    private string $destination;
    private bool $createWebpage;
    private bool $retryAutomatically;
    private int $maxRetryDelay;
    /** @var resource|null */
    private $drainLock = null;

    public function __construct()
    {
        $this->queueFile = PathUtility::getAbsolutePath('var/run/remotestorage_queue.php');
        $this->legacyQueueFile = PathUtility::getAbsolutePath('var/run/remotestorage_queue.json');
        $this->destination = RemoteStorageService::getInstance()->getDestinationId();
        $config = ConfigurationService::getInstance()->getConfiguration()['ftp'];
        $this->createWebpage = $config['create_webpage'];
        $this->retryAutomatically = $config['retry_automatic'];
        $this->maxRetryDelay = $config['retry_max_delay_minutes'] * 60;
    }

    /**
     * Compares local images, thumbs, and retained originals against remote storage and queues missing files.
     *
     * @return array{uploads: int, originals: int, alreadyQueued: int}
     */
    public function enqueueMissing(RemoteStorageService $remoteStorage, bool $keepOriginal): array
    {
        $storageFolder = $remoteStorage->getStorageFolder();
        $remoteImages = $remoteStorage->listFileNames($storageFolder . '/images');
        $remoteThumbs = $remoteStorage->listFileNames($storageFolder . '/thumbs');
        $remoteOriginals = $keepOriginal ? $remoteStorage->listFileNames($storageFolder . '/originals') : [];

        // Only clear an outage pause once all remote directory listings succeeded.
        $this->markConnectionRestored();

        $imagesDir = FolderEnum::IMAGES->absolute();
        $thumbsDir = FolderEnum::THUMBS->absolute();
        $localValidImages = [];
        $missingUploads = [];
        foreach ($this->listLocalMediaFiles($imagesDir) as $file) {
            if (!is_file($thumbsDir . DIRECTORY_SEPARATOR . $file)) {
                continue;
            }
            $localValidImages[$file] = true;
            if (!isset($remoteImages[$file]) || !isset($remoteThumbs[$file])) {
                $missingUploads[] = $file;
            }
        }

        $candidateOriginals = [];
        if ($keepOriginal) {
            $tempDir = FolderEnum::TEMP->absolute();
            foreach ($this->listLocalMediaFiles($tempDir) as $file) {
                $stem = pathinfo($file, PATHINFO_FILENAME);
                $ext = pathinfo($file, PATHINFO_EXTENSION);
                if (
                    !str_contains($stem, '_ai_')
                    && preg_match('/-[0-9]+$/', $stem) !== 1
                    && (
                        is_file($tempDir . DIRECTORY_SEPARATOR . $stem . '-0.' . $ext)
                        || is_file($tempDir . DIRECTORY_SEPARATOR . $stem . '-0.jpg')
                    )
                ) {
                    // Rendered collages in data/tmp/ include post-processing; only their raw single shots belong in originals/.
                    continue;
                }
                if (isset($remoteOriginals[$file])) {
                    continue;
                }
                $parent = $this->resolveOriginalParent($file, $localValidImages, $remoteImages, $remoteThumbs);
                if ($parent === null) {
                    // Skip orphaned originals without a valid gallery image and thumbnail.
                    continue;
                }
                $candidateOriginals[$file] = $parent;
            }
        }

        $alreadyQueued = 0;
        $queuedUploads = 0;
        $queuedOriginals = 0;
        $this->modify(function (array &$data) use ($missingUploads, $candidateOriginals, &$alreadyQueued, &$queuedUploads, &$queuedOriginals): void {
            $images = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR;
            $thumbs = FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR;
            $temp = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR;
            $queuedAnyUpload = false;

            foreach (array_unique($missingUploads) as $file) {
                $image = @hash_file('xxh3', $images . $file);
                $thumb = @hash_file('xxh3', $thumbs . $file);
                if ($image === false || $thumb === false) {
                    continue;
                }
                $photoId = $this->destination . ':' . $file;
                if (($data['entries'][$photoId]['operation'] ?? null) === 'delete') {
                    continue;
                }
                $queuedAnyUpload = true;
                if ($this->enqueueUpload($data['entries'], $file, 'upload', $image . '/' . $thumb, true)) {
                    $queuedUploads++;
                } elseif (in_array($data['entries'][$photoId]['status'] ?? null, [self::STATUS_PENDING, self::STATUS_UPLOADING], true)) {
                    $alreadyQueued++;
                }
            }

            foreach ($candidateOriginals as $file => $parent) {
                $photoId = $this->destination . ':' . $file;
                $parentId = $this->destination . ':' . $parent;
                if (
                    ($data['entries'][$photoId]['operation'] ?? null) === 'delete'
                    || ($data['entries'][$parentId]['operation'] ?? null) === 'delete'
                ) {
                    continue;
                }
                $revision = @hash_file('xxh3', $temp . $file);
                if ($revision === false) {
                    continue;
                }
                $entryId = $this->destination . ':original:' . $file;
                if ($this->enqueueUpload($data['entries'], $file, 'original', $revision, true)) {
                    $queuedOriginals++;
                } elseif (in_array($data['entries'][$entryId]['status'] ?? null, [self::STATUS_PENDING, self::STATUS_UPLOADING], true)) {
                    $alreadyQueued++;
                }
            }

            if ($this->createWebpage && $queuedAnyUpload) {
                $id = $this->destination . ':';
                $data['entries'][$id] ??= $this->newEntry($id, '', 'gallery', $this->destination);
            }
        });

        return [
            'uploads' => $queuedUploads,
            'originals' => $queuedOriginals,
            'alreadyQueued' => $alreadyQueued,
        ];
    }

    /**
     * @param array<string, true> $localValidImages
     * @param array<string, true> $remoteImages
     * @param array<string, true> $remoteThumbs
     */
    private function resolveOriginalParent(string $file, array $localValidImages, array $remoteImages, array $remoteThumbs): ?string
    {
        $hasValidParent = static fn (string $candidate): bool => isset($localValidImages[$candidate])
            || (isset($remoteImages[$candidate]) && isset($remoteThumbs[$candidate]));

        if ($hasValidParent($file)) {
            return $file;
        }
        $stem = pathinfo($file, PATHINFO_FILENAME);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        if (preg_match('/^(.+)-[0-9]+(_ai_[a-z0-9-]+)$/D', $stem, $m) === 1) {
            $parent = $m[1] . $m[2] . '.' . $ext;
            if ($hasValidParent($parent)) {
                return $parent;
            }
            if ($hasValidParent($m[1] . $m[2] . '.jpg')) {
                return $m[1] . $m[2] . '.jpg';
            }
        }
        if (preg_match('/^(.+)-[0-9]+$/D', $stem, $m) === 1) {
            $parent = $m[1] . '.' . $ext;
            if ($hasValidParent($parent)) {
                return $parent;
            }
            if ($hasValidParent($m[1] . '.jpg')) {
                return $m[1] . '.jpg';
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function listLocalMediaFiles(string $directory): array
    {
        if (!is_dir($directory) || !is_readable($directory)) {
            return [];
        }
        $entries = @scandir($directory);
        if (!is_array($entries)) {
            return [];
        }
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || !preg_match('/^[A-Za-z0-9._-]+\.(jpe?g|png|webp)$/iD', $entry)) {
                continue;
            }
            if (is_file($directory . DIRECTORY_SEPARATOR . $entry)) {
                $files[] = $entry;
            }
        }

        return $files;
    }

    /**
     * @param string[] $filenames
     * @param string[] $originals
     * @return list<string>
     */
    public function enqueue(array $filenames, array $originals = []): array
    {
        $uploadsCount = 0;
        $originalsCount = 0;

        return $this->enqueueInternal($filenames, $originals, false, $uploadsCount, $originalsCount);
    }

    /**
     * @param string[] $filenames
     * @param string[] $originals
     * @return list<string>
     */
    private function enqueueInternal(array $filenames, array $originals, bool $requeueFinished, int &$uploadsCount, int &$originalsCount): array
    {
        if ($filenames === [] && $originals === []) {
            return [];
        }
        $images = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR;
        $thumbs = FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR;
        $temp = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR;
        $queued = [];
        $this->modify(function (array &$data) use ($filenames, $originals, $images, $thumbs, $temp, $requeueFinished, &$queued, &$uploadsCount, &$originalsCount): void {
            // Fingerprint inside the queue lock so a media reset cannot leave jobs for deleted photos.
            foreach (array_unique($filenames) as $file) {
                $image = @hash_file('xxh3', $images . $file);
                $thumb = @hash_file('xxh3', $thumbs . $file);
                if ($image === false || $thumb === false) {
                    continue;
                }

                $queued[] = $file;
                if ($this->enqueueUpload($data['entries'], $file, 'upload', $image . '/' . $thumb, $requeueFinished)) {
                    $uploadsCount++;
                }
            }

            foreach (array_unique($originals) as $file) {
                $revision = @hash_file('xxh3', $temp . $file);
                if ($revision !== false && $this->enqueueUpload($data['entries'], $file, 'original', $revision, $requeueFinished)) {
                    $originalsCount++;
                }
            }

            if ($this->createWebpage && $queued !== []) {
                $id = $this->destination . ':';
                $data['entries'][$id] ??= $this->newEntry($id, '', 'gallery', $this->destination);
            }
        });

        return $queued;
    }

    private function enqueueUpload(array &$entries, string $file, string $operation, string $revision, bool $requeueFinished = false): bool
    {
        $photoId = $this->destination . ':' . $file;
        $id = $operation === 'original' ? $this->destination . ':original:' . $file : $photoId;
        $previous = $entries[$id] ?? null;
        if ($operation === 'original' && ($entries[$photoId]['operation'] ?? null) === 'delete') {
            // A retry of the old delete must not remove this regenerated original.
            $remoteMayExist = ($previous['remoteMayExist'] ?? false) || $entries[$photoId]['status'] !== self::STATUS_DONE;
            if ($entries[$photoId]['status'] !== self::STATUS_UPLOADING) {
                unset($entries[$photoId]);
            }
            $entries[$id] = $this->newEntry($id, $file, $operation, $this->destination, $revision, $remoteMayExist);
            return true;
        }
        if ($previous !== null && $previous['operation'] === $operation && $previous['revision'] === $revision) {
            if (!$requeueFinished || in_array($previous['status'], [self::STATUS_PENDING, self::STATUS_UPLOADING], true)) {
                return false;
            }
        }
        $entries[$id] = $this->newEntry($id, $file, $operation, $this->destination, $revision, $previous['remoteMayExist'] ?? false);

        return true;
    }

    /** Remove local media and clear the queue without waiting for remote I/O. */
    public function resetMedia(callable $removeMedia): void
    {
        $lock = $this->lock(LOCK_EX);
        try {
            $removeMedia();
            foreach ([$this->queueFile, $this->legacyQueueFile] as $file) {
                if (is_file($file) && !unlink($file)) {
                    throw new \RuntimeException('Unable to reset remote storage queue.');
                }
            }
        } finally {
            fclose($lock);
        }
    }

    /** Cancel uploads on every tracked destination and queue cleanup wherever a remote copy may exist. */
    public function delete(array $filenames, bool $deleteRemote): void
    {
        $this->modify(function (array &$data) use ($filenames, $deleteRemote): void {
            $tracked = [];
            foreach ($data['entries'] as $id => $entry) {
                if ($entry['operation'] === 'gallery' || !in_array($entry['file'], $filenames, true)) {
                    continue;
                }
                $tracked[$entry['file']] = true;
                if ($entry['operation'] === 'delete') {
                    continue;
                }
                // An original can accompany an already uploaded result even if its own upload is still pending.
                $entry['remoteMayExist'] = $entry['remoteMayExist'] || $entry['operation'] === 'original';
                self::rememberMediaDestination($data, $entry);
                unset($data['entries'][$id]);
            }

            foreach ($filenames as $file) {
                if ($deleteRemote) {
                    $destinations = $data['mediaDestinations'][$file] ?? [];
                    if ($destinations === [] && !isset($tracked[$file])) {
                        // Photos uploaded before queue tracking may still exist remotely.
                        $destinations = [$this->destination];
                    }
                    foreach ($destinations as $destination) {
                        $id = $destination . ':' . $file;
                        $data['entries'][$id] ??= $this->newEntry($id, $file, 'delete', $destination, remoteMayExist: true);
                    }
                }
                unset($data['mediaDestinations'][$file]);
            }
        });
    }

    public function recoverInterrupted(): void
    {
        $this->modify(function (array &$data): void {
            foreach ($data['entries'] as &$entry) {
                if ($entry['status'] === self::STATUS_UPLOADING) {
                    // The drain lock proves no worker can still own this claim.
                    $entry['status'] = self::STATUS_PENDING;
                    $entry['attempts'] = max(0, $entry['attempts'] - 1);
                    $entry['updatedAt'] = time();
                }
            }
        });
    }

    /**
     * @param string[] $priority
     * @param string[] $exclude
     */
    public function claimNext(array $priority = [], array $exclude = [], ?string $selector = null): ?array
    {
        $claimed = null;
        $this->modify(function (array &$data) use ($priority, $exclude, $selector, &$claimed): void {
            $pending = array_filter(
                $data['entries'],
                fn (array $entry): bool => $entry['status'] === self::STATUS_PENDING
                    && !$this->isBlocked($entry)
                    && ($selector === null || self::entrySelector($entry) === $selector)
                    && !in_array($entry['id'], $exclude, true)
            );
            $id = array_key_first($pending);
            foreach ($priority as $file) {
                $preferred = $this->destination . ':' . $file;
                if (isset($pending[$preferred])) {
                    $id = $preferred;
                    break;
                }
            }
            if ($id === null) {
                return;
            }

            $entry = &$data['entries'][$id];
            $entry['status'] = self::STATUS_UPLOADING;
            $entry['attempts']++;
            $entry['updatedAt'] = time();
            if (in_array($entry['operation'], ['upload', 'original'], true)) {
                $entry['remoteMayExist'] = true;
            }
            $claimed = $entry;
        });

        return $claimed;
    }

    public function markDone(array $entry): bool
    {
        return $this->completeClaim($entry, static function (array &$current): void {
            $current['status'] = self::STATUS_DONE;
            $current['error'] = null;
            $current['uploadedAt'] = time();
        });
    }

    public function markFailed(array $entry, string $error, bool $terminal = false): void
    {
        $this->completeClaim($entry, static function (array &$current) use ($error, $terminal): void {
            $current['status'] = $terminal || $current['attempts'] >= self::MAX_ATTEMPTS ? self::STATUS_FAILED : self::STATUS_PENDING;
            $current['error'] = $error;
        });
    }

    /** Restore the job and pause its destination together. Returns true at the start of an outage. */
    public function pauseAfterConnectionFailure(array $claim, string $error): bool
    {
        $started = false;
        $this->modify(function (array &$data) use ($claim, $error, &$started): void {
            $now = time();
            $id = $claim['id'];
            if (!self::isCurrentClaim($data['entries'][$id] ?? null, $claim)) {
                return;
            }

            $entry = &$data['entries'][$id];
            $entry['status'] = self::STATUS_PENDING;
            $entry['attempts'] = max(0, $entry['attempts'] - 1);
            $entry['error'] = $error;
            $entry['updatedAt'] = $now;

            $previousDelay = $data['retryDelays'][$this->destination] ?? null;
            $started = $previousDelay === null;
            $delay = $started ? self::FIRST_RETRY_SECONDS : min($this->maxRetryDelay, $previousDelay * 2);
            $data['retryDelays'][$this->destination] = $delay;
            $data['pausedUntil'][$this->destination] = $now + $delay;
        });

        return $started;
    }

    /** @return array{retryAt: int|null}|null A null retryAt waits for an admin retry. */
    public function getConnectionRetry(): ?array
    {
        $retryAt = $this->read()['pausedUntil'][$this->destination] ?? null;
        if ($retryAt === null) {
            return null;
        }

        // Zero allows an immediate trial after an explicit admin retry.
        return ['retryAt' => $this->retryAutomatically || $retryAt === 0 ? $retryAt : null];
    }

    public function markConnectionRestored(): bool
    {
        $restored = false;
        $this->modify(function (array &$data) use (&$restored): void {
            $restored = isset($data['pausedUntil'][$this->destination]);
            unset($data['pausedUntil'][$this->destination], $data['retryDelays'][$this->destination]);
        });

        return $restored;
    }

    public function retryFailed(?string $filename = null): int
    {
        return $this->retryJobs($filename, null);
    }

    public function retryEntry(string $selector): bool
    {
        return $this->retryJobs(null, $selector) === 1;
    }

    private function retryJobs(?string $filename, ?string $selector): int
    {
        $count = 0;
        $this->modify(function (array &$data) use ($filename, $selector, &$count): void {
            foreach ($data['entries'] as &$entry) {
                $matches = $selector === null
                    ? $entry['status'] === self::STATUS_FAILED && ($filename === null || $entry['file'] === $filename)
                    : self::entrySelector($entry) === $selector;
                if (!$matches || !$this->canRetryEntry($entry)) {
                    continue;
                }
                $entry['status'] = self::STATUS_PENDING;
                $entry['attempts'] = 0;
                $entry['error'] = null;
                $entry['uploadedAt'] = null;
                $entry['updatedAt'] = time();
                $count++;
            }
            if (($selector === null || $count > 0) && isset($data['pausedUntil'][$this->destination])) {
                $data['pausedUntil'][$this->destination] = 0;
            }
        });

        return $count;
    }

    public function clearFinished(): int
    {
        $count = 0;
        $this->modify(static function (array &$data) use (&$count): void {
            foreach ($data['entries'] as $id => $entry) {
                if (in_array($entry['status'], [self::STATUS_DONE, self::STATUS_FAILED], true)) {
                    self::rememberMediaDestination($data, $entry);
                    unset($data['entries'][$id]);
                    $count++;
                }
            }
        });

        return $count;
    }

    public function getStatusForFiles(array $filenames): array
    {
        $entries = $this->read()['entries'];
        $result = [];
        foreach ($filenames as $file) {
            $entry = $entries[$this->destination . ':' . $file] ?? null;
            $result[$file] = [
                'status' => $entry !== null && $entry['operation'] === 'upload' ? $entry['status'] : 'unknown',
            ];
        }

        return $result;
    }

    public function getCounts(?array $entries = null): array
    {
        $counts = [self::STATUS_PENDING => 0, self::STATUS_UPLOADING => 0, self::STATUS_DONE => 0, self::STATUS_FAILED => 0, 'blocked' => 0];
        foreach ($entries ?? $this->getEntries() as $entry) {
            $counts[$entry['blocked'] ? 'blocked' : $entry['status']]++;
        }

        return $counts;
    }

    public function getEntries(): array
    {
        $entries = $this->read()['entries'];
        return array_values(array_map(function (array $entry): array {
            $entry['blocked'] = $entry['status'] !== self::STATUS_DONE && $this->isBlocked($entry);
            $entry['destinationUnknown'] = $entry['destination'] === '';
            $entry['galleryDisabled'] = $entry['destination'] === $this->destination && $entry['operation'] === 'gallery' && !$this->createWebpage;
            $entry['retryable'] = $this->canRetryEntry($entry);
            $entry['id'] = self::entrySelector($entry);
            unset($entry['destination'], $entry['revision']);
            return $entry;
        }, $entries));
    }

    public function acquireDrainLock(): bool
    {
        $handle = fopen(PathUtility::getAbsolutePath('var/run/remotestorage_drain.lock'), 'c');
        if ($handle === false) {
            throw new \RuntimeException('Unable to open remote storage drain lock.');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->drainLock = $handle;

        return true;
    }

    public function releaseDrainLock(): void
    {
        if ($this->drainLock !== null) {
            fclose($this->drainLock);
            $this->drainLock = null;
        }
    }

    private function isBlocked(array $entry): bool
    {
        return $entry['destination'] !== $this->destination || ($entry['operation'] === 'gallery' && !$this->createWebpage);
    }

    private function canRetryEntry(array $entry): bool
    {
        return $entry['status'] !== self::STATUS_UPLOADING && !$this->isBlocked($entry);
    }

    // An upload and its later deletion share the queue key.
    private static function entrySelector(array $entry): string
    {
        return $entry['operation'] . ':' . $entry['id'];
    }

    private function newEntry(string $id, string $file, string $operation, string $destination, string $revision = '', bool $remoteMayExist = false): array
    {
        $now = time();

        return [
            'id' => $id,
            'file' => $file,
            'operation' => $operation,
            'destination' => $destination,
            'revision' => $revision,
            'remoteMayExist' => $remoteMayExist,
            'status' => self::STATUS_PENDING,
            'attempts' => 0,
            'error' => null,
            'enqueuedAt' => $now,
            'updatedAt' => $now,
            'uploadedAt' => null,
        ];
    }

    private function completeClaim(array $claim, callable $complete): bool
    {
        $completed = false;
        $this->modify(static function (array &$data) use ($claim, $complete, &$completed): void {
            $id = $claim['id'];
            $entry = $data['entries'][$id] ?? null;
            if (!self::isCurrentClaim($entry, $claim)) {
                return;
            }
            $complete($entry);
            $entry['updatedAt'] = time();
            $data['entries'][$id] = $entry;
            $completed = true;
        });

        return $completed;
    }

    /** @phpstan-assert-if-true array $entry */
    private static function isCurrentClaim(?array $entry, array $claim): bool
    {
        return $entry !== null && $entry['status'] === self::STATUS_UPLOADING
            && $entry['operation'] === $claim['operation'] && $entry['revision'] === $claim['revision'];
    }

    private function read(): array
    {
        $lock = $this->lock(LOCK_SH);
        try {
            return $this->readLocked();
        } finally {
            fclose($lock);
        }
    }

    private function modify(callable $mutator): void
    {
        $lock = $this->lock(LOCK_EX);
        try {
            $original = $this->readLocked();
            $data = $original;
            foreach ($data['entries'] as $id => $entry) {
                if ($entry['status'] === self::STATUS_DONE && $entry['updatedAt'] < time() - self::DONE_RETENTION_SECONDS) {
                    self::rememberMediaDestination($data, $entry);
                    unset($data['entries'][$id]);
                }
            }
            $mutator($data);

            if ($data !== $original || is_file($this->legacyQueueFile)) {
                $this->writeLocked($data);
            }
            if (is_file($this->legacyQueueFile)) {
                unlink($this->legacyQueueFile);
            }
        } finally {
            fclose($lock);
        }
    }

    private static function rememberMediaDestination(array &$data, array $entry): void
    {
        if ($entry['remoteMayExist'] && ($entry['operation'] !== 'delete' || $entry['status'] !== self::STATUS_DONE)) {
            // Remote cleanup must still target the original destination after clearing queue history.
            $file = $entry['file'];
            $data['mediaDestinations'][$file] = array_values(array_unique([
                ...($data['mediaDestinations'][$file] ?? []),
                $entry['destination'],
            ]));
        }
    }

    /**
     * @param LOCK_EX|LOCK_SH $operation
     * @return resource
     */
    private function lock(int $operation)
    {
        $lock = fopen($this->queueFile . '.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Unable to open remote storage queue lock.');
        }
        if (!flock($lock, $operation)) {
            fclose($lock);
            throw new \RuntimeException('Unable to lock remote storage queue.');
        }

        return $lock;
    }

    private function readLocked(): array
    {
        clearstatcache();
        $data = ['entries' => [], 'pausedUntil' => []];
        if (is_file($this->queueFile)) {
            $contents = file_get_contents($this->queueFile);
            if ($contents === false || !str_starts_with($contents, self::FILE_HEADER)) {
                throw new \RuntimeException('Unable to read remote storage queue.');
            }
            return $this->decode(substr($contents, strlen(self::FILE_HEADER)));
        }
        if (is_file($this->legacyQueueFile)) {
            $contents = file_get_contents($this->legacyQueueFile);
            if ($contents === false) {
                throw new \RuntimeException('Unable to read legacy remote storage queue.');
            }
            foreach ($this->decode($contents)['entries'] as $file => $entry) {
                // Old queue rows have no destination. Never guess where to send these photos.
                $id = ':' . $file;
                $data['entries'][$id] = array_replace(
                    $this->newEntry($id, (string) $file, 'upload', ''),
                    array_intersect_key($entry, array_flip(['status', 'attempts', 'error', 'enqueuedAt', 'updatedAt', 'uploadedAt'])),
                    ['remoteMayExist' => $entry['attempts'] > 0]
                );
            }
        }

        return $data;
    }

    private function decode(string $contents): array
    {
        $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_array($data['entries'] ?? null)) {
            throw new \RuntimeException('Invalid remote storage queue.');
        }

        return $data;
    }

    private function writeLocked(array $data): void
    {
        $encoded = self::FILE_HEADER . json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        $temporary = $this->queueFile . '.' . bin2hex(random_bytes(8)) . '.php';
        try {
            if (file_put_contents($temporary, $encoded) !== strlen($encoded)) {
                throw new \RuntimeException('Unable to save remote storage queue.');
            }
            @chmod($temporary, 0600);
            if (!rename($temporary, $this->queueFile)) {
                throw new \RuntimeException('Unable to save remote storage queue.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self();
    }
}
