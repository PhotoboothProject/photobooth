<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use RuntimeException;

/**
 * File based job state. Writes are atomic (temp file plus rename).
 */
final class AiJobStore
{
    public const ID_PATTERN = '/^ai_[a-f0-9]{12}$/';

    public function __construct(private readonly string $dir) {}

    public static function isValidId(string $jobId): bool
    {
        return preg_match(self::ID_PATTERN, $jobId) === 1;
    }

    public function dir(): string
    {
        return $this->dir;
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
        file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        if (!rename($tmp, $this->path($jobId))) {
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

    public function ensureDir(): void
    {
        if (!is_dir($this->dir) && !mkdir($this->dir, 0o775, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Unable to create AI job directory.');
        }
    }
}
