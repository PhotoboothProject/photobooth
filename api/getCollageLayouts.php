<?php

require_once '../lib/boot.php';

use Photobooth\Collage;
use Photobooth\Utility\CollagePreviewUtility;
use Photobooth\Utility\PathUtility;

header('Content-Type: application/json');

$allowedOrientations = ['landscape', 'portrait'];
$requestedOrientation = isset($_GET['orientation']) ? (string) $_GET['orientation'] : 'landscape';
$orientation = in_array($requestedOrientation, $allowedOrientations, true) ? $requestedOrientation : 'landscape';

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

// Theme-local collages scanned last so matching IDs override global layouts.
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
    $layoutData = CollagePreviewUtility::loadLayoutData($layoutId, $orientation, true);
    if (is_array($layoutData) && isset($layoutData['name']) && is_string($layoutData['name']) && $layoutData['name'] !== '') {
        $layout['label'] = $layoutData['name'];
    }
    $layout['preview'] = CollagePreviewUtility::buildPreviewSvg($layoutId, $layoutData, $orientation, $config['collage'] ?? []);
}
unset($layout);

usort($layouts, static function (array $left, array $right): int {
    return strnatcasecmp($left['label'], $right['label']);
});

echo json_encode($layouts);

exit();
