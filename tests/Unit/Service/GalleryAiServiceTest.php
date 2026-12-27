<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\GalleryAiService;
use Photobooth\Utility\PathUtility;

final class GalleryAiServiceTest extends TestCase
{
    private string $dir;
    private string $tmpDir;
    private ?string $oldRoot;
    private mixed $oldConfig;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/pb_gallery_ai_' . bin2hex(random_bytes(4));
        $this->tmpDir = $this->dir . '/data/tmp';
        foreach (['config', 'data/tmp', 'template/collage/landscape'] as $folder) {
            mkdir($this->dir . '/' . $folder, 0o775, true);
        }
        file_put_contents($this->dir . '/template/collage/landscape/three.json', json_encode([
            'width' => 300,
            'height' => 100,
            'layout' => [
                ['0', '0', '100', '100', '0'],
                ['100', '0', '100', '100', '0'],
                ['200', '0', '100', '100', '0'],
            ],
        ]));
        file_put_contents($this->dir . '/template/collage/landscape/2+2-2.json', json_encode([
            'width' => 1800,
            'height' => 1200,
            'layout' => [
                ['x*0.08', 'y*0.08', 'x*0.4', 'y*0.4', '0'],
                ['x*0.52', 'y*0.08', 'x*0.4', 'y*0.4', '0'],
                ['x*0.08', 'y*0.52', 'x*0.4', 'y*0.4', '0'],
                ['x*0.52', 'y*0.52', 'x*0.4', 'y*0.4', '0'],
            ],
        ]));
        file_put_contents(
            $this->dir . '/config/my.config.inc.php',
            "<?php return ['collage' => ['layout' => '2+2-2', 'limit' => 4, 'orientation' => 'landscape', 'placeholder' => false]];"
        );

        $this->oldRoot = PathUtility::$rootPathCache;
        $this->oldConfig = $GLOBALS[ConfigurationService::class] ?? null;
        PathUtility::$rootPathCache = $this->dir . DIRECTORY_SEPARATOR;
        unset($GLOBALS[ConfigurationService::class]);
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->oldRoot;
        if ($this->oldConfig === null) {
            unset($GLOBALS[ConfigurationService::class]);
        } else {
            $GLOBALS[ConfigurationService::class] = $this->oldConfig;
        }
        $this->removeDirectory($this->dir);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isLink() || !$item->isDir()) {
                @unlink($item->getPathname());
            } else {
                @rmdir($item->getPathname());
            }
        }
        @rmdir($path);
    }

    private function createTmpFile(string $filename): void
    {
        file_put_contents($this->tmpDir . '/' . $filename, 'img');
    }

    /**
     * @return array<string, mixed>
     */
    private function enabledConfig(array $aiOverrides = [], array $collageOverrides = []): array
    {
        return [
            'ai' => array_merge([
                'enabled' => true,
                'gallery_button' => true,
                'enable_picture' => true,
                'enable_collage' => false,
            ], $aiOverrides),
            'collage' => array_merge([
                'layout' => '2+2-2',
                'limit' => 4,
                'orientation' => 'landscape',
                'placeholder' => false,
            ], $collageOverrides),
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function galleryAiEnabledProvider(): array
    {
        return [
            'empty config' => [[], false],
            'ai disabled and gallery_button enabled' => [['ai' => ['enabled' => false, 'gallery_button' => true]], false],
            'ai enabled and gallery_button disabled' => [['ai' => ['enabled' => true, 'gallery_button' => false]], false],
            'ai enabled and gallery_button missing' => [['ai' => ['enabled' => true]], false],
            'ai enabled and gallery_button enabled' => [['ai' => ['enabled' => true, 'gallery_button' => true]], true],
            'selfie mode stays enabled when both flags are true' => [
                ['ai' => ['enabled' => true, 'gallery_button' => true], 'ui' => ['selfie_mode' => true]],
                true,
            ],
        ];
    }

    #[DataProvider('galleryAiEnabledProvider')]
    public function testIsGalleryAiEnabledCases(array $config, bool $expected): void
    {
        self::assertSame($expected, GalleryAiService::isGalleryAiEnabled($config));
    }

    public function testResolvesNonAiPhotoWithTmpOriginal(): void
    {
        $this->createTmpFile('20261225_001100.jpg');

        $result = GalleryAiService::resolveOriginalInTmp('20261225_001100.jpg', $this->enabledConfig(), $this->tmpDir);

        self::assertSame([
            'enabled' => true,
            'available' => true,
            'originalFile' => '20261225_001100.jpg',
            'sourceStyle' => 'photo',
        ], $result);
    }

    public function testResolvesAiImageToPreProcessedOriginalNeverAiCopyInTmp(): void
    {
        $this->createTmpFile('20261225_001100.jpg');
        $this->createTmpFile('20261225_001100_ai_western.jpg');
        $this->createTmpFile('20261225_001100_ai_pop-art.jpg');

        $western = GalleryAiService::resolveOriginalInTmp('20261225_001100_ai_western.jpg', $this->enabledConfig(), $this->tmpDir);
        $popArt = GalleryAiService::resolveOriginalInTmp('20261225_001100_ai_pop-art.jpg', $this->enabledConfig(), $this->tmpDir);

        $expected = [
            'enabled' => true,
            'available' => true,
            'originalFile' => '20261225_001100.jpg',
            'sourceStyle' => 'photo',
        ];
        self::assertSame($expected, $western);
        self::assertSame($expected, $popArt);
    }

    public function testReturnsUnavailableWhenTmpOriginalIsMissing(): void
    {
        $this->createTmpFile('20261225_001100_ai_western.jpg');
        $config = $this->enabledConfig();

        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], GalleryAiService::resolveOriginalInTmp('20261225_001100.jpg', $config, $this->tmpDir));

        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], GalleryAiService::resolveOriginalInTmp('20261225_001100_ai_western.jpg', $config, $this->tmpDir));
    }

    public function testReturnsUnavailableWhenAdminSettingIsDisabledEvenWithTmpOriginal(): void
    {
        $this->createTmpFile('20261225_001100.jpg');

        $disabledButton = $this->enabledConfig(['gallery_button' => false]);
        self::assertSame([
            'enabled' => false,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], GalleryAiService::resolveOriginalInTmp('20261225_001100.jpg', $disabledButton, $this->tmpDir));

        $disabledAi = $this->enabledConfig(['enabled' => false, 'gallery_button' => true]);
        self::assertSame([
            'enabled' => false,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], GalleryAiService::resolveOriginalInTmp('20261225_001100_ai_western.jpg', $disabledAi, $this->tmpDir));
    }

    public function testReturnsUnavailableWhenEnablePictureIsFalse(): void
    {
        $this->createTmpFile('20261225_001100.jpg');
        $config = $this->enabledConfig(['enable_picture' => false]);

        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], GalleryAiService::resolveOriginalInTmp('20261225_001100.jpg', $config, $this->tmpDir));
    }

    public function testCollageResolutionRequiresEnableCollageCompleteFramesAndIsolatesConfig(): void
    {
        $this->createTmpFile('col_1.jpg');
        $this->createTmpFile('col_1-0.jpg');
        $this->createTmpFile('col_1-1.jpg');
        $this->createTmpFile('col_1-2.jpg');

        $threeFrameConfig = $this->enabledConfig(
            ['enable_collage' => true],
            ['layout' => 'three', 'limit' => 3, 'orientation' => 'landscape', 'placeholder' => false]
        );
        self::assertSame([
            'enabled' => true,
            'available' => true,
            'originalFile' => 'col_1.jpg',
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_1.jpg', $threeFrameConfig, $this->tmpDir));

        $fourFrameConfig = $this->enabledConfig(
            ['enable_collage' => true],
            ['layout' => '2+2-2', 'limit' => 4, 'orientation' => 'landscape', 'placeholder' => false]
        );
        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_1.jpg', $fourFrameConfig, $this->tmpDir));

        $this->createTmpFile('col_1-3.jpg');
        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_1.jpg', $threeFrameConfig, $this->tmpDir));
        self::assertSame([
            'enabled' => true,
            'available' => true,
            'originalFile' => 'col_1.jpg',
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_1_ai_comic.jpg', $fourFrameConfig, $this->tmpDir));

        $collageDisabledConfig = $this->enabledConfig(
            ['enable_collage' => false],
            ['layout' => '2+2-2', 'limit' => 4, 'orientation' => 'landscape', 'placeholder' => false]
        );
        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_1.jpg', $collageDisabledConfig, $this->tmpDir));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidFilenameProvider(): array
    {
        return [
            'empty' => [''],
            'parent traversal unix' => ['../x.jpg'],
            'parent traversal windows' => ['..\\x.jpg'],
            'nested path' => ['sub/x.jpg'],
            'non-image extension' => ['not-an-image.txt'],
            'query suffix' => ['20261225_001100.jpg?v=1'],
            'missing extension' => ['20261225_001100'],
            'null byte' => ["20261225_001100\0.jpg"],
        ];
    }

    #[DataProvider('invalidFilenameProvider')]
    public function testRejectsInvalidAndTraversalFilenames(string $filename): void
    {
        $this->createTmpFile('x.jpg');
        $this->createTmpFile('20261225_001100.jpg');

        $result = GalleryAiService::resolveOriginalInTmp($filename, $this->enabledConfig(), $this->tmpDir);

        self::assertFalse($result['available']);
        self::assertNull($result['originalFile']);
    }

    public function testRejectsSymlinkEscapingTmpDirectory(): void
    {
        $outside = $this->dir . '/outside.jpg';
        file_put_contents($outside, 'secret');
        $link = $this->tmpDir . '/escaped.jpg';

        if (!@symlink($outside, $link)) {
            self::markTestSkipped('Symlink creation is not permitted in this environment.');
        }

        $result = GalleryAiService::resolveOriginalInTmp('escaped.jpg', $this->enabledConfig(), $this->tmpDir);

        self::assertFalse($result['available']);
        self::assertNull($result['originalFile']);
    }

    public function testReturnsUnavailableWhenTmpDirectoryDoesNotExist(): void
    {
        $missingDir = $this->dir . '/non-existent-tmp';
        $result = GalleryAiService::resolveOriginalInTmp('20261225_001100.jpg', $this->enabledConfig(), $missingDir);

        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'photo',
        ], $result);
    }

    public function testCollageReturnsUnavailableWhenLayoutDefinitionIsMissing(): void
    {
        $this->createTmpFile('col_missing.jpg');
        for ($i = 0; $i < 4; $i++) {
            $this->createTmpFile('col_missing-' . $i . '.jpg');
        }

        $missingLayoutConfig = $this->enabledConfig(
            ['enable_collage' => true],
            ['layout' => 'collage.json', 'limit' => 4, 'orientation' => 'landscape', 'placeholder' => false]
        );

        self::assertSame([
            'enabled' => true,
            'available' => false,
            'originalFile' => null,
            'sourceStyle' => 'collage',
        ], GalleryAiService::resolveOriginalInTmp('col_missing.jpg', $missingLayoutConfig, $this->tmpDir));
    }
}
