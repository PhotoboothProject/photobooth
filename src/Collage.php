<?php

namespace Photobooth;

use GdImage;
use Photobooth\Dto\CollageConfig;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use Psr\Log\LoggerInterface;

class Collage
{
    public const EDITOR_LAYOUT_FILE = 'private/collage.json';

    public static int $collageHeight = 0;
    public static int $collageWidth = 0;
    public static bool $drawDashedLine = false;
    public static string $pictureOrientation = '';
    public static bool $rotateAfterCreation = false;
    public static string $layoutPath = '';

    private static function normalizeLayoutId(string $layoutId): ?string
    {
        $layoutId = trim($layoutId);
        if ($layoutId === '') {
            return null;
        }

        if (str_contains($layoutId, "\0")) {
            return null;
        }

        if (str_contains($layoutId, '/') || str_contains($layoutId, '\\')) {
            return null;
        }

        return $layoutId;
    }

    private static function isLayoutsPath(string $path): bool
    {
        $layoutsDir = realpath(PathUtility::getAbsolutePath('private/collage/layouts'));
        if ($layoutsDir === false) {
            return false;
        }
        $layoutsRoot = rtrim($layoutsDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $layoutsRoot);
    }

    private static function isThemeLayoutsPath(string $path, string $themeName): bool
    {
        if ($themeName === '') {
            return false;
        }
        $themeDir = realpath(PathUtility::getAbsolutePath('private/themes/' . $themeName . '/collage'));
        if ($themeDir === false) {
            return false;
        }
        $themeRoot = rtrim($themeDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($path, $themeRoot);
    }

    /**
     * @param list<string> $candidates
     * @param array<string, string> $stagedFiles
     * @return array{string, string}|null
     */
    private static function findLayoutFile(array $candidates, bool $modern, array $stagedFiles, ?string $themeName = null): ?array
    {
        foreach ($candidates as $relativePath) {
            $path = $stagedFiles[$relativePath] ?? PathUtility::getAbsolutePath($relativePath);
            if ($modern) {
                $realPath = is_file($path) ? realpath($path) : false;
                if ($realPath === false || !self::isLayoutsPath($realPath)) {
                    continue;
                }
                $path = $realPath;
            } elseif ($themeName !== null) {
                if (isset($stagedFiles[$relativePath])) {
                    if (!is_file($path)) {
                        continue;
                    }
                } else {
                    $realPath = is_file($path) ? realpath($path) : false;
                    if ($realPath === false || !self::isThemeLayoutsPath($realPath, $themeName)) {
                        continue;
                    }
                    $path = $realPath;
                }
            } elseif (!file_exists($path)) {
                continue;
            }
            return [$path, $relativePath];
        }

        return null;
    }

    public static function reset(): void
    {
        self::$collageHeight = 0;
        self::$collageWidth = 0;
        self::$drawDashedLine = false;
        self::$pictureOrientation = '';
        self::$rotateAfterCreation = false;
        self::$layoutPath = '';
    }

    public static function parseBoolean(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['enabled', 'true', '1', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($normalized, ['disabled', 'false', '0', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return (bool) $value;
    }

    /**
     * Calculate collage limit based on layout definition and placeholder settings.
     *
     * @return array{limit:int, placeholderEnabled:bool}
     */
    public static function calculateLimit(
        array $collageConfig,
        ?LoggerInterface $logger = null,
        ?string $themeName = null
    ): array {
        $layout = $collageConfig['layout'] ?? '';
        if ($layout instanceof \BackedEnum) {
            $layout = (string) $layout->value;
        } else {
            $layout = (string) $layout;
        }
        $orientation = (string) ($collageConfig['orientation'] ?? 'landscape');
        $placeholderEnabled = self::parseBoolean($collageConfig['placeholder'] ?? false);
        $placeholderPosition = (int) ($collageConfig['placeholderposition'] ?? 0);
        $placeholderPath = $collageConfig['placeholderpath'] ?? null;

        $fallbackLimit = (int) ($collageConfig['limit'] ?? 1);
        if ($fallbackLimit < 1) {
            $fallbackLimit = 1;
        }
        $limit = $fallbackLimit;
        $logger = $logger ?? LoggerService::getInstance()->getLogger('main');

        [$collageConfigFilePath, $collageJson] = self::readLayout($layout, $orientation, [], $themeName);

        if ($collageConfigFilePath !== null) {
            if (is_array($collageJson)) {
                $layoutConfigArray = !empty($collageJson['layout'])
                    ? $collageJson['layout']
                    : $collageJson;

                if (array_key_exists('placeholder', $collageJson)) {
                    $placeholderEnabled = self::parseBoolean($collageJson['placeholder']);
                }
                if (isset($collageJson['placeholderposition'])) {
                    $placeholderPosition = (int) $collageJson['placeholderposition'];
                }
                if (array_key_exists('placeholderpath', $collageJson) && is_string($collageJson['placeholderpath']) && trim($collageJson['placeholderpath']) !== '') {
                    $placeholderPath = trim($collageJson['placeholderpath']);
                }

                if (str_starts_with($layout, '2x')) {
                    $limit = (int) ceil(count($layoutConfigArray) / 2);
                } else {
                    $limit = count($layoutConfigArray);
                }

                if ($placeholderEnabled) {
                    if ($placeholderPosition > 0 && $placeholderPosition <= $limit) {
                        $limit--;
                    } else {
                        $placeholderEnabled = false;
                        $logger->debug('Placeholder position not in range. Placeholder disabled.');
                    }

                    if ($placeholderPath === null || $placeholderPath === '') {
                        $placeholderEnabled = false;
                        $logger->debug('Collage Placeholder is empty. Collage Placeholder disabled.');
                    }
                }
            } else {
                $logger->debug('No valid collage json found. Collage disabled.');
            }
        }

        if ($limit < 1) {
            $limit = $fallbackLimit;
            $placeholderEnabled = false;
            $logger->debug('Invalid collage limit, must be 1 or greater. Collage disabled.');
        }

        return [
            'limit' => $limit,
            'placeholderEnabled' => $placeholderEnabled,
        ];
    }

    public static function getCollageConfigPath(string $collageLayout, string $pictureOrientation, ?string $themeName = null): ?string
    {
        return self::findCollageConfigFile($collageLayout, $pictureOrientation, [], $themeName)[0] ?? null;
    }

    public static function normalizeThemeName(?string $themeName): string
    {
        $name = trim((string) $themeName);
        if ($name === '' || preg_match('/^[a-zA-Z0-9_\-]+$/', $name) !== 1) {
            return '';
        }

        return $name;
    }

    /**
     * Resolve the currently active theme name from the configuration.
     * Used to look up theme-local collage layouts first.
     */
    public static function getCurrentThemeName(): string
    {
        try {
            $config = \Photobooth\Service\ConfigurationService::getInstance()->getConfiguration();
            $name = (string) ($config['theme']['current'] ?? '');
        } catch (\Throwable) {
            $name = '';
        }

        return self::normalizeThemeName($name);
    }

    /**
     * Project-relative path of the collage generator's layout file.
     * Inside a theme the editor prefers an existing orientation-specific copy
     * and otherwise targets private/themes/<theme>/collage/collage.json.
     */
    public static function getEditorLayoutPath(?string $orientation = null, ?string $themeName = null): string
    {
        $resolvedTheme = $themeName === null ? self::getCurrentThemeName() : self::normalizeThemeName($themeName);
        if ($resolvedTheme !== '') {
            $file = basename(self::EDITOR_LAYOUT_FILE);
            if (in_array($orientation, ['landscape', 'portrait'], true)) {
                $orientationPath = 'private/themes/' . $resolvedTheme . '/collage/' . $orientation . '/' . $file;
                if (is_file(PathUtility::getAbsolutePath($orientationPath))) {
                    return $orientationPath;
                }
            }

            return 'private/themes/' . $resolvedTheme . '/collage/' . $file;
        }

        return self::EDITOR_LAYOUT_FILE;
    }

    /**
     * @param array<string, string> $stagedFiles
     * @return array{string, string}|null
     */
    private static function findCollageConfigFile(string $collageLayout, string $pictureOrientation, array $stagedFiles = [], ?string $themeName = null): ?array
    {
        $layoutId = self::normalizeLayoutId($collageLayout);
        if ($layoutId === null) {
            return null;
        }

        $layoutName = str_ends_with($layoutId, '.json') ? substr($layoutId, 0, -5) : $layoutId;

        self::$drawDashedLine = str_starts_with($layoutName, '2x');

        $resolvedTheme = $themeName === null ? self::getCurrentThemeName() : self::normalizeThemeName($themeName);
        $candidates = self::getCollageConfigCandidates($layoutId, $pictureOrientation, $resolvedTheme);
        $file = self::findLayoutFile($candidates['theme'], false, $stagedFiles, $resolvedTheme)
            ?? self::findLayoutFile($candidates['layouts'], true, $stagedFiles)
            ?? self::findLayoutFile($candidates['legacy'], false, $stagedFiles);
        if ($file !== null) {
            self::$layoutPath = $file[0];
        }
        return $file;
    }

    /** @return array{theme: list<string>, layouts: list<string>, legacy: list<string>} */
    public static function getCollageConfigCandidates(string $layoutId, string $orientation, ?string $themeName = null): array
    {
        $layoutId = self::normalizeLayoutId($layoutId);
        if ($layoutId === null) {
            return ['theme' => [], 'layouts' => [], 'legacy' => []];
        }

        $file = str_ends_with($layoutId, '.json') ? $layoutId : $layoutId . '.json';

        $resolvedTheme = $themeName === null ? self::getCurrentThemeName() : self::normalizeThemeName($themeName);
        $themeCandidates = $resolvedTheme !== '' ? [
            'private/themes/' . $resolvedTheme . '/collage/' . $orientation . '/' . $file,
            'private/themes/' . $resolvedTheme . '/collage/' . $file,
        ] : [];

        return [
            'theme' => $themeCandidates,
            'layouts' => [
                'private/collage/layouts/' . $orientation . '/' . $file,
                'private/collage/layouts/' . $file,
            ],
            'legacy' => [
                'private/collage/' . $orientation . '/' . $file,
                'private/collage/' . $file,
                'private/' . $file,
                'template/collage/' . $orientation . '/' . $file,
                'template/collage/' . $file,
            ],
        ];
    }

    public static function getTextPositionKey(string $layout, string $orientation): string
    {
        return $orientation . ':' . rawurlencode($layout);
    }

    public static function usesEditorLayout(string $layout, string $orientation, ?string $themeName = null): bool
    {
        [$path] = self::readLayout($layout, $orientation, [], $themeName);
        return self::isEditorLayout($layout, $path, $orientation, $themeName);
    }

    private static function isEditorLayout(string $layout, ?string $path, ?string $orientation = null, ?string $themeName = null): bool
    {
        if ($path === null) {
            return in_array(trim($layout), ['collage', 'collage.json'], true);
        }
        $editorPath = realpath(PathUtility::getAbsolutePath(self::EDITOR_LAYOUT_FILE));
        if ($editorPath !== false && realpath($path) === $editorPath) {
            return true;
        }
        $themeEditorPath = realpath(PathUtility::getAbsolutePath(self::getEditorLayoutPath($orientation, $themeName)));
        return $themeEditorPath !== false && realpath($path) === $themeEditorPath;
    }

    /**
     * @param array<string, string> $stagedFiles Temporary files keyed by their future project-relative path.
     * @return array{?string, ?array, ?string}
     */
    public static function readLayout(string $layout, string $orientation, array $stagedFiles = [], ?string $themeName = null): array
    {
        $resolvedTheme = $themeName === null ? self::getCurrentThemeName() : self::normalizeThemeName($themeName);
        $file = self::findCollageConfigFile($layout, $orientation, $stagedFiles, $resolvedTheme);
        if ($file === null) {
            return [null, null, null];
        }

        [$path, $relativePath] = $file;
        $json = json_decode((string) file_get_contents($path), true);
        if (!is_array($json) && self::isThemeLayoutsPath($path, $resolvedTheme)) {
            $candidates = self::getCollageConfigCandidates($layout, $orientation, $resolvedTheme);
            $fallback = self::findLayoutFile($candidates['layouts'], true, $stagedFiles)
                ?? self::findLayoutFile($candidates['legacy'], false, $stagedFiles);
            if ($fallback !== null && $fallback[0] !== $path) {
                [$path, $relativePath] = $fallback;
                self::$layoutPath = $path;
                $json = json_decode((string) file_get_contents($path), true);
            }
        }
        if (!is_array($json) && self::isLayoutsPath($path)) {
            $legacy = self::findLayoutFile(self::getCollageConfigCandidates($layout, $orientation, $resolvedTheme)['legacy'], false, $stagedFiles);
            if ($legacy !== null && $legacy[0] !== $path) {
                [$path, $relativePath] = $legacy;
                self::$layoutPath = $path;
                $json = json_decode((string) file_get_contents($path), true);
            }
        }
        return [$path, is_array($json) ? $json : null, $relativePath];
    }

    public static function createCollage(array $config, array $srcImagePaths, string $destImagePath, ?ImageFilterEnum $filter = null, ?CollageConfig $c = null): bool
    {
        $imageHandler = new Image();
        $imageHandler->jpegQuality = 100;
        $rendered = self::renderCollage($config, $srcImagePaths, $filter, $c, $imageHandler, false);
        if (!isset($rendered[0])) {
            return false;
        }

        $imageHandler->saveJpeg($rendered[0], $destImagePath);
        return true;
    }

    /** @return array{GdImage, ?GdImage}|false */
    public static function renderCollagePreview(array $config, array $srcImagePaths, ?ImageFilterEnum $filter, CollageConfig $c, string $centerText = '', bool $compositeText = false): array|false
    {
        $rendered = self::renderCollage($config, $srcImagePaths, $filter, $c, new Image(), true, $centerText, $compositeText);
        return isset($rendered[0]) ? [$rendered[0], $rendered[1]] : false;
    }

    public static function renderCollageTextPreview(array $config, CollageConfig $c, string $centerText = ''): GdImage|false
    {
        $rendered = self::renderCollage($config, [], null, $c, new Image(), true, $centerText, textOnly: true);
        return $rendered[1] ?? false;
    }

    /** @return array{?GdImage, ?GdImage}|false */
    private static function renderCollage(array $config, array $srcImagePaths, ?ImageFilterEnum $filter, ?CollageConfig $c, Image $imageHandler, bool $preview, string $centerText = '', bool $compositeText = false, bool $textOnly = false): array|false
    {
        if ($c === null) {
            $c = CollageConfigFactory::fromConfig($config);
        }
        self::reset();
        $editImages = [];

        self::$pictureOrientation = $c->collageOrientation;

        [$collageConfigFilePath, $collageJson, $collageConfigRelativePath] = self::readLayout($c->collageLayout, self::$pictureOrientation);
        $collageConfigIsPrivate = is_string($collageConfigRelativePath)
            && str_starts_with(str_replace('\\', '/', $collageConfigRelativePath), 'private/');

        // Save the original admin setting for text on collage
        $adminTextOnCollageEnabled = $c->textOnCollageEnabled;

        if ($collageConfigFilePath !== null) {
            if (is_array($collageJson)) {
                if (isset($collageJson['layout']) && !empty($collageJson['layout'])) {
                    $layoutConfigArray = $collageJson['layout'];

                    if (isset($collageJson['background_color']) && !empty($collageJson['background_color'])) {
                        $c->collageBackgroundColor = $collageJson['background_color'];
                    }

                    if (isset($collageJson['background']) && !empty($collageJson['background'])) {
                        $c->collageBackground = $collageJson['background'];
                    }

                    if (isset($collageJson['width']) && isset($collageJson['height'])) {
                        self::$collageWidth = $collageJson['width'];
                        self::$collageHeight = $collageJson['height'];
                    }

                    if (isset($collageJson['apply_frame']) && in_array($collageJson['apply_frame'], ['once', 'always'])) {
                        $c->collageTakeFrame = $collageJson['apply_frame'];
                    }

                    if (isset($collageJson['frame']) && !empty($collageJson['frame'])) {
                        $c->collageFrame = $collageJson['frame'];
                    }

                    if (array_key_exists('placeholder', $collageJson)) {
                        $overridePlaceholder = self::parseBoolean($collageJson['placeholder']);
                        $slotCount = str_starts_with($c->collageLayout, '2x')
                            ? (int) ceil(count($layoutConfigArray) / 2)
                            : count($layoutConfigArray);
                        if (!$overridePlaceholder) {
                            $c->collagePlaceholder = false;
                            if ($slotCount > 0) {
                                $c->collageLimit = $slotCount;
                            }
                        } else {
                            $c->collagePlaceholder = true;
                            if ($slotCount > 0) {
                                $c->collageLimit = $slotCount;
                            }
                            if (isset($collageJson['placeholderposition'])) {
                                $c->collagePlaceholderPosition = (int) $collageJson['placeholderposition'] - 1;
                            }
                            if (array_key_exists('placeholderpath', $collageJson) && is_string($collageJson['placeholderpath']) && trim($collageJson['placeholderpath']) !== '') {
                                $c->collagePlaceholderPath = trim($collageJson['placeholderpath']);
                            }
                        }
                    }

                    // JSON can only override if admin setting allows text
                    if ($adminTextOnCollageEnabled === 'enabled' && isset($collageJson['text_custom_style'])) {
                        $c->textOnCollageEnabled = $collageJson['text_custom_style'] ? 'enabled' : 'disabled';
                    }

                    if ($c->textOnCollageEnabled === 'enabled') {
                        $c->textOnCollageFontSize = isset($collageJson['text_font_size']) ? $collageJson['text_font_size'] : $c->textOnCollageFontSize;
                        $c->textOnCollageRotation = isset($collageJson['text_rotation']) ? $collageJson['text_rotation'] : $c->textOnCollageRotation;
                        $c->textOnCollageLocationX = isset($collageJson['text_locationx']) ? $collageJson['text_locationx'] : $c->textOnCollageLocationX;
                        $c->textOnCollageLocationY = isset($collageJson['text_locationy']) ? $collageJson['text_locationy'] : $c->textOnCollageLocationY;
                        $c->textOnCollageFontColor = isset($collageJson['text_font_color']) ? $collageJson['text_font_color'] : $c->textOnCollageFontColor;
                        $c->textOnCollageFont = isset($collageJson['text_font']) ? $collageJson['text_font'] : $c->textOnCollageFont;
                        $c->textOnCollageLine1 = array_key_exists('text_line1', $collageJson) ? $collageJson['text_line1'] : $c->textOnCollageLine1;
                        $c->textOnCollageLine2 = array_key_exists('text_line2', $collageJson) ? $collageJson['text_line2'] : $c->textOnCollageLine2;
                        $c->textOnCollageLine3 = array_key_exists('text_line3', $collageJson) ? $collageJson['text_line3'] : $c->textOnCollageLine3;
                        $c->textOnCollageLinespace = isset($collageJson['text_linespace']) ? $collageJson['text_linespace'] : $c->textOnCollageLinespace;
                    }

                    // private/ layouts may disable text or override rotation.
                    // Other layouts keep admin rotation and need allow_selection to disable text.
                    if ($adminTextOnCollageEnabled === 'enabled') {
                        $allowJsonTextOverrides = $c->collageAllowSelection || $collageConfigIsPrivate;
                        if ($allowJsonTextOverrides && isset($collageJson['text_disabled']) && $collageJson['text_disabled'] === true) {
                            $c->textOnCollageEnabled = 'disabled';
                        } elseif (isset($collageJson['text_alignment']) && is_array($collageJson['text_alignment'])) {
                            $ta = $collageJson['text_alignment'];
                            $c->textOnCollageEnabled = 'enabled';

                            $replace = ['x' => (string) self::$collageWidth, 'y' => (string) self::$collageHeight];

                            // Check if zone mode
                            if (isset($ta['mode']) && $ta['mode'] === 'zone') {
                                // Zone mode: store zone parameters for Image::applyTextInZone()
                                $c->textZoneMode = true;
                                $c->textZoneX = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['x'] ?? '0'));
                                $c->textZoneY = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['y'] ?? '0'));
                                $c->textZoneW = isset($ta['w']) ? (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['w'])) : 0;
                                $c->textZoneH = isset($ta['h']) ? (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['h'])) : 0;
                                $c->textZonePadding = isset($ta['padding']) ? (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['padding'])) : 0;
                                $c->textZoneAlign = $ta['align'] ?? 'center';
                                $c->textZoneValign = $ta['valign'] ?? 'middle';
                                $c->textZoneRotation = $c->textOnCollageRotation;
                                if ($collageConfigIsPrivate && isset($ta['rotation'])) {
                                    $c->textZoneRotation = (int) $ta['rotation'];
                                }

                                // In zone mode: ignore admin X/Y values
                                // Keep admin font, color, text lines, fontSize (as start), lineHeight (as factor)
                            } else {
                                // Legacy mode: calculate X/Y position based on alignment
                                $zoneX = Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['x'] ?? '0'));
                                $zoneY = Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['y'] ?? '0'));
                                $zoneW = isset($ta['w']) ? Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['w'])) : 0;
                                $zoneH = isset($ta['h']) ? Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['h'])) : 0;

                                if (isset($ta['fontSize'])) {
                                    $c->textOnCollageFontSize = (int) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['fontSize']));
                                }

                                if ($collageConfigIsPrivate && isset($ta['rotation'])) {
                                    $c->textOnCollageRotation = (int) $ta['rotation'];
                                }

                                if (isset($ta['lineHeight'])) {
                                    $c->textOnCollageLinespace = (int) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $ta['lineHeight']));
                                }

                                $align = $ta['align'] ?? 'start';
                                $valign = $ta['valign'] ?? 'top';

                                if ($align === 'center' || $valign === 'middle') {
                                    $textLines = [];
                                    if ($c->textOnCollageLine1 !== '') {
                                        $textLines[] = $c->textOnCollageLine1;
                                    }
                                    if ($c->textOnCollageLine2 !== '') {
                                        $textLines[] = $c->textOnCollageLine2;
                                    }
                                    if ($c->textOnCollageLine3 !== '') {
                                        $textLines[] = $c->textOnCollageLine3;
                                    }

                                    if (count($textLines) > 0 && file_exists($c->textOnCollageFont)) {
                                        $maxWidth = 0;
                                        foreach ($textLines as $line) {
                                            $bbox = imagettfbbox($c->textOnCollageFontSize, $c->textOnCollageRotation, $c->textOnCollageFont, $line);
                                            if ($bbox) {
                                                $width = abs($bbox[2] - $bbox[0]);
                                                if ($width > $maxWidth) {
                                                    $maxWidth = $width;
                                                }
                                            }
                                        }
                                        $totalHeight = $c->textOnCollageFontSize + (count($textLines) - 1) * $c->textOnCollageLinespace;

                                        if ($align === 'center') {
                                            $c->textOnCollageLocationX = (int) ($zoneX + ($zoneW - $maxWidth) / 2);
                                        } else {
                                            $c->textOnCollageLocationX = (int) $zoneX;
                                        }

                                        if ($valign === 'middle') {
                                            $c->textOnCollageLocationY = (int) ($zoneY + ($zoneH - $totalHeight) / 2 + $c->textOnCollageFontSize);
                                        } else {
                                            $c->textOnCollageLocationY = (int) ($zoneY + $c->textOnCollageFontSize);
                                        }
                                    } else {
                                        $c->textOnCollageLocationX = (int) $zoneX;
                                        $c->textOnCollageLocationY = (int) $zoneY;
                                    }
                                } else {
                                    $c->textOnCollageLocationX = (int) $zoneX;
                                    $c->textOnCollageLocationY = (int) $zoneY;
                                }
                            }
                        }
                    }
                } else {
                    $layoutConfigArray = $collageJson;
                }
            } else {
                return false;
            }
        }

        // If no dimensions given by the layout create Collage based on 300dpi 4x6in
        // Scale collages with the height
        if (self::$collageHeight === 0) {
            self::$collageHeight = 1200;
        }

        if (self::$collageWidth === 0) {
            self::$collageWidth = 1800;
        }

        if ($textOnly) {
            if (empty($layoutConfigArray)) {
                return false;
            }
            return [null, self::renderCollageCaption($config, $c, $imageHandler, $collageConfigFilePath, $layoutConfigArray, $centerText)];
        }

        // colors for background and while rotating jpeg images
        $colorComponents = $imageHandler->getColorComponents($c->collageBackgroundColor);
        list($bg_r, $bg_g, $bg_b) = $colorComponents;
        $bg_color_hex = hexdec(substr($c->collageBackgroundColor, 1));
        if (!is_int($bg_color_hex)) {
            throw new \Exception('Cannot convert the hexadecimal collage background color to its decimal equivalent!');
        }

        // dashedline color on 2x3 and 2x4 collage layouts
        $dashedColorComponents = $imageHandler->getColorComponents($c->collageDashedLineColor);
        list($dashed_r, $dashed_g, $dashed_b) = $dashedColorComponents;

        // validate that there is the correct amount of images
        if (($c->collagePlaceholder && count($srcImagePaths) !== $c->collageLimit - 1) || (!$c->collagePlaceholder && count($srcImagePaths) !== $c->collageLimit)) {
            throw new \Exception('Invalid number of images.');
        }

        //Use offset to reflect image file numbering
        $placeholderOffset = 0;
        $placeholderIndex = $c->collagePlaceholder ? $c->collagePlaceholderPosition : -1;
        for ($i = 0; $i < $c->collageLimit; $i++) {
            if ($i === $placeholderIndex) {
                $editImages[] = PathUtility::getAbsolutePath($c->collagePlaceholderPath);
                $placeholderOffset = 1;
            } else {
                $srcIndex = $i - $placeholderOffset;
                if (!isset($srcImagePaths[$srcIndex])) {
                    throw new \Exception('The file undefined does not exist.');
                }
                if ($srcImagePaths[$srcIndex] instanceof GdImage) {
                    if (!$preview) {
                        throw new \InvalidArgumentException('In-memory GdImage frames are only supported for renderCollagePreview().');
                    }
                    // Accept in-memory GdImage frames so AI collage previews/assembly avoid writing temp files.
                    $editImages[] = $srcImagePaths[$srcIndex];
                    continue;
                }
                if (!file_exists($srcImagePaths[$srcIndex])) {
                    throw new \Exception('The file ' . $srcImagePaths[$srcIndex] . ' does not exist.');
                }
                $path = $srcImagePaths[$srcIndex];
                if (!$preview) {
                    $editfilename = substr($path, 0, -4) . '-edit.jpg';
                    if (!copy($path, $editfilename)) {
                        throw new \Exception('Failed to copy image for editing.');
                    }
                    $path = $editfilename;
                }
                $editImages[] = $path;
            }
        }

        $imageHandler->framePath = Helper::getPrefixedFile($c->collageFrame, $c->collageLayout);
        $imageHandler->frameExtend = false;

        if (!$preview) {
            foreach ($editImages as $i => $path) {
                if ($i === $placeholderIndex) {
                    continue;
                }
                $imageResource = self::preparePicture($path, $i, $c, $filter, $imageHandler);
                if ($imageHandler->imageModified) {
                    $imageHandler->saveJpeg($imageResource, $path);
                    $imageHandler->imageModified = false;
                }
                unset($imageResource);
            }
        }

        if (strpos($c->collageLayout, '2x') === 0) {
            $editImages = array_merge($editImages, $editImages);
        }

        if (self::$collageWidth < 1 || self::$collageHeight < 1) {
            throw new \Exception('Collage dimensions must be positive.');
        }
        $my_collage = imagecreatetruecolor(self::$collageWidth, self::$collageHeight);
        if (!$my_collage instanceof \GdImage) {
            throw new \Exception('Failed to create collage resource.');
        }

        $c->collageBackground = Helper::getPrefixedFile($c->collageBackground, $c->collageLayout);
        if (!empty($c->collageBackground)) {
            $backgroundImage = $imageHandler->createFromImage($c->collageBackground);
            if (!$backgroundImage instanceof \GdImage) {
                throw new \Exception('Failed to create collage background image resource.');
            }
            $backgroundImage = $imageHandler->resizeImage($backgroundImage, self::$collageWidth, self::$collageHeight);
            if (!$backgroundImage instanceof \GdImage) {
                throw new \Exception('Failed to resize collage background image resource.');
            }
            imagecopy($my_collage, $backgroundImage, 0, 0, 0, 0, self::$collageWidth, self::$collageHeight);
            unset($backgroundImage);
        } else {
            $background = imagecolorallocate($my_collage, $bg_r, $bg_g, $bg_b);
            imagefill($my_collage, 0, 0, (int) $background);
        }

        $imageHandler->addPictureApplyFrame = $c->collageTakeFrame === 'always' ? true : false;

        $pictureOptions = [];
        if (isset($layoutConfigArray)) {
            foreach ($layoutConfigArray as $layoutConfig) {
                if (!is_array($layoutConfig) || count($layoutConfig) < 5 || count($layoutConfig) > 6) {
                    return false;
                }

                $singlePictureOptions = [];
                for ($j = 0; $j < count($layoutConfig); $j++) {
                    $processed = $layoutConfig[$j];
                    if ($j !== 5) {
                        $value = str_replace(['x', 'y'], [(string) self::$collageWidth, (string) self::$collageHeight], $layoutConfig[$j]);
                        $processed = Helper::doMath($value);
                    }
                    $singlePictureOptions[] = $processed;
                }
                $pictureOptions[] = $singlePictureOptions;
            }
        }

        if (empty($pictureOptions)) {
            throw new \Exception('Failed to get picture options.');
        }

        foreach ($pictureOptions as $i => $singlePictureOptions) {
            $sourceIndex = $i % $c->collageLimit;
            $tmpImg = $preview || $sourceIndex === $placeholderIndex
                ? self::preparePicture($editImages[$i], $sourceIndex, $c, $filter, $imageHandler)
                : ($editImages[$i] instanceof GdImage ? $editImages[$i] : $imageHandler->createFromImage($editImages[$i]));
            if (!$tmpImg instanceof GdImage) {
                throw new \Exception('Failed to create tmp image resource.');
            }
            $imageHandler->setAddPictureOptions(
                (int)$singlePictureOptions[0],
                (int)$singlePictureOptions[1],
                (int)$singlePictureOptions[2],
                (int)$singlePictureOptions[3],
                (int)$singlePictureOptions[4],
                isset($singlePictureOptions[5]) ? (bool)$singlePictureOptions[5] : null
            );

            $imageHandler->addPicture($tmpImg, $my_collage);
            unset($tmpImg);
        }

        if (self::$drawDashedLine == true) {
            self::$collageWidth = (int) imagesx($my_collage);
            self::$collageHeight = (int) imagesy($my_collage);
            $imageHandler->dashedLineColor = (string) imagecolorallocate($my_collage, $dashed_r, $dashed_g, $dashed_b);
            $replace = ['x' => (string) self::$collageWidth, 'y' => (string) self::$collageHeight];
            if (self::$pictureOrientation === 'portrait') {
                $midY = self::$collageHeight / 2;
                if (is_array($layoutConfigArray)) {
                    $layoutCount = count($layoutConfigArray);
                    $uniquePhotoCount = (int) ($layoutCount / 2);
                    $topMax = null;
                    $bottomMin = null;

                    for ($i = 0; $i < $layoutCount; $i++) {
                        $entry = $layoutConfigArray[$i];
                        if (!is_array($entry) || count($entry) < 4) {
                            continue;
                        }
                        $y = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $entry[1]));
                        $h = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $entry[3]));
                        if ($i < $uniquePhotoCount) {
                            $topMax = $topMax === null ? ($y + $h) : max($topMax, $y + $h);
                        } else {
                            $bottomMin = $bottomMin === null ? $y : min($bottomMin, $y);
                        }
                    }

                    if ($topMax !== null && $bottomMin !== null) {
                        $midY = ($topMax + $bottomMin) / 2;
                    }
                }
                $imageHandler->dashedLineStartX = intval(self::$collageWidth * 0.03);
                $imageHandler->dashedLineStartY = (int) round($midY);
                $imageHandler->dashedLineEndX = intval(self::$collageWidth * 0.97);
                $imageHandler->dashedLineEndY = (int) round($midY);
            } else {
                $midX = self::$collageWidth / 2;
                if (is_array($layoutConfigArray)) {
                    $layoutCount = count($layoutConfigArray);
                    $uniquePhotoCount = (int) ($layoutCount / 2);
                    $leftMax = null;
                    $rightMin = null;

                    for ($i = 0; $i < $layoutCount; $i++) {
                        $entry = $layoutConfigArray[$i];
                        if (!is_array($entry) || count($entry) < 4) {
                            continue;
                        }
                        $x = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $entry[0]));
                        $w = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $entry[2]));
                        if ($i < $uniquePhotoCount) {
                            $leftMax = $leftMax === null ? ($x + $w) : max($leftMax, $x + $w);
                        } else {
                            $rightMin = $rightMin === null ? $x : min($rightMin, $x);
                        }
                    }

                    if ($leftMax !== null && $rightMin !== null) {
                        $midX = ($leftMax + $rightMin) / 2;
                    }
                }
                $imageHandler->dashedLineStartX = (int) round($midX);
                $imageHandler->dashedLineStartY = 0;
                $imageHandler->dashedLineEndX = (int) round($midX);
                $imageHandler->dashedLineEndY = intval(self::$collageHeight);
            }
            $imageHandler->drawDashedLine($my_collage);
        }

        if ($c->collageTakeFrame === 'once') {
            $my_collage = $imageHandler->applyFrame($my_collage);
        }

        $textLayer = self::renderCollageCaption(
            $config,
            $c,
            $imageHandler,
            $collageConfigFilePath,
            $layoutConfigArray ?? [],
            $centerText,
            $preview ? null : $my_collage
        );
        if ($compositeText && $textLayer !== null) {
            imagealphablending($my_collage, true);
            imagecopy($my_collage, $textLayer, 0, 0, 0, 0, imagesx($my_collage), imagesy($my_collage));
            $textLayer = null;
        }

        // Rotate image if needed
        if (self::$rotateAfterCreation) {
            $my_collage = imagerotate($my_collage, -90, $bg_color_hex);
            if (!$my_collage instanceof \GdImage) {
                throw new \Exception('Failed to rotate collage resource after creation.');
            }
        }

        if (!$preview) {
            for ($i = 0; $i < $c->collageLimit; $i++) {
                if ($i !== $placeholderIndex && is_string($editImages[$i])) {
                    unlink($editImages[$i]);
                }
            }
        }

        return [$my_collage, $textLayer];
    }

    private static function renderCollageCaption(array $config, CollageConfig $c, Image $imageHandler, ?string $collageConfigFilePath, array $layoutConfigArray, string $centerText, ?GdImage $image = null): ?GdImage
    {
        if ($c->textOnCollageEnabled !== 'enabled') {
            return null;
        }

        $positionKey = self::getTextPositionKey($c->collageLayout, $c->collageOrientation);
        $text = self::isEditorLayout($c->collageLayout, $collageConfigFilePath)
            ? null
            : ($config['textoncollage']['layout_text_positions'][$positionKey] ?? null);
        if ($text !== null) {
            $c->textOnCollageLine1 = $text['line1'] ?? $c->textOnCollageLine1;
            $c->textOnCollageLine2 = $text['line2'] ?? $c->textOnCollageLine2;
            $c->textOnCollageLine3 = $text['line3'] ?? $c->textOnCollageLine3;
            $c->textOnCollageFontSize = $text['font_size'] ?? $c->textOnCollageFontSize;
            $c->textOnCollageLinespace = $text['linespace'] ?? $c->textOnCollageLinespace;
            $c->textOnCollageRotation = $text['rotation'] ?? $c->textOnCollageRotation;
            if ($c->textZoneMode) {
                $c->textZoneX = $text['locationx'];
                $c->textZoneY = $text['locationy'];
            } else {
                $c->textOnCollageLocationX = $text['locationx'];
                $c->textOnCollageLocationY = $text['locationy'];
            }
        }

        $imageHandler->setPhotoTextOptions([
            'font_size' => $c->textOnCollageFontSize,
            'linespace' => $c->textOnCollageLinespace,
            'locationx' => $c->textOnCollageLocationX,
            'locationy' => $c->textOnCollageLocationY,
            'rotation' => $c->textOnCollageRotation,
            'font_color' => $c->textOnCollageFontColor,
            'font' => $c->textOnCollageFont,
            'line1' => $c->textOnCollageLine1,
            'line2' => $c->textOnCollageLine2,
            'line3' => $c->textOnCollageLine3,
        ]);

        // Set zone mode properties if enabled
        $imageHandler->textZoneMode = $c->textZoneMode;
        if ($c->textZoneMode) {
            if (isset($text['rotation'])) {
                $c->textZoneRotation = (int) $text['rotation'];
            }
            $imageHandler->textZoneX = $c->textZoneX;
            $imageHandler->textZoneY = $c->textZoneY;
            $imageHandler->textZoneW = $c->textZoneW;
            $imageHandler->textZoneH = $c->textZoneH;
            $imageHandler->textZonePadding = $c->textZonePadding;
            $imageHandler->textZoneAlign = $c->textZoneAlign;
            $imageHandler->textZoneValign = $c->textZoneValign;
            $imageHandler->textZoneRotation = $c->textZoneRotation;
        }

        $repeatX = $repeatY = 0;
        $duplicate = str_starts_with($c->collageLayout, '2x');
        if ($duplicate) {
            $horizontal = self::$pictureOrientation === 'landscape';
            $axis = $horizontal ? 0 : 1;
            $shift = (int) (($horizontal ? self::$collageWidth : self::$collageHeight) / 2);
            if ($layoutConfigArray !== []) {
                $layoutCount = count($layoutConfigArray);
                $uniquePhotoCount = (int) ($layoutCount / 2);
                $first = $second = null;
                $replace = ['x' => (string) self::$collageWidth, 'y' => (string) self::$collageHeight];
                for ($index = 0; $index < $layoutCount; $index++) {
                    $entry = $layoutConfigArray[$index] ?? null;
                    if (!is_array($entry) || count($entry) < 2) {
                        continue;
                    }
                    $coordinate = (float) Helper::doMath(str_replace(array_keys($replace), array_values($replace), $entry[$axis]));
                    if ($index < $uniquePhotoCount) {
                        $first = $first === null ? $coordinate : min($first, $coordinate);
                    } else {
                        $second = $second === null ? $coordinate : min($second, $coordinate);
                    }
                }
                if ($first !== null && $second !== null) {
                    $shift = (int) round($second - $first);
                }
            }
            $repeatX = $horizontal ? $shift : 0;
            $repeatY = $horizontal ? 0 : $shift;
        }

        if ($image === null) {
            $textCanvas = $imageHandler->renderTextLayerForSize(self::$collageWidth, self::$collageHeight, $centerText, $repeatX, $repeatY);
            $c->textOnCollageLocationX = $imageHandler->fontLocationX;
            $c->textOnCollageLocationY = $imageHandler->fontLocationY;
            $c->textZoneX = $imageHandler->textZoneX;
            $c->textZoneY = $imageHandler->textZoneY;
        } else {
            $textCanvas = $image;
            $imageHandler->applyText($textCanvas);
        }

        if ($duplicate) {
            $imageHandler->fontLocationX += $repeatX;
            $imageHandler->fontLocationY += $repeatY;
            $imageHandler->textZoneX += $repeatX;
            $imageHandler->textZoneY += $repeatY;
            $imageHandler->applyText($textCanvas);
        }

        return $image === null ? $textCanvas : null;
    }

    private static function preparePicture(string|GdImage $path, int $index, CollageConfig $c, ?ImageFilterEnum $filter, Image $imageHandler): GdImage
    {
        if ($path instanceof GdImage) {
            // Clone so repeated slots (e.g. double-strip layouts) are not flipped/filtered twice in place.
            $w = imagesx($path);
            $h = imagesy($path);
            $image = imagecreatetruecolor($w, $h);
            if (!$image instanceof GdImage) {
                throw new \Exception('Failed to clone image resource.');
            }
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagecopy($image, $path, 0, 0, 0, 0, $w, $h);
            imagealphablending($image, true);
        } else {
            $image = $imageHandler->createFromImage($path);
        }
        if (!$image instanceof GdImage) {
            throw new \Exception('Failed to create image resource.');
        }

        if ($c->pictureFlip !== 'off' && (!$c->collagePlaceholder || $c->collagePlaceholderPosition !== $index)) {
            if ($c->pictureFlip === 'flip-horizontal') {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            } elseif ($c->pictureFlip === 'flip-vertical') {
                imageflip($image, IMG_FLIP_VERTICAL);
            } elseif ($c->pictureFlip === 'flip-both') {
                imageflip($image, IMG_FLIP_BOTH);
            }
            $imageHandler->imageModified = true;
        }

        if ($filter !== null && $filter !== ImageFilterEnum::PLAIN) {
            ImageUtility::applyFilter($filter, $image);
            $imageHandler->imageModified = true;
        }

        if ($c->pictureRotation !== 0) {
            $image = $imageHandler->rotateResizeImage(image: $image, degrees: $c->pictureRotation, bgColor: $c->collageBackgroundColor);
            if (!$image instanceof GdImage) {
                throw new \Exception('Failed to rotate and resize image resource.');
            }
        }

        if ($c->collagePolaroidEffect === 'enabled') {
            $imageHandler->polaroidRotation = $c->collagePolaroidRotation;
            $image = $imageHandler->effectPolaroid($image);
        }

        return $image;
    }

    public static function getCollageFiles(array $collage, string $filename_tmp, string $file, array $srcImages): array
    {
        $collageBasename = substr($filename_tmp, 0, -4);
        $singleImageBase = substr($file, 0, -4);

        $collageSrcImagePaths = [];

        for ($i = 0; $i < $collage['limit']; $i++) {
            $collageSrcImagePaths[] = $collageBasename . '-' . $i . '.jpg';
            if ($collage['keep_single_images']) {
                $srcImages[] = $singleImageBase . '-' . $i . '.jpg';
            }
        }
        return [$collageSrcImagePaths, $srcImages];
    }
}
