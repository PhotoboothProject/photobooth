<?php

require_once '../lib/boot.php';

use Photobooth\Collage;
use Photobooth\Helper;
use Photobooth\Utility\PathUtility;

header('Content-Type: application/json');

$allowedOrientations = ['landscape', 'portrait'];
$requestedOrientation = isset($_GET['orientation']) ? (string) $_GET['orientation'] : 'landscape';
$orientation = in_array($requestedOrientation, $allowedOrientations, true) ? $requestedOrientation : 'landscape';
$fallbackOrientation = $orientation === 'landscape' ? 'portrait' : 'landscape';

function evaluateCollageExpression(string $expr, float $x, float $y): float
{
    $expr = str_replace(['x', 'y'], [(string) $x, (string) $y], $expr);

    try {
        if (preg_match('/^[\d\.\+\-\*\/\(\)\s]+$/', $expr)) {
            return (float) eval("return $expr;");
        }
    } catch (\Throwable $e) {
        return 0.0;
    }

    return (float) $expr;
}

function loadCollageLayoutData(string $layoutId, string $orientation): ?array
{
    $jsonPath = Collage::getCollageConfigPath($layoutId, $orientation);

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
        return [
            'layout' => $data,
        ];
    }

    return null;
}

function ensurePrivateLayoutDirectories(): void
{
    $directories = [
        'private/collage/layouts',
        'private/collage/layouts/landscape',
        'private/collage/layouts/portrait',
    ];

    foreach ($directories as $directory) {
        $absolutePath = PathUtility::getAbsolutePath($directory);
        if (is_dir($absolutePath)) {
            continue;
        }

        @mkdir($absolutePath, 0775, true);
    }
}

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

function buildCollageLayoutPreviewSvg(string $layoutId, ?array $layoutData, string $orientation = 'landscape', array $collageConfig = []): string
{
    $backgroundColor = '';
    $defaultWidth = $orientation === 'portrait' ? 1200 : 1800;
    $defaultHeight = $orientation === 'portrait' ? 1800 : 1200;
    $uniquePhotoCount = 4;
    if (!is_array($layoutData) || empty($layoutData['layout']) || !is_array($layoutData['layout'])) {
        $width = $defaultWidth;
        $height = $defaultHeight;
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
        $width = (float) ($layoutData['width'] ?? $defaultWidth);
        $height = (float) ($layoutData['height'] ?? $defaultHeight);
        $scale = 0.1;

        $layoutName = str_ends_with($layoutId, '.json') ? substr($layoutId, 0, -5) : $layoutId;
        $isPhotostrip = str_starts_with($layoutName, '2x');
        $layoutCount = count($layoutData['layout']);
        $uniquePhotoCount = $isPhotostrip ? (int) ($layoutCount / 2) : $layoutCount;

        $positions = [];
        $photoNum = 1;

        foreach ($layoutData['layout'] as $index => $photoLayout) {
            if (!is_array($photoLayout) || count($photoLayout) < 4) {
                continue;
            }

            $x = evaluateCollageExpression((string) $photoLayout[0], $width, $height);
            $y = evaluateCollageExpression((string) $photoLayout[1], $width, $height);
            $w = evaluateCollageExpression((string) $photoLayout[2], $width, $height);
            $h = evaluateCollageExpression((string) $photoLayout[3], $width, $height);
            $rot = isset($photoLayout[4]) ? evaluateCollageExpression((string) $photoLayout[4], $width, $height) : 0.0;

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

    $rawBgColor = (isset($layoutData['background_color']) && is_string($layoutData['background_color']) && trim($layoutData['background_color']) !== '')
        ? trim($layoutData['background_color'])
        : trim((string) ($collageConfig['background_color'] ?? ''));
    if ($rawBgColor !== '' && preg_match('/^#[0-9a-fA-F]{3,8}$/', $rawBgColor)) {
        $backgroundColor = $rawBgColor;
    }

    $rawBackground = !empty($layoutData['background']) ? (string) $layoutData['background'] : (string) ($collageConfig['background'] ?? '');
    $backgroundUrl = resolveCollagePreviewAsset($rawBackground, $layoutId, true);

    $rawFrame = !empty($layoutData['frame']) ? (string) $layoutData['frame'] : (string) ($collageConfig['frame'] ?? '');
    $frameUrl = resolveCollagePreviewAsset($rawFrame, $layoutId, true);
    $applyFrame = (isset($layoutData['apply_frame']) && in_array($layoutData['apply_frame'], ['once', 'always'], true))
        ? (string) $layoutData['apply_frame']
        : (string) ($collageConfig['take_frame'] ?? 'off');
    if ($frameUrl === '' || !in_array($applyFrame, ['once', 'always'], true)) {
        $applyFrame = '';
        $frameUrl = '';
    }

    $placeholderEnabled = array_key_exists('placeholder', $layoutData ?? [])
        ? (bool) $layoutData['placeholder']
        : (bool) ($collageConfig['placeholder'] ?? false);
    $placeholderPosition = isset($layoutData['placeholderposition'])
        ? (int) $layoutData['placeholderposition']
        : (int) ($collageConfig['placeholderposition'] ?? 0);
    $rawPlaceholder = !empty($layoutData['placeholderpath'])
        ? (string) $layoutData['placeholderpath']
        : (string) ($collageConfig['placeholderpath'] ?? '');
    $placeholderUrl = ($placeholderEnabled && $placeholderPosition > 0 && $placeholderPosition <= $uniquePhotoCount)
        ? resolveCollagePreviewAsset($rawPlaceholder, $layoutId, false)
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
    $svg = sprintf(
        '<svg class="collageSelector__preview" viewBox="0 0 %d %d"%s xmlns="http://www.w3.org/2000/svg" aria-hidden="true">',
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

    foreach ($positions as $pos) {
        $centerX = $pos['x'] + $pos['w'] / 2;
        $centerY = $pos['y'] + $pos['h'] / 2;
        // GD imagerotate uses CCW degrees; SVG rotate() uses CW degrees
        $svgRot = $pos['rot'] != 0.0 ? -$pos['rot'] : 0.0;
        $rotAttrs = $svgRot != 0.0
            ? sprintf(' data-rotation="%s" transform="rotate(%s %s %s)"', number_format($svgRot, 2, '.', ''), number_format($svgRot, 2, '.', ''), number_format($centerX, 1, '.', ''), number_format($centerY, 1, '.', ''))
            : '';

        $isPlaceholderSlot = $placeholderUrl !== '' && $pos['num'] === $placeholderPosition;
        $svg .= sprintf(
            '<rect data-num="%d" data-x="%s" data-y="%s" data-w="%s" data-h="%s" x="%s" y="%s" width="%s" height="%s" fill="#4A90E2" stroke="#FFFFFF" stroke-width="2" rx="2"%s/>',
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
            $svg .= sprintf(
                '<text x="%s" y="%s" text-anchor="middle" dominant-baseline="middle" fill="#FFFFFF" font-size="28" font-weight="bold" font-family="Arial, sans-serif"%s>%d</text>',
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

    $layoutName = str_ends_with($layoutId, '.json') ? substr($layoutId, 0, -5) : $layoutId;
    $isPhotostrip = str_starts_with($layoutName, '2x');
    if ($isPhotostrip) {
        if ($width > $height) {
            $middleY = $viewBoxHeight / 2;
            $svg .= sprintf(
                '<line x1="0" y1="%s" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5" opacity="0.8"/>',
                number_format($middleY, 1, '.', ''),
                number_format($viewBoxWidth, 1, '.', ''),
                number_format($middleY, 1, '.', '')
            );
        } else {
            $middleX = $viewBoxWidth / 2;
            $svg .= sprintf(
                '<line x1="%s" y1="0" x2="%s" y2="%s" stroke="#FF0000" stroke-width="2" stroke-dasharray="5,5" opacity="0.8"/>',
                number_format($middleX, 1, '.', ''),
                number_format($middleX, 1, '.', ''),
                number_format($viewBoxHeight, 1, '.', '')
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

    $svg .= sprintf(
        '<rect x="0" y="0" width="%s" height="%s" fill="none" stroke="#666666" stroke-width="1" rx="2"/>',
        number_format($viewBoxWidth, 1, '.', ''),
        number_format($viewBoxHeight, 1, '.', '')
    );
    $svg .= '</svg>';

    return $svg;
}

$layouts = [];
$seen = [];

ensurePrivateLayoutDirectories();

$readLayoutsFromDir = static function (string $dirPath, bool $isPrivateSource) use (&$layouts, &$seen): void {
    if (!is_dir($dirPath)) {
        return;
    }

    $iterator = new DirectoryIterator($dirPath);
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }

        if (strtolower($fileInfo->getExtension()) !== 'json') {
            continue;
        }

        $layoutId = pathinfo($fileInfo->getFilename(), PATHINFO_FILENAME);
        if ($layoutId === '') {
            continue;
        }

        $label = $layoutId;
        $isValidJson = true;
        $contents = file_get_contents($fileInfo->getPathname());
        if ($contents !== false) {
            $decoded = json_decode($contents, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                $isValidJson = false;
            } elseif (isset($decoded['name']) && is_string($decoded['name']) && $decoded['name'] !== '') {
                $label = $decoded['name'];
            }
        } else {
            $isValidJson = false;
        }

        if ($isPrivateSource && !$isValidJson) {
            continue;
        }

        if (isset($seen[$layoutId])) {
            $layouts[$seen[$layoutId]] = [
                'id' => $layoutId,
                'label' => $label,
            ];
            continue;
        }

        $layouts[] = [
            'id' => $layoutId,
            'label' => $label,
        ];
        $seen[$layoutId] = count($layouts) - 1;
    }
};

$readLayoutFile = static function (string $filePath, bool $isPrivateSource) use (&$layouts, &$seen): void {
    if (!is_file($filePath)) {
        return;
    }

    if (strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION)) !== 'json') {
        return;
    }

    $layoutId = (string) pathinfo($filePath, PATHINFO_FILENAME);
    if ($layoutId === '') {
        return;
    }

    $label = $layoutId;
    $isValidJson = true;
    $contents = file_get_contents($filePath);
    if ($contents !== false) {
        $decoded = json_decode($contents, true);
        if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
            $isValidJson = false;
        } elseif (isset($decoded['name']) && is_string($decoded['name']) && $decoded['name'] !== '') {
            $label = $decoded['name'];
        }
    } else {
        $isValidJson = false;
    }

    if ($isPrivateSource && !$isValidJson) {
        return;
    }

    if (isset($seen[$layoutId])) {
        $layouts[$seen[$layoutId]] = [
            'id' => $layoutId,
            'label' => $label,
        ];
        return;
    }

    $layouts[] = [
        'id' => $layoutId,
        'label' => $label,
    ];
    $seen[$layoutId] = count($layouts) - 1;
};

$templateLayoutsDir = PathUtility::getAbsolutePath('template/collage');
$templateOrientationDirs = [
    $templateLayoutsDir . DIRECTORY_SEPARATOR . 'landscape',
    $templateLayoutsDir . DIRECTORY_SEPARATOR . 'portrait',
];

$privateLayoutsDir = PathUtility::getAbsolutePath('private/collage/layouts');
$privateOrientationDirs = [
    $privateLayoutsDir . DIRECTORY_SEPARATOR . 'landscape',
    $privateLayoutsDir . DIRECTORY_SEPARATOR . 'portrait',
];

$legacyPrivateCollageDir = PathUtility::getAbsolutePath('private/collage');
$legacyPrivateOrientationDirs = [
    $legacyPrivateCollageDir . DIRECTORY_SEPARATOR . 'landscape',
    $legacyPrivateCollageDir . DIRECTORY_SEPARATOR . 'portrait',
];
$legacyPrivateRootCollageJson = PathUtility::getAbsolutePath('private/collage.json');

foreach ($templateOrientationDirs as $orientationDir) {
    $readLayoutsFromDir($orientationDir, false);
}
$readLayoutsFromDir($templateLayoutsDir, false);

foreach ($privateOrientationDirs as $orientationDir) {
    $readLayoutsFromDir($orientationDir, true);
}
$readLayoutsFromDir($privateLayoutsDir, true);

foreach ($legacyPrivateOrientationDirs as $orientationDir) {
    $readLayoutsFromDir($orientationDir, true);
}
$readLayoutsFromDir($legacyPrivateCollageDir, true);
$readLayoutFile($legacyPrivateRootCollageJson, true);

// Theme-local collages: private/themes/<theme>/collage/ (optional landscape/ and portrait/ subdirs).
// Scanned last so a theme layout with the same id as a global one replaces it.
$themeName = Collage::getCurrentThemeName();
if ($themeName !== '') {
    $themeCollageDir = PathUtility::getAbsolutePath('private/themes/' . $themeName . '/collage');
    foreach ([
        $themeCollageDir . DIRECTORY_SEPARATOR . 'landscape',
        $themeCollageDir . DIRECTORY_SEPARATOR . 'portrait',
        $themeCollageDir,
    ] as $themeDir) {
        $readLayoutsFromDir($themeDir, true);
    }
}

foreach ($layouts as &$layout) {
    $layoutId = (string) $layout['id'];
    $layoutData = loadCollageLayoutData($layoutId, $orientation);
    if ($layoutData === null && $fallbackOrientation !== $orientation) {
        $layoutData = loadCollageLayoutData($layoutId, $fallbackOrientation);
    }
    if (is_array($layoutData) && isset($layoutData['name']) && is_string($layoutData['name']) && $layoutData['name'] !== '') {
        $layout['label'] = $layoutData['name'];
    }
    $layout['preview'] = buildCollageLayoutPreviewSvg($layoutId, $layoutData, $orientation, $config['collage'] ?? []);
}
unset($layout);

usort($layouts, static function (array $left, array $right): int {
    return strnatcasecmp($left['label'], $right['label']);
});

echo json_encode($layouts);

exit();
