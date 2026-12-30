<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use PHPUnit\Framework\TestCase;

final class DatabaseManagerServiceTest extends TestCase
{
    private string $tmpDir;
    private string $originalDbFile;
    private DatabaseManagerService $db;
    private mixed $previousDbGlobal = null;
    private mixed $previousConfigGlobal = null;

    protected function setUp(): void
    {
        $this->previousDbGlobal = $GLOBALS[DatabaseManagerService::class] ?? null;
        $this->previousConfigGlobal = $GLOBALS[ConfigurationService::class] ?? null;
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pb_db_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        $this->db = DatabaseManagerService::getInstance();
        $this->originalDbFile = $this->db->databaseFile;
        $this->db->databaseFile = $this->tmpDir . DIRECTORY_SEPARATOR . 'db.txt';
    }

    protected function tearDown(): void
    {
        $this->db->databaseFile = $this->originalDbFile;
        if ($this->previousDbGlobal === null) {
            unset($GLOBALS[DatabaseManagerService::class]);
        } else {
            $GLOBALS[DatabaseManagerService::class] = $this->previousDbGlobal;
        }
        if ($this->previousConfigGlobal === null) {
            unset($GLOBALS[ConfigurationService::class]);
        } else {
            $GLOBALS[ConfigurationService::class] = $this->previousConfigGlobal;
        }
        if (is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    public function testAppendDeduplicatesAndDeleteRemovesFile(): void
    {
        $this->db->appendContentToDB('a.jpg');
        $this->db->appendContentToDB('a.jpg');
        $this->db->appendContentToDB('b.jpg');

        self::assertSame(['a.jpg', 'b.jpg'], $this->db->getContentFromDB());

        $this->db->deleteContentFromDB('a.jpg');
        self::assertSame(['b.jpg'], $this->db->getContentFromDB());

        $this->db->deleteContentFromDB('b.jpg');
        self::assertFileDoesNotExist($this->db->databaseFile);
    }

    public function testClearDbRemovesDatabaseAndLockFile(): void
    {
        $this->db->appendContentToDB('x.jpg');
        self::assertFileExists($this->db->databaseFile);
        self::assertFileExists($this->db->databaseFile . '.lock');

        self::assertTrue($this->db->clearDB());
        self::assertFileDoesNotExist($this->db->databaseFile);
        self::assertFileDoesNotExist($this->db->databaseFile . '.lock');
    }
}
