<?php

use Photobooth\Collage;
use Photobooth\Service\ThemeService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ThemeServiceTest extends TestCase
{
    public function testThemeCaptionPositionsOnlyOverrideTheLayoutsInTheTheme(): void
    {
        $local = [
            'landscape:main' => ['locationx' => 10, 'locationy' => 20],
            'landscape:extra' => ['locationx' => 30, 'locationy' => 40],
            'portrait:main' => ['locationx' => 50, 'locationy' => 60],
        ];
        $theme = ['collage' => ['layout' => 'main']];
        $this->assertSame($local, ThemeService::mergeCollageTextPositions($local, $theme));

        $theme['textoncollage']['layout_text_positions'] = [];
        $this->assertSame([
            'landscape:extra' => ['locationx' => 30, 'locationy' => 40],
            'portrait:main' => ['locationx' => 50, 'locationy' => 60],
        ], ThemeService::mergeCollageTextPositions($local, $theme));

        $theme['textoncollage']['layout_text_positions']['landscape:main'] = ['locationx' => 70, 'locationy' => 80];
        $this->assertSame([
            'landscape:main' => ['locationx' => 70, 'locationy' => 80],
            'landscape:extra' => ['locationx' => 30, 'locationy' => 40],
            'portrait:main' => ['locationx' => 50, 'locationy' => 60],
        ], ThemeService::mergeCollageTextPositions($local, $theme));
    }

    public function testThemeWithoutRelativePhotoPositionKeepsTheLocalPosition(): void
    {
        $relative = ['x' => 20, 'y' => 50, 'width' => 200, 'height' => 100, 'scale_with_image' => true];
        $current = ['locationx' => 20, 'locationy' => 50, 'relative_position' => $relative];
        $target = ['locationx' => 20, 'locationy' => 50];

        $this->assertSame($relative, ThemeService::getRelativePictureTextPosition($current, $target, ['textonpicture' => $target]));
        $this->assertSame([], ThemeService::getRelativePictureTextPosition($current, $target, [
            'textonpicture' => $target + ['relative_position' => []],
        ]));
    }

    public function testThemeTransfersCollageLayoutsAndTheirAssets(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-theme-' . bin2hex(random_bytes(8));
        $source = $root . '/source/';
        $target = $root . '/target/';
        $filesystem = new Filesystem();
        $primaryLayout = 'private/collage/layouts/landscape/disco-2+2.json';
        $alternateLayout = 'private/collage/alt.json';
        $invalidOverride = 'private/collage/layouts/alt.json';
        $font = 'private/themes/disco/assets/caption.ttf';
        $frame = 'private/images/frame.png';
        $layoutFrame = 'private/images/disco-2+2_frame.png';
        $archive = null;

        try {
            $filesystem->dumpFile($source . $primaryLayout, '{"width":1800,"height":1200,"frame":"","text_font":"' . $font . '"}');
            $filesystem->dumpFile($source . $alternateLayout, '{"width":1600,"height":1200}');
            $filesystem->dumpFile($source . $invalidOverride, '{');
            $filesystem->dumpFile($source . $font, 'font fixture');
            $filesystem->dumpFile($source . $frame, 'base frame');
            $filesystem->dumpFile($source . $layoutFrame, 'layout frame');
            $filesystem->dumpFile($source . 'private/collage/layouts/unused.json', '{}');
            $filesystem->dumpFile($target . $invalidOverride, '{');

            PathUtility::$rootPathCache = realpath($source) . DIRECTORY_SEPARATOR;
            $service = new ThemeService();
            $positions = ['landscape:disco-2%2B2' => ['locationx' => 140, 'locationy' => 910, 'font_size' => 135]];
            $service->save('disco', [
                'collage' => ['layout' => 'disco-2+2', 'orientation' => 'landscape', 'layouts_enabled' => ['alt'], 'frame' => $frame],
                'textoncollage' => ['layout_text_positions' => $positions],
            ]);
            $export = $service->exportTheme('disco');
            $archive = $export['file'] ?? null;
            $this->assertTrue($export['success']);
            $this->assertNotNull($archive);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($archive));
            $this->assertSame('font fixture', $zip->getFromName($font));
            $this->assertSame('layout frame', $zip->getFromName($layoutFrame));
            $this->assertFalse($zip->getFromName('private/collage/layouts/unused.json'));
            $zip->close();

            PathUtility::$rootPathCache = realpath($target) . DIRECTORY_SEPARATOR;
            $service = new ThemeService();
            $import = $service->importTheme($archive, 'renamed');
            $this->assertTrue($import['success']);
            $this->assertSame($positions, $service->get('renamed')['textoncollage']['layout_text_positions'] ?? null);
            $this->assertSame(realpath($target . $primaryLayout), Collage::getCollageConfigPath('disco-2+2', 'landscape'));
            $this->assertJsonStringEqualsJsonFile($target . $alternateLayout, '{"width":1600,"height":1200}');
            $this->assertSame('{', file_get_contents($target . $invalidOverride));
            $this->assertSame(['width' => 1600, 'height' => 1200], Collage::readLayout('alt', 'landscape')[1]);
            $this->assertJsonStringEqualsJsonFile(
                $target . $primaryLayout,
                '{"width":1800,"height":1200,"frame":"","text_font":"private/themes/renamed/assets/caption.ttf"}'
            );
            $this->assertSame('font fixture', file_get_contents($target . 'private/themes/renamed/assets/caption.ttf'));

            $shadowingLayout = $target . 'private/collage/layouts/landscape/alt.json';
            $filesystem->dumpFile($shadowingLayout, '{"width":600,"height":400}');
            $conflict = $service->importTheme($archive, 'conflict');
            $this->assertFalse($conflict['success']);
            $this->assertStringContainsString('takes precedence', $conflict['message'] ?? '');
            $this->assertNull($service->get('conflict'));
            $filesystem->remove($shadowingLayout);

            $this->assertTrue($zip->open($archive));
            $this->assertTrue($zip->addFromString($frame, 'replacement frame'));
            $this->assertTrue($zip->addFromString($alternateLayout, '{'));
            $this->assertTrue($zip->close());
            $invalid = $service->importTheme($archive, 'invalid');
            $this->assertFalse($invalid['success']);
            $this->assertStringContainsString('Invalid collage layout JSON', $invalid['message'] ?? '');
            $this->assertSame('base frame', file_get_contents($target . $frame));
            $this->assertNull($service->get('invalid'));
        } finally {
            Collage::reset();
            PathUtility::$rootPathCache = $oldRoot;
            $filesystem->remove($root);
            if ($archive !== null) {
                $filesystem->remove($archive);
            }
        }
    }

    public function testThemeTransfersALayoutUnderItsSymlinkName(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-theme-' . bin2hex(random_bytes(8));
        $filesystem = new Filesystem();
        $layouts = 'private/collage/layouts/';
        $archive = null;

        try {
            $filesystem->dumpFile($root . '/source/' . $layouts . 'original.json', '{"layout":[{"x":0,"y":0}]}');
            if (!@symlink('original.json', $root . '/source/' . $layouts . 'alias.json')) {
                $this->markTestSkipped('Creating a symbolic link is unavailable.');
            }
            PathUtility::$rootPathCache = realpath($root . '/source') . DIRECTORY_SEPARATOR;
            $service = new ThemeService();
            $service->save('linked', ['collage' => ['layout' => 'alias']]);
            $export = $service->exportTheme('linked');
            $archive = $export['file'] ?? null;
            $this->assertTrue($export['success']);
            $this->assertNotNull($archive);

            $filesystem->mkdir($root . '/target');
            PathUtility::$rootPathCache = realpath($root . '/target') . DIRECTORY_SEPARATOR;
            $service = new ThemeService();
            $import = $service->importTheme($archive);
            $this->assertTrue($import['success']);
            $this->assertSame(['layout' => [['x' => 0, 'y' => 0]]], Collage::readLayout('alias', 'landscape')[1]);
        } finally {
            Collage::reset();
            PathUtility::$rootPathCache = $oldRoot;
            $filesystem->remove($root);
            if ($archive !== null) {
                $filesystem->remove($archive);
            }
        }
    }
}
