<?php

namespace Photobooth\Utility;

use Photobooth\Collage;
use Photobooth\Helper;

class CollagePreviewUtility
{
    public static function evaluateExpression(string $expr, float $x, float $y): float
    {
        $expr = str_replace(['x', 'y'], [(string) $x, (string) $y], $expr);

        try {
            if (preg_match('/^[\d\.\+\-\*\/\(\)\s]+$/', $expr)) {
                return (float) eval("return $expr;");
            }
        } catch (\Throwable) {
            return 0.0;
        }

        return (float) $expr;
    }

    public static function loadLayoutData(string $layoutId, string $orientation = 'landscape', bool $allowFallbackOrientation = false): ?array
    {
        $jsonPath = Collage::getCollageConfigPath($layoutId, $orientation);
        if (($jsonPath === null || !is_file($jsonPath)) && $allowFallbackOrientation) {
            $fallbackOrientation = $orientation === 'landscape' ? 'portrait' : 'landscape';
            $jsonPath = Collage::getCollageConfigPath($layoutId, $fallbackOrientation);
        }

        if ($jsonPath === null || !is_file($jsonPath)) {
            return null;
        }

        $jsonContent = file_get_contents($jsonPath);
        if ($jsonContent === false) {
            return null;
        }

        $data = json_decode($jsonContent, true);
        if (!is_array($data)) {
            return null;
        }

        if (isset($data['layout']) && is_array($data['layout'])) {
            return $data;
        }

        if (isset($data[0]) && is_array($data[0])) {
            return ['layout' => $data];
        }

        return null;
    }

    public static function resolveAsset(string $path, string $layoutId, bool $allowPrefix = true): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }
        if (PathUtility::isUrl($path)) {
            $scheme = strtolower((string) parse_url($path, PHP_URL_SCHEME));
            return filter_var($path, FILTER_VALIDATE_URL) !== false && in_array($scheme, ['http', 'https'], true) ? $path : '';
        }

        $abs = PathUtility::getAbsolutePath($path);
        if ($allowPrefix) {
            $abs = Helper::getPrefixedFile($abs, $layoutId);
        }
        $root = rtrim((string) realpath(PathUtility::getRootPath()), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $real = is_file($abs) ? realpath($abs) : false;
        if ($real === false || !str_starts_with($real, $root)) {
            return '';
        }

        return PathUtility::getPublicPath(PathUtility::toProjectRelative($real));
    }

    /**
     * @return list<array{x: float, y: float, w: float, h: float, num: int, rot: float}>
     */
    private static function defaultPositions(string $orientation): array
    {
        return $orientation === 'portrait'
            ? [
                ['x' => 0.0, 'y' => 0.0, 'w' => 60.0, 'h' => 90.0, 'num' => 1, 'rot' => 0.0],
                ['x' => 60.0, 'y' => 0.0, 'w' => 60.0, 'h' => 90.0, 'num' => 2, 'rot' => 0.0],
                ['x' => 0.0, 'y' => 90.0, 'w' => 60.0, 'h' => 90.0, 'num' => 3, 'rot' => 0.0],
                ['x' => 60.0, 'y' => 90.0, 'w' => 60.0, 'h' => 90.0, 'num' => 4, 'rot' => 0.0],
            ]
            : [
                ['x' => 0.0, 'y' => 0.0, 'w' => 90.0, 'h' => 60.0, 'num' => 1, 'rot' => 0.0],
                ['x' => 90.0, 'y' => 0.0, 'w' => 90.0, 'h' => 60.0, 'num' => 2, 'rot' => 0.0],
                ['x' => 0.0, 'y' => 60.0, 'w' => 90.0, 'h' => 60.0, 'num' => 3, 'rot' => 0.0],
                ['x' => 90.0, 'y' => 60.0, 'w' => 90.0, 'h' => 60.0, 'num' => 4, 'rot' => 0.0],
            ];
    }

    public static function buildPreviewSvg(
        string $layoutId,
        ?array $layoutData,
        string $orientation = 'landscape',
        array $collageConfig = [],
        bool $animated = false,
        bool $animate = true
    ): string {
        $defaultWidth = $orientation === 'portrait' ? 1200 : 1800;
        $defaultHeight = $orientation === 'portrait' ? 1800 : 1200;
        $layoutName = str_ends_with($layoutId, '.json') ? substr($layoutId, 0, -5) : $layoutId;
        $isPhotostrip = str_starts_with($layoutName, '2x');
        $uniquePhotoCount = 4;

        if (!is_array($layoutData) || empty($layoutData['layout']) || !is_array($layoutData['layout'])) {
            $width = (float) $defaultWidth;
            $height = (float) $defaultHeight;
            $positions = self::defaultPositions($orientation);
        } else {
            $width = (float) ($layoutData['width'] ?? $defaultWidth);
            $height = (float) ($layoutData['height'] ?? $defaultHeight);
            $scale = 0.1;
            $layoutCount = count($layoutData['layout']);
            $uniquePhotoCount = $isPhotostrip ? (int) ($layoutCount / 2) : $layoutCount;

            $positions = [];
            $photoNum = 1;
            foreach ($layoutData['layout'] as $index => $photoLayout) {
                if (!is_array($photoLayout) || count($photoLayout) < 4) {
                    continue;
                }

                $x = self::evaluateExpression((string) $photoLayout[0], $width, $height);
                $y = self::evaluateExpression((string) $photoLayout[1], $width, $height);
                $w = self::evaluateExpression((string) $photoLayout[2], $width, $height);
                $h = self::evaluateExpression((string) $photoLayout[3], $width, $height);
                $rot = isset($photoLayout[4]) ? self::evaluateExpression((string) $photoLayout[4], $width, $height) : 0.0;

                $displayNum = $isPhotostrip && $index >= $uniquePhotoCount
                    ? ($index - $uniquePhotoCount + 1)
                    : $photoNum;

                $positions[] = [
                    'x' => $x * $scale,
                    'y' => $y * $scale,
                    'w' => $w * $scale,
                    'h' => $h * $scale,
                    'num' => $displayNum,
                    'rot' => $rot,
                ];

                if (!$isPhotostrip || $index < $uniquePhotoCount - 1) {
                    $photoNum++;
                } elseif ($index === $uniquePhotoCount - 1) {
                    $photoNum = 1;
                }
            }

            if (empty($positions)) {
                $positions = self::defaultPositions($orientation);
            }
        }

        $backgroundColor = '';
        $rawBgColor = (isset($layoutData['background_color']) && is_string($layoutData['background_color']) && trim($layoutData['background_color']) !== '')
            ? trim($layoutData['background_color'])
            : trim((string) ($collageConfig['background_color'] ?? ''));
        if ($rawBgColor !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $rawBgColor)) {
            $backgroundColor = $rawBgColor;
        }

        $rawBackground = !empty($layoutData['background']) ? (string) $layoutData['background'] : (string) ($collageConfig['background'] ?? '');
        $backgroundUrl = self::resolveAsset($rawBackground, $layoutId, true);

        $hasLayoutFrame = is_array($layoutData) && array_key_exists('frame', $layoutData);
        $rawFrame = $hasLayoutFrame ? (string) $layoutData['frame'] : (string) ($collageConfig['frame'] ?? '');
        $frameUrl = self::resolveAsset($rawFrame, $layoutId, true);
        if (!$hasLayoutFrame && $frameUrl !== '' && !PathUtility::isUrl($rawFrame)) {
            $frameAbs = Helper::getPrefixedFile(PathUtility::getAbsolutePath(trim($rawFrame)), $layoutId);
            $frameSize = is_file($frameAbs) ? @getimagesize($frameAbs) : false;
            if (is_array($frameSize) && $frameSize[0] > 0 && $frameSize[1] > 0) {
                $frameIsLandscape = $frameSize[0] > $frameSize[1];
                $layoutIsLandscape = $width > $height;
                if (($frameSize[0] !== $frameSize[1]) && ($width !== $height) && $frameIsLandscape !== $layoutIsLandscape) {
                    $frameUrl = '';
                }
            }
        }
        $applyFrame = (isset($layoutData['apply_frame']) && in_array($layoutData['apply_frame'], ['once', 'always'], true))
            ? (string) $layoutData['apply_frame']
            : (string) ($collageConfig['take_frame'] ?? 'off');
        if ($frameUrl === '' || !in_array($applyFrame, ['once', 'always'], true)) {
            $applyFrame = '';
            $frameUrl = '';
        }

        $placeholderEnabled = is_array($layoutData) && array_key_exists('placeholder', $layoutData)
            ? Collage::parseBoolean($layoutData['placeholder'])
            : Collage::parseBoolean($collageConfig['placeholder'] ?? false);
        $placeholderPosition = is_array($layoutData) && isset($layoutData['placeholderposition'])
            ? (int) $layoutData['placeholderposition']
            : (int) ($collageConfig['placeholderposition'] ?? 0);
        $rawPlaceholder = is_array($layoutData) && !empty($layoutData['placeholderpath'])
            ? (string) $layoutData['placeholderpath']
            : (string) ($collageConfig['placeholderpath'] ?? '');
        $placeholderUrl = ($placeholderEnabled && $placeholderPosition > 0 && $placeholderPosition <= $uniquePhotoCount)
            ? self::resolveAsset($rawPlaceholder, $layoutId, false)
            : '';
        if ($placeholderUrl === '') {
            $placeholderPosition = 0;
        }

        $viewBoxWidth = $width * 0.1;
        $viewBoxHeight = $height * 0.1;

        $extraAttrs = '';
        if ($backgroundColor !== '') {
            $extraAttrs .= ' data-background-color="' . htmlspecialchars($backgroundColor, ENT_QUOTES) . '"';
        }
        if ($backgroundUrl !== '') {
            $extraAttrs .= ' data-background="' . htmlspecialchars($backgroundUrl, ENT_QUOTES) . '"';
        }
        if ($frameUrl !== '') {
            $extraAttrs .= ' data-frame="' . htmlspecialchars($frameUrl, ENT_QUOTES) . '" data-apply-frame="' . htmlspecialchars($applyFrame, ENT_QUOTES) . '"';
        }
        if ($placeholderUrl !== '') {
            $extraAttrs .= ' data-placeholder="' . htmlspecialchars($placeholderUrl, ENT_QUOTES) . '" data-placeholder-position="' . $placeholderPosition . '"';
        }

        $staticClass = $animated && !$animate ? ' collagePreviewStatic' : '';
        $svg = sprintf(
            '<svg class="collageSelector__preview%s" viewBox="0 0 %d %d"%s xmlns="http://www.w3.org/2000/svg" aria-hidden="true">',
            $staticClass,
            (int) round($viewBoxWidth),
            (int) round($viewBoxHeight),
            $extraAttrs
        );

        if ($backgroundColor !== '') {
            $svg .= sprintf(
                '<rect data-role="background" x="0" y="0" width="%s" height="%s" fill="%s"/>',
                number_format($viewBoxWidth, 1, '.', ''),
                number_format($viewBoxHeight, 1, '.', ''),
                htmlspecialchars($backgroundColor, ENT_QUOTES)
            );
        }
        if ($backgroundUrl !== '') {
            $svg .= sprintf(
                '<image data-role="background" href="%s" x="0" y="0" width="%s" height="%s" preserveAspectRatio="xMidYMid slice"/>',
                htmlspecialchars($backgroundUrl, ENT_QUOTES),
                number_format($viewBoxWidth, 1, '.', ''),
                number_format($viewBoxHeight, 1, '.', '')
            );
        }

        foreach ($positions as $pieceIndex => $pos) {
            $centerX = $pos['x'] + $pos['w'] / 2;
            $centerY = $pos['y'] + $pos['h'] / 2;
            // GD imagerotate uses CCW degrees; SVG rotate() uses CW degrees.
            $svgRot = $pos['rot'] != 0.0 ? -$pos['rot'] : 0.0;
            $transform = $svgRot != 0.0
                ? sprintf(' transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', ''))
                : '';
            $rotAttrs = $svgRot != 0.0
                ? sprintf(' data-rotation="%s"%s', number_format($svgRot, 2, '.', ''), $transform)
                : '';

            $pieceAttrs = $animated
                ? sprintf(' class="collagePiece" style="animation-delay:%ss"', number_format($pieceIndex * 0.1, 2, '.', ''))
                : '';
            $labelAttrs = $animated
                ? sprintf(' class="collagePieceLabel" style="animation-delay:%ss"', number_format($pieceIndex * 0.1 + 0.08, 2, '.', ''))
                : '';

            $isPlaceholderSlot = $placeholderUrl !== '' && $pos['num'] === $placeholderPosition;
            $svg .= sprintf(
                '<rect%s data-num="%d" data-x="%s" data-y="%s" data-w="%s" data-h="%s" x="%s" y="%s" width="%s" height="%s" fill="#4A90E2" stroke="#FFFFFF" stroke-width="2" rx="2"%s/>',
                $pieceAttrs,
                $pos['num'],
                number_format($pos['x'], 1, '.', ''),
                number_format($pos['y'], 1, '.', ''),
                number_format($pos['w'], 1, '.', ''),
                number_format($pos['h'], 1, '.', ''),
                number_format($pos['x'] + 2, 1, '.', ''),
                number_format($pos['y'] + 2, 1, '.', ''),
                number_format($pos['w'] - 4, 1, '.', ''),
                number_format($pos['h'] - 4, 1, '.', ''),
                $rotAttrs
            );

            if (!$isPlaceholderSlot) {
                $displayShotNum = $placeholderUrl !== '' && $pos['num'] > $placeholderPosition
                    ? $pos['num'] - 1
                    : $pos['num'];
                $svg .= sprintf(
                    '<text%s x="%s" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FFFFFF" font-size="28" font-weight="bold" font-family="Arial, sans-serif"%s>%d</text>',
                    $labelAttrs,
                    number_format($centerX, 1, '.', ''),
                    number_format($centerY + 2, 1, '.', ''),
                    $transform,
                    $displayShotNum
                );
            } else {
                $svg .= sprintf(
                    '<image data-role="placeholder" href="%s" x="%s" y="%s" width="%s" height="%s" preserveAspectRatio="xMidYMid slice"%s/>',
                    htmlspecialchars($placeholderUrl, ENT_QUOTES),
                    number_format($pos['x'] + 2, 1, '.', ''),
                    number_format($pos['y'] + 2, 1, '.', ''),
                    number_format($pos['w'] - 4, 1, '.', ''),
                    number_format($pos['h'] - 4, 1, '.', ''),
                    $transform
                );
            }

            if ($frameUrl !== '' && $applyFrame === 'always') {
                $svg .= sprintf(
                    '<image data-role="frame" href="%s" x="%s" y="%s" width="%s" height="%s" preserveAspectRatio="none"%s/>',
                    htmlspecialchars($frameUrl, ENT_QUOTES),
                    number_format($pos['x'] + 2, 1, '.', ''),
                    number_format($pos['y'] + 2, 1, '.', ''),
                    number_format($pos['w'] - 4, 1, '.', ''),
                    number_format($pos['h'] - 4, 1, '.', ''),
                    $transform
                );
            }
        }

        if ($frameUrl !== '' && $applyFrame === 'once') {
            $svg .= sprintf(
                '<image data-role="frame" href="%s" x="0" y="0" width="%s" height="%s" preserveAspectRatio="none"/>',
                htmlspecialchars($frameUrl, ENT_QUOTES),
                number_format($viewBoxWidth, 1, '.', ''),
                number_format($viewBoxHeight, 1, '.', '')
            );
        }

        $cutAttrs = $animated
            ? sprintf(' class="collageCut" style="animation-delay:%ss"', number_format(count($positions) * 0.1, 2, '.', ''))
            : ' opacity="0.8"';
        $frameAttrs = $animated
            ? sprintf(' class="collageFrame" style="animation-delay:%ss"', number_format(count($positions) * 0.1 + 0.1, 2, '.', ''))
            : '';

        if ($isPhotostrip) {
            if ($width > $height) {
                $middleY = $viewBoxHeight / 2;
                $svg .= sprintf(
                    '<line%s x1="0" y1="%s" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5"/>',
                    $cutAttrs,
                    number_format($middleY, 1, '.', ''),
                    number_format($viewBoxWidth, 1, '.', ''),
                    number_format($middleY, 1, '.', '')
                );
                if ($animated) {
                    $svg .= sprintf(
                        '<text%s x="6" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FF0000" font-size="8" font-weight="bold">✂</text>',
                        $cutAttrs,
                        number_format($middleY, 1, '.', '')
                    );
                }
            } else {
                $middleX = $viewBoxWidth / 2;
                $svg .= sprintf(
                    '<line%s x1="%s" y1="0" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5"/>',
                    $cutAttrs,
                    number_format($middleX, 1, '.', ''),
                    number_format($middleX, 1, '.', ''),
                    number_format($viewBoxHeight, 1, '.', '')
                );
                if ($animated) {
                    $svg .= sprintf(
                        '<text%s x="%s" y="6" text-anchor="middle" fill="#FF0000" font-size="8" font-weight="bold">✂</text>',
                        $cutAttrs,
                        number_format($middleX, 1, '.', '')
                    );
                }
            }
        }

        $svg .= sprintf(
            '<rect%s x="0" y="0" width="%s" height="%s" fill="none" stroke="#666666" stroke-width="1" rx="2"/>',
            $frameAttrs,
            number_format($viewBoxWidth, 1, '.', ''),
            number_format($viewBoxHeight, 1, '.', '')
        );
        $svg .= '</svg>';

        return $svg;
    }
}
