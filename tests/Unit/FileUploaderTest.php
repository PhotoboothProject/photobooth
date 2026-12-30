<?php

namespace Photobooth\Tests\Unit;

use Photobooth\FileUploader;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\VideoUtility;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class FileUploaderTest extends TestCase
{
    public function testSameNamedUploadsUseTheirOwnSizeAndContents(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-upload-' . bin2hex(random_bytes(6));
        $folder = $root . '/data/tmp';
        $input = $root . '/incoming';
        self::assertTrue(mkdir($folder, 0700, true));
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $contents = 'This file contains plain text.';
            self::assertSame(strlen($contents), file_put_contents($input, $contents));
            $uploader = new FileUploader('data/tmp', [
                'name' => ['photo.jpg', 'photo.jpg'],
                'error' => [UPLOAD_ERR_NO_FILE, UPLOAD_ERR_OK],
                'tmp_name' => ['', $input],
                'type' => ['', 'image/jpeg'],
                'size' => [0, strlen($contents)],
            ], new NamedLogger('file-uploader-test', 0));

            $result = $uploader->uploadFiles();

            self::assertFalse($result['success']);
            self::assertSame(['photo.jpg' => 'upload_wrong_type'], $result['failedFiles']);
        } finally {
            PathUtility::$rootPathCache = $previousRoot;
            if (is_file($input)) {
                unlink($input);
            }
            rmdir($folder);
            rmdir($root . '/data');
            rmdir($root);
        }
    }

    public function testScreensaverFolderAcceptsImagesAndVideos(): void
    {
        $uploader = new FileUploader('private/screensavers', [], new NamedLogger('file-uploader-test', 0));
        $reflection = new ReflectionClass($uploader);
        $typeChecker = $reflection->getProperty('typeChecker')->getValue($uploader);

        $this->assertEqualsCanonicalizing(
            array_merge(ImageUtility::supportedMimeTypesSelect, VideoUtility::supportedMimeTypesSelect),
            $typeChecker['private/screensavers'],
        );
    }
}
