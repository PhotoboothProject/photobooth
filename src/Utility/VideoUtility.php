<?php

namespace Photobooth\Utility;

use Exception;

class VideoUtility
{
    public const supportedFileExtensionsProcessing = [
        'mp4',
        '3gp',
        'mov',
        'avi',
        'wmv',
    ];

    public const supportedMimeTypesSelect = [
        'video/mp4',
        'video/3gpp',
        'video/quicktime',
        'video/x-msvideo',
        'video/x-ms-wmv'
    ];

    public const supportedFileExtensionsSelect = [
        'mp4',
        '3gp',
        'mov',
        'avi',
        'wmv',
    ];

    public static function getVideoPreview(
        string $relativeVideoPath = '',
        array $attributes = [],
        bool $defer = false,
    ): string {

        if (!empty($relativeVideoPath)) {
            if (preg_match('#^https?://#i', $relativeVideoPath) === 1) {
                $parsed = parse_url($relativeVideoPath);
                if (
                    filter_var($relativeVideoPath, FILTER_VALIDATE_URL) !== false
                    && is_array($parsed)
                    && isset($parsed['scheme'], $parsed['host'])
                    && !isset($parsed['user'], $parsed['pass'])
                ) {
                    $attributes[$defer ? 'data-src' : 'src'] = $relativeVideoPath;
                } else {
                    $attributes['alt'] = 'Invalid video URL: ' . $relativeVideoPath;
                }
            } else {
                $rootPath = realpath(PathUtility::getRootPath());
                $candidatePath = PathUtility::getRootPath() . $relativeVideoPath;
                $resolvedPath = realpath($candidatePath);

                //check on fs if video exists inside project root
                if (
                    $rootPath === false
                    || $resolvedPath === false
                    || !str_starts_with($resolvedPath, $rootPath . DIRECTORY_SEPARATOR)
                    || !is_file($resolvedPath)
                ) {
                    $attributes['alt'] = 'Video not found: ' . $relativeVideoPath;
                } else {
                    $videoPathPublic   = PathUtility::getPublicPath($relativeVideoPath);
                    $attributes[$defer ? 'data-src' : 'src'] = $videoPathPublic;
                }
            }
        } else {
            $attributes['alt'] = 'No video specified';
        }

        return '<video autoplay muted loop playsinline ' . ComponentUtility::renderAttributes($attributes) . '></video>';
    }

    /**
     * @throws Exception
     */
    public static function getVideosFromPath(string $path, bool $processing = true): array
    {
        $allowedExtensions = $processing ? self::supportedFileExtensionsProcessing : self::supportedFileExtensionsSelect;

        return FileUtility::getFilesFromPath($path, $allowedExtensions);
    }
}
