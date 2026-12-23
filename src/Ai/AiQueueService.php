<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use RuntimeException;

/**
 * Job lifecycle: enqueue (fast, no provider call), process (worker), cancel, status.
 * States: queued -> running -> completed | failed | fallback | canceled.
 */
final class AiQueueService
{
    public const MAX_PARALLEL = 2;
    public const JOB_DEADLINE_SECONDS = 60;
    private const FINAL = ['completed', 'failed', 'fallback', 'canceled'];

    /** @var array<string, AiProviderInterface> */
    private array $drivers;

    /** @var callable(string): void */
    private $launcher;

    /** @var (callable(string, string, array<string, mixed>, bool, string): ?string)|null */
    private $publisher;

    /** @var (callable(list<string>, string, bool): bool)|null */
    private $collageAssembler;

    /** @var callable(int): void */
    private $sleeper;

    /**
     * @param list<array<string, mixed>> $providerConfigs
     * @param array<string, mixed> $settings maxJobsPerDay, maxJobsPerEvent (0 = unlimited)
     * @param (callable(string): void)|null $launcher Starts the background worker for a job id.
     * @param (callable(string, string, array<string, mixed>, bool, string): ?string)|null $publisher Registers a result in the gallery and returns the gallery file name.
     * @param (callable(int): void)|null $sleeper Sleep function in microseconds (injectable for tests).
     * @param (callable(list<string>, string, bool): bool)|null $collageAssembler Assembles transformed single collage photos.
     */
    public function __construct(
        private readonly AiJobStore $store,
        private readonly string $sourceRootDir,
        private readonly string $aiOutputDir,
        private readonly array $providerConfigs,
        private readonly ThemeManager $themeManager,
        private readonly array $settings = [],
        ?ProviderRegistry $registry = null,
        ?callable $launcher = null,
        ?callable $publisher = null,
        ?callable $sleeper = null,
        private readonly int $jobDeadlineSeconds = self::JOB_DEADLINE_SECONDS,
        ?callable $collageAssembler = null,
    ) {
        $this->publisher = $publisher;
        $this->collageAssembler = $collageAssembler;
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
        $reg = $registry ?? new ProviderRegistry();
        foreach ([
            new GeminiImageAdapter(),
            new OpenAiImageAdapter(),
            new OpenAiCompatibleAdapter(),
            new OpenRouterAdapter(),
            new ReplicateAdapter(),
            new ComfyUiAdapter(),
            new DryRunAdapter(),
        ] as $adapter) {
            if (!$reg->has($adapter->driver())) {
                $reg->register($adapter);
            }
        }
        $this->drivers = $reg->all();
        $this->launcher = $launcher ?? static function (string $jobId): void {
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function enqueue(string $owner, string $themeId, string $sourceFile, string $clientRequestId, bool $applyFrame = false, string $sourceStyle = 'photo'): array
    {
        $clientRequestId = substr(trim($clientRequestId), 0, 128);
        if ($clientRequestId !== '') {
            $existing = $this->store->findByClientRequestId($owner, $clientRequestId);
            if ($existing !== null) {
                return $existing;
            }
        }

        $theme = $this->themeManager->findById($themeId);
        if ($theme === null || empty($theme['enabled'])) {
            return $this->reject($clientRequestId, $themeId, 'THEME_NOT_FOUND');
        }
        $sourcePath = $this->resolveSource($sourceFile);
        if ($sourcePath === null) {
            return $this->reject($clientRequestId, $themeId, 'INVALID_SOURCE');
        }
        if ($this->chainFor($theme) === []) {
            return $this->reject($clientRequestId, $themeId, 'NOT_CONFIGURED');
        }

        $this->store->ensureDir();
        $lock = fopen($this->store->dir() . DIRECTORY_SEPARATOR . 'enqueue.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Unable to lock AI queue.');
        }
        try {
            $this->cleanupExpired();
            if ($clientRequestId !== '') {
                $existing = $this->store->findByClientRequestId($owner, $clientRequestId);
                if ($existing !== null) {
                    return $existing;
                }
            }
            if ($this->budgetExceeded()) {
                return $this->reject($clientRequestId, $themeId, 'BUDGET_EXCEEDED');
            }

            $jobId = 'ai_' . bin2hex(random_bytes(6));
            $now = time();
            $state = [
                'jobId' => $jobId,
                'owner' => $owner,
                'clientRequestId' => $clientRequestId,
                'themeId' => $themeId,
                'status' => 'queued',
                'sourceFile' => basename($sourcePath),
                'sourceStyle' => $sourceStyle === 'collage' ? 'collage' : 'photo',
                'applyFrameToResult' => $applyFrame,
                'outputFile' => null,
                'profileId' => null,
                'attempts' => 0,
                'durationMs' => 0,
                'errorCode' => null,
                'createdAt' => $now,
                'updatedAt' => $now,
            ];
            $this->store->write($state);
            $this->countUsage();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        ($this->launcher)($state['jobId']);

        return $state;
    }

    /**
     * Worker entry: runs provider chain for a queued job.
     *
     * @return array<string, mixed>|null
     */
    public function process(string $jobId): ?array
    {
        $state = $this->store->read($jobId);
        if ($state === null) {
            return null;
        }
        $lock = fopen($this->store->lockPath($jobId), 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }

            return $state; // another worker owns it
        }

        try {
            $state = $this->store->read($jobId) ?? $state;
            if (($state['status'] ?? '') !== 'queued') {
                return $state;
            }
            $theme = $this->themeManager->findById((string) $state['themeId']);
            $source = $this->resolveSource((string) $state['sourceFile']);
            $chain = $theme !== null ? $this->chainFor($theme) : [];
            if ($theme === null || $source === null || $chain === []) {
                return $this->finish($state, 'failed', $theme === null ? 'THEME_NOT_FOUND' : ($source === null ? 'INVALID_SOURCE' : 'NOT_CONFIGURED'));
            }

            $deadline = microtime(true) + max(1, $this->jobDeadlineSeconds);
            $owner = (string) ($state['owner'] ?? '');
            $parallelLockPath = $this->store->dir() . DIRECTORY_SEPARATOR . 'parallel.lock';
            while (true) {
                $parallelLock = fopen($parallelLockPath, 'c');
                if ($parallelLock === false || !flock($parallelLock, LOCK_EX)) {
                    if (is_resource($parallelLock)) {
                        fclose($parallelLock);
                    }
                    throw new RuntimeException('Unable to lock AI parallel counter.');
                }
                try {
                    if ($this->isCanceled($jobId)) {
                        return $this->store->read($jobId);
                    }
                    if ($this->countRunning($owner) < self::MAX_PARALLEL) {
                        $started = $this->withStateLock($jobId, function () use ($jobId, &$state): bool {
                            $current = $this->store->read($jobId);
                            if ($current === null) {
                                return false;
                            }
                            if (($current['status'] ?? '') !== 'queued') {
                                $state = $current;

                                return false;
                            }
                            $current['status'] = 'running';
                            $current['updatedAt'] = time();
                            $this->store->write($current);
                            $state = $current;

                            return true;
                        });
                        if (!$started) {
                            return $this->store->read($jobId);
                        }
                        break;
                    }
                } finally {
                    flock($parallelLock, LOCK_UN);
                    fclose($parallelLock);
                }
                if (microtime(true) >= $deadline) {
                    return $this->finish($state, 'failed', 'JOB_TIMEOUT');
                }
                ($this->sleeper)(250_000);
            }

            $isCollage = ($state['sourceStyle'] ?? 'photo') === 'collage';
            $collageSources = ($isCollage && $this->collageAssembler !== null)
                ? $this->resolveCollageSources((string) $state['sourceFile'])
                : [];
            if ($collageSources !== []) {
                return $this->processCollage($state, $theme, $chain, $collageSources);
            }

            $normalized = $this->store->dir() . DIRECTORY_SEPARATOR . $jobId . '_in.jpg';
            $input = ImageNormalizer::normalize($source, $normalized) ?? $source;
            try {
                $res = $this->runChainForImage($state, $theme, $chain, $input, $deadline);
            } finally {
                @unlink($normalized);
            }
            if (!$res['ok']) {
                if ($res['errorCode'] === 'CANCELED') {
                    return $this->store->read($jobId);
                }

                return $this->finish($state, 'failed', $res['errorCode']);
            }
            $canceled = $this->withStateLock($jobId, function () use ($jobId): ?array {
                $current = $this->store->read($jobId);
                if ($current !== null && ($current['status'] ?? '') === 'canceled') {
                    return $current;
                }

                return null;
            });
            if ($canceled !== null) {
                if (isset($res['outputPath'])) {
                    @unlink($res['outputPath']);
                }

                return $canceled;
            }
            if (isset($res['outputPath'])) {
                $state['outputFile'] = basename($res['outputPath']);
            }
            if ($this->publisher !== null) {
                $sourceStyle = (string) ($state['sourceStyle'] ?? 'photo');
                $gallery = null;
                if (isset($res['outputBytes'])) {
                    $gallery = GalleryPublisher::publishBytes($res['outputBytes'], (string) $state['sourceFile'], $theme, (bool) $state['applyFrameToResult'], $sourceStyle);
                } elseif (isset($res['outputPath'])) {
                    $gallery = ($this->publisher)($res['outputPath'], (string) $state['sourceFile'], $theme, (bool) $state['applyFrameToResult'], $sourceStyle);
                }
                if ($gallery === null) {
                    if (isset($res['outputPath'])) {
                        @unlink($res['outputPath']);
                    }

                    return $this->finish($state, 'failed', 'PUBLISH_FAILED');
                }
                if (isset($res['outputPath'])) {
                    @unlink($res['outputPath']);
                }
                $state['outputFile'] = $gallery;
            }
            $state['profileId'] = $res['profileId'];
            $state['durationMs'] = $res['durationMs'];

            return $this->finish($state, $res['usedFallback'] ? 'fallback' : 'completed', null);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Transforms all single source photos of a collage and assembles them with the configured layout.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $theme
     * @param list<array<string, mixed>> $chain
     * @param list<string> $collageSources
     * @return array<string, mixed>|null
     */
    private function processCollage(array &$state, array $theme, array $chain, array $collageSources): ?array
    {
        $jobId = (string) $state['jobId'];
        $total = count($collageSources);
        $deadline = microtime(true) + max($this->jobDeadlineSeconds, $total * 45);
        $initCanceled = $this->withStateLock($jobId, function () use ($jobId, $total, &$state): ?array {
            $current = $this->store->read($jobId);
            if ($current !== null && ($current['status'] ?? '') === 'canceled') {
                return $current;
            }
            $state['progress'] = ['completed' => 0, 'total' => $total];
            $state['updatedAt'] = time();
            $this->store->write($state);

            return null;
        });
        if ($initCanceled !== null) {
            return $initCanceled;
        }

        $useInMemory = $this->aiOutputDir === '';
        /** @var list<string> $transformedPaths */
        $transformedPaths = [];
        $transformedBytes = [];
        $totalDurationMs = 0;
        $anyFallback = false;
        $lastProfileId = '';
        $collageSeed = random_int(0, PHP_INT_MAX);

        foreach ($collageSources as $index => $singleSourcePath) {
            $latest = $this->store->read($jobId);
            if ($latest !== null && ($latest['status'] ?? null) === 'canceled') {
                foreach ($transformedPaths as $p) {
                    @unlink($p);
                }

                return $latest;
            }
            if ($index > 0 && $this->budgetExceeded()) {
                foreach ($transformedPaths as $p) {
                    @unlink($p);
                }

                return $this->finish($state, 'failed', 'BUDGET_EXCEEDED');
            }

            $collageDir = $useInMemory ? null : $this->aiOutputDir;
            $normalized = $this->store->dir() . DIRECTORY_SEPARATOR . $jobId . '_' . $index . '_in.jpg';
            $input = ImageNormalizer::normalize($singleSourcePath, $normalized) ?? $singleSourcePath;
            try {
                $res = $this->runChainForImage($state, $theme, $chain, $input, $deadline, $jobId . '_p' . $index, $index, $collageSeed, $collageDir);
            } finally {
                @unlink($normalized);
            }
            if (!$res['ok']) {
                foreach ($transformedPaths as $p) {
                    @unlink($p);
                }
                if ($res['errorCode'] === 'CANCELED') {
                    return $this->store->read($jobId);
                }

                return $this->finish($state, 'failed', $res['errorCode']);
            }

            if ($useInMemory) {
                if (!isset($res['outputBytes'])) {
                    if (isset($res['outputPath'])) {
                        @unlink($res['outputPath']);
                    }

                    return $this->finish($state, 'failed', 'PROVIDER_ERROR');
                }
                $transformedBytes[] = $res['outputBytes'];
            } else {
                if (!isset($res['outputPath'])) {
                    return $this->finish($state, 'failed', 'PROVIDER_ERROR');
                }
                $transformedPaths[] = $res['outputPath'];
            }
            $totalDurationMs += $res['durationMs'];
            $anyFallback = $anyFallback || $res['usedFallback'];
            $lastProfileId = $res['profileId'];
            if ($index > 0) {
                $this->countUsage();
            }
            $stepCanceled = $this->withStateLock($jobId, function () use ($jobId, $index, &$state): ?array {
                $current = $this->store->read($jobId);
                if ($current !== null && ($current['status'] ?? '') === 'canceled') {
                    return $current;
                }
                $state['progress']['completed'] = $index + 1;
                $state['updatedAt'] = time();
                $this->store->write($state);

                return null;
            });
            if ($stepCanceled !== null) {
                foreach ($transformedPaths as $p) {
                    @unlink($p);
                }

                return $stepCanceled;
            }
        }

        $canceled = $this->withStateLock($jobId, function () use ($jobId): ?array {
            $current = $this->store->read($jobId);
            if ($current !== null && ($current['status'] ?? '') === 'canceled') {
                return $current;
            }

            return null;
        });
        if ($canceled !== null) {
            foreach ($transformedPaths as $p) {
                @unlink($p);
            }

            return $canceled;
        }

        if ($useInMemory) {
            $collageImage = GalleryPublisher::assembleCollageFromBytes($transformedBytes, (bool) $state['applyFrameToResult']);
            if ($collageImage === null) {
                return $this->finish($state, 'failed', 'PUBLISH_FAILED');
            }
            $gallery = GalleryPublisher::publishGdImage($collageImage, (string) $state['sourceFile'], $theme, false, 'collage');
            if ($gallery === null) {
                return $this->finish($state, 'failed', 'PUBLISH_FAILED');
            }
            // Write raw AI collage frames only after publish succeeds so canceled/failed jobs leave no orphans in data/tmp.
            foreach ($transformedBytes as $frameIndex => $frameBytes) {
                GalleryPublisher::saveRawFrameToTmp($frameBytes, (string) $state['sourceFile'], $theme, $frameIndex);
            }
            $state['outputFile'] = $gallery;
            $state['profileId'] = $lastProfileId;
            $state['durationMs'] = $totalDurationMs;

            return $this->finish($state, $anyFallback ? 'fallback' : 'completed', null);
        }

        $collageDir = $this->aiOutputDir;
        if (!is_dir($collageDir)) {
            @mkdir($collageDir, 0o775, true);
        }
        $assembledPath = $collageDir . DIRECTORY_SEPARATOR . $jobId . '_collage.jpg';
        $assembler = $this->collageAssembler;
        $assembledOk = $assembler !== null && $assembler($transformedPaths, $assembledPath, (bool) $state['applyFrameToResult']);
        foreach ($transformedPaths as $p) {
            @unlink($p);
        }
        if (!$assembledOk || !is_file($assembledPath)) {
            @unlink($assembledPath);

            return $this->finish($state, 'failed', 'PUBLISH_FAILED');
        }

        if ($this->publisher !== null) {
            $gallery = ($this->publisher)($assembledPath, (string) $state['sourceFile'], $theme, false, 'collage');
            if ($gallery === null) {
                @unlink($assembledPath);

                return $this->finish($state, 'failed', 'PUBLISH_FAILED');
            }
            @unlink($assembledPath);
            $state['outputFile'] = $gallery;
        } else {
            $state['outputFile'] = basename($assembledPath);
        }

        $state['profileId'] = $lastProfileId;
        $state['durationMs'] = $totalDurationMs;

        return $this->finish($state, $anyFallback ? 'fallback' : 'completed', null);
    }

    /**
     * Runs the provider fallback chain with retry for a single input image.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $theme
     * @param list<array<string, mixed>> $chain
     * @return array{ok: true, outputBytes: string, profileId: string, durationMs: int, usedFallback: bool}|array{ok: true, outputPath: string, profileId: string, durationMs: int, usedFallback: bool}|array{ok: false, errorCode: string}
     */
    private function runChainForImage(
        array &$state,
        array $theme,
        array $chain,
        string $input,
        float $deadline,
        string $callJobId = '',
        ?int $variantIndex = null,
        ?int $variantSeed = null,
        ?string $outputDirOverride = null,
    ): array {
        $jobId = (string) $state['jobId'];
        $adapterJobId = $callJobId !== '' ? $callJobId : $jobId;
        $lastError = 'PROVIDER_ERROR';
        $resolvedPrompt = PromptExpander::expand((string) ($theme['prompt'] ?? ''), $variantIndex, $variantSeed);
        $resolvedNegative = PromptExpander::expand((string) ($theme['negativePrompt'] ?? ''), $variantIndex, $variantSeed);

        foreach (array_slice($chain, 0, 2) as $index => $profile) {
            $driver = $this->drivers[(string) ($profile['driver'] ?? '')] ?? null;
            if ($driver === null) {
                $lastError = 'NOT_CONFIGURED';
                continue;
            }
            for ($try = 0; $try < 2; $try++) {
                if ($this->isCanceled($jobId)) {
                    return ['ok' => false, 'errorCode' => 'CANCELED'];
                }
                $remaining = (int) floor($deadline - microtime(true));
                if ($remaining < AiSchema::TIMEOUT_MIN) {
                    return ['ok' => false, 'errorCode' => 'JOB_TIMEOUT'];
                }
                $timeout = min($remaining, (int) ($profile['timeoutSeconds'] ?? AiSchema::TIMEOUT_MAX));
                $job = new AiJob(
                    jobId: $adapterJobId,
                    clientRequestId: (string) $state['clientRequestId'],
                    sourceImagePath: $input,
                    themeId: (string) $state['themeId'],
                    prompt: $resolvedPrompt,
                    negativePrompt: $resolvedNegative,
                    applyFrameToResult: (bool) $state['applyFrameToResult'],
                    timeoutSeconds: $timeout,
                    providerOptions: ['aiOutputDir' => $outputDirOverride ?? $this->aiOutputDir],
                );
                $profileForCall = $profile;
                $profileForCall['timeoutSeconds'] = $timeout;
                if (!empty($theme['modelOverride'])) {
                    $profileForCall['model'] = (string) $theme['modelOverride'];
                }
                $state['attempts'] = (int) $state['attempts'] + 1;
                $result = $driver->transform($job, $profileForCall);
                $expectInMemory = ($outputDirOverride ?? $this->aiOutputDir) === '';
                if ($expectInMemory && $result->ok && $result->outputImageBytes !== null && $result->outputImageBytes !== '') {
                    return [
                        'ok' => true,
                        'outputBytes' => $result->outputImageBytes,
                        'profileId' => (string) ($profile['id'] ?? ''),
                        'durationMs' => $result->durationMs,
                        'usedFallback' => $index > 0,
                    ];
                }
                if (!$expectInMemory && $result->ok && $result->outputImagePath !== null && is_file($result->outputImagePath)) {
                    return [
                        'ok' => true,
                        'outputPath' => $result->outputImagePath,
                        'profileId' => (string) ($profile['id'] ?? ''),
                        'durationMs' => $result->durationMs,
                        'usedFallback' => $index > 0,
                    ];
                }
                $lastError = $result->errorCode ?? 'PROVIDER_ERROR';
                if ($lastError === 'PROVIDER_RATE_LIMIT' && $try === 0) {
                    ($this->sleeper)(random_int(1_000_000, 3_000_000));
                    continue;
                }
                break;
            }
        }

        return ['ok' => false, 'errorCode' => $lastError];
    }

    /**
     * Resolves single collage source images (<base>-0.<ext>, <base>-1.<ext>, ...).
     *
     * @return list<string>
     */
    private function resolveCollageSources(string $sourceFile): array
    {
        $base = pathinfo($sourceFile, PATHINFO_FILENAME);
        $ext = pathinfo($sourceFile, PATHINFO_EXTENSION) ?: 'jpg';
        $paths = [];
        for ($i = 0; $i < 8; $i++) {
            $resolved = $this->resolveSource($base . '-' . $i . '.' . $ext);
            if ($resolved === null) {
                break;
            }
            $paths[] = $resolved;
        }

        return count($paths) >= 2 ? $paths : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cancel(string $owner, string $jobId): ?array
    {
        if (!AiJobStore::isValidId($jobId)) {
            return null;
        }

        return $this->withStateLock($jobId, function () use ($owner, $jobId): ?array {
            $state = $this->store->read($jobId);
            if ($state === null || ($state['owner'] ?? null) !== $owner) {
                return null;
            }
            if (!in_array($state['status'] ?? '', self::FINAL, true)) {
                $state['status'] = 'canceled';
                $state['errorCode'] = 'CANCELED';
                $state['updatedAt'] = time();
                $this->store->write($state);
            }

            return $state;
        });
    }

    /**
     * Deletes finished job state and lock files older than the given TTL.
     */
    public function cleanupExpired(int $ttlSeconds = 3600): int
    {
        if (!is_dir($this->store->dir())) {
            return 0;
        }
        $cutoff = time() - max(0, $ttlSeconds);
        $removed = 0;
        foreach ($this->store->all() as $state) {
            if (!in_array((string) ($state['status'] ?? ''), self::FINAL, true)) {
                continue;
            }
            if ((int) ($state['updatedAt'] ?? 0) < $cutoff) {
                $id = (string) $state['jobId'];
                $this->store->delete($id);
                $stateLock = $this->stateLockPath($id);
                if (is_file($stateLock)) {
                    @unlink($stateLock);
                }
                foreach (glob($this->store->dir() . DIRECTORY_SEPARATOR . $id . '*_in.jpg') ?: [] as $normalized) {
                    if (is_file($normalized)) {
                        @unlink($normalized);
                    }
                }
                $removed++;
            }
        }

        return $removed;
    }

    private function countRunning(string $owner): int
    {
        $count = 0;
        foreach ($this->store->all() as $state) {
            if (($state['owner'] ?? null) === $owner && $this->effectiveStatus($state) === 'running') {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function status(string $owner, string $jobId): ?array
    {
        $state = $this->store->read($jobId);
        if ($state === null || ($state['owner'] ?? null) !== $owner) {
            return null;
        }
        $effective = $this->effectiveStatus($state);
        if ($effective !== ($state['status'] ?? '')) {
            return $this->withStateLock($jobId, function () use ($owner, $jobId): ?array {
                $current = $this->store->read($jobId);
                if ($current === null || ($current['owner'] ?? null) !== $owner) {
                    return null;
                }
                $effective = $this->effectiveStatus($current);
                if ($effective !== ($current['status'] ?? '')) {
                    $current['status'] = $effective;
                    $current['errorCode'] = 'JOB_TIMEOUT';
                    $current['updatedAt'] = time();
                    $this->store->write($current);
                }

                return $current;
            });
        }

        return $state;
    }

    /**
     * Strips internals before sending to the client.
     *
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    public static function publicState(array $state): array
    {
        return array_intersect_key($state, array_flip(['jobId', 'themeId', 'status', 'outputFile', 'errorCode', 'applyFrameToResult', 'progress']));
    }

    /**
     * @param array<string, mixed> $state
     */
    private function effectiveStatus(array $state): string
    {
        $status = (string) ($state['status'] ?? '');
        $total = (int) ($state['progress']['total'] ?? 1);
        $effectiveDeadline = ($status === 'running' && $total > 1)
            ? max($this->jobDeadlineSeconds, $total * 45)
            : $this->jobDeadlineSeconds;
        if (in_array($status, ['queued', 'running'], true) && (int) ($state['updatedAt'] ?? 0) < time() - ($effectiveDeadline + 10)) {
            return 'failed';
        }

        return $status;
    }

    /** @phpstan-impure */
    private function isCanceled(string $jobId): bool
    {
        return ($this->store->read($jobId)['status'] ?? '') === 'canceled';
    }

    /**
     * @param array<string, mixed> $state
     * @return array<string, mixed>
     */
    private function finish(array $state, string $status, ?string $errorCode): array
    {
        $jobId = (string) ($state['jobId'] ?? '');
        if (!AiJobStore::isValidId($jobId)) {
            $state['status'] = $status;
            $state['errorCode'] = $errorCode;
            $state['updatedAt'] = time();
            $this->store->write($state);

            return $state;
        }

        return $this->withStateLock($jobId, function () use ($jobId, $state, $status, $errorCode): array {
            $current = $this->store->read($jobId);
            if ($current !== null && ($current['status'] ?? '') === 'canceled') {
                return $current;
            }
            $state['status'] = $status;
            $state['errorCode'] = $errorCode;
            $state['updatedAt'] = time();
            $this->store->write($state);

            return $state;
        });
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withStateLock(string $jobId, callable $callback): mixed
    {
        $this->store->ensureDir();
        $lock = fopen($this->stateLockPath($jobId), 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to lock AI job state.');
        }
        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function stateLockPath(string $jobId): string
    {
        return $this->store->dir() . DIRECTORY_SEPARATOR . $jobId . '.state.lock';
    }

    /**
     * @return array<string, mixed>
     */
    private function reject(string $clientRequestId, string $themeId, string $errorCode): array
    {
        return ['jobId' => '', 'clientRequestId' => $clientRequestId, 'themeId' => $themeId, 'status' => 'failed', 'errorCode' => $errorCode];
    }

    private function resolveSource(string $sourceFile): ?string
    {
        $name = basename(str_replace('\\', '/', $sourceFile));
        if ($name === '' || $name !== $sourceFile || !preg_match('/\.(jpe?g|png|webp)$/i', $name)) {
            return null;
        }
        $root = realpath($this->sourceRootDir);
        $real = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $name);

        return $real !== false && is_file($real) && str_starts_with($real, $root . DIRECTORY_SEPARATOR) ? $real : null;
    }

    /**
     * Enabled profiles for a theme: theme.profileIds in order, otherwise all enabled sorted by priority.
     *
     * @param array<string, mixed> $theme
     * @return list<array<string, mixed>>
     */
    private function chainFor(array $theme): array
    {
        $enabled = array_values(array_filter($this->providerConfigs, static fn ($p): bool => is_array($p) && !empty($p['enabled']) && isset($p['id'])));
        $ids = is_array($theme['profileIds'] ?? null) ? $theme['profileIds'] : [];
        if ($ids === []) {
            usort($enabled, static fn (array $a, array $b): int => ((int) ($a['priority'] ?? 0)) <=> ((int) ($b['priority'] ?? 0)));

            return $enabled;
        }
        $byId = [];
        foreach ($enabled as $profile) {
            $byId[(string) $profile['id']] = $profile;
        }
        // Central Admin config profile always takes precedence over legacy theme profileIds.
        if (isset($byId['admin-primary'])) {
            usort($enabled, static fn (array $a, array $b): int => ((int) ($a['priority'] ?? 0)) <=> ((int) ($b['priority'] ?? 0)));

            return $enabled;
        }

        return array_values(array_filter(array_map(static fn ($id) => $byId[(string) $id] ?? null, $ids)));
    }

    private function budgetExceeded(): bool
    {
        $usage = $this->readUsage();
        $perDay = (int) ($this->settings['maxJobsPerDay'] ?? 0);
        $perEvent = (int) ($this->settings['maxJobsPerEvent'] ?? 0);

        return ($perDay > 0 && $usage['dayCount'] >= $perDay) || ($perEvent > 0 && $usage['eventCount'] >= $perEvent);
    }

    private function countUsage(): void
    {
        $this->store->incrementUsage();
    }

    /**
     * @return array{day: string, dayCount: int, eventCount: int}
     */
    private function readUsage(): array
    {
        return $this->store->readUsage();
    }
}
