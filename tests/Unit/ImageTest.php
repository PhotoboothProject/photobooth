<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Image;
use PHPUnit\Framework\TestCase;

final class ImageTest extends TestCase
{
    public function testPhotoFrameSwitchParsesBothStates(): void
    {
        require_once __DIR__ . '/../../lib/test-text-position.php';

        $previousPost = $_POST;
        $frame = [
            'frame_left_percentage' => 5,
            'frame_right_percentage' => 5,
            'frame_top_percentage' => 5,
            'frame_bottom_percentage' => 15,
        ];
        try {
            $_POST = ['picture' => $frame];
            $this->assertSame($frame, readTestPictureFrameSettings($frame));
            foreach (['true', 'false'] as $state) {
                $_POST['picture']['extend_by_frame'] = $state;
                $this->assertSame(['extend_by_frame' => $state === 'true'] + $frame, readTestPictureFrameSettings($frame));
            }
        } finally {
            $_POST = $previousPost;
        }
    }

    public function testPhotoPreviewAndCaptureUseTheSameVisibleTextAfterFilterAndFrame(): void
    {
        require_once __DIR__ . '/../../lib/test-text-position.php';

        $image = imagecreatetruecolor(1000, 700);
        $renderer = new Image();
        $renderer->framePath = 'resources/img/frames/frame.png';
        $renderer->frameExtend = true;
        $renderer->frameExtendLeft = $renderer->frameExtendRight = 10;
        $stored = ['locationx' => 500, 'locationy' => 82, 'font_size' => 80, 'linespace' => 40, 'rotation' => 12];

        foreach ([[0, 1250, 625, 103, 100, 50], [600, 750, 375, 62, 60, 30]] as [$processSize, $framedWidth, $x, $y, $fontSize, $lineSpacing]) {
            [$resized, $originalWidth] = $renderer->resizeForPhotoEffects($image, ImageFilterEnum::NEGATE, false, $processSize);
            $framed = $renderer->applyFrame($resized);
            $this->assertInstanceOf(\GdImage::class, $framed);
            $this->assertSame($framedWidth, imagesx($framed));
            $this->assertSame(1000, $originalWidth);
            $scale = $framedWidth / $originalWidth;
            $pixels = Image::scalePhotoTextSettings($stored, $scale);
            $this->assertSame([$x, $y, $fontSize, $lineSpacing], [$pixels['locationx'], $pixels['locationy'], $pixels['font_size'], $pixels['linespace']]);
            $this->assertSame(12, $pixels['rotation']);
        }

        $this->assertSame([$image, null], $renderer->resizeForPhotoEffects($image, ImageFilterEnum::PLAIN, false, 600));
        [$resized, $originalWidth] = $renderer->resizeForPhotoEffects($image, ImageFilterEnum::PLAIN, true, 600);
        $this->assertSame([600, 1000], [imagesx($resized), $originalWidth]);
    }

    public function testLegacyPhotoTextKeepsItsConfiguredCoordinatesWithoutAReferenceImage(): void
    {
        $image = imagecreatetruecolor(1920, 1280);
        $text = ['locationx' => 705, 'locationy' => 1475, 'font_size' => 80, 'linespace' => 90];

        $this->assertSame($text, Image::scalePhotoTextSettings($text, 1.0, $image));
        $this->assertSame(
            ['locationx' => 353, 'locationy' => 738, 'font_size' => 40, 'linespace' => 45],
            Image::scalePhotoTextSettings($text, 0.5, $image)
        );
    }

    public function testSavedFontUsesTheOutputDimensionsRegardlessOfSourceWidth(): void
    {
        $text = [
            'locationx' => 500,
            'locationy' => 400,
            'font_size' => 60,
            'linespace' => 30,
            'relative_position' => ['x' => 375, 'y' => 300, 'width' => 750, 'height' => 600, 'scale_with_image' => true],
        ];
        $image = imagecreatetruecolor(750, 600);

        $preview = Image::scalePhotoTextSettings($text, 750 / 1000, $image);
        $capture = Image::scalePhotoTextSettings($text, 750 / 2000, $image);
        $this->assertSame($preview, $capture);
        $this->assertSame([375, 300, 60, 30], [$capture['locationx'], $capture['locationy'], $capture['font_size'], $capture['linespace']]);

        $smaller = Image::scalePhotoTextSettings($text, 1.0, imagecreatetruecolor(750, 300));
        $this->assertSame([375, 150, 30, 15], [$smaller['locationx'], $smaller['locationy'], $smaller['font_size'], $smaller['linespace']]);
    }

    public function testPhotoTextStaysCenteredOrInsideTheCornerWhenImageWidthChanges(): void
    {
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontSize = 80;
        $renderer->fontLocationX = 0;
        $renderer->fontLocationY = 0;
        $renderer->textLine1 = 'Photo';
        $probe = imagecreatetruecolor(1, 1);
        $bounds = [];
        $renderer->applyText($probe, $bounds);
        $bounds = $this->assertTextBounds($bounds);
        $geometry = $renderer->getPhotoTextGeometry($bounds);

        $smallerImage = imagecreatetruecolor(800, 640);
        foreach ([
            [600 - $geometry['offset_x'], 400 - $geometry['offset_y'], 400, 320, false],
            [1192 - $bounds[2], 792 - $bounds[3], 794, 634, true],
        ] as [$x, $y, $expectedX, $expectedY, $corner]) {
            $position = ['x' => (int) round($x), 'y' => (int) round($y), 'width' => 1200, 'height' => 800] + $geometry;
            $renderer->placePhotoText($smallerImage, $position);
            $actual = [];
            $renderer->applyText($smallerImage, $actual);
            $actual = $this->assertTextBounds($actual);
            $this->assertEqualsWithDelta($expectedX, $corner ? $actual[2] : ($actual[0] + $actual[2]) / 2, 1);
            $this->assertEqualsWithDelta($expectedY, $corner ? $actual[3] : ($actual[1] + $actual[3]) / 2, 1);
        }
    }

    public function testPhotoPreviewEncodesJpegAndPngInMemory(): void
    {
        require_once __DIR__ . '/../../lib/test-text-position.php';

        $image = imagecreatetruecolor(64, 32);
        $layer = Image::createTextLayer($image);
        foreach ([[$image, 90, 'jpeg', IMAGETYPE_JPEG], [$layer, null, 'png', IMAGETYPE_PNG]] as [$resource, $quality, $format, $type]) {
            $url = encodeTestPreviewImage($resource, $quality);
            $prefix = 'data:image/' . $format . ';base64,';
            $this->assertStringStartsWith($prefix, $url);
            $bytes = base64_decode(substr($url, strlen($prefix)), true);
            $this->assertIsString($bytes);
            $dimensions = getimagesizefromstring($bytes);
            $this->assertIsArray($dimensions);
            $this->assertSame([64, 32, $type], array_slice($dimensions, 0, 3));
        }
    }

    public function testTextLayerMatchesTheImageSizeAndKeepsUndrawnPixelsTransparent(): void
    {
        $image = imagecreatetruecolor(64, 32);
        $layer = Image::createTextLayer($image);
        $this->assertSame([64, 32], [imagesx($layer), imagesy($layer)]);

        imagesetpixel($layer, 10, 10, 0xffffff);
        ob_start();
        imagepng($layer);
        $png = imagecreatefromstring((string) ob_get_clean());

        $this->assertInstanceOf(\GdImage::class, $png);
        $this->assertSame(127, imagecolorat($png, 0, 0) >> 24);
        $this->assertSame(0xffffff, imagecolorat($png, 10, 10));
        $this->assertSame(0, imagecolorat($image, 10, 10));
    }

    public function testTextBoundsTranslateEvenWhenTheTextIsOutsideTheImage(): void
    {
        $image = imagecreatetruecolor(200, 160);
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontRotation = 22;
        $renderer->fontSize = 28;
        $renderer->textLine1 = 'Photo';
        $renderer->textLine2 = 'Test';
        $renderer->textLineSpacing = 32;
        $renderer->fontLocationX = 20;
        $renderer->fontLocationY = 70;

        $inside = [];
        $renderer->applyText($image, $inside);
        $inside = $this->assertTextBounds($inside);

        $renderer->fontLocationX -= 300;
        $renderer->fontLocationY += 200;
        $outside = [];
        $renderer->applyText($image, $outside);
        $outside = $this->assertTextBounds($outside);
        foreach ([-300, 200, -300, 200] as $axis => $translation) {
            $this->assertEqualsWithDelta($inside[$axis] + $translation, $outside[$axis], 1);
        }
    }

    public function testTextZoneRotatesBothLinesAroundTheZoneCenter(): void
    {
        $image = imagecreatetruecolor(320, 240);
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontSize = 24;
        $renderer->textLine1 = 'Photo';
        $renderer->textLine2 = 'Test';
        $renderer->textLineSpacing = 32;
        $renderer->textZoneMode = true;
        $renderer->textZoneX = 60;
        $renderer->textZoneY = 40;
        $renderer->textZoneW = 240;
        $renderer->textZoneH = 120;

        $unrotated = [];
        $renderer->applyText($image, $unrotated);
        $unrotated = $this->assertTextBounds($unrotated);
        [$left, $top, $right, $bottom] = $unrotated;
        $renderer->textZoneRotation = 90;
        $rotated = [];
        $renderer->applyText($image, $rotated);
        $rotated = $this->assertTextBounds($rotated);

        $centerX = 180;
        $centerY = 100;
        $expected = [
            $centerX + $top - $centerY,
            $centerY - $right + $centerX,
            $centerX + $bottom - $centerY,
            $centerY - $left + $centerX,
        ];
        foreach ($expected as $axis => $coordinate) {
            $this->assertEqualsWithDelta($coordinate, $rotated[$axis], 2);
        }
    }

    public function testCenteringUsesTheCurrentImageAndIncludesTheRepeatedCaption(): void
    {
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontSize = 24;
        $renderer->textLine1 = 'Photo';
        foreach ([[200, 160, 0], [300, 200, 150]] as [$width, $height, $repeatX]) {
            $image = imagecreatetruecolor($width, $height);
            $renderer->fontLocationX = -200;
            $renderer->fontLocationY = 300;
            $layer = $renderer->renderTextLayer($image, 'xy', $repeatX);

            $bounds = [];
            $renderer->applyText($layer, $bounds);
            $bounds = $this->assertTextBounds($bounds);
            $this->assertEqualsWithDelta($width, $bounds[0] + $bounds[2] + $repeatX, 2);
            $this->assertEqualsWithDelta($height, $bounds[1] + $bounds[3], 2);
        }
    }

    public function testTopAndBottomPresetsCenterTextInsideThePrintMargins(): void
    {
        $image = imagecreatetruecolor(300, 240);
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontSize = 24;
        $renderer->textLine1 = 'Photo';
        $repeatY = 120;
        $margin = (int) ceil(240 * Image::PRINT_GUIDE_VERTICAL_BLEED) + 1;

        foreach (['top', 'bottom'] as $preset) {
            $layer = $renderer->renderTextLayer($image, $preset, repeatY: $repeatY);
            $bounds = [];
            $renderer->applyText($layer, $bounds);
            $bounds = $this->assertTextBounds($bounds);
            $this->assertEqualsWithDelta(300, $bounds[0] + $bounds[2], 2);
            $distanceFromEdge = $preset === 'top' ? $bounds[1] : 240 - $bounds[3] - $repeatY;
            $this->assertEqualsWithDelta($margin, $distanceFromEdge, 1);
        }
    }

    public function testSetPhotoTextOptionsMapsAllTextFields(): void
    {
        $renderer = new Image();
        $renderer->setPhotoTextOptions([
            'font_size' => 72,
            'linespace' => 88,
            'locationx' => 120,
            'locationy' => 240,
            'rotation' => -15,
            'font_color' => '#123456',
            'font' => 'resources/fonts/GreatVibes-Regular.ttf',
            'line1' => 'Line 1',
            'line2' => 'Line 2',
            'line3' => 'Line 3',
        ]);

        self::assertSame(72, $renderer->fontSize);
        self::assertSame(88, $renderer->textLineSpacing);
        self::assertSame(120, $renderer->fontLocationX);
        self::assertSame(240, $renderer->fontLocationY);
        self::assertSame(-15, $renderer->fontRotation);
        self::assertSame('#123456', $renderer->fontColor);
        self::assertSame('resources/fonts/GreatVibes-Regular.ttf', $renderer->fontPath);
        self::assertSame('Line 1', $renderer->textLine1);
        self::assertSame('Line 2', $renderer->textLine2);
        self::assertSame('Line 3', $renderer->textLine3);
    }

    /** @return array{int, int, int, int} */
    private function assertTextBounds(?array $bounds): array
    {
        self::assertNotNull($bounds);
        self::assertCount(4, $bounds);
        foreach ([0, 1, 2, 3] as $index) {
            self::assertArrayHasKey($index, $bounds);
            self::assertIsInt($bounds[$index]);
        }

        return [$bounds[0], $bounds[1], $bounds[2], $bounds[3]];
    }
}
