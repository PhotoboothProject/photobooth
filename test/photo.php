<?php

require_once __DIR__ . '/../admin/admin_boot.php';
require_once __DIR__ . '/../lib/test-text-position.php';

use Photobooth\Image;
use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Processor\ImageProcessor;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$languageService = LanguageService::getInstance();
$errorMessage = '';
$processor = null;
$database = null;
$positionPage = $positionTarget = 'photo';
$positionEditable = true;
try {
    $submittedText = readTestTextSettings($positionTarget);
    $submittedFrame = $submittedText !== null ? readTestPictureFrameSettings($config['picture']) : [];
    $vars['fileName'] = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
    $vars['style'] = 'photo';
    $vars['imageFilter'] = $config['filters']['defaults'];
    $vars['isCollage'] = false;
    $vars['editSingleCollage'] = false;
    $vars['isChroma'] = false;
    $vars['srcImages'] = [];
    $vars['srcImages'][] = $vars['fileName'];
    $vars['singleImageFile'] = $vars['fileName'];
    $vars['tmpFile'] = FolderEnum::TEST->absolute() . DIRECTORY_SEPARATOR . $vars['fileName'];
    $vars['resultFile'] = $vars['tmpFile'];

    $imageHandler = new Image();
    $imageHandler->debugLevel = $config['dev']['loglevel'];
    $imageHandler->imageModified = false;

    $demoImages = ImageUtility::getDemoImages();
    $demoImages = array_combine(array_map('basename', $demoImages), $demoImages);
    $lastDemoImage = $_SESSION['testPhotoDemoImage'] ?? '';
    $demoImage = $submittedText !== null ? ($_POST['demo_image'] ?? '') : '';
    if (($_SESSION['testTextPositionSaved'] ?? null) === $positionPage && $submittedText === null) {
        $demoImage = $lastDemoImage;
    }
    if (!is_string($demoImage) || !isset($demoImages[$demoImage])) {
        $choices = $demoImages;
        if (count($choices) > 1) {
            unset($choices[$lastDemoImage]);
        }
        $demoImage = (string) array_rand($choices);
    }

    $imageResource = $imageHandler->createFromImage($demoImages[$demoImage]);
    if (!$imageResource) {
        throw new \Exception('Error creating image resource.');
    }
    if (class_exists('Photobooth\Processor\ImageProcessor')) {
        $processor = new ImageProcessor($imageHandler, $logger, $database, $vars, $config);
        if (method_exists($processor, 'preImageProcessing')) {
            [$imageHandler, $vars, $config, $imageResource] = $processor->preImageProcessing($imageHandler, $vars, $config, $imageResource);
        }
    }
    $imageHandler->framePath = PathUtility::getPublicPath($config['picture']['frame']);
    [$imageResource, $originalWidth] = $imageHandler->resizeForPhotoEffects($imageResource, $vars['imageFilter'], $config['rembg']['enabled'], (int) ($config['filters']['process_size'] ?? 0));

    // apply filter
    if ($vars['imageFilter'] !== null && $vars['imageFilter'] !== ImageFilterEnum::PLAIN) {
        try {
            ImageUtility::applyFilter($vars['imageFilter'], $imageResource);
            $imageHandler->imageModified = true;
        } catch (\Exception $e) {
            throw new \Exception('Error applying image filter.');
        }
    }

    if ($config['picture']['flip'] !== 'off') {
        try {
            if ($config['picture']['flip'] === 'flip-horizontal') {
                imageflip($imageResource, IMG_FLIP_HORIZONTAL);
            } elseif ($config['picture']['flip'] === 'flip-vertical') {
                imageflip($imageResource, IMG_FLIP_VERTICAL);
            } elseif ($config['picture']['flip'] === 'flip-both') {
                imageflip($imageResource, IMG_FLIP_BOTH);
            }
            $imageHandler->imageModified = true;
        } catch (\Exception $e) {
            throw new \Exception('Error flipping image.');
        }
    }

    if ((int)$config['picture']['rotation'] !== 0) {
        $imageResource = $imageHandler->rotateResizeImage(
            image: $imageResource,
            degrees: (int)$config['picture']['rotation'],
        );
        if (!$imageResource) {
            throw new \Exception('Error resizing resource.');
        }
    }

    if ($config['picture']['polaroid_effect']) {
        $imageHandler->polaroidRotation = $config['picture']['polaroid_rotation'];
        $imageResource = $imageHandler->effectPolaroid($imageResource);
        if (!$imageResource) {
            throw new \Exception('Error applying polaroid effect.');
        }
    }

    $picture = array_replace($config['picture'], $submittedFrame);
    if ($picture['take_frame']) {
        $imageHandler->frameExtend = $picture['extend_by_frame'];
        if ($picture['extend_by_frame']) {
            $imageHandler->frameExtendLeft = $picture['frame_left_percentage'];
            $imageHandler->frameExtendRight = $picture['frame_right_percentage'];
            $imageHandler->frameExtendBottom = $picture['frame_bottom_percentage'];
            $imageHandler->frameExtendTop = $picture['frame_top_percentage'];
        }
        $imageResource = $imageHandler->applyFrame($imageResource);
        if (!$imageResource) {
            throw new \Exception('Error applying frame to image resource.');
        }
    }

    if ($processor !== null && $processor instanceof ImageProcessor && method_exists($processor, 'postImageProcessing')) {
        [$imageHandler, $vars, $config, $imageResource] = $processor->postImageProcessing($imageHandler, $vars, $config, $imageResource);
    }

    $previewDimensions = [imagesx($imageResource), imagesy($imageResource)];
    [$width, $height] = $previewDimensions;
    $scale = $originalWidth === null ? 1.0 : $width / $originalWidth;
    $textNumberLimits = getTestPhotoTextLimits($scale);
    $configuredText = $config['textonpicture'];
    $referencePosition = $configuredText['relative_position'] ?? [];
    $_SESSION['testPhotoDemoImage'] = $demoImage;

    if ($submittedText === null) {
        $text = Image::scalePhotoTextSettings($configuredText, $scale, $imageResource);
        $text = recoverTestPhotoTextPosition($text, $picture, $width, $height, $originalWidth !== null);
    } else {
        $referencePosition = [];
        $previousWidth = filter_var($_POST['preview_width'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $previousHeight = filter_var($_POST['preview_height'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($previousWidth !== false && $previousHeight !== false) {
            $previousXOffset = filter_var($_POST['preview_text_offset_x'] ?? null, FILTER_VALIDATE_INT);
            $previousYOffset = filter_var($_POST['preview_text_offset_y'] ?? null, FILTER_VALIDATE_INT);
            if (($width !== $previousWidth || $height !== $previousHeight) && $previousXOffset !== false && $previousYOffset !== false) {
                $referencePosition = [
                    'x' => $submittedText['locationx'],
                    'y' => $submittedText['locationy'],
                    'offset_x' => $previousXOffset,
                    'offset_y' => $previousYOffset,
                    'width' => $previousWidth,
                    'height' => $previousHeight,
                ];
            }
            $submittedText = resizeTestPhotoTextPosition($submittedText, $width, $height, $previousWidth, $previousHeight);
        }
        $settings = unscaleTestPhotoText($submittedText, $configuredText, $scale, $textNumberLimits);
        $text = Image::scalePhotoTextSettings(array_replace($configuredText, $settings), $scale);
        $text['locationx'] = $submittedText['locationx'];
        $text['locationy'] = $submittedText['locationy'];
    }

    $imageHandler->fontSize = $text['font_size'];
    $imageHandler->fontRotation = $text['rotation'];
    $imageHandler->fontLocationX = $text['locationx'];
    $imageHandler->fontLocationY = $text['locationy'];
    $imageHandler->fontColor = $text['font_color'];
    $imageHandler->fontPath = $text['font'];
    $imageHandler->textLine1 = $text['line1'];
    $imageHandler->textLine2 = $text['line2'];
    $imageHandler->textLine3 = $text['line3'];
    $imageHandler->textLineSpacing = $text['linespace'];
    $imageHandler->placePhotoTextCenter($imageResource, $referencePosition);
    if ($submittedText !== null && $_POST['position_action'] === 'save') {
        [$textOffsetX, $textOffsetY] = $imageHandler->getPhotoTextCenterOffset();
        $submittedText['locationx'] = $imageHandler->fontLocationX;
        $submittedText['locationy'] = $imageHandler->fontLocationY;
        $settings = unscaleTestPhotoText($submittedText, $configuredText, $scale, $textNumberLimits);
        $settings['relative_position'] = [
            'x' => $submittedText['locationx'],
            'y' => $submittedText['locationy'],
            'offset_x' => $textOffsetX,
            'offset_y' => $textOffsetY,
            'width' => $width,
            'height' => $height,
        ];
        if (saveTestTextSettings($settings, $positionPage, frame: $submittedFrame)) {
            exit;
        }
    }
    $renderedBounds = [];
    $textLayer = $imageHandler->renderTextLayer($imageResource, readTestTextCenter(), positionLimit: $textNumberLimits['locationx'][1], renderedBounds: $renderedBounds);
    [$textOffsetX, $textOffsetY] = $imageHandler->getPhotoTextCenterOffset($renderedBounds);

    $positionX = $imageHandler->fontLocationX;
    $positionY = $imageHandler->fontLocationY;
    $textLines = [$text['line1'], $text['line2'], $text['line3']];
    $textDimensions = ['font_size' => $imageHandler->fontSize, 'linespace' => $imageHandler->textLineSpacing, 'rotation' => $imageHandler->fontRotation];

    $previewImageUrl = encodeTestPreviewImage($imageResource, $imageHandler->jpegQuality);
    unset($imageResource);
    $previewTextUrl = encodeTestPreviewImage($textLayer);
    unset($textLayer);
} catch (\Exception $e) {
    $errorMessage = $e->getMessage();
    $logger->error($errorMessage);
}

$pageTitle = 'Picture test - ' . ApplicationService::getInstance()->getTitle();
$showTestTextStyles = true;
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="w-full h-screen grid place-items-center absolute bg-brand-2 px-6 py-12 overflow-x-hidden overflow-y-auto">
    <div class="w-full flex items-center justify-center flex-col">
        <div class="w-full max-w-3xl rounded-lg p-4 sm:p-8 bg-white flex flex-col shadow-xl">
            <div class="w-full flex flex-col items-center justify-center text-2xl font-bold text-brand-1 mb-2">
                <?=$languageService->translate('pictureTest')?>
            </div>
            <?php
                    if (empty($errorMessage)) {
                        include PathUtility::getAbsolutePath('template/components/test-text-position.php');
                    } else {
                        echo '<div class="flex flex-col gap-2">';
                        echo '<div class="flex flex-col justify-between p-2 rounded-sm bg-red-300 text-red-800 border-2 border-red-800"><div class="col-span-1">' . htmlspecialchars($errorMessage) . '</div></div>';
                        if (http_response_code() === 409) {
                            echo '<a class="underline" href="' . htmlspecialchars(PathUtility::getPublicPath('test/photo.php')) . '">' . $languageService->translate('reload') . '</a>';
                        }
                        echo '</div>';
                    }
?>
        </div>

        <div class="w-full max-w-xl my-12 border-b border-solid border-white border-opacity-20">
        </div>

        <div class="w-full max-w-xl rounded-lg py-8 bg-white flex flex-col shadow-xl relative">
            <div class="grid grid-cols-1 md:grid-cols-2 gap-4 px-4 ">
            <?php
echo getMenuBtn(PathUtility::getPublicPath('admin'), 'admin_panel', $config['icons']['admin']);
echo getMenuBtn(PathUtility::getPublicPath('test'), 'testMenu', $config['icons']['admin']);
?>
            </div>
        </div>
    </div>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
