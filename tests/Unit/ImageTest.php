<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Image;
use PHPUnit\Framework\TestCase;

final class ImageTest extends TestCase
{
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
        $this->assertCount(4, $inside);

        $renderer->fontLocationX -= 300;
        $renderer->fontLocationY += 200;
        $outside = [];
        $renderer->applyText($image, $outside);
        $this->assertCount(4, $outside);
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
        $this->assertCount(4, $unrotated);
        [$left, $top, $right, $bottom] = $unrotated;
        $renderer->textZoneRotation = 90;
        $rotated = [];
        $renderer->applyText($image, $rotated);
        $this->assertCount(4, $rotated);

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
            $this->assertCount(4, $bounds);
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

            $this->assertCount(4, $bounds);
            $this->assertEqualsWithDelta(300, $bounds[0] + $bounds[2], 2);
            $distanceFromEdge = $preset === 'top' ? $bounds[1] : 240 - $bounds[3] - $repeatY;
            $this->assertEqualsWithDelta($margin, $distanceFromEdge, 1);
        }
    }
}
