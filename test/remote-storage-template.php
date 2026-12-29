<?php

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;

require_once '../lib/boot.php';

$config = $configurationService = ConfigurationService::getInstance()->getConfiguration();
$languageService = LanguageService::getInstance();

$resolveContainedPath = static function (string $path): ?string {
    if ($path === '' || str_contains($path, "\0")) {
        return null;
    }
    $realRoot = realpath(PathUtility::getRootPath());
    $realPath = realpath(PathUtility::getAbsolutePath($path));
    if ($realRoot === false || $realPath === false || !is_file($realPath)) {
        return null;
    }
    $prefix = rtrim($realRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (DIRECTORY_SEPARATOR === '\\') {
        return str_starts_with(strtolower($realPath), strtolower($prefix)) ? $realPath : null;
    }

    return str_starts_with($realPath, $prefix) ? $realPath : null;
};

$templateLocation = $resolveContainedPath((string) $config['ftp']['template_location']);
if ($templateLocation === null) {
    http_response_code(400);
    echo 'Remote gallery template is missing or outside the Photobooth root directory.';
    exit();
}
$templateConfig = [
    'meta' => [
        'sitename' => 'Photobooth',
        'lang' => $config['ui']['language'],
        'title' => $config['ftp']['title'],
        'max-age' => 60,
    ],
    'paths' => [
        'images' => '../' . FolderEnum::IMAGES->value,
        'thumbs' => '../' . FolderEnum::THUMBS->value,
    ],
    'files' => [
        'download_prefix' => SlugUtility::create($config['ftp']['title']),
    ],
    'labels' => [
        'close' => $languageService->translate('close'),
        'share' => $languageService->translate('shareMessage'),
        'download' => $languageService->translate('download'),
        'download_confirmation_images' => $languageService->translate('download_confirmation_images'),
    ],
    'theme' => [
        '--primary-color' => $config['colors']['primary'],
        '--secondary-color' => $config['colors']['secondary'],
        '--button-font-color' => $config['fonts']['button_font_color'] ?? '#ffffff',
        '--font-color' => $config['colors']['font'],
    ]
];

// apply the same developer overrides used by RemoteStorageService::createWebpage()
$realOverride = $resolveContainedPath((string) $config['ftp']['template_config_location']);
if ($realOverride !== null) {
    $overrides = include $realOverride;
    if (is_array($overrides)) {
        $templateConfig = array_replace_recursive($templateConfig, $overrides);
    }
}

// the preview always reads from the local folders
$templateConfig['paths'] = [
    'images' => '../' . FolderEnum::IMAGES->value,
    'thumbs' => '../' . FolderEnum::THUMBS->value,
];

unset($config);
require_once $templateLocation;
