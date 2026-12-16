<?php

require_once __DIR__ . '/../admin/admin_boot.php';
require_once __DIR__ . '/../lib/test-text-position.php';

use Photobooth\Collage;
use Photobooth\Image;
use Photobooth\Enum\FolderEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Processor\ImageProcessor;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;

if (Collage::usesEditorLayout($config['collage']['layout'], $config['collage']['orientation'])) {
    header('Location: ' . PathUtility::getPublicPath('admin/generator/'), true, 303);
    exit;
}

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

$languageService = LanguageService::getInstance();
$errorMessage = '';
$database = null;
$processor = null;
$usesFileHooks = false;
$demoCopies = [];
$positionPage = 'collage';
$saved = false;

try {
    $positionTarget = Collage::getTextPositionKey($config['collage']['layout'], $config['collage']['orientation']);
    $submittedText = readTestTextSettings($positionTarget);
    $vars['fileName'] = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.jpg';
    $vars['style'] = 'collage';
    $vars['imageFilter'] = $config['filters']['defaults'];
    $vars['isCollage'] = true;
    $vars['editSingleCollage'] = false;
    $vars['isChroma'] = false;
    $vars['srcImages'] = [];
    $vars['srcImages'][] = $vars['fileName'];
    $vars['singleImageFile'] = $vars['fileName'];
    $vars['tmpFile'] = FolderEnum::TEST->absolute() . DIRECTORY_SEPARATOR . $vars['fileName'];
    $vars['resultFile'] = $vars['tmpFile'];
    $textLayerFile = substr($vars['tmpFile'], 0, -4) . '-text.png';

    $imageHandler = new Image();
    $imageHandler->debugLevel = $config['dev']['loglevel'];
    $imageHandler->imageModified = false;

    if (class_exists('Photobooth\Processor\ImageProcessor')) {
        $processor = new ImageProcessor($imageHandler, $logger, $database, $vars, $config);
        $usesFileHooks = method_exists($processor, 'preCollageProcessing') || method_exists($processor, 'postCollageProcessing');
    }

    $demoImages = ImageUtility::getDemoImages($config['collage']['limit'], random: false);
    if ($usesFileHooks) {
        // Private hooks can read or replace the source and result files.
        foreach ($demoImages as $i => $image) {
            $path = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $i . '_' . $vars['fileName'];
            if (!copy($image, $path)) {
                throw new \Exception('Failed to copy image.');
            }
            $demoCopies[] = $path;
            $vars['collageSrcImagePaths'][] = $path;
        }
    }

    if ($processor !== null && $processor instanceof ImageProcessor && method_exists($processor, 'preCollageProcessing')) {
        list($imageHandler, $vars, $config) = $processor->preCollageProcessing($imageHandler, $vars, $config);
    }

    $collageConfig = CollageConfigFactory::fromConfig($config);
    $collageConfig->textOnCollageEnabled = 'enabled';
    $previewConfig = $config;
    if ($submittedText !== null) {
        $previewConfig['textoncollage']['layout_text_positions'][$positionTarget] = $submittedText;
    }
    $centerText = readTestTextCenter();
    if ($usesFileHooks) {
        if (!Collage::createCollage($previewConfig, $vars['collageSrcImagePaths'], $vars['tmpFile'], $vars['imageFilter'], $collageConfig, $textLayerFile, $centerText)
            || !is_file($vars['tmpFile'])
        ) {
            throw new \RuntimeException('Failed to generate test collage.');
        }
    } else {
        $rendered = Collage::renderCollagePreview($previewConfig, $demoImages, $vars['imageFilter'], $collageConfig, $centerText);
        if ($rendered === false) {
            throw new \RuntimeException('Failed to generate test collage.');
        }
        [$previewImage, $previewText] = $rendered;
        unset($rendered);
    }

    if ($processor !== null && $processor instanceof ImageProcessor && method_exists($processor, 'postCollageProcessing')) {
        list($imageHandler, $vars, $config) = $processor->postCollageProcessing($imageHandler, $vars, $config);
    }
    $positionEditable = $collageConfig->textOnCollageEnabled === 'enabled';
    $positionInZone = $collageConfig->textZoneMode;
    $positionX = $positionInZone ? (int) round($collageConfig->textZoneX) : $collageConfig->textOnCollageLocationX;
    $positionY = $positionInZone ? (int) round($collageConfig->textZoneY) : $collageConfig->textOnCollageLocationY;
    $textLines = [$collageConfig->textOnCollageLine1, $collageConfig->textOnCollageLine2, $collageConfig->textOnCollageLine3];
    $textDimensions = [
        'font_size' => $collageConfig->textOnCollageFontSize,
        'linespace' => $collageConfig->textOnCollageLinespace,
        'rotation' => $positionInZone ? $collageConfig->textZoneRotation : $collageConfig->textOnCollageRotation,
    ];
    if ($positionEditable && $submittedText !== null && $_POST['position_action'] === 'save') {
        $saved = saveTestTextSettings($submittedText, $positionPage, $positionTarget);
    }

    if (!$saved && isset($previewImage)) {
        $previewDimensions = [imagesx($previewImage), imagesy($previewImage)];
        $previewImageUrl = encodeTestPreviewImage($previewImage, 100);
        unset($previewImage);
        if ($previewText !== null) {
            $previewTextUrl = encodeTestPreviewImage($previewText);
            unset($previewText);
        }
    }
} catch (\Exception $e) {
    $errorMessage = $e->getMessage();
    $logger->error($errorMessage);
} finally {
    foreach ($demoCopies as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}
if ($saved) {
    exit;
}

$pageTitle = 'Collage test - ' . ApplicationService::getInstance()->getTitle();
$showTestTextStyles = true;
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
?>

<div class="w-full h-screen grid place-items-center absolute bg-brand-2 px-6 py-12 overflow-x-hidden overflow-y-auto">
    <div class="w-full flex items-center justify-center flex-col">
        <div class="w-full max-w-3xl rounded-lg p-4 sm:p-8 bg-white flex flex-col shadow-xl">
            <div class="w-full flex flex-col items-center justify-center text-2xl font-bold text-brand-1 mb-2">
                <?=$languageService->translate('collageTest')?>
            </div>
            <?php
                    if (empty($errorMessage)) {
                        include PathUtility::getAbsolutePath('template/components/test-text-position.php');
                    } else {
                        echo '<div class="flex flex-col gap-2">';
                        echo '<div class="flex flex-col justify-between p-2 rounded-sm bg-red-300 text-red-800 border-2 border-red-800"><div class="col-span-1">' . htmlspecialchars($errorMessage) . '</div></div>';
                        if (http_response_code() === 409) {
                            echo '<a class="underline" href="' . htmlspecialchars(PathUtility::getPublicPath('test/collage.php')) . '">' . $languageService->translate('reload') . '</a>';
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
echo getMenuBtn(PathUtility::getPublicPath('admin/generator'), 'layout_generator', $config['icons']['take_collage']);
?>
            </div>
        </div>
    </div>
</div>

<?php
include PathUtility::getAbsolutePath('admin/components/footer.scripts.php');
include PathUtility::getAbsolutePath('admin/components/footer.admin.php');
