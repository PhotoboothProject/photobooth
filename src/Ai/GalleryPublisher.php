<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use GdImage;
use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Image;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\FileUtility;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;

/**
 * Registers an AI result as a normal gallery image (images, thumbs, database), so QR, print and mail work unchanged.
 */
final class GalleryPublisher
{
    private const AI_FILENAME_SEPARATOR = '_ai_';

    /**
     * @param array<string, mixed> $theme
     * @return string|null File name inside the images folder, or null on failure.
     */
    public static function publish(string $aiFile, string $sourceFile, array $theme, bool $applyFrame, string $sourceStyle = 'photo'): ?string
    {
        $raw = @file_get_contents($aiFile);
        if ($raw === false) {
            return null;
        }

        return self::publishBytes($raw, $sourceFile, $theme, $applyFrame, $sourceStyle);
    }

    /**
     * Publishes raw AI image bytes directly to data/tmp (if keep_original), data/images, and data/thumbs.
     *
     * @param array<string, mixed> $theme
     * @return string|null File name inside the images folder, or null on failure.
     */
    public static function publishBytes(string $raw, string $sourceFile, array $theme, bool $applyFrame, string $sourceStyle = 'photo'): ?string
    {
        $image = @imagecreatefromstring($raw);
        if (!$image instanceof GdImage) {
            return null;
        }

        return self::publishGdImage($image, $sourceFile, $theme, $applyFrame, $sourceStyle);
    }

    /**
     * Publishes an in-memory GD image directly to data/tmp (if keep_original), data/images, and data/thumbs.
     *
     * @param array<string, mixed> $theme
     * @return string|null File name inside the images folder, or null on failure.
     */
    public static function publishGdImage(GdImage $image, string $sourceFile, array $theme, bool $applyFrame, string $sourceStyle = 'photo'): ?string
    {
        $config = ConfigurationService::getInstance()->getConfiguration();

        $slug = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($theme['slug'] ?? $theme['id'] ?? 'theme'))) ?: 'theme';
        $name = pathinfo($sourceFile, PATHINFO_FILENAME) . self::AI_FILENAME_SEPARATOR . $slug . '.jpg';
        $target = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $name;
        $thumb = FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $name;
        $existed = is_file($target);

        $handler = new Image();
        $handler->jpegQuality = (int) $config['jpeg_quality']['image'];
        $permissions = (string) ($config['picture']['permissions'] ?? '');
        $isCollage = $sourceStyle === 'collage';
        $rawImage = null;
        if (!$isCollage && !empty($config['picture']['keep_original'])) {
            $w = imagesx($image);
            $h = imagesy($image);
            $cloned = imagecreatetruecolor($w, $h);
            if ($cloned instanceof GdImage) {
                imagealphablending($cloned, false);
                imagesavealpha($cloned, true);
                imagecopy($cloned, $image, 0, 0, 0, 0, $w, $h);
                imagealphablending($cloned, true);
                $rawImage = $cloned;
            }
        }
        $image = self::applyPostProcessing($image, $handler, $config, $applyFrame, $sourceStyle);

        if (!$isCollage && !empty($config['textonpicture']['enabled'])) {
            $scale = 1.0;
            $sourcePath = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . basename($sourceFile);
            if (is_file($sourcePath)) {
                $origSize = @getimagesize($sourcePath);
                if (is_array($origSize)) {
                    $scale = self::computeTextScale(
                        imagesx($image),
                        (int) $origSize[0],
                        (int) $origSize[1],
                        (int) ($config['picture']['rotation'] ?? 0),
                    );
                }
            }
            try {
                $withText = $handler->applyPhotoText($image, $config['textonpicture'], $scale);
                if ($withText instanceof GdImage) {
                    $image = $withText;
                }
            } catch (\Throwable $e) {
                // Keep AI image if configured text font cannot be rendered.
                LoggerService::getInstance()->getLogger('main')->warning('AI gallery text overlay failed.', [
                    'file' => $name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        if (!$handler->saveJpeg($image, $target)) {
            return null;
        }
        if ($permissions !== '') {
            @chmod($target, (int) octdec($permissions));
        }
        if ($rawImage instanceof GdImage) {
            $tmpTarget = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $name;
            if ($handler->saveJpeg($rawImage, $tmpTarget) && $permissions !== '') {
                @chmod($tmpTarget, (int) octdec($permissions));
            }
        }
        $thumbResource = $handler->resizeImage($image, (int) substr((string) $config['picture']['thumb_size'], 0, -2));
        if ($thumbResource instanceof GdImage) {
            $handler->jpegQuality = (int) $config['jpeg_quality']['thumb'];
            if ($handler->saveJpeg($thumbResource, $thumb) && $permissions !== '') {
                @chmod($thumb, (int) octdec($permissions));
            }
        }

        if (!$existed && !empty($config['database']['enabled'])) {
            DatabaseManagerService::getInstance()->appendContentToDB($name);
        }

        if (!empty($config['ftp']['enabled'])) {
            try {
                $remoteStorage = RemoteStorageService::getInstance();
                $folder = $remoteStorage->getStorageFolder();
                $remoteStorage->write($folder . '/images/' . $name, (string) file_get_contents($target));
                if (is_file($thumb)) {
                    $remoteStorage->write($folder . '/thumbs/' . $name, (string) file_get_contents($thumb));
                }
                if (!empty($config['ftp']['create_webpage'])) {
                    $remoteStorage->createWebpage();
                }
            } catch (\Throwable $e) {
                // Keep local AI result if remote storage upload fails.
                LoggerService::getInstance()->getLogger('main')->warning('AI remote storage upload failed.', [
                    'file' => $name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $name;
    }

    /**
     * Counts published AI results by theme slug in a gallery image directory.
     *
     * @return array<array-key, int>
     */
    public static function countResultsBySlug(string $imageDirectory): array
    {
        if (!is_dir($imageDirectory) || !is_readable($imageDirectory)) {
            return [];
        }

        try {
            $files = FileUtility::getFilesFromPath($imageDirectory, ['jpg', 'jpeg']);
        } catch (\Exception) {
            return [];
        }

        $counts = [];
        foreach ($files as $file) {
            $filename = pathinfo($file, PATHINFO_FILENAME);
            $separator = strrpos($filename, self::AI_FILENAME_SEPARATOR);
            if ($separator === false || $separator === 0) {
                continue;
            }

            $slug = substr($filename, $separator + strlen(self::AI_FILENAME_SEPARATOR));
            if (preg_match('/^[a-z0-9-]+$/D', $slug) !== 1) {
                continue;
            }

            $counts[$slug] = ($counts[$slug] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * Computes textonpicture scale relative to the source image width after rotation.
     */
    public static function computeTextScale(int $resultWidth, int $origWidth, int $origHeight, int $rotation): float
    {
        $divisor = ($rotation % 180) !== 0 ? $origHeight : $origWidth;
        if ($resultWidth <= 0 || $divisor <= 0) {
            return 1.0;
        }

        return $resultWidth / $divisor;
    }

    /**
     * Applies configured Photobooth post-processing (flip, rotation, polaroid, frame) to an AI result image.
     *
     * @param array<string, mixed> $config
     */
    public static function applyPostProcessing(
        GdImage $image,
        Image $handler,
        array $config,
        bool $applyFrame,
        string $sourceStyle = 'photo',
        ?string $frameOverride = null,
    ): GdImage {
        $isCollage = $sourceStyle === 'collage';
        if (!$isCollage) {
            $flip = (string) ($config['picture']['flip'] ?? 'off');
            if ($flip === 'flip-horizontal') {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            } elseif ($flip === 'flip-vertical') {
                imageflip($image, IMG_FLIP_VERTICAL);
            } elseif ($flip === 'flip-both') {
                imageflip($image, IMG_FLIP_BOTH);
            }

            $rotation = (int) ($config['picture']['rotation'] ?? 0);
            if ($rotation !== 0) {
                $rotated = $handler->rotateResizeImage(image: $image, degrees: $rotation);
                if ($rotated instanceof GdImage) {
                    $image = $rotated;
                }
            }

            if (!empty($config['picture']['polaroid_effect'])) {
                $handler->polaroidRotation = (int) ($config['picture']['polaroid_rotation'] ?? 0);
                $polaroid = $handler->effectPolaroid($image);
                if ($polaroid instanceof GdImage) {
                    $image = $polaroid;
                }
            }
        }

        $shouldApplyFrame = $isCollage
            ? ($config['collage']['take_frame'] ?? 'off') === 'once'
            : !empty($config['picture']['take_frame']);
        $frame = trim((string) ($isCollage ? ($config['collage']['frame'] ?? '') : ($config['picture']['frame'] ?? '')));
        if ($applyFrame && $shouldApplyFrame && ($frameOverride !== null || $frame !== '')) {
            $resolvedFrame = ($frameOverride !== null && is_file($frameOverride))
                ? $frameOverride
                : self::resolveFramePath($frame);
            if ($resolvedFrame !== null) {
                $handler->framePath = $resolvedFrame;
                $handler->frameExtend = !$isCollage && (bool) ($config['picture']['extend_by_frame'] ?? false);
                if ($handler->frameExtend) {
                    $handler->frameExtendLeft = (int) ($config['picture']['frame_left_percentage'] ?? 0);
                    $handler->frameExtendRight = (int) ($config['picture']['frame_right_percentage'] ?? 0);
                    $handler->frameExtendBottom = (int) ($config['picture']['frame_bottom_percentage'] ?? 0);
                    $handler->frameExtendTop = (int) ($config['picture']['frame_top_percentage'] ?? 0);
                }
                $image = $handler->applyFrame($image);
            }
        }

        return $image;
    }

    /**
     * Assembles transformed single collage photos using the configured Photobooth collage layout.
     *
     * @param list<string> $transformedPaths
     */
    public static function assembleCollage(array $transformedPaths, string $destPath, bool $applyFrame): bool
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        if (!$applyFrame) {
            $config['collage']['take_frame'] = 'off';
        } elseif (trim((string) ($config['collage']['frame'] ?? '')) !== '') {
            $resolved = self::resolveFramePath(trim((string) $config['collage']['frame']));
            if ($resolved !== null) {
                $config['collage']['frame'] = $resolved;
            } else {
                $config['collage']['take_frame'] = 'off';
            }
        }

        return Collage::createCollage($config, $transformedPaths, $destPath);
    }

    /**
     * Saves a single raw AI collage frame directly into data/tmp as <base>-<index>_ai_<slug>.jpg when keep_original is enabled.
     *
     * @param array<string, mixed> $theme
     */
    public static function saveRawFrameToTmp(string $raw, string $sourceFile, array $theme, int $index): void
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        if (empty($config['picture']['keep_original'])) {
            return;
        }
        $image = @imagecreatefromstring($raw);
        if (!$image instanceof GdImage) {
            return;
        }
        $slug = preg_replace('/[^a-z0-9-]/', '', strtolower((string) ($theme['slug'] ?? $theme['id'] ?? 'theme'))) ?: 'theme';
        $name = pathinfo($sourceFile, PATHINFO_FILENAME) . '-' . $index . self::AI_FILENAME_SEPARATOR . $slug . '.jpg';
        $tmpTarget = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $name;
        $handler = new Image();
        $handler->jpegQuality = (int) $config['jpeg_quality']['image'];
        $permissions = (string) ($config['picture']['permissions'] ?? '');
        if ($handler->saveJpeg($image, $tmpTarget) && $permissions !== '') {
            @chmod($tmpTarget, (int) octdec($permissions));
        }
    }

    /**
     * Assembles transformed single collage photos from in-memory bytes directly into a GdImage.
     *
     * @param list<string> $rawImages
     */
    public static function assembleCollageFromBytes(array $rawImages, bool $applyFrame): ?GdImage
    {
        $config = ConfigurationService::getInstance()->getConfiguration();
        if (!$applyFrame) {
            $config['collage']['take_frame'] = 'off';
        } elseif (trim((string) ($config['collage']['frame'] ?? '')) !== '') {
            $resolved = self::resolveFramePath(trim((string) $config['collage']['frame']));
            if ($resolved !== null) {
                $config['collage']['frame'] = $resolved;
            } else {
                $config['collage']['take_frame'] = 'off';
            }
        }
        $images = [];
        foreach ($rawImages as $bytes) {
            $gd = @imagecreatefromstring($bytes);
            if (!$gd instanceof GdImage) {
                return null;
            }
            $images[] = $gd;
        }
        $collageConfig = CollageConfigFactory::fromConfig($config);
        // Disable flip/rotation so AI frames are placed as returned by the provider.
        $collageConfig->pictureFlip = 'off';
        $collageConfig->pictureRotation = 0;
        $rendered = Collage::renderCollagePreview($config, $images, null, $collageConfig, compositeText: true);

        return ($rendered !== false && $rendered[0] instanceof GdImage) ? $rendered[0] : null;
    }

    /**
     * Resolves a configured frame path for CLI/worker context (including api/randomImg.php?dir=...).
     */
    private static function resolveFramePath(string $frame): ?string
    {
        if (str_contains($frame, 'api/randomImg.php')) {
            $query = parse_url($frame, PHP_URL_QUERY);
            $params = [];
            if (is_string($query)) {
                parse_str($query, $params);
            }
            $dir = 'demoframes';
            if (isset($params['dir']) && is_string($params['dir']) && $params['dir'] !== '') {
                $normalized = str_replace('\\', '/', $params['dir']);
                $segments = explode('/', $normalized);
                if (in_array('..', $segments, true)) {
                    return null;
                }
                $candidate = trim($normalized, '/');
                if (
                    str_starts_with($candidate, 'private/')
                    || str_starts_with($candidate, 'resources/')
                    || str_starts_with($candidate, 'data/')
                    || $candidate === 'demoframes'
                ) {
                    $dir = $candidate;
                } else {
                    return null;
                }
            }
            try {
                $resolved = ImageUtility::getRandomImageFromPath($dir);
            } catch (\Throwable $e) {
                LoggerService::getInstance()->getLogger('main')->warning('AI random frame lookup failed.', [
                    'dir' => $dir,
                    'error' => $e->getMessage(),
                ]);

                return null;
            }

            return $resolved !== '' && is_file($resolved) ? $resolved : null;
        }

        if (PathUtility::isUrl($frame)) {
            return (new UrlGuard())->check($frame, false) === null ? $frame : null;
        }

        $abs = PathUtility::getAbsolutePath($frame);

        return is_file($abs) ? $abs : null;
    }
}
