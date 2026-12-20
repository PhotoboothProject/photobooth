<?php

declare(strict_types=1);

require_once __DIR__ . '/common.inc.php';

use Photobooth\Ai\AiJob;
use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\GalleryPublisher;
use Photobooth\Ai\ImageNormalizer;
use Photobooth\Ai\PromptExpander;
use Photobooth\Collage;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Image;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;

/**
 * Admin test pages: transform the currently shown preview (data URL) or raw demo image with a theme.
 * Nothing is published or stored; the result is returned as data URL.
 */
$input = aiReadPost();

/** @var array<string, mixed> $config */
if (!empty($config['login']['enabled']) && empty($_SESSION['auth'])) {
    aiRespond(401, ['ok' => false, 'errorCode' => 'UNAUTHORIZED']);
}

$themeId = (string) ($input['themeId'] ?? '');
$style = (string) ($input['style'] ?? '');
$demoImage = (string) ($input['demoImage'] ?? '');
$source = (string) ($input['source'] ?? '');
if ($themeId === '') {
    aiRespond(400, ['ok' => false, 'errorCode' => 'MISSING_PARAMS']);
}

$bytes = false;
$collageSources = [];
if ($style === 'collage') {
    $collageLimit = max(1, (int) ($config['collage']['limit'] ?? 4));
    $collageSources = ImageUtility::getDemoImages($collageLimit, random: false);
    if ($collageSources === []) {
        aiRespond(400, ['ok' => false, 'errorCode' => 'INVALID_IMAGE']);
    }
} elseif ($style === 'photo' && $demoImage !== '') {
    $demoImages = ImageUtility::getDemoImages();
    $demoMap = array_combine(array_map('basename', $demoImages), $demoImages);
    if (!isset($demoMap[$demoImage])) {
        aiRespond(400, ['ok' => false, 'errorCode' => 'INVALID_IMAGE']);
    }
    $bytes = @file_get_contents($demoMap[$demoImage]);
} else {
    if (!preg_match('#^data:image/(jpeg|png);base64,([A-Za-z0-9+/=]+)$#', $source, $m) || strlen($source) > 20_000_000) {
        aiRespond(400, ['ok' => false, 'errorCode' => 'MISSING_PARAMS']);
    }
    $bytes = base64_decode($m[2], true);
}

$activeFilter = is_array($config['ai']['active_themes'] ?? null)
    ? array_values(array_filter(array_map('strval', $config['ai']['active_themes']), static fn (string $v): bool => $v !== ''))
    : [];
$theme = AiRuntime::themeManager()->findById($themeId);
if ($theme === null || empty($theme['enabled']) || ($activeFilter !== [] && !in_array($themeId, $activeFilter, true))) {
    aiRespond(404, ['ok' => false, 'errorCode' => 'THEME_NOT_FOUND']);
}

$profile = AiRuntime::profiles()[0] ?? null;
if ($profile === null || !is_string($profile['driver'] ?? null) || !AiRuntime::registry()->has($profile['driver'])) {
    aiRespond(422, ['ok' => false, 'errorCode' => 'NOT_CONFIGURED']);
}
if (!empty($theme['modelOverride'])) {
    $profile['model'] = (string) $theme['modelOverride'];
}

if ($style === 'collage') {
    $tempFiles = [];
    $transformedPaths = [];
    $responseStatus = 500;
    $responsePayload = ['ok' => false, 'errorCode' => 'ERROR'];
    try {
        $adapter = AiRuntime::registry()->get($profile['driver']);
        $timeout = max(1, (int) ($profile['timeoutSeconds'] ?? 40));
        $rawPrompt = (string) ($theme['prompt'] ?? '');
        $rawNegativePrompt = (string) ($theme['negativePrompt'] ?? '');
        $collageSeed = random_int(0, PHP_INT_MAX);

        foreach ($collageSources as $index => $singleSourcePath) {
            $normalizedPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'aitest_c_' . bin2hex(random_bytes(6)) . '_' . $index . '.jpg';
            $inputPath = ImageNormalizer::normalize($singleSourcePath, $normalizedPath) ?? $singleSourcePath;
            if (is_file($normalizedPath)) {
                $tempFiles[] = $normalizedPath;
            }
            $job = new AiJob(
                jobId: 'aitest_' . bin2hex(random_bytes(6)),
                clientRequestId: 'aitest_' . bin2hex(random_bytes(6)),
                sourceImagePath: $inputPath,
                themeId: $themeId,
                prompt: PromptExpander::expand($rawPrompt, $index, $collageSeed),
                negativePrompt: PromptExpander::expand($rawNegativePrompt, $index, $collageSeed),
                timeoutSeconds: $timeout,
                providerOptions: ['aiOutputDir' => ''],
            );
            $result = $adapter->transform($job, $profile);
            $rawFrameBytes = $result->outputImageBytes;
            if (!$result->ok || $rawFrameBytes === null || $rawFrameBytes === '') {
                $responseStatus = 422;
                $responsePayload = ['ok' => false, 'errorCode' => $result->errorCode ?? 'ERROR', 'message' => (string) ($result->errorMessage ?? '')];
                $transformedPaths = [];
                break;
            }
            $frameMime = (new finfo(FILEINFO_MIME_TYPE))->buffer($rawFrameBytes);
            if (!in_array($frameMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $responseStatus = 422;
                $responsePayload = ['ok' => false, 'errorCode' => 'UNSUPPORTED_MIME'];
                $transformedPaths = [];
                break;
            }
            $gdFrame = @imagecreatefromstring($rawFrameBytes);
            if (!$gdFrame instanceof \GdImage) {
                $responseStatus = 422;
                $responsePayload = ['ok' => false, 'errorCode' => 'UNSUPPORTED_MIME'];
                $transformedPaths = [];
                break;
            }
            AiRuntime::incrementUsage();
            $transformedPaths[] = $gdFrame;
        }

        if ($transformedPaths !== []) {
            $previewConfig = $config;
            if (empty($config['ai']['apply_frame_to_result'])) {
                $previewConfig['collage']['take_frame'] = 'off';
            }
            $collageConfig = CollageConfigFactory::fromConfig($previewConfig);
            $collageConfig->pictureFlip = 'off';
            $collageConfig->pictureRotation = 0;
            $collageConfig->textOnCollageEnabled = 'disabled';
            $rendered = Collage::renderCollagePreview(
                $previewConfig,
                $transformedPaths,
                $previewConfig['filters']['defaults'] ?? null,
                $collageConfig,
                compositeText: false,
            );
            if ($rendered === false || !$rendered[0] instanceof \GdImage) {
                $responseStatus = 500;
                $responsePayload = ['ok' => false, 'errorCode' => 'COLLAGE_FAILED'];
            } else {
                ob_start();
                $encoded = imagejpeg($rendered[0], null, (int) ($config['jpeg_quality']['image'] ?? 85));
                $jpegBytes = ob_get_clean();
                unset($rendered);
                if (!$encoded || !is_string($jpegBytes) || $jpegBytes === '') {
                    $responseStatus = 500;
                    $responsePayload = ['ok' => false, 'errorCode' => 'COLLAGE_FAILED'];
                } else {
                    $responseStatus = 200;
                    $responsePayload = ['ok' => true, 'image' => 'data:image/jpeg;base64,' . base64_encode($jpegBytes)];
                }
            }
        }
    } finally {
        foreach ($tempFiles as $tmpFile) {
            if (is_file($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    aiRespond($responseStatus, $responsePayload);
}

$srcMime = $bytes !== false ? (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes) : false;
if ($bytes === false || !in_array($srcMime, ['image/jpeg', 'image/png'], true)) {
    aiRespond(400, ['ok' => false, 'errorCode' => 'INVALID_IMAGE']);
}
$sourcePath = tempnam(sys_get_temp_dir(), 'aitest_');
if ($sourcePath === false) {
    aiRespond(500, ['ok' => false, 'errorCode' => 'TEMP_FILE_FAILED']);
}

$normalizedPath = $sourcePath . '_norm.jpg';
$responseStatus = 500;
$responsePayload = ['ok' => false, 'errorCode' => 'ERROR'];
try {
    if (file_put_contents($sourcePath, $bytes) === false) {
        $responseStatus = 500;
        $responsePayload = ['ok' => false, 'errorCode' => 'TEMP_FILE_FAILED'];
    } else {
        $inputPath = ImageNormalizer::normalize($sourcePath, $normalizedPath) ?? $sourcePath;
        $job = new AiJob(
            jobId: 'aitest_' . bin2hex(random_bytes(6)),
            clientRequestId: 'aitest_' . bin2hex(random_bytes(6)),
            sourceImagePath: $inputPath,
            themeId: $themeId,
            prompt: PromptExpander::expand((string) ($theme['prompt'] ?? '')),
            negativePrompt: PromptExpander::expand((string) ($theme['negativePrompt'] ?? '')),
            timeoutSeconds: max(1, (int) ($profile['timeoutSeconds'] ?? 40)),
            providerOptions: ['aiOutputDir' => ''],
        );
        $result = AiRuntime::registry()->get($profile['driver'])->transform($job, $profile);
        $rawBytes = $result->outputImageBytes;
        if (!$result->ok || $rawBytes === null || $rawBytes === '') {
            $responseStatus = 422;
            $responsePayload = ['ok' => false, 'errorCode' => $result->errorCode ?? 'ERROR', 'message' => (string) ($result->errorMessage ?? '')];
        } else {
            $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($rawBytes);
            if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                $responseStatus = 422;
                $responsePayload = ['ok' => false, 'errorCode' => 'UNSUPPORTED_MIME'];
            } else {
                AiRuntime::incrementUsage();
                $responseBytes = $rawBytes;
                $responseMime = $mime;
                if ($style === 'photo') {
                    $gdImage = @imagecreatefromstring($responseBytes);
                    if ($gdImage instanceof \GdImage) {
                        $handler = new Image();
                        $framePath = PathUtility::getPublicPath((string) ($config['picture']['frame'] ?? ''));
                        $sessionFrame = $_SESSION['testPhotoFrame'] ?? [];
                        $frameOverride = (($sessionFrame['path'] ?? null) === $framePath && is_file((string) ($sessionFrame['file'] ?? '')))
                            ? (string) $sessionFrame['file']
                            : null;
                        $gdImage = GalleryPublisher::applyPostProcessing(
                            $gdImage,
                            $handler,
                            $config,
                            !empty($config['ai']['apply_frame_to_result']),
                            'photo',
                            $frameOverride,
                        );
                        ob_start();
                        $encoded = imagejpeg($gdImage, null, (int) ($config['jpeg_quality']['image'] ?? 85));
                        $jpegBytes = ob_get_clean();
                        unset($gdImage);
                        if ($encoded && is_string($jpegBytes) && $jpegBytes !== '') {
                            $responseBytes = $jpegBytes;
                            $responseMime = 'image/jpeg';
                        }
                    }
                }
                $responseStatus = 200;
                $responsePayload = ['ok' => true, 'image' => 'data:' . $responseMime . ';base64,' . base64_encode($responseBytes)];
            }
        }
    }
} finally {
    @unlink($sourcePath);
    if (is_file($normalizedPath)) {
        @unlink($normalizedPath);
    }
}

aiRespond($responseStatus, $responsePayload);
