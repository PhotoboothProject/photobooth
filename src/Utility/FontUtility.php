<?php

namespace Photobooth\Utility;

use Photobooth\Enum\FolderEnum;

class FontUtility
{
    public const supportedFileExtensionsProcessing = [
        'ttf',
    ];

    public const supportedFileExtensionsSelect = [
        'ttf',
    ];

    public const supportedMimeTypesSelect = [
        'font/ttf',
        'application/octet-stream',
    ];

    public static function getFontPath(string $font): string
    {
        $fontName = basename($font);
        $privateFontPath = FolderEnum::PRIVATE->absolute() . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . $fontName;
        $fontPath = FolderEnum::RESOURCES->absolute() . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR . $fontName;

        if (is_readable($privateFontPath)) {
            return $privateFontPath;
        } elseif (is_readable($fontPath)) {
            return $fontPath;
        }

        return '';
    }

    /** @var array<string, string> */
    private static array $previewDataUriCache = [];

    /** @var array<string, array<string, string>> */
    private static array $fontsByPathCache = [];

    public static function getFontPreviewImage(
        string $fontPath,
        int $width = 300,
        int $height = 200,
        int $fontSize = 34,
        array $textLines = [
            'Photobooth!',
            'We love',
            'OpenSource.'
        ],
        array $attributes = [],
    ): string {
        if ($width <= 0 || $height <= 0) {
            throw new \ValueError('Font preview dimensions must be positive.');
        }

        $absoluteFontPath = $fontPath ? self::getFontPath($fontPath) : '';
        $mtime = ($absoluteFontPath !== '' && is_readable($absoluteFontPath)) ? (int) @filemtime($absoluteFontPath) : 0;
        $size = ($absoluteFontPath !== '' && is_readable($absoluteFontPath)) ? (int) @filesize($absoluteFontPath) : 0;
        $cacheKey = sha1(json_encode([
            $absoluteFontPath,
            $mtime,
            $size,
            $width,
            $height,
            $fontSize,
            $textLines,
        ], JSON_THROW_ON_ERROR));

        if (isset(self::$previewDataUriCache[$cacheKey])) {
            $attributes['src'] = self::$previewDataUriCache[$cacheKey];
            return '<img ' . ComponentUtility::renderAttributes($attributes) . '>';
        }

        $cacheDir = PathUtility::getAbsolutePath('var/cache/font-previews');
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $cacheKey . '.png';
        if (is_readable($cacheFile)) {
            $cached = @file_get_contents($cacheFile);
            if ($cached !== false && $cached !== '') {
                $dataUri = 'data:image/png;base64,' . base64_encode($cached);
                self::$previewDataUriCache[$cacheKey] = $dataUri;
                $attributes['src'] = $dataUri;
                return '<img ' . ComponentUtility::renderAttributes($attributes) . '>';
            }
        }

        $lineHeight = (int) round($fontSize * 1.5);

        $image = imagecreatetruecolor($width, $height);
        $backgroundColor = (int) imagecolorallocate($image, 255, 255, 255);
        imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $backgroundColor);

        if ($absoluteFontPath && is_readable($absoluteFontPath)) {
            $textColor = (int) imagecolorallocate($image, 0, 0, 0);
            $x = 10;
            $y = $lineHeight;
            foreach ($textLines as $line) {
                imagefttext($image, $fontSize, 0, $x, $y, $textColor, $absoluteFontPath, $line);
                $y += $lineHeight;
            }
        }

        ob_start();
        imagepng($image);
        $imageData = (string) ob_get_contents();
        ob_end_clean();

        if ($imageData !== '' && (is_dir($cacheDir) || @mkdir($cacheDir, 0775, true))) {
            @file_put_contents($cacheFile, $imageData, LOCK_EX);
        }

        $dataUri = 'data:image/png;base64,' . base64_encode($imageData);
        self::$previewDataUriCache[$cacheKey] = $dataUri;
        $attributes['src'] = $dataUri;

        return '<img ' . ComponentUtility::renderAttributes($attributes) . '>';
    }

    public static function getFontsFromPath(string $path, bool $processing = true): array
    {
        if (!PathUtility::isAbsolutePath($path)) {
            $path = PathUtility::getAbsolutePath($path);
        }
        if (!PathUtility::isAbsolutePath($path)) {
            throw new \Exception('Path ' . $path . ' does not exist.');
        }

        $cacheKey = $path . '|' . ($processing ? '1' : '0');
        if (isset(self::$fontsByPathCache[$cacheKey])) {
            return self::$fontsByPathCache[$cacheKey];
        }

        $files = [];
        foreach (new \DirectoryIterator($path) as $file) {
            if (!$file->isFile() || !in_array(strtolower($file->getExtension()), $processing ? self::supportedFileExtensionsProcessing : self::supportedFileExtensionsSelect)) {
                continue;
            }
            $files[$file->getBasename('.' . $file->getExtension())] = $path . '/' . $file->getFilename();
        }

        self::$fontsByPathCache[$cacheKey] = $files;

        return $files;
    }
}
