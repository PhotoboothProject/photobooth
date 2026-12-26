<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

final class CollageTest extends TestCase
{
    public function testEditorOwnershipFollowsTheLayoutFileActuallyUsed(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $root = (realpath($temp) ?: $temp) . '/photobooth-layouts-' . bin2hex(random_bytes(6));
        mkdir($root . '/private/collage/layouts/portrait', 0700, true);
        mkdir($root . '/private/collage/layouts/landscape', 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $this->assertTrue(Collage::usesEditorLayout('collage.json', 'landscape'));
            file_put_contents($root . '/private/collage.json', '{"layout":[[0,0,100,100]]}');
            file_put_contents($root . '/private/collage/layouts/landscape/collage.json', 'invalid');
            file_put_contents($root . '/private/collage/layouts/portrait/collage.json', '{"layout":[[0,0,100,100]]}');

            $this->assertTrue(Collage::usesEditorLayout('collage.json', 'landscape'));
            $this->assertTrue(Collage::usesEditorLayout('collage', 'landscape'));
            $this->assertFalse(Collage::usesEditorLayout('collage.json', 'portrait'));
            $this->assertFalse(Collage::usesEditorLayout('other-layout', 'landscape'));
        } finally {
            Collage::reset();
            PathUtility::$rootPathCache = $previousRoot;
            (new Filesystem())->remove($root);
        }
    }

    public function testPreviewRendersBothCopiesAndLeavesSourceFilesUntouched(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $root = (realpath($temp) ?: $temp) . '/photobooth-preview-' . bin2hex(random_bytes(6));
        mkdir($root . '/private/collage/layouts', 0700, true);
        mkdir($root . '/private/fonts', 0700);
        copy(__DIR__ . '/../../resources/fonts/GreatVibes-Regular.ttf', $root . '/private/fonts/GreatVibes-Regular.ttf');
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $photo = imagecreatetruecolor(60, 40);
            imagefilledrectangle($photo, 0, 0, 29, 39, 0xff0000);
            imagefilledrectangle($photo, 30, 0, 59, 39, 0x0000ff);
            imagepng($photo, $root . '/source.png');
            imagefilledrectangle($photo, 0, 0, 59, 39, 0x00ff00);
            imagepng($photo, $root . '/placeholder.png');
            $sourceHash = hash_file('sha256', $root . '/source.png');
            $placeholderHash = hash_file('sha256', $root . '/placeholder.png');
            file_put_contents($root . '/private/collage/layouts/2x-preview.json', json_encode([
                'width' => 120,
                'height' => 80,
                'layout' => [[0, 0, 60, 40, 0], [0, 40, 60, 40, 0], [60, 0, 60, 40, 0], [60, 40, 60, 40, 0]],
            ], JSON_THROW_ON_ERROR));

            $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
            $config['collage']['layout'] = '2x-preview';
            $config['collage']['orientation'] = 'landscape';
            $config['collage']['limit'] = 1;
            $config['collage']['placeholder'] = 'enabled';
            $config['collage']['placeholderposition'] = 2;
            $config['collage']['placeholderpath'] = 'placeholder.png';
            $config['picture']['flip'] = 'flip-horizontal';
            $config['textoncollage']['line1'] = '';
            $config['textoncollage']['line2'] = '';
            $config['textoncollage']['line3'] = '';
            $collage = CollageConfigFactory::fromConfig($config);
            $collage->textOnCollageEnabled = 'enabled';

            $rendered = Collage::renderCollagePreview($config, [$root . '/source.png'], null, $collage);
            $this->assertIsArray($rendered);
            [$image, $textLayer] = $rendered;
            $this->assertSame([120, 80], [imagesx($image), imagesy($image)]);
            $this->assertInstanceOf(\GdImage::class, $textLayer);
            $this->assertSame([120, 80], [imagesx($textLayer), imagesy($textLayer)]);
            $this->assertSame(0x0000ff, imagecolorat($image, 10, 10));
            $this->assertSame(0x0000ff, imagecolorat($image, 70, 10));
            $this->assertSame(0x00ff00, imagecolorat($image, 10, 50));
            $this->assertSame(0x00ff00, imagecolorat($image, 70, 50));
            $this->assertSame(['.', '..', 'placeholder.png', 'private', 'source.png'], scandir($root));
            $this->assertSame($sourceHash, hash_file('sha256', $root . '/source.png'));
            $this->assertSame($placeholderHash, hash_file('sha256', $root . '/placeholder.png'));

            // Hooks can return original sources that already have a sibling edit file.
            file_put_contents($root . '/source-edit.jpg', 'existing edit');
            $collage->textOnCollageLine1 = 'Test';
            $collage->textOnCollageFont = 'GreatVibes-Regular.ttf';
            $collage->textOnCollageFontColor = '#123456';
            $collage->textOnCollageFontSize = 14;
            $collage->textOnCollageLocationX = 12;
            $collage->textOnCollageLocationY = 30;
            $rendered = Collage::renderCollagePreview($config, [$root . '/source.png'], ImageFilterEnum::NEGATE, $collage);
            $this->assertIsArray($rendered);
            [$baseImage] = $rendered;
            $rendered = Collage::renderCollagePreview($config, [$root . '/source.png'], ImageFilterEnum::NEGATE, $collage, compositeText: true);
            $this->assertIsArray($rendered);
            [$image, $textLayer] = $rendered;
            $this->assertNull($textLayer);
            $this->assertSame(0xffff00, imagecolorat($image, 10, 10));
            foreach ([0, 60] as $offset) {
                $captionPixels = 0;
                for ($y = 0; $y < 40; $y++) {
                    for ($x = $offset; $x < $offset + 55; $x++) {
                        $captionPixels += (int) (imagecolorat($image, $x, $y) !== imagecolorat($baseImage, $x, $y));
                    }
                }
                $this->assertGreaterThan(0, $captionPixels, 'Caption at x=' . $offset);
            }
            $this->assertSame(['.', '..', 'placeholder.png', 'private', 'source-edit.jpg', 'source.png'], scandir($root));
            $this->assertSame('existing edit', file_get_contents($root . '/source-edit.jpg'));
            $this->assertSame($sourceHash, hash_file('sha256', $root . '/source.png'));
            $this->assertSame($placeholderHash, hash_file('sha256', $root . '/placeholder.png'));

            $fullConfig = clone $collage;
            $textConfig = clone $collage;
            $fullPreview = Collage::renderCollagePreview($config, [$root . '/source.png'], ImageFilterEnum::NEGATE, $fullConfig, 'xy');
            $this->assertIsArray($fullPreview);
            $fullText = $fullPreview[1];
            $textOnly = Collage::renderCollageTextPreview($config, $textConfig, 'xy');
            $this->assertInstanceOf(\GdImage::class, $fullText);
            $this->assertInstanceOf(\GdImage::class, $textOnly);
            $this->assertSame([120, 80], [imagesx($textOnly), imagesy($textOnly)]);
            $this->assertSame($fullConfig->textOnCollageLocationX, $textConfig->textOnCollageLocationX);
            $this->assertSame($fullConfig->textOnCollageLocationY, $textConfig->textOnCollageLocationY);

            $differentPixels = 0;
            for ($y = 0; $y < 80; $y++) {
                for ($x = 0; $x < 120; $x++) {
                    $differentPixels += (int) (imagecolorat($fullText, $x, $y) !== imagecolorat($textOnly, $x, $y));
                }
            }
            $this->assertSame(0, $differentPixels);
        } finally {
            Collage::reset();
            PathUtility::$rootPathCache = $previousRoot;
            $filesystem = new Filesystem();
            $fontPath = $root . '/private/fonts/GreatVibes-Regular.ttf';
            $normalizedFontPath = PathUtility::fixFilePath($fontPath);
            $lockedAncestors = array_map(
                static fn (string $path): string => PathUtility::fixFilePath($path),
                [dirname($fontPath), dirname($fontPath, 2), $root]
            );
            if (is_dir($root)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );
                foreach ($iterator as $item) {
                    $itemPath = $item->getPathname();
                    $normalizedItemPath = PathUtility::fixFilePath($itemPath);
                    try {
                        $filesystem->remove($itemPath);
                    } catch (IOException $exception) {
                        $isLockedFont = $normalizedItemPath === $normalizedFontPath;
                        $isLockedAncestor = in_array($normalizedItemPath, $lockedAncestors, true) && is_file($fontPath);
                        if (PHP_OS_FAMILY !== 'Windows' || (!$isLockedFont && !$isLockedAncestor)) {
                            throw $exception;
                        }
                    }
                }
                try {
                    $filesystem->remove($root);
                } catch (IOException $exception) {
                    if (PHP_OS_FAMILY !== 'Windows' || !is_file($fontPath)) {
                        throw $exception;
                    }
                }
            }
        }
    }
}
