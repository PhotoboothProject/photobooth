<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use RuntimeException;
use UnexpectedValueException;

/**
 * File based job state. Writes are atomic (temp file plus rename).
 */
final class AiJobStore
{
    public const ID_PATTERN = '/^ai_[a-f0-9]{12}$/';

    public function __construct(private readonly string $dir)
    {
    }

    public static function isValidId(string $jobId): bool
    {
        return preg_match(self::ID_PATTERN, $jobId) === 1;
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return resource */
    public function lock(string $name)
    {
        $this->ensureDir();
        $lock = fopen($this->dir . DIRECTORY_SEPARATOR . $name . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to lock AI queue.');
        }

        return $lock;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function withStateLock(string $jobId, callable $callback): mixed
    {
        if (!self::isValidId($jobId)) {
            throw new RuntimeException('Invalid AI job id.');
        }
        $lock = $this->lock($jobId . '.state');
        try {
            return $callback();
        } finally {
            fclose($lock);
        }
    }

    /** @param callable(): void $removeMedia */
    public function resetMedia(callable $removeMedia): void
    {
        $lock = $this->lock('enqueue');
        try {
            // Wait for any publication already in progress before deleting the gallery.
            foreach (glob($this->dir . DIRECTORY_SEPARATOR . 'ai_*.json') ?: [] as $file) {
                $jobId = basename($file, '.json');
                if (self::isValidId($jobId)) {
                    $this->withStateLock($jobId, static function () use ($file): void {
                        if (is_file($file) && !unlink($file)) {
                            throw new RuntimeException('Unable to remove AI job.');
                        }
                    });
                }
            }
            $removeMedia();
        } finally {
            fclose($lock);
        }
    }

    public function path(string $jobId): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $jobId . '.json';
    }

    public function lockPath(string $jobId): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . $jobId . '.lock';
    }

    /**
     * @return array<string, mixed>|null
     */
    public function read(string $jobId): ?array
    {
        if (!self::isValidId($jobId) || !is_file($this->path($jobId))) {
            return null;
        }
        $raw = @file_get_contents($this->path($jobId));
        if ($raw === false) {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed> $state
     */
    public function write(array $state): void
    {
        $this->ensureDir();
        $jobId = (string) ($state['jobId'] ?? '');
        if (!self::isValidId($jobId)) {
            throw new RuntimeException('Invalid AI job id.');
        }
        $tmp = $this->path($jobId) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if ($written === false || !rename($tmp, $this->path($jobId))) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write AI job state.');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $jobs = [];
        foreach (glob($this->dir . DIRECTORY_SEPARATOR . 'ai_*.json') ?: [] as $file) {
            $state = $this->read(basename($file, '.json'));
            if ($state !== null) {
                $jobs[] = $state;
            }
        }

        return $jobs;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByClientRequestId(string $owner, string $clientRequestId): ?array
    {
        foreach ($this->all() as $state) {
            if (($state['owner'] ?? null) === $owner && ($state['clientRequestId'] ?? null) === $clientRequestId) {
                return $state;
            }
        }

        return null;
    }

    public function delete(string $jobId): void
    {
        if (!self::isValidId($jobId)) {
            return;
        }
        foreach ([$this->path($jobId), $this->lockPath($jobId)] as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }

    /**
     * @return array{day: string, dayCount: int, eventCount: int}
     */
    public function readUsage(): array
    {
        $doc = $this->readUsageDocument();

        return [
            'day' => $doc['day'],
            'dayCount' => $doc['dayCount'],
            'eventCount' => $doc['eventCount'],
        ];
    }

    /**
     * Read-only per-theme usage stats (never creates directories or files).
     *
     * @return array<string, array{count: int, lastUsed: int}>
     */
    public function readThemeUsage(): array
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'usage.json';
        if (!is_file($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return [];
        }
        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        if (!is_array($data)) {
            return [];
        }

        return $this->sanitizeThemeUsage($data['themes'] ?? null);
    }

    public function recordThemeUsage(string $themeId, ?int $timestamp = null): void
    {
        $themeId = trim($themeId);
        if ($themeId === '') {
            return;
        }
        $usedAt = max(0, $timestamp ?? time());
        $lock = $this->lock('usage');
        try {
            try {
                $usage = $this->readUsageDocument();
            } catch (JsonException $e) {
                throw new RuntimeException('Invalid AI usage counters.', 0, $e);
            }
            $existing = $usage['themes'][$themeId] ?? ['count' => 0, 'lastUsed' => 0];
            $usage['themes'][$themeId] = [
                'count' => $existing['count'] + 1,
                'lastUsed' => max($existing['lastUsed'], $usedAt),
            ];
            $this->writeUsageDocument($usage, 'Unable to record AI theme usage.');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function reserveUsage(int $maxPerEvent, int $maxPerDay = 0): bool
    {
        $lock = $this->lock('usage');
        try {
            $usage = $this->readUsageDocument();
            if (($maxPerEvent > 0 && $usage['eventCount'] >= $maxPerEvent) || ($maxPerDay > 0 && $usage['dayCount'] >= $maxPerDay)) {
                return false;
            }
            $usage['dayCount']++;
            $usage['eventCount']++;
            $this->writeUsageDocument($usage, 'Unable to reserve AI usage.');

            return true;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function resetUsageCounters(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $lock = $this->lock('usage');
        try {
            $file = $this->dir . DIRECTORY_SEPARATOR . 'usage.json';
            if (!is_file($file)) {
                return;
            }
            try {
                $usage = $this->readUsageDocument();
            } catch (JsonException | UnexpectedValueException) {
                $this->unlinkUsageFile($file, 'Unable to reset AI usage counters.');

                return;
            }
            if ($usage['themes'] === []) {
                $this->unlinkUsageFile($file, 'Unable to reset AI usage counters.');

                return;
            }
            $usage['day'] = date('Y-m-d');
            $usage['dayCount'] = 0;
            $usage['eventCount'] = 0;
            $this->writeUsageDocument($usage, 'Unable to reset AI usage counters.');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function resetThemeUsage(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $lock = $this->lock('usage');
        try {
            $file = $this->dir . DIRECTORY_SEPARATOR . 'usage.json';
            if (!is_file($file)) {
                return;
            }
            try {
                $usage = $this->readUsageDocument();
            } catch (JsonException | UnexpectedValueException) {
                $this->unlinkUsageFile($file, 'Unable to reset AI theme usage.');

                return;
            }
            if ($usage['dayCount'] === 0 && $usage['eventCount'] === 0) {
                $this->unlinkUsageFile($file, 'Unable to reset AI theme usage.');

                return;
            }
            $usage['themes'] = [];
            $this->writeUsageDocument($usage, 'Unable to reset AI theme usage.');
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function unlinkUsageFile(string $file, string $errorMessage): void
    {
        if (is_file($file) && !unlink($file)) {
            throw new RuntimeException($errorMessage);
        }
    }

    /**
     * @return array{day: string, dayCount: int, eventCount: int, themes: array<string, array{count: int, lastUsed: int}>}
     */
    private function readUsageDocument(): array
    {
        $file = $this->dir . DIRECTORY_SEPARATOR . 'usage.json';
        $today = date('Y-m-d');
        $raw = @file_get_contents($file);
        if ($raw === false) {
            if (!is_file($file)) {
                return ['day' => $today, 'dayCount' => 0, 'eventCount' => 0, 'themes' => []];
            }
            throw new RuntimeException('Unable to read AI usage counters.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data) || !is_string($data['day'] ?? null) || !is_int($data['dayCount'] ?? null)
            || !is_int($data['eventCount'] ?? null) || $data['dayCount'] < 0 || $data['eventCount'] < 0) {
            throw new UnexpectedValueException('Invalid AI usage counters.');
        }

        return [
            'day' => $today,
            'dayCount' => $data['day'] === $today ? $data['dayCount'] : 0,
            'eventCount' => $data['eventCount'],
            'themes' => $this->sanitizeThemeUsage($data['themes'] ?? null),
        ];
    }

    /**
     * @param array{day: string, dayCount: int, eventCount: int, themes: array<string, array{count: int, lastUsed: int}>} $usage
     */
    private function writeUsageDocument(array $usage, string $errorMessage): void
    {
        $payload = [
            'day' => $usage['day'],
            'dayCount' => $usage['dayCount'],
            'eventCount' => $usage['eventCount'],
        ];
        if ($usage['themes'] !== []) {
            $payload['themes'] = $usage['themes'];
        }
        $file = $this->dir . DIRECTORY_SEPARATOR . 'usage.json';
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        if (file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new RuntimeException($errorMessage);
        }
    }

    /**
     * @return array<string, array{count: int, lastUsed: int}>
     */
    private function sanitizeThemeUsage(mixed $rawThemes): array
    {
        if (!is_array($rawThemes)) {
            return [];
        }
        $clean = [];
        foreach ($rawThemes as $id => $entry) {
            $key = (string) $id;
            if ($key === '' || !is_array($entry)) {
                continue;
            }
            $count = $entry['count'] ?? null;
            $lastUsed = $entry['lastUsed'] ?? null;
            if (!is_int($count) || $count < 0 || !is_int($lastUsed) || $lastUsed < 0) {
                continue;
            }
            $clean[$key] = ['count' => $count, 'lastUsed' => $lastUsed];
        }

        return $clean;
    }

    public function ensureDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0o775, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Unable to create AI job directory.');
        }
    }
}
