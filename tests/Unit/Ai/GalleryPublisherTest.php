<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\AdapterHelper;
use Photobooth\Ai\AiJob;
use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\DryRunAdapter;
use Photobooth\Ai\GalleryPublisher;
use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class GalleryPublisherTest extends TestCase
{
    public function testComputeTextScaleAccountsForRotation(): void
    {
        self::assertSame(0.5, GalleryPublisher::computeTextScale(1000, 2000, 1500, 0));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(1000, 2000, 1500, 180));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, 90));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, 270));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, -90));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(1000, 0, 1500, 0));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(1000, 2000, 0, 90));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(0, 2000, 1500, 0));
    }

    public function testExplicitOutputDirReturnsEmptyWhenUnset(): void
    {
        $job = new AiJob(
            jobId: 'j1',
            clientRequestId: 'c1',
            sourceImagePath: '/tmp/in.jpg',
            themeId: 'theme',
            prompt: 'prompt',
        );

        self::assertSame('', AdapterHelper::explicitOutputDir($job, []));
        self::assertSame('/tmp/out', AdapterHelper::explicitOutputDir($job, ['outputDir' => '/tmp/out']));
    }

    public function testDryRunAdapterReturnsBytesInMemoryWithoutOutputDir(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ai_dry_');
        self::assertIsString($tmp);
        $img = imagecreatetruecolor(16, 16);
        self::assertInstanceOf(\GdImage::class, $img);
        imagejpeg($img, $tmp);

        try {
            $job = new AiJob(
                jobId: 'j2',
                clientRequestId: 'c2',
                sourceImagePath: $tmp,
                themeId: 'theme',
                prompt: 'prompt',
                providerOptions: ['aiOutputDir' => ''],
            );
            $res = (new DryRunAdapter())->transform($job, ['id' => 'dry', 'outputDir' => sys_get_temp_dir()]);
            self::assertTrue($res->ok);
            self::assertNull($res->outputImagePath);
            self::assertNotNull($res->outputImageBytes);
            self::assertNotSame('', $res->outputImageBytes);
        } finally {
            @unlink($tmp);
        }
    }

    public function testCollageRenderClonesGdImageWithoutMutatingSource(): void
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $config['collage']['take_frame'] = 'off';
        $config['collage']['placeholder'] = false;
        $collageConfig = CollageConfigFactory::fromConfig($config);
        $collageConfig->textOnCollageEnabled = 'disabled';
        $collageConfig->pictureFlip = 'flip-horizontal';

        $imgs = [];
        for ($i = 0; $i < $collageConfig->collageLimit; $i++) {
            $im = imagecreatetruecolor(100, 100);
            self::assertInstanceOf(\GdImage::class, $im);
            imagefilledrectangle($im, 0, 0, 49, 99, (int) imagecolorallocate($im, 255, 0, 0));
            imagefilledrectangle($im, 50, 0, 99, 99, (int) imagecolorallocate($im, 0, 0, 255));
            $imgs[] = $im;
        }

        $rendered = Collage::renderCollagePreview($config, $imgs, null, $collageConfig, compositeText: true);
        self::assertIsArray($rendered);
        self::assertInstanceOf(\GdImage::class, $rendered[0]);

        $leftPixel = imagecolorat($imgs[0], 5, 50);
        self::assertSame(255, ($leftPixel >> 16) & 0xFF);
        self::assertSame(0, $leftPixel & 0xFF);
    }

    public function testAssembleCollageFromBytesReturnsGdImageWithoutTypeError(): void
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        $collageConfig = CollageConfigFactory::fromConfig($config);
        $rawImages = [];
        for ($i = 0; $i < $collageConfig->collageLimit; $i++) {
            $im = imagecreatetruecolor(80, 80);
            self::assertInstanceOf(\GdImage::class, $im);
            ob_start();
            imagejpeg($im);
            $bytes = ob_get_clean();
            self::assertIsString($bytes);
            $rawImages[] = $bytes;
        }

        $result = GalleryPublisher::assembleCollageFromBytes($rawImages, false);
        self::assertInstanceOf(\GdImage::class, $result);
    }

    public function testDoesNotQueueOriginalsWhenThumbnailSaveFails(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai_thumb_fail_' . bin2hex(random_bytes(6));
        $filesystem = new Filesystem();
        $filesystem->mkdir([$directory . '/config', $directory . '/var/run']);
        $savedRoot = PathUtility::$rootPathCache;
        $savedServices = [];
        foreach ([ConfigurationService::class, ImageMetadataCacheService::class, LoggerService::class, RemoteStorageService::class, RemoteStorageQueueService::class] as $service) {
            $savedServices[$service] = $GLOBALS[$service] ?? null;
            unset($GLOBALS[$service]);
        }

        try {
            PathUtility::$rootPathCache = $directory . DIRECTORY_SEPARATOR;
            $filesystem->mkdir([FolderEnum::TEMP->absolute(), FolderEnum::IMAGES->absolute()]);
            $filesystem->dumpFile(FolderEnum::THUMBS->absolute(), 'not-a-directory');
            $filesystem->dumpFile($directory . '/config/my.config.inc.php', '<?php return ' . var_export([
                'database' => ['enabled' => false],
                'ftp' => ['enabled' => true, 'create_webpage' => false],
                'picture' => ['keep_original' => true],
            ], true) . ';');

            $remote = $this->createPartialMock(RemoteStorageService::class, ['getDestinationId', 'write']);
            $remote->method('getDestinationId')->willReturn('fixture');
            $remote->expects(self::never())->method('write');
            $GLOBALS[RemoteStorageService::class] = $remote;

            $image = imagecreatetruecolor(24, 16);
            self::assertInstanceOf(\GdImage::class, $image);
            self::assertSame('capture_ai_test.jpg', GalleryPublisher::publishGdImage($image, 'capture.jpg', ['slug' => 'test'], false));
            self::assertNull(RemoteStorageQueueService::getInstance()->claimNext());
        } finally {
            foreach ($savedServices as $service => $instance) {
                unset($GLOBALS[$service]);
                if ($instance !== null) {
                    $GLOBALS[$service] = $instance;
                }
            }
            PathUtility::$rootPathCache = $savedRoot;
            $filesystem->remove($directory);
        }
    }

    public function testConfigStoreMatchesRuntimePaths(): void
    {
        $store = AiRuntime::configStore();
        $prop = new \ReflectionProperty($store, 'dataDir');
        $dataDir = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, (string) $prop->getValue($store));
        self::assertStringEndsWith('private' . DIRECTORY_SEPARATOR . 'ai', $dataDir);
    }

    public function testCountResultsBySlugCountsOnlyPublishedJpegFiles(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai_gallery_' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0700));

        $files = [
            'photo_ai_theme-a.jpg',
            'photo_ai_theme-a.JPEG',
            'photo_ai_theme-b.JpG',
            'photo_ai_source_ai_theme-a.jpeg',
            'collage-2_ai_theme-c.jpg',
            'photo-theme-a.jpg',
            '_ai_theme-a.jpg',
            'photo_ai_.jpg',
            'photo_ai_Theme-a.jpg',
            'photo_ai_theme-a.jpg.tmp',
            'photo_ai_theme-a.png',
        ];
        $nestedDirectory = $directory . DIRECTORY_SEPARATOR . 'subfolder';
        $namedDirectory = $directory . DIRECTORY_SEPARATOR . 'folder_ai_theme-d.jpg';
        $nestedFile = $nestedDirectory . DIRECTORY_SEPARATOR . 'nested_ai_theme-e.jpg';

        try {
            foreach ($files as $filename) {
                self::assertNotFalse(file_put_contents($directory . DIRECTORY_SEPARATOR . $filename, 'fixture'));
            }
            self::assertTrue(mkdir($nestedDirectory, 0700));
            self::assertNotFalse(file_put_contents($nestedFile, 'fixture'));
            self::assertTrue(mkdir($namedDirectory, 0700));

            $counts = GalleryPublisher::countResultsBySlug($directory);
            ksort($counts);

            self::assertSame(['theme-a' => 3, 'theme-b' => 1, 'theme-c' => 1], $counts);
        } finally {
            foreach ($files as $filename) {
                @unlink($directory . DIRECTORY_SEPARATOR . $filename);
            }
            @unlink($nestedFile);
            @rmdir($nestedDirectory);
            @rmdir($namedDirectory);
            @rmdir($directory);
        }
    }

    public function testCountResultsBySlugReturnsEmptyForMissingDirectory(): void
    {
        $directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ai_gallery_missing_' . bin2hex(random_bytes(6));

        self::assertSame([], GalleryPublisher::countResultsBySlug($directory));
    }
}
