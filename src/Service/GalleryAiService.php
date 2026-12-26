<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Ai\GalleryPublisher;
use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;

final class GalleryAiService
{
    /**
     * @param array<string, mixed> $config
     */
    public static function isGalleryAiEnabled(array $config): bool
    {
        $aiConfig = is_array($config['ai'] ?? null) ? $config['ai'] : [];

        return !empty($aiConfig['enabled']) && !empty($aiConfig['gallery_button']);
    }

    /**
     * Resolves the pre-processed non-AI original filename in data/tmp for a gallery image.
     *
     * @param array<string, mixed> $config
     * @return array{enabled: bool, available: bool, originalFile: ?string, sourceStyle: string}
     */
    public static function resolveOriginalInTmp(string $galleryFile, array $config = [], ?string $tmpDir = null): array
    {
        if ($config !== [] && !self::isGalleryAiEnabled($config)) {
            return [
                'enabled' => false,
                'available' => false,
                'originalFile' => null,
                'sourceStyle' => 'photo',
            ];
        }

        $clean = basename(str_replace('\\', '/', $galleryFile));
        if (
            $clean === ''
            || $clean !== $galleryFile
            || preg_match('/^[A-Za-z0-9._-]+$/', $clean) !== 1
            || preg_match('/\.(jpe?g|png|webp)$/i', $clean) !== 1
        ) {
            return [
                'enabled' => true,
                'available' => false,
                'originalFile' => null,
                'sourceStyle' => 'photo',
            ];
        }

        $stem = pathinfo($clean, PATHINFO_FILENAME);
        $ext = pathinfo($clean, PATHINFO_EXTENSION);
        $candidates = [];

        if (preg_match('/^(.+)_ai_([a-z0-9-]+)$/D', $stem, $matches) === 1) {
            $originalBase = $matches[1];
            $candidates[] = $originalBase . '.' . $ext;
            if (strtolower($ext) !== 'jpg') {
                $candidates[] = $originalBase . '.jpg';
            }
        } else {
            $originalBase = $stem;
            $candidates[] = $clean;
        }

        $root = realpath($tmpDir ?? FolderEnum::TEMP->absolute());
        if ($root === false || !is_dir($root)) {
            return [
                'enabled' => true,
                'available' => false,
                'originalFile' => null,
                'sourceStyle' => 'photo',
            ];
        }

        $rootPrefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $matchedCandidate = null;
        foreach ($candidates as $candidate) {
            if (self::isAiFilename($candidate)) {
                continue;
            }
            if (self::resolveSafeFile($rootPrefix, $candidate) !== null) {
                $matchedCandidate = $candidate;
                break;
            }
        }

        if ($matchedCandidate === null) {
            return [
                'enabled' => true,
                'available' => false,
                'originalFile' => null,
                'sourceStyle' => 'photo',
            ];
        }

        $origExt = pathinfo($matchedCandidate, PATHINFO_EXTENSION) ?: 'jpg';
        $hasConfig = $config !== [];
        $aiConfig = is_array($config['ai'] ?? null) ? $config['ai'] : [];

        if (self::resolveSafeFile($rootPrefix, $originalBase . '-0.' . $origExt) !== null) {
            if ($hasConfig && empty($aiConfig['enable_collage'])) {
                return [
                    'enabled' => true,
                    'available' => false,
                    'originalFile' => null,
                    'sourceStyle' => 'collage',
                ];
            }

            if (isset($config['collage']) && is_array($config['collage'])) {
                $layout = $config['collage']['layout'] ?? '';
                $layout = $layout instanceof \BackedEnum ? (string) $layout->value : (string) $layout;
                $orientation = (string) ($config['collage']['orientation'] ?? 'landscape');
                if (Collage::readLayout($layout, $orientation)[1] === null) {
                    return [
                        'enabled' => true,
                        'available' => false,
                        'originalFile' => null,
                        'sourceStyle' => 'collage',
                    ];
                }
                $limit = Collage::calculateLimit($config['collage'])['limit'];
            } else {
                $collageSettings = GalleryPublisher::collageSettings(null);
                if ($collageSettings === null) {
                    return [
                        'enabled' => true,
                        'available' => false,
                        'originalFile' => null,
                        'sourceStyle' => 'collage',
                    ];
                }
                $limit = (int) ($collageSettings['limit'] ?? 4);
            }

            if ($limit < 1) {
                $limit = 1;
            }

            for ($i = 0; $i < $limit; $i++) {
                if (self::resolveSafeFile($rootPrefix, $originalBase . '-' . $i . '.' . $origExt) === null) {
                    return [
                        'enabled' => true,
                        'available' => false,
                        'originalFile' => null,
                        'sourceStyle' => 'collage',
                    ];
                }
            }

            if (self::resolveSafeFile($rootPrefix, $originalBase . '-' . $limit . '.' . $origExt) !== null) {
                return [
                    'enabled' => true,
                    'available' => false,
                    'originalFile' => null,
                    'sourceStyle' => 'collage',
                ];
            }

            return [
                'enabled' => true,
                'available' => true,
                'originalFile' => $matchedCandidate,
                'sourceStyle' => 'collage',
            ];
        }

        if ($hasConfig && array_key_exists('enable_picture', $aiConfig) && empty($aiConfig['enable_picture'])) {
            return [
                'enabled' => true,
                'available' => false,
                'originalFile' => null,
                'sourceStyle' => 'photo',
            ];
        }

        return [
            'enabled' => true,
            'available' => true,
            'originalFile' => $matchedCandidate,
            'sourceStyle' => 'photo',
        ];
    }

    private static function isAiFilename(string $filename): bool
    {
        $stem = pathinfo($filename, PATHINFO_FILENAME);

        return preg_match('/^(.+)_ai_([a-z0-9-]+)$/D', $stem) === 1;
    }

    private static function resolveSafeFile(string $rootPrefix, string $filename): ?string
    {
        $real = realpath($rootPrefix . $filename);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }
        if (!str_starts_with($real, $rootPrefix)) {
            return null;
        }

        return $real;
    }
}
