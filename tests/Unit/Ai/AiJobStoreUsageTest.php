<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiJobStore;
use RuntimeException;

final class AiJobStoreUsageTest extends TestCase
{
    private string $dir;
    private AiJobStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_usage_' . bin2hex(random_bytes(4));
        $this->store = new AiJobStore($this->dir);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    public function testReadThemeUsageIsReadOnlyAndToleratesMissingDir(): void
    {
        self::assertSame([], $this->store->readThemeUsage());
        self::assertDirectoryDoesNotExist($this->dir);
    }

    public function testRecordThemeUsageInitializesValidUsageDocumentAndIgnoresBlankThemeId(): void
    {
        $this->store->recordThemeUsage('   ');
        self::assertDirectoryDoesNotExist($this->dir);

        $this->store->recordThemeUsage('western', 1700000000);
        self::assertSame(
            ['day' => date('Y-m-d'), 'dayCount' => 0, 'eventCount' => 0],
            $this->store->readUsage(),
        );
        self::assertSame(
            ['western' => ['count' => 1, 'lastUsed' => 1700000000]],
            $this->store->readThemeUsage(),
        );
    }

    public function testRecordThemeUsageIncrementsAndKeepsLastUsedMonotonic(): void
    {
        $this->store->recordThemeUsage('space', 1700000500);
        $this->store->recordThemeUsage('space', 1700000100);
        $this->store->recordThemeUsage('space', 1700000900);

        self::assertSame(
            ['space' => ['count' => 3, 'lastUsed' => 1700000900]],
            $this->store->readThemeUsage(),
        );
    }

    public function testNumericThemeIdsSurviveJsonDecode(): void
    {
        $this->store->recordThemeUsage('123', 1700000200);
        $this->store->recordThemeUsage('123', 1700000300);

        self::assertSame(
            ['123' => ['count' => 2, 'lastUsed' => 1700000300]],
            $this->store->readThemeUsage(),
        );
    }

    public function testReserveUsagePreservesThemeStatsIncludingDayRollover(): void
    {
        mkdir($this->dir, 0o775, true);
        file_put_contents($this->dir . '/usage.json', json_encode([
            'day' => '2000-01-01',
            'dayCount' => 7,
            'eventCount' => 12,
            'themes' => [
                'neon' => ['count' => 4, 'lastUsed' => 1700000123],
            ],
        ], JSON_THROW_ON_ERROR));

        self::assertTrue($this->store->reserveUsage(0, 5));
        self::assertSame(
            ['day' => date('Y-m-d'), 'dayCount' => 1, 'eventCount' => 13],
            $this->store->readUsage(),
        );
        self::assertSame(
            ['neon' => ['count' => 4, 'lastUsed' => 1700000123]],
            $this->store->readThemeUsage(),
        );
    }

    public function testLegacyUsageWithoutThemesAndMalformedEntriesAreHandledSafely(): void
    {
        mkdir($this->dir, 0o775, true);
        file_put_contents($this->dir . '/usage.json', json_encode([
            'day' => date('Y-m-d'),
            'dayCount' => 2,
            'eventCount' => 5,
        ], JSON_THROW_ON_ERROR));
        self::assertSame([], $this->store->readThemeUsage());

        file_put_contents($this->dir . '/usage.json', json_encode([
            'day' => date('Y-m-d'),
            'dayCount' => 2,
            'eventCount' => 5,
            'themes' => [
                'valid' => ['count' => 3, 'lastUsed' => 100],
                'bad-count' => ['count' => -1, 'lastUsed' => 100],
                'bad-type' => ['count' => '3', 'lastUsed' => 100],
                'bad-ts' => ['count' => 1, 'lastUsed' => -5],
                '' => ['count' => 1, 'lastUsed' => 1],
                'scalar' => 42,
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(
            ['valid' => ['count' => 3, 'lastUsed' => 100]],
            $this->store->readThemeUsage(),
        );
    }

    public function testCorruptUsageThrowsOnRecordWithoutOverwritingAndReadsEmpty(): void
    {
        mkdir($this->dir, 0o775, true);
        $file = $this->dir . '/usage.json';

        foreach (['{broken', '{}'] as $corrupt) {
            file_put_contents($file, $corrupt);
            self::assertSame([], $this->store->readThemeUsage());
            try {
                $this->store->recordThemeUsage('western', 1700000000);
                self::fail('Expected RuntimeException for corrupt usage.json: ' . $corrupt);
            } catch (RuntimeException) {
                self::assertSame($corrupt, file_get_contents($file));
            }
        }
    }

    public function testDeletingUsageFileResetsBothBudgetAndThemeStats(): void
    {
        $this->store->reserveUsage(0);
        $this->store->recordThemeUsage('western', 1700000000);

        unlink($this->dir . '/usage.json');

        self::assertSame(0, $this->store->readUsage()['eventCount']);
        self::assertSame([], $this->store->readThemeUsage());
    }

    public function testResetUsageCountersPreservesThemeStatsAndUnlinksWhenEmpty(): void
    {
        $this->store->resetUsageCounters();
        self::assertDirectoryDoesNotExist($this->dir);

        $this->store->reserveUsage(0);
        $this->store->recordThemeUsage('western', 1700000000);
        $this->store->resetUsageCounters();

        self::assertSame(
            ['day' => date('Y-m-d'), 'dayCount' => 0, 'eventCount' => 0],
            $this->store->readUsage(),
        );
        self::assertSame(
            ['western' => ['count' => 1, 'lastUsed' => 1700000000]],
            $this->store->readThemeUsage(),
        );

        file_put_contents($this->dir . '/usage.json', json_encode([
            'day' => date('Y-m-d'),
            'dayCount' => 3,
            'eventCount' => 5,
        ], JSON_THROW_ON_ERROR));
        $this->store->resetUsageCounters();
        self::assertFileDoesNotExist($this->dir . '/usage.json');

        file_put_contents($this->dir . '/usage.json', '{broken');
        $this->store->resetUsageCounters();
        self::assertFileDoesNotExist($this->dir . '/usage.json');
    }

    public function testResetThemeUsagePreservesBudgetCountersAndUnlinksWhenZero(): void
    {
        $this->store->resetThemeUsage();
        self::assertDirectoryDoesNotExist($this->dir);

        $this->store->reserveUsage(0);
        $this->store->recordThemeUsage('western', 1700000000);
        $this->store->resetThemeUsage();

        self::assertSame(
            ['day' => date('Y-m-d'), 'dayCount' => 1, 'eventCount' => 1],
            $this->store->readUsage(),
        );
        self::assertSame([], $this->store->readThemeUsage());

        file_put_contents($this->dir . '/usage.json', json_encode([
            'day' => date('Y-m-d'),
            'dayCount' => 0,
            'eventCount' => 0,
            'themes' => ['western' => ['count' => 2, 'lastUsed' => 1700000000]],
        ], JSON_THROW_ON_ERROR));
        $this->store->resetThemeUsage();
        self::assertFileDoesNotExist($this->dir . '/usage.json');

        file_put_contents($this->dir . '/usage.json', '{broken');
        $this->store->resetThemeUsage();
        self::assertFileDoesNotExist($this->dir . '/usage.json');
    }

    public function testResetUsageAndThemeUsageDoNotDeleteFileWhenWriteFails(): void
    {
        $this->store->reserveUsage(0);
        $this->store->recordThemeUsage('western', 1700000000);
        $file = $this->dir . '/usage.json';
        $original = file_get_contents($file);

        $handle = null;
        if (PHP_OS_FAMILY === 'Windows') {
            // Holding an open handle on Windows blocks rename() onto usage.json.
            $handle = fopen($file, 'rb');
            self::assertIsResource($handle);
        } else {
            if (!@chmod($this->dir, 0o555)) {
                self::markTestSkipped('Could not make directory read-only.');
            }
            $probe = @fopen($this->dir . '/.write_probe', 'wb');
            if (is_resource($probe)) {
                fclose($probe);
                @unlink($this->dir . '/.write_probe');
                @chmod($this->dir, 0o775);
                self::markTestSkipped('Filesystem ignores read-only directory mode (e.g. running as root).');
            }
        }

        try {
            try {
                $this->store->resetUsageCounters();
                self::fail('Expected RuntimeException when resetUsageCounters write fails.');
            } catch (RuntimeException) {
                self::assertFileExists($file);
                self::assertSame($original, file_get_contents($file));
            }

            try {
                $this->store->resetThemeUsage();
                self::fail('Expected RuntimeException when resetThemeUsage write fails.');
            } catch (RuntimeException) {
                self::assertFileExists($file);
                self::assertSame($original, file_get_contents($file));
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                @chmod($this->dir, 0o775);
            }
        }
    }
}
