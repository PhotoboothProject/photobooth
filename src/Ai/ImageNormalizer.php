<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Scales the source image down before upload (max edge 2048 px, max 4 MB JPEG). The original is never touched.
 */
final class ImageNormalizer
{
    public const MAX_EDGE = 2048;
    public const MAX_BYTES = 4 * 1024 * 1024;

    /**
     * @return string|null Path of the normalized copy, or null on failure.
     */
    public static function normalize(string $source, string $target): ?string
    {
        $info = @getimagesize($source);
        if ($info === false || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $raw = @file_get_contents($source);
        $image = $raw === false ? false : @imagecreatefromstring($raw);
        if ($image === false) {
            return null;
        }

        if (function_exists('exif_read_data') && $info[2] === IMAGETYPE_JPEG) {
            $exif = @exif_read_data($source);
            $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
            $rotated = match ($orientation) {
                3 => imagerotate($image, 180, 0),
                6 => imagerotate($image, -90, 0),
                8 => imagerotate($image, 90, 0),
                default => false,
            };
            if ($rotated !== false) {
                $image = $rotated;
            }
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, self::MAX_EDGE / max($width, $height));
        if ($scale < 1.0) {
            $scaled = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
            if ($scaled !== false) {
                $image = $scaled;
            }
        }

        foreach ([90, 80, 70, 60, 50] as $quality) {
            ob_start();
            imagejpeg($image, null, $quality);
            $bytes = (string) ob_get_clean();
            if (strlen($bytes) <= self::MAX_BYTES) {
                return file_put_contents($target, $bytes) === false ? null : $target;
            }
        }

        return null;
    }
}
