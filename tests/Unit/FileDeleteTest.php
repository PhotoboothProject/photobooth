<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Enum\FolderEnum;
use Photobooth\FileDelete;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class FileDeleteTest extends TestCase
{
    public function testFailedArchiveKeepsTheGalleryImage(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-delete-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        $tmp = FolderEnum::TEMP->absolute();
        $gallery = FolderEnum::IMAGES->absolute();
        $name = 'original_ai_theme.jpg';

        try {
            self::assertTrue(mkdir($tmp, 0700, true));
            self::assertTrue(mkdir($gallery, 0700, true));
            self::assertNotFalse(file_put_contents($tmp . '/deleted', 'blocks archive directory'));
            self::assertNotFalse(file_put_contents($tmp . '/' . $name, 'raw'));
            self::assertNotFalse(file_put_contents($gallery . '/' . $name, 'published'));

            $delete = new FileDelete($name, [$gallery, $tmp], true);
            $delete->deleteFiles();

            self::assertFalse($delete->getLogData()['success']);
            self::assertFileExists($tmp . '/' . $name);
            self::assertFileExists($gallery . '/' . $name);
        } finally {
            PathUtility::$rootPathCache = $previousRoot;
            foreach ([$tmp . '/deleted', $tmp . '/' . $name, $gallery . '/' . $name] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach ([$tmp, $gallery, $root . '/data', $root] as $dir) {
                if (is_dir($dir)) {
                    rmdir($dir);
                }
            }
        }
    }
}
