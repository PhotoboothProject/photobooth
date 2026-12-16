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
            $limits = getTestPhotoTextLimits($scale);
            $this->assertSame($stored, unscaleTestPhotoText($pixels, $stored, $scale, $limits));

            $pixels['locationx'] = $scale > 1 ? 650 : 390;
            $this->assertSame(520, unscaleTestPhotoText($pixels, $stored, $scale, $limits)['locationx']);
        }

        $this->assertSame([$image, null], $renderer->resizeForPhotoEffects($image, ImageFilterEnum::PLAIN, false, 600));
        [$resized, $originalWidth] = $renderer->resizeForPhotoEffects($image, ImageFilterEnum::PLAIN, true, 600);
        $this->assertSame([600, 1000], [imagesx($resized), $originalWidth]);
    }

    public function testPhotoTextStaysAtItsRelativePositionWhenTheFrameChanges(): void
    {
        require_once __DIR__ . '/../../lib/test-text-position.php';

        $text = ['locationx' => 705, 'locationy' => 1475, 'font_size' => 80, 'linespace' => 90];
        $picture = [
            'take_frame' => true,
            'extend_by_frame' => false,
            'frame_left_percentage' => 5,
            'frame_right_percentage' => 5,
            'frame_top_percentage' => 5,
            'frame_bottom_percentage' => 15,
        ];
        $recovered = recoverTestPhotoTextPosition($text, $picture, 1920, 1280, false);
        $this->assertSame([705, 1180], [$recovered['locationx'], $recovered['locationy']]);
        $this->assertSame($text, recoverTestPhotoTextPosition($text, $picture, 1920, 1500, false));

        $resized = resizeTestPhotoTextPosition($text, 1920, 1280, 2133, 1600);
        $this->assertSame([635, 1180], [$resized['locationx'], $resized['locationy']]);
        $text['relative_position'] = ['x' => 705, 'y' => 1475, 'width' => 2133, 'height' => 1600];
        $image = imagecreatetruecolor(960, 640);
        $projected = Image::scalePhotoTextSettings($text, 0.5, $image);
        $this->assertSame([317, 590, 40, 45], [$projected['locationx'], $projected['locationy'], $projected['font_size'], $projected['linespace']]);
        $this->assertSame($projected, recoverTestPhotoTextPosition($projected, $picture, 960, 640, true));
    }

    public function testPhotoTextKeepsItsVisualCenterAndCornerPlacementWhenResized(): void
    {
        $renderer = new Image();
        $renderer->fontPath = 'resources/fonts/GreatVibes-Regular.ttf';
        $renderer->fontSize = 80;
        $renderer->textLine1 = 'Photo';
        [$offsetX, $offsetY] = $renderer->getPhotoTextCenterOffset();
        $this->assertGreaterThan(0, $offsetX);

        $smallerImage = imagecreatetruecolor(800, 640);
        foreach ([[600, 400, 400, 320], [1080, 720, 720, 576]] as [$oldX, $oldY, $newX, $newY]) {
            $position = [
                'x' => $oldX - $offsetX,
                'y' => $oldY - $offsetY,
                'offset_x' => $offsetX,
                'offset_y' => $offsetY,
                'width' => 1200,
                'height' => 800,
            ];
            $renderer->placePhotoTextCenter($smallerImage, $position);
            $bounds = [];
            $renderer->applyText($smallerImage, $bounds);
            $this->assertCount(4, $bounds);
            $this->assertEqualsWithDelta($newX, ($bounds[0] + $bounds[2]) / 2, 1);
            $this->assertEqualsWithDelta($newY, ($bounds[1] + $bounds[3]) / 2, 1);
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
