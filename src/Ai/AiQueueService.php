<?php

declare(strict_types=1);

namespace Photobooth\Ai;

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

    /** @var callable(int): void */
    private $sleeper;

    /**
     * @param list<array<string, mixed>> $providerConfigs
     * @param array<string, mixed> $settings maxJobsPerDay, maxJobsPerEvent (0 = unlimited)
     * @param (callable(string): void)|null $launcher Starts the background worker for a job id.
     * @param (callable(int): void)|null $sleeper Sleep function in microseconds (injectable for tests).
     */
    public function __construct(
        private readonly AiJobStore $store,
        private readonly string $sourceRootDir,
        private readonly array $providerConfigs,
        private readonly ThemeManager $themeManager,
        private readonly array $settings = [],
        ?ProviderRegistry $registry = null,
        ?callable $launcher = null,
        ?callable $sleeper = null,
        private readonly int $jobDeadlineSeconds = self::JOB_DEADLINE_SECONDS,
    ) {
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
    public function enqueue(string $owner, string $themeId, string $sourceFile, string $clientRequestId, bool $applyFrame = false, string $sourceStyle = 'photo', ?string $collageLayout = null): array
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
        if ($this->chainFor($theme) === []) {
            return $this->reject($clientRequestId, $themeId, 'NOT_CONFIGURED');
        }

        $lock = $this->store->lock('enqueue');
        try {
            $this->cleanupExpired();
            if ($clientRequestId !== '') {
                $existing = $this->store->findByClientRequestId($owner, $clientRequestId);
                if ($existing !== null) {
                    return $existing;
                }
            }
            $sourcePath = $this->resolveSource($sourceFile);
            if ($sourcePath === null || ($sourceStyle === 'collage' && $this->resolveCollageSources($sourceFile, $collageLayout) === [])) {
                return $this->reject($clientRequestId, $themeId, 'INVALID_SOURCE');
            }
            if (!$this->reserveUsage()) {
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
                'collageLayout' => $collageLayout,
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
            $state = $this->store->read($jobId);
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
            while (true) {
                $parallelLock = $this->store->lock('parallel');
                try {
                    if ($this->isStopped($jobId)) {
                        return $this->store->read($jobId);
                    }
                    if ($this->countRunning($owner) < self::MAX_PARALLEL) {
                        $started = $this->store->withStateLock($jobId, function () use ($jobId, &$state): bool {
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

            if (($state['sourceStyle'] ?? 'photo') === 'collage') {
                $collageSources = $this->resolveCollageSources((string) $state['sourceFile'], $state['collageLayout'] ?? null);
                if ($collageSources === []) {
                    return $this->finish($state, 'failed', 'INVALID_SOURCE');
                }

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
            $state['profileId'] = $res['profileId'];
            $state['durationMs'] = $res['durationMs'];

            return $this->finish($state, $res['usedFallback'] ? 'fallback' : 'completed', null, static fn () => GalleryPublisher::publishBytes(
                $res['outputBytes'],
                (string) $state['sourceFile'],
                $theme,
                (bool) $state['applyFrameToResult'],
                (string) ($state['sourceStyle'] ?? 'photo'),
            ));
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
        $state['progress'] = ['completed' => 0, 'total' => $total];
        if (!$this->saveProgress($state)) {
            return $this->store->read($jobId);
        }

        $transformedBytes = [];
        $totalDurationMs = 0;
        $anyFallback = false;
        $lastProfileId = '';
        $collageSeed = random_int(0, PHP_INT_MAX);

        foreach ($collageSources as $index => $singleSourcePath) {
            if ($index > 0 && !$this->reserveUsage()) {
                return $this->finish($state, 'failed', 'BUDGET_EXCEEDED');
            }

            $normalized = $this->store->dir() . DIRECTORY_SEPARATOR . $jobId . '_' . $index . '_in.jpg';
            $input = ImageNormalizer::normalize($singleSourcePath, $normalized) ?? $singleSourcePath;
            try {
                $res = $this->runChainForImage($state, $theme, $chain, $input, $deadline, $jobId . '_p' . $index, $index, $collageSeed);
            } finally {
                @unlink($normalized);
            }
            if (!$res['ok']) {
                if ($res['errorCode'] === 'CANCELED') {
                    return $this->store->read($jobId);
                }

                return $this->finish($state, 'failed', $res['errorCode']);
            }

            $transformedBytes[] = $res['outputBytes'];
            $totalDurationMs += $res['durationMs'];
            $anyFallback = $anyFallback || $res['usedFallback'];
            $lastProfileId = $res['profileId'];
            $state['progress']['completed'] = $index + 1;
            if (!$this->saveProgress($state)) {
                return $this->store->read($jobId);
            }
        }

        $collageImage = GalleryPublisher::assembleCollageFromBytes($transformedBytes, (bool) $state['applyFrameToResult'], $state['collageLayout'] ?? null);
        if ($collageImage === null) {
            return $this->finish($state, 'failed', 'PUBLISH_FAILED');
        }
        $state['profileId'] = $lastProfileId;
        $state['durationMs'] = $totalDurationMs;

        return $this->finish($state, $anyFallback ? 'fallback' : 'completed', null, static function () use ($collageImage, $state, $theme, $transformedBytes): ?string {
            $gallery = GalleryPublisher::publishGdImage($collageImage, (string) $state['sourceFile'], $theme, false, 'collage');
            if ($gallery !== null) {
                foreach ($transformedBytes as $frameIndex => $frameBytes) {
                    GalleryPublisher::saveRawFrameToTmp($frameBytes, (string) $state['sourceFile'], $theme, $frameIndex);
                }
            }

            return $gallery;
        });
    }

    /**
     * @param array<string, mixed> $state
     */
    private function saveProgress(array $state): bool
    {
        $jobId = (string) $state['jobId'];

        return $this->store->withStateLock($jobId, function () use ($jobId, $state): bool {
            if (($this->store->read($jobId)['status'] ?? null) !== 'running') {
                return false;
            }
            $state['updatedAt'] = time();
            $this->store->write($state);

            return true;
        });
    }

    /**
     * Runs the provider fallback chain with retry for a single input image.
     *
     * @param array<string, mixed> $state
     * @param array<string, mixed> $theme
     * @param list<array<string, mixed>> $chain
     * @return array{ok: true, outputBytes: string, profileId: string, durationMs: int, usedFallback: bool}|array{ok: false, errorCode: string}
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
            foreach ([false, true] as $isRetry) {
                if ($this->isStopped($jobId)) {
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
                    providerOptions: ['aiOutputDir' => ''],
                );
                $profileForCall = $profile;
                $profileForCall['timeoutSeconds'] = $timeout;
                if (!empty($theme['modelOverride'])) {
                    $profileForCall['model'] = (string) $theme['modelOverride'];
                }
                $state['attempts'] = (int) $state['attempts'] + 1;
                $result = $driver->transform($job, $profileForCall);
                if ($result->ok && $result->outputImageBytes !== null && $result->outputImageBytes !== '') {
                    return [
                        'ok' => true,
                        'outputBytes' => $result->outputImageBytes,
                        'profileId' => (string) ($profile['id'] ?? ''),
                        'durationMs' => $result->durationMs,
                        'usedFallback' => $index > 0,
                    ];
                }
                $lastError = $result->errorCode ?? 'PROVIDER_ERROR';
                if ($lastError === 'PROVIDER_RATE_LIMIT' && !$isRetry) {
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
    private function resolveCollageSources(string $sourceFile, ?string $collageLayout): array
    {
        $settings = GalleryPublisher::collageSettings($collageLayout);
        if ($settings === null) {
            return [];
        }
        $limit = $settings['limit'];
        $base = pathinfo($sourceFile, PATHINFO_FILENAME);
        $ext = pathinfo($sourceFile, PATHINFO_EXTENSION) ?: 'jpg';
        $paths = [];
        for ($i = 0; $i <= $limit; $i++) {
            $resolved = $this->resolveSource($base . '-' . $i . '.' . $ext);
            if ($resolved === null) {
                break;
            }
            $paths[] = $resolved;
        }

        return count($paths) === $limit ? $paths : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cancel(string $owner, string $jobId): ?array
    {
        if (!AiJobStore::isValidId($jobId)) {
            return null;
        }

        return $this->store->withStateLock($jobId, function () use ($owner, $jobId): ?array {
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
                $stateLock = $this->store->dir() . DIRECTORY_SEPARATOR . $id . '.state.lock';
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
            return $this->store->withStateLock($jobId, function () use ($owner, $jobId): ?array {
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
    private function isStopped(string $jobId): bool
    {
        return !in_array($this->store->read($jobId)['status'] ?? null, ['queued', 'running'], true);
    }

    /**
     * @param array<string, mixed> $state
     * @param (callable(): ?string)|null $publish
     * @return array<string, mixed>|null
     */
    private function finish(array $state, string $status, ?string $errorCode, ?callable $publish = null): ?array
    {
        $jobId = (string) $state['jobId'];
        $justCompleted = false;

        // Cancel and media reset must see either an unpublished job or the final gallery result.
        $result = $this->store->withStateLock($jobId, function () use ($jobId, $state, $status, $errorCode, $publish, &$justCompleted): ?array {
            $current = $this->store->read($jobId);
            if ($current === null || $current['status'] !== $state['status']) {
                return $current;
            }
            if ($publish !== null) {
                $state['outputFile'] = $publish();
                if ($state['outputFile'] === null) {
                    $status = 'failed';
                    $errorCode = 'PUBLISH_FAILED';
                }
            }
            $state['status'] = $status;
            $state['errorCode'] = $errorCode;
            $state['updatedAt'] = time();
            $this->store->write($state);
            $justCompleted = ($status === 'completed');

            return $state;
        });

        // Record theme usage after releasing the state lock so usage.lock stays a strict leaf lock.
        if ($justCompleted) {
            try {
                $this->store->recordThemeUsage((string) ($state['themeId'] ?? ''));
            } catch (\Throwable $e) {
                if (isset($GLOBALS[\Photobooth\Service\LoggerService::class]) && $GLOBALS[\Photobooth\Service\LoggerService::class] instanceof \Photobooth\Service\LoggerService) {
                    try {
                        $GLOBALS[\Photobooth\Service\LoggerService::class]->getLogger('main')->warning('Failed to record AI theme usage: ' . $e->getMessage());
                    } catch (\Throwable) {
                        // Logging must never fail a published job.
                    }
                }
            }
        }

        return $result;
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
        $enabled = array_values(array_filter($this->providerConfigs, static fn (array $p): bool => !empty($p['enabled']) && isset($p['id'])));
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

    private function reserveUsage(): bool
    {
        return $this->store->reserveUsage(
            (int) ($this->settings['maxJobsPerEvent'] ?? 0),
            (int) ($this->settings['maxJobsPerDay'] ?? 0),
        );
    }
}
