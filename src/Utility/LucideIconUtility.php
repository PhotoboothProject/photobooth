<?php

namespace Photobooth\Utility;

final class LucideIconUtility
{
    private static ?array $iconNames = null;

    /**
     * @return string[]
     */
    public static function getIconNames(): array
    {
        if (self::$iconNames !== null) {
            return self::$iconNames;
        }

        $iconsPath = PathUtility::getAbsolutePath('node_modules/lucide/dist/esm/icons');
        if (!is_dir($iconsPath)) {
            $bundledManifest = PathUtility::getAbsolutePath('resources/lucide-icons.json');
            if (is_file($bundledManifest)) {
                $decoded = json_decode((string) file_get_contents($bundledManifest), true);
                if (is_array($decoded) && count($decoded) > 0) {
                    $manifestIcons = array_values(array_unique(array_filter($decoded, 'is_string')));
                    sort($manifestIcons, SORT_STRING);
                    self::$iconNames = $manifestIcons;
                    return self::$iconNames;
                }
            }
            self::$iconNames = self::getFallbackIcons();
            return self::$iconNames;
        }

        $icons = [];
        $files = scandir($iconsPath);
        if (is_array($files)) {
            foreach ($files as $file) {
                if (!str_ends_with($file, '.mjs')) {
                    continue;
                }

                $name = substr($file, 0, -4);
                if ($name !== '') {
                    $icons[] = $name;
                }
            }
        }

        if (count($icons) === 0) {
            self::$iconNames = self::getFallbackIcons();
            return self::$iconNames;
        }

        sort($icons, SORT_STRING);
        self::$iconNames = array_values(array_unique($icons));
        return self::$iconNames;
    }

    private static function getFallbackIcons(): array
    {
        return [
            'camera',
            'camera-off',
            'heart',
            'heart-pulse',
            'party-popper',
            'gift',
            'cake',
            'tree-pine',
            'snowflake',
            'users',
            'anchor',
            'apple',
            'cog',
        ];
    }
}
