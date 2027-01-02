<?php

/**
 * @var array{collage: array} $config
 */

use Photobooth\Collage;
use Photobooth\Helper;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

/**
 * Evaluate layout expression (e.g., "x*0.5" → 900 if x=1800)
 */
function evaluateLayoutExpression(string $expr, float $x, float $y): float
{
    // Replace x and y with actual values
    $expr = str_replace(['x', 'y'], [(string)$x, (string)$y], $expr);

    // Safely evaluate simple math expressions
    try {
        // Only allow numbers, operators, parentheses, and dots
        if (preg_match('/^[\d\.\+\-\*\/\(\)\s]+$/', $expr)) {
            return (float)eval("return $expr;");
        }
    } catch (\Throwable $e) {
        // Fallback on error
        return 0.0;
    }

    return (float)$expr;
}

/**
 * Load collage layout from JSON file
 */
function loadCollageLayoutFromJson(string $layoutId, string $orientation = 'landscape'): ?array
{
    $fallbackOrientation = $orientation === 'landscape' ? 'portrait' : 'landscape';
    $jsonPath = Collage::getCollageConfigPath($layoutId, $orientation);
    if ((!$jsonPath || !file_exists($jsonPath)) && $fallbackOrientation !== $orientation) {
        $jsonPath = Collage::getCollageConfigPath($layoutId, $fallbackOrientation);
    }

    if (!$jsonPath || !file_exists($jsonPath)) {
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
        return [
            'layout' => $data,
        ];
    }

    return null;
}

/**
 * Resolve a collage design asset path (with optional layout-prefix lookup) to a public URL.
 */
function resolveCollagePreviewAsset(string $path, string $layoutId, bool $allowPrefix = true): string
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
 * Generate SVG preview for collage layout (dynamically from JSON)
 */
function getLayoutPreviewSvg(string $layoutId, string $orientation = 'landscape', ?array $layoutData = null, bool $animate = true, array $collageConfig = []): string
{
    $isPhotostrip = false;
    // Try to load layout from JSON
    if ($layoutData === null) {
        $layoutData = loadCollageLayoutFromJson($layoutId, $orientation);
    }

    $backgroundColor = '';
    $uniquePhotoCount = 4;
    if (!$layoutData) {
        // Fallback to simple 2x2 grid if JSON can't be loaded
        $width = $orientation === 'portrait' ? 1200 : 1800;
        $height = $orientation === 'portrait' ? 1800 : 1200;
        $positions = $orientation === 'portrait'
            ? [
                ['x' => 0, 'y' => 0, 'w' => 60, 'h' => 90, 'num' => 1, 'rot' => 0.0],
                ['x' => 60, 'y' => 0, 'w' => 60, 'h' => 90, 'num' => 2, 'rot' => 0.0],
                ['x' => 0, 'y' => 90, 'w' => 60, 'h' => 90, 'num' => 3, 'rot' => 0.0],
                ['x' => 60, 'y' => 90, 'w' => 60, 'h' => 90, 'num' => 4, 'rot' => 0.0],
            ]
            : [
                ['x' => 0, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 1, 'rot' => 0.0],
                ['x' => 90, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 2, 'rot' => 0.0],
                ['x' => 0, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 3, 'rot' => 0.0],
                ['x' => 90, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 4, 'rot' => 0.0],
            ];
    } else {
        // Extract dimensions from JSON
        $defaultWidth = $orientation === 'portrait' ? 1200 : 1800;
        $defaultHeight = $orientation === 'portrait' ? 1800 : 1200;
        $width = (float)($layoutData['width'] ?? $defaultWidth);
        $height = (float)($layoutData['height'] ?? $defaultHeight);

        // Scale factor for SVG preview (typically /10 for nice numbers)
        $scale = 0.1;

        // Check if this is a photostrip layout (2x4 or 2x3) where photos are duplicated
        $layoutName = str_ends_with($layoutId, '.json') ? substr($layoutId, 0, -5) : $layoutId;
        $isPhotostrip = str_starts_with($layoutName, '2x');

        // Calculate how many unique photos (half of total for photostrips)
        $layoutCount = count($layoutData['layout']);
        $uniquePhotoCount = $isPhotostrip ? (int)($layoutCount / 2) : $layoutCount;

        // Process each photo position from layout array
        $positions = [];
        $photoNum = 1;

        foreach ($layoutData['layout'] as $index => $photoLayout) {
            // photoLayout format: [x, y, width, height, rotation, ?frame]
            if (!is_array($photoLayout) || count($photoLayout) < 4) {
                continue;
            }

            $x = evaluateLayoutExpression((string)$photoLayout[0], $width, $height);
            $y = evaluateLayoutExpression((string)$photoLayout[1], $width, $height);
            $w = evaluateLayoutExpression((string)$photoLayout[2], $width, $height);
            $h = evaluateLayoutExpression((string)$photoLayout[3], $width, $height);
            $rot = isset($photoLayout[4]) ? evaluateLayoutExpression((string)$photoLayout[4], $width, $height) : 0.0;

            // For photostrips: reset numbering after first half
            $displayNum = $isPhotostrip && $index >= $uniquePhotoCount
                ? ($index - $uniquePhotoCount + 1)
                : $photoNum;

            // Scale to SVG coordinates
            $positions[] = [
                'x' => $x * $scale,
                'y' => $y * $scale,
                'w' => $w * $scale,
                'h' => $h * $scale,
                'num' => $displayNum,
                'rot' => $rot,
            ];

            // Only increment if not in second half of photostrip
            if (!$isPhotostrip || $index < $uniquePhotoCount - 1) {
                $photoNum++;
            } elseif ($index === $uniquePhotoCount - 1) {
                $photoNum = 1; // Reset for second half
            }
        }

        if (empty($positions)) {
            $positions = $orientation === 'portrait'
                ? [
                    ['x' => 0, 'y' => 0, 'w' => 60, 'h' => 90, 'num' => 1, 'rot' => 0.0],
                    ['x' => 60, 'y' => 0, 'w' => 60, 'h' => 90, 'num' => 2, 'rot' => 0.0],
                    ['x' => 0, 'y' => 90, 'w' => 60, 'h' => 90, 'num' => 3, 'rot' => 0.0],
                    ['x' => 60, 'y' => 90, 'w' => 60, 'h' => 90, 'num' => 4, 'rot' => 0.0],
                ]
                : [
                    ['x' => 0, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 1, 'rot' => 0.0],
                    ['x' => 90, 'y' => 0, 'w' => 90, 'h' => 60, 'num' => 2, 'rot' => 0.0],
                    ['x' => 0, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 3, 'rot' => 0.0],
                    ['x' => 90, 'y' => 60, 'w' => 90, 'h' => 60, 'num' => 4, 'rot' => 0.0],
                ];
        }
    }

    // Resolve effective design assets (JSON overrides global collage config)
    $rawBgColor = (isset($layoutData['background_color']) && is_string($layoutData['background_color']) && trim($layoutData['background_color']) !== '')
        ? trim($layoutData['background_color'])
        : trim((string)($collageConfig['background_color'] ?? ''));
    if ($rawBgColor !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $rawBgColor)) {
        $backgroundColor = $rawBgColor;
    }

    $rawBackground = !empty($layoutData['background']) ? (string)$layoutData['background'] : (string)($collageConfig['background'] ?? '');
    $backgroundUrl = resolveCollagePreviewAsset($rawBackground, $layoutId, true);

    $rawFrame = !empty($layoutData['frame']) ? (string)$layoutData['frame'] : (string)($collageConfig['frame'] ?? '');
    $frameUrl = resolveCollagePreviewAsset($rawFrame, $layoutId, true);
    $applyFrame = (isset($layoutData['apply_frame']) && in_array($layoutData['apply_frame'], ['once', 'always'], true))
        ? (string)$layoutData['apply_frame']
        : (string)($collageConfig['take_frame'] ?? 'off');
    if ($frameUrl === '' || !in_array($applyFrame, ['once', 'always'], true)) {
        $applyFrame = '';
        $frameUrl = '';
    }

    $placeholderEnabled = array_key_exists('placeholder', $layoutData ?? [])
        ? (bool)$layoutData['placeholder']
        : (bool)($collageConfig['placeholder'] ?? false);
    $placeholderPosition = isset($layoutData['placeholderposition'])
        ? (int)$layoutData['placeholderposition']
        : (int)($collageConfig['placeholderposition'] ?? 0);
    $rawPlaceholder = !empty($layoutData['placeholderpath'])
        ? (string)$layoutData['placeholderpath']
        : (string)($collageConfig['placeholderpath'] ?? '');
    $placeholderUrl = ($placeholderEnabled && $placeholderPosition > 0 && $placeholderPosition <= $uniquePhotoCount)
        ? resolveCollagePreviewAsset($rawPlaceholder, $layoutId, false)
        : '';
    if ($placeholderUrl === '') {
        $placeholderPosition = 0;
    }

    // Calculate viewBox from actual dimensions
    $viewBoxWidth = $width * 0.1;
    $viewBoxHeight = $height * 0.1;

    // Start SVG with dynamic viewBox and design metadata for live assembly preview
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
    $svg = sprintf(
        '<svg class="collageSelector__preview%s" viewBox="0 0 %d %d"%s xmlns="http://www.w3.org/2000/svg" aria-hidden="true">',
        $animate ? '' : ' collagePreviewStatic',
        (int)round($viewBoxWidth),
        (int)round($viewBoxHeight),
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

    // Draw each position (staggered assemble animation via CSS classes)
    foreach ($positions as $pieceIndex => $pos) {
        $centerX = $pos['x'] + $pos['w'] / 2;
        $centerY = $pos['y'] + $pos['h'] / 2;
        // GD imagerotate uses CCW degrees; SVG rotate() uses CW degrees
        $svgRot = $pos['rot'] != 0.0 ? -$pos['rot'] : 0.0;
        $rotAttrs = $svgRot != 0.0
            ? sprintf(' data-rotation="%s" transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', ''))
            : '';

        $isPlaceholderSlot = $placeholderUrl !== '' && $pos['num'] === $placeholderPosition;
        // Rectangle with border (data-* holds exact un-inset coordinates for live assembly preview)
        $svg .= sprintf(
            '<rect class="collagePiece" style="animation-delay:%ss" data-num="%d" data-x="%s" data-y="%s" data-w="%s" data-h="%s" x="%s" y="%s" width="%s" height="%s" fill="#4A90E2" stroke="#FFFFFF" stroke-width="2" rx="2"%s/>',
            number_format($pieceIndex * 0.1, 2, '.', ''),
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
            // Number text centered
            $svg .= sprintf(
                '<text class="collagePieceLabel" style="animation-delay:%ss" x="%s" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FFFFFF" font-size="28" font-weight="bold" font-family="Arial, sans-serif"%s>%d</text>',
                number_format($pieceIndex * 0.1 + 0.08, 2, '.', ''),
                number_format($centerX, 1, '.', ''),
                number_format($centerY + 2, 1, '.', ''),
                $svgRot != 0.0 ? sprintf(' transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', '')) : '',
                $pos['num']
            );
        } else {
            $svg .= sprintf(
                '<image data-role="placeholder" href="%s" x="%s" y="%s" width="%s" height="%s" preserveAspectRatio="xMidYMid slice"%s/>',
                htmlspecialchars($placeholderUrl, ENT_QUOTES),
                number_format($pos['x'] + 2, 1, '.', ''),
                number_format($pos['y'] + 2, 1, '.', ''),
                number_format($pos['w'] - 4, 1, '.', ''),
                number_format($pos['h'] - 4, 1, '.', ''),
                $svgRot != 0.0 ? sprintf(' transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', '')) : ''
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
                $svgRot != 0.0 ? sprintf(' transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', '')) : ''
            );
        }
    }

    // All pieces animated in; cut line and frame follow
    $cutDelay = number_format(count($positions) * 0.1, 2, '.', '');
    $frameDelay = number_format(count($positions) * 0.1 + 0.1, 2, '.', '');

    // Add cut line for photostrip layouts (2x*)
    if ($isPhotostrip) {
        // Dashed line in middle showing where it will be cut
        if ($width > $height) {
            // Landscape layout (e.g. 1800x1200) -> Horizontal cut
            $middleY = $viewBoxHeight / 2;
            $svg .= sprintf(
                '<line class="collageCut" style="animation-delay:%ss" x1="0" y1="%s" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5"/>',
                $cutDelay,
                number_format($middleY, 1, '.', ''),
                number_format($viewBoxWidth, 1, '.', ''),
                number_format($middleY, 1, '.', '')
            );
            // Scissors icon or text
            $svg .= sprintf(
                '<text class="collageCut" style="animation-delay:%ss" x="6" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FF0000" font-size="8" font-weight="bold">✂</text>',
                $cutDelay,
                number_format($middleY, 1, '.', '')
            );
        } else {
            // Portrait layout (e.g. 1200x1800) -> Vertical cut
            $middleX = $viewBoxWidth / 2;
            $svg .= sprintf(
                '<line class="collageCut" style="animation-delay:%ss" x1="%s" y1="0" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5"/>',
                $cutDelay,
                number_format($middleX, 1, '.', ''),
                number_format($middleX, 1, '.', ''),
                number_format($viewBoxHeight, 1, '.', '')
            );
            // Scissors icon or text at middle
            $svg .= sprintf(
                '<text class="collageCut" style="animation-delay:%ss" x="%s" y="6" text-anchor="middle" fill="#FF0000" font-size="8" font-weight="bold">✂</text>',
                $cutDelay,
                number_format($middleX, 1, '.', '')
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

    // Add outer border to show final photo format
    $svg .= sprintf(
        '<rect class="collageFrame" style="animation-delay:%ss" x="0" y="0" width="%s" height="%s" fill="none" stroke="#666666" stroke-width="1" rx="2"/>',
        $frameDelay,
        number_format($viewBoxWidth, 1, '.', ''),
        number_format($viewBoxHeight, 1, '.', '')
    );
    $svg .= '</svg>';
    return $svg;
}

function renderCollageOptionsFromConfig(array $collageConfig): string
{
    $languageService = LanguageService::getInstance();

    $html = '<div id="collageSelector">';
    $html .= '<div class="modal hidden" id="collageSelectorModal" aria-hidden="true" role="dialog" aria-labelledby="collageSelectorTitle">';
    $html .= '<div class="modal-inner">';
    $html .= '<div class="modal-body">';
    $html .= '<h3 id="collageSelectorTitle">' . $languageService->translate('selectCollageLayout') . '</h3>';
    $html .= '<div class="collageSelector__options">';

    // Get orientation from config (landscape or portrait)
    $orientation = $collageConfig['orientation'] ?? 'landscape';
    $animate = ($collageConfig['preview_animation'] ?? true) === true;

    $layoutsEnabled = $collageConfig['layouts_enabled'] ?? [];
    $layoutsEnabled = is_array($layoutsEnabled) ? $layoutsEnabled : [];
    $layoutIds = [];

    foreach ($layoutsEnabled as $layoutValue) {
        $layoutId = $layoutValue instanceof \BackedEnum ? (string) $layoutValue->value : (string) $layoutValue;
        $layoutId = trim($layoutId);
        if ($layoutId === '' || in_array($layoutId, $layoutIds, true)) {
            continue;
        }
        $layoutIds[] = $layoutId;
    }

    foreach ($layoutIds as $layoutId) {
        $collageConfig['layout'] = $layoutId;
        $limitData = Collage::calculateLimit($collageConfig);
        $limit = $limitData['limit'];
        $layoutData = loadCollageLayoutFromJson($layoutId, $orientation);
        $label = $layoutId;
        if (is_array($layoutData) && isset($layoutData['name']) && is_string($layoutData['name']) && $layoutData['name'] !== '') {
            $label = $layoutData['name'];
        }

        $html .= sprintf(
            '<button type="button" class="collageSelector__option cursor-pointer" data-layout="%s" data-limit="%d">' .
            '<div class="collageSelector__preview-container">%s</div>' .
            '<div class="collageSelector__label">%s</div>' .
            '</button>',
            htmlspecialchars($layoutId, ENT_QUOTES),
            $limit,
            getLayoutPreviewSvg($layoutId, $orientation, $layoutData, $animate, $collageConfig),
            htmlspecialchars($label, ENT_QUOTES)
        );
    }

    $html .= '</div>'; // .collageSelector__options
    $html .= '</div>'; // .modal-body
    $html .= '<div class="modal-buttonbar">';
    $html .= '<button type="button" class="modal-button" id="collageSelectorClose" data-modal-close>';
    $html .= '<span class="modal-button--icon"><i class="fa fa-times"></i></span>';
    $html .= '<span class="modal-button--label">' . $languageService->translate('close') . '</span>';
    $html .= '</button>';
    $html .= '</div>'; // .modal-buttonbar
    $html .= '</div>'; // .modal-inner
    $html .= '</div>'; // .modal
    $html .= '</div>'; // #collageSelector

    return $html;
}

echo renderCollageOptionsFromConfig($config['collage']);
