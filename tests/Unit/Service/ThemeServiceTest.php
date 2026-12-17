<?php

use Photobooth\Collage;
use Photobooth\Service\ThemeService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class ThemeServiceTest extends TestCase
{
    public function testThemeTransfersCollageLayoutsAndTheirAssets(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-theme-' . bin2hex(random_bytes(8));
        $source = $root . '/source/';
        $target = $root . '/target/';
        $filesystem = new Filesystem();
        $primaryLayout = 'private/collage/layouts/landscape/disco-2+2.json';
        $alternateLayout = 'private/collage/layouts/alt.json';
        $font = 'private/themes/disco/assets/caption.ttf';
        $frame = 'private/images/frame.png';
        $layoutFrame = 'private/images/disco-2+2_frame.png';
        $archive = null;

        try {
            $filesystem->dumpFile($source . $primaryLayout, '{"width":1800,"height":1200,"frame":"","text_font":"' . $font . '"}');
            $filesystem->dumpFile($source . $alternateLayout, '{"width":1600,"height":1200}');
            $filesystem->dumpFile($source . $font, 'font fixture');
            $filesystem->dumpFile($source . $frame, 'base frame');
            $filesystem->dumpFile($source . $layoutFrame, 'layout frame');
            $filesystem->dumpFile($source . 'private/collage/layouts/unused.json', '{}');
            $filesystem->mkdir($target);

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
}
