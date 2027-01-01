<?php

/** @var array $config */
/** @var array $defaultConfig */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Collage;
use Photobooth\Enum\FolderEnum;
use Photobooth\Environment;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LanguageService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\MailService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Service\ThemeService;
use Photobooth\Service\ProcessService;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\AdminKeypad;
use Photobooth\Utility\EventIconCatalogUtility;
use Photobooth\Utility\EventSymbolUtility;
use Photobooth\Utility\Go2rtcUtility;
use Photobooth\Utility\PathUtility;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

header('Content-Type: application/json');
$loggerService = LoggerService::getInstance();
$logger = $loggerService->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));
$languageService = LanguageService::getInstance();

checkCsrfOrFail($_POST);

$configurationService = ConfigurationService::getInstance();
$defaultConfig = $configurationService->getDefaultConfiguration();

$data = ArrayUtility::replaceBooleanValues($_POST);
foreach (['printer', 'unlock_notice'] as $field) {
    if (is_string($_POST['print'][$field] ?? null)) {
        $data['print'][$field] = $_POST['print'][$field];
    }
}
// Remote storage text fields can contain literal 'true' and 'false' values.
foreach (['host', 'username', 'password', 'private_key', 'passphrase', 'title', 'path', 'url', 'qr_link', 'template_location', 'template_config_location'] as $field) {
    if (is_string($_POST['ftp'][$field] ?? null)) {
        $data['ftp'][$field] = $_POST['ftp'][$field];
    }
}
foreach (['device_name', 'button_label', 'daemon_url', 'quickshare_video', 'airdrop_video', 'modal_title', 'select_prompt', 'android_hint', 'iphone_hint', 'guide_caption', 'android_title', 'android_sub', 'iphone_title', 'iphone_sub', 'no_android_text', 'no_iphone_text', 'waiting_accept_text', 'finished_text'] as $field) {
    if (is_string($_POST['wireless_share'][$field] ?? null)) {
        $data['wireless_share'][$field] = $_POST['wireless_share'][$field];
    }
}
$action = $data['type'] ?? null;

if ($action === 'unlockPrint') {
    echo json_encode(['success' => PrintManagerService::getInstance()->unlockPrint()]);
    exit();
}

if ($action === 'event_symbol_upload') {
    $respondError = static function (int $statusCode, string $message): never {
        http_response_code($statusCode);
        echo json_encode([
            'status' => 'error',
            'message' => $message,
        ]);
        exit();
    };

    if (!isset($_FILES['event_symbol_image']) || !is_array($_FILES['event_symbol_image'])) {
        $respondError(400, $languageService->translate('event_symbol:api_no_file_uploaded'));
    }

    $upload = $_FILES['event_symbol_image'];
    $uploadError = isset($upload['error']) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;
    if ($uploadError !== UPLOAD_ERR_OK) {
        $respondError(
            400,
            str_replace(
                '%d',
                (string) $uploadError,
                $languageService->translate('event_symbol:api_upload_failed_code'),
            ),
        );
    }

    $tmpName = (string) ($upload['tmp_name'] ?? '');
    if ($tmpName === '' || !is_uploaded_file($tmpName)) {
        $respondError(400, $languageService->translate('event_symbol:api_invalid_upload_file'));
    }

    $originalName = (string) ($upload['name'] ?? '');
    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (!EventIconCatalogUtility::isAllowedCustomImageExtension($extension)) {
        $respondError(415, $languageService->translate('event_symbol:api_file_type_not_allowed'));
    }

    $maxBytes = 8 * 1024 * 1024;
    $sizeBytes = @filesize($tmpName);
    if ($sizeBytes === false || $sizeBytes <= 0) {
        $respondError(400, $languageService->translate('event_symbol:api_file_empty_or_too_large'));
    }
    if ($sizeBytes > $maxBytes) {
        $respondError(413, $languageService->translate('event_symbol:api_file_empty_or_too_large'));
    }

    $allowedMimes = [
        'svg' => ['image/svg+xml', 'text/xml', 'application/xml'],
        'png' => ['image/png'],
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'webp' => ['image/webp'],
        'gif' => ['image/gif'],
        'avif' => ['image/avif'],
    ];
    $mime = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $mime = (string) finfo_file($finfo, $tmpName);
        }
    }
    if ($mime === '' || !isset($allowedMimes[$extension]) || !in_array($mime, $allowedMimes[$extension], true)) {
        $respondError(415, $languageService->translate('event_symbol:api_invalid_mime_type'));
    }

    $sanitizedSvg = null;
    if ($extension === 'svg') {
        $rawSvg = @file_get_contents($tmpName);
        $sanitizedSvg = is_string($rawSvg) ? EventSymbolUtility::sanitizeSvg($rawSvg) : null;
        if ($sanitizedSvg === null) {
            $respondError(415, $languageService->translate('event_symbol:api_invalid_mime_type'));
        }
    }

    $targetDirRelative = EventIconCatalogUtility::getCustomImageDirectoryRelative();
    $targetDirAbsolute = EventIconCatalogUtility::getCustomImageDirectoryAbsolute();
    if (!is_dir($targetDirAbsolute) && !@mkdir($targetDirAbsolute, 0775, true) && !is_dir($targetDirAbsolute)) {
        $respondError(500, $languageService->translate('event_symbol:api_upload_dir_create_failed'));
    }
    if (!is_writable($targetDirAbsolute)) {
        $respondError(500, $languageService->translate('event_symbol:api_upload_dir_not_writable'));
    }

    $htaccessPath = $targetDirAbsolute . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccessPath)) {
        @file_put_contents(
            $htaccessPath,
            "Options -Indexes\n<IfModule mod_headers.c>\n    Header set X-Content-Type-Options \"nosniff\"\n    Header set Content-Security-Policy \"sandbox\"\n</IfModule>\n"
        );
    }

    $basename = strtolower(pathinfo($originalName, PATHINFO_FILENAME));
    $basename = preg_replace('/[^a-z0-9._-]+/', '-', $basename);
    $basename = trim((string) $basename, '-._');
    if ($basename === '') {
        $basename = 'symbol';
    }

    $fileName = $basename . '.' . $extension;
    $counter = 1;
    while (file_exists($targetDirAbsolute . DIRECTORY_SEPARATOR . $fileName) && $counter < 1000) {
        $fileName = $basename . '-' . $counter . '.' . $extension;
        $counter++;
    }
    if (file_exists($targetDirAbsolute . DIRECTORY_SEPARATOR . $fileName)) {
        $fileName = $basename . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
    }

    $targetAbsolutePath = $targetDirAbsolute . DIRECTORY_SEPARATOR . $fileName;
    if ($sanitizedSvg !== null) {
        $saved = false;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $handle = @fopen($targetAbsolutePath, 'xb');
            if ($handle !== false) {
                $written = @fwrite($handle, $sanitizedSvg);
                fclose($handle);
                if ($written !== false && $written === strlen($sanitizedSvg)) {
                    $saved = true;
                } else {
                    @unlink($targetAbsolutePath);
                }
                break;
            }
            $fileName = $basename . '-' . bin2hex(random_bytes(4)) . '.' . $extension;
            $targetAbsolutePath = $targetDirAbsolute . DIRECTORY_SEPARATOR . $fileName;
        }
        if (!$saved) {
            $respondError(500, $languageService->translate('event_symbol:api_file_save_failed'));
        }
    } elseif (!move_uploaded_file($tmpName, $targetAbsolutePath)) {
        $respondError(500, $languageService->translate('event_symbol:api_file_save_failed'));
    }
    @chmod($targetAbsolutePath, 0644);

    $relativePath = $targetDirRelative . '/' . $fileName;
    $iconEntry = EventIconCatalogUtility::buildCustomImageEntry($relativePath);
    if ($iconEntry === null) {
        @unlink($targetAbsolutePath);
        $respondError(500, $languageService->translate('event_symbol:api_custom_icon_create_failed'));
    }

    EventIconCatalogUtility::invalidateCache();

    echo json_encode([
        'status' => 'success',
        'message' => $languageService->translate('event_symbol:api_upload_success'),
        'icon' => $iconEntry,
    ]);
    exit();
} elseif ($action === 'event_symbol_delete') {
    $respondError = static function (int $statusCode, string $message): never {
        http_response_code($statusCode);
        echo json_encode([
            'status' => 'error',
            'message' => $message,
        ]);
        exit();
    };

    $value = (string) ($data['value'] ?? '');
    $normalized = EventSymbolUtility::normalizeCustomImageValue($value);
    if ($normalized === '') {
        $respondError(400, $languageService->translate('event_symbol:api_invalid_custom_image_selection'));
    }

    $relativePath = EventSymbolUtility::getCustomImagePath($normalized);
    $relativePath = ltrim(PathUtility::fixFilePath($relativePath), '/');
    $allowedDirRelative = rtrim(EventIconCatalogUtility::getCustomImageDirectoryRelative(), '/');
    $allowedPrefix = $allowedDirRelative . '/';
    if (!str_starts_with(strtolower($relativePath), strtolower($allowedPrefix)) || str_contains($relativePath, '..')) {
        $respondError(400, $languageService->translate('event_symbol:api_invalid_file_path'));
    }

    $fileName = substr($relativePath, strlen($allowedPrefix));
    if ($fileName === '' || $fileName !== basename($fileName)) {
        $respondError(400, $languageService->translate('event_symbol:api_invalid_file_path'));
    }

    $targetDirAbsolute = EventIconCatalogUtility::getCustomImageDirectoryAbsolute();
    $realTargetDir = realpath($targetDirAbsolute);
    $candidatePath = $targetDirAbsolute . DIRECTORY_SEPARATOR . $fileName;
    if ($realTargetDir === false || is_link($candidatePath) || !is_file($candidatePath)) {
        $respondError(404, $languageService->translate('event_symbol:api_file_not_found'));
    }

    $realCandidate = realpath($candidatePath);
    if ($realCandidate === false || dirname($realCandidate) !== $realTargetDir) {
        $respondError(400, $languageService->translate('event_symbol:api_invalid_file_path'));
    }

    if (!@unlink($realCandidate)) {
        $respondError(500, $languageService->translate('event_symbol:api_file_delete_failed'));
    }

    EventIconCatalogUtility::invalidateCache();

    echo json_encode([
        'status' => 'success',
        'message' => $languageService->translate('event_symbol:api_delete_success'),
    ]);
    exit();
} elseif ($action === 'event_symbol_catalog') {
    echo json_encode([
        'status' => 'success',
        'catalog' => EventIconCatalogUtility::getCatalog(true),
    ]);
    exit();
    // Reset
} elseif ($action === 'reset') {
    $resetOptions = [
        'remove_media' => (bool) ($data['reset']['remove_media'] ?? false),
        'remove_print_db' => (bool) ($data['reset']['remove_print_db'] ?? false),
        'remove_ai_usage' => (bool) ($data['reset']['remove_ai_usage'] ?? false),
        'remove_ai_theme_usage' => (bool) ($data['reset']['remove_ai_theme_usage'] ?? false),
        'remove_mail_db' => (bool) ($data['reset']['remove_mail_db'] ?? false),
        'remove_config' => (bool) ($data['reset']['remove_config'] ?? false),
    ];
    $beginReset = static function () use ($loggerService, $logger, $resetOptions): void {
        $loggerService->addLogger('main');
        $loggerService->addLogger('synctodrive');
        $loggerService->addLogger('remotebuzzer');
        $loggerService->reset();
        $logger->debug(basename($_SERVER['PHP_SELF']));
        $logger->info('Resetting Photobooth.', $resetOptions);
    };

    // Remove images, videos and database
    if ($resetOptions['remove_media']) {
        try {
            \Photobooth\Ai\AiRuntime::store()->resetMedia(static function () use ($beginReset, $logger): void {
                RemoteStorageQueueService::getInstance()->resetMedia(static function () use ($beginReset, $logger): void {
                    $beginReset();
                    $logger->info('Remove media.');
                    $imageFolders = [
                        FolderEnum::IMAGES->absolute(),
                        FolderEnum::KEYING->absolute(),
                        FolderEnum::PRINT->absolute(),
                        FolderEnum::QR->absolute(),
                        FolderEnum::TEST->absolute(),
                        FolderEnum::THUMBS->absolute(),
                        FolderEnum::TEMP->absolute(),
                    ];
                    $filesystem = new Filesystem();
                    $finder = (new Finder())
                        ->files()
                        ->in($imageFolders)
                        ->name(['*.jpg', '*.mp4', '*.gif']);
                    foreach ($finder as $file) {
                        $logger->info($file->getRealPath() . ' deleted.');
                        $filesystem->remove($file->getRealPath());
                    }
                    $filesystem->remove(glob(FolderEnum::TEST->absolute() . DIRECTORY_SEPARATOR . '*-text.png') ?: []);
                    $wsCacheDir = \Photobooth\Service\WirelessShareService::getBleCacheDir();
                    if (is_dir($wsCacheDir) && !is_link($wsCacheDir)) {
                        $filesystem->remove(glob($wsCacheDir . DIRECTORY_SEPARATOR . '*') ?: []);
                    }

                    $aiJobsDir = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'ai-jobs';
                    if (is_dir($aiJobsDir)) {
                        foreach (['ai_*.tmp', 'ai_*_in.jpg'] as $pattern) {
                            $filesystem->remove(glob($aiJobsDir . DIRECTORY_SEPARATOR . $pattern) ?: []);
                        }
                    }

                    $database = DatabaseManagerService::getInstance();
                    if ($database->clearDB()) {
                        $logger->debug($database->databaseFile . ' deleted.');
                    } elseif (is_file($database->databaseFile)) {
                        throw new \RuntimeException('Unable to remove the media database.');
                    }

                    ImageMetadataCacheService::getInstance()->clear();
                    $logger->debug('Image metadata cache cleared.');
                });
            });
        } catch (\Throwable $error) {
            $logger->error('Media reset failed.', ['error' => $error->getMessage()]);
            http_response_code(500);
            echo json_encode(['status' => 'error', 'message' => LanguageService::getInstance()->translate('reset:failed')]);
            exit();
        }
        $logger->info('Remote storage queue cleared.');
    } else {
        $beginReset();
    }

    // Remove print database
    if ($resetOptions['remove_print_db']) {
        $logger->info('Remove print database.');
        $printManager = PrintManagerService::getInstance();
        if ($printManager->removePrintDb()) {
            $logger->info('printed.csv deleted.');
        }
        if ($printManager->unlockPrint()) {
            $logger->info('print.lock deleted.');
        }
        if ($printManager->removePrintCounter()) {
            $logger->info('print.count deleted.');
        }
    }

    // Reset AI usage counters (preserves per-theme sort statistics)
    if ($resetOptions['remove_ai_usage']) {
        $logger->info('Reset AI usage counters.');
        \Photobooth\Ai\AiRuntime::store()->resetUsageCounters();
    }

    // Reset AI theme usage statistics
    if ($resetOptions['remove_ai_theme_usage']) {
        $logger->info('Reset AI theme usage statistics.');
        \Photobooth\Ai\AiRuntime::store()->resetThemeUsage();
    }

    // Remove mail database
    if ($resetOptions['remove_mail_db']) {
        $logger->info('Remove mail database.');
        $mailService = MailService::getInstance();
        $mailService->resetDatabase();
    }

    // Remove personal config
    if ($resetOptions['remove_config']) {
        $logger->info('Remove "config/my.config.inc.php".');
        if (is_file(PathUtility::getAbsolutePath('config/my.config.inc.php'))) {
            unlink(PathUtility::getAbsolutePath('config/my.config.inc.php'));
        }
    }

    echo json_encode([
        'status' => 'success',
        'message' => 'Photobooth resetted.'
    ]);
} elseif ($action === 'config') {
    $logger->debug('Saving Photobooth configuration...');
    $expectedRevision = is_scalar($data['configuration_revision'] ?? null) ? (string) $data['configuration_revision'] : '';
    $captionSettings = is_string($data['theme_caption_settings'] ?? null) ? json_decode($data['theme_caption_settings'], true) : null;
    unset($data['configuration_revision'], $data['theme_caption_settings']);
    $newConfig = ArrayUtility::mergeRecursive($defaultConfig, $data);
    // Keep the raw text because the form parser converts the strings 'true' and 'false' to booleans.
    $newConfig['ui']['custom_css'] = $_POST['ui']['custom_css'] ?? $config['ui']['custom_css'];
    $iconifyToCache = [];
    if (isset($newConfig['event']['symbol'])) {
        $newConfig['event']['symbol'] = EventSymbolUtility::normalize($newConfig['event']['symbol']);
        if (EventSymbolUtility::getSymbolType($newConfig['event']['symbol']) === 'iconify') {
            $iconifyToCache[$newConfig['event']['symbol']] = true;
        }
    }
    if (isset($newConfig['icons']) && is_array($newConfig['icons'])) {
        $newConfig['icons'] = EventSymbolUtility::normalizeIconsConfig(
            $newConfig['icons'],
            is_array($defaultConfig['icons'] ?? null) ? $defaultConfig['icons'] : []
        );
        foreach ($newConfig['icons'] as $iconKey => $iconValue) {
            if (
                !in_array($iconKey, EventSymbolUtility::NON_SINGLE_ICON_KEYS, true)
                && is_string($iconValue)
                && EventSymbolUtility::getSymbolType($iconValue) === 'iconify'
            ) {
                $iconifyToCache[$iconValue] = true;
            }
        }
    }

    $rootPath = PathUtility::getRootPath();

    $normalizePath = static function (?string $path) use ($rootPath): ?string {
        if ($path === null || $path === '') {
            return $path;
        }

        // Strip installation root from absolute filesystem paths written by the file chooser
        if ($rootPath !== '' && str_starts_with($path, $rootPath)) {
            $path = substr($path, strlen($rootPath));
        }

        // Trim leading slashes so we store project-relative paths like
        // "private/..." or "resources/..." instead of "/private/...".
        return ltrim($path, '/');
    };

    // Logo and UI images
    $newConfig['logo']['path']             = $normalizePath($newConfig['logo']['path'] ?? null);
    $newConfig['ui']['shutter_cheese_img'] = $normalizePath($newConfig['ui']['shutter_cheese_img'] ?? null);

    // Frames and backgrounds which may be selected via image picker
    $newConfig['picture']['frame']       = $normalizePath($newConfig['picture']['frame'] ?? null);
    $newConfig['collage']['frame']       = $normalizePath($newConfig['collage']['frame'] ?? null);
    $newConfig['background']['defaults'] = $normalizePath($newConfig['background']['defaults'] ?? null);
    $newConfig['background']['admin']    = $normalizePath($newConfig['background']['admin'] ?? null);
    $newConfig['background']['chroma']   = $normalizePath($newConfig['background']['chroma'] ?? null);
    $newConfig['collage']['placeholderpath'] = $normalizePath($newConfig['collage']['placeholderpath'] ?? null);
    $newConfig['screensaver']['image_source']   = $normalizePath($newConfig['screensaver']['image_source'] ?? null);
    $newConfig['screensaver']['video_source']   = $normalizePath($newConfig['screensaver']['video_source'] ?? null);
    $newConfig['wireless_share']['quickshare_video'] = $normalizePath($newConfig['wireless_share']['quickshare_video'] ?? null);
    $newConfig['wireless_share']['airdrop_video'] = $normalizePath($newConfig['wireless_share']['airdrop_video'] ?? null);
    if (isset($newConfig['screensaver']['switch_seconds'])) {
        $newConfig['screensaver']['switch_seconds'] = (int)$newConfig['screensaver']['switch_seconds'];
    }
    if (isset($newConfig['screensaver']['timeout_minutes'])) {
        $newConfig['screensaver']['timeout_minutes'] = (int)$newConfig['screensaver']['timeout_minutes'];
    }
    if (isset($newConfig['screensaver']['text_backdrop_opacity'])) {
        $newConfig['screensaver']['text_backdrop_opacity'] = (float)$newConfig['screensaver']['text_backdrop_opacity'];
    }

    // Fonts selected via font picker
    $newConfig['textonpicture']['font'] = $normalizePath($newConfig['textonpicture']['font'] ?? null);
    $newConfig['textoncollage']['font'] = $normalizePath($newConfig['textoncollage']['font'] ?? null);
    $newConfig['textonprint']['font']   = $normalizePath($newConfig['textonprint']['font'] ?? null);
    $newConfig['print']['frame']        = $normalizePath($newConfig['print']['frame'] ?? null);

    $keepExistingSecret = static function (string $key, ?string $current, array $config): ?string {
        if (($current ?? '') === '' && isset($config['login'][$key])) {
            return $config['login'][$key];
        }
        return $current;
    };

    $newConfig['login']['password']   = $keepExistingSecret('password', $newConfig['login']['password'] ?? null, $config);
    $newConfig['login']['pin']        = $keepExistingSecret('pin', $newConfig['login']['pin'] ?? null, $config);
    $newConfig['login']['rental_pin'] = $keepExistingSecret('rental_pin', $newConfig['login']['rental_pin'] ?? null, $config);

    // Hash password early when a new value is provided
    if (!empty($newConfig['login']['password']) && $newConfig['login']['password'] !== ($config['login']['password'] ?? null)) {
        $newConfig['login']['password'] = password_hash($newConfig['login']['password'], PASSWORD_DEFAULT);
    }

    $loginEnabled      = !empty($newConfig['login']['enabled']);
    $loginKeypad       = !empty($newConfig['login']['keypad']);
    $rentalKeypad      = !empty($newConfig['login']['rental_keypad']);
    $loginPinIsHashed  = AdminKeypad::isHashedPin($newConfig['login']['pin'] ?? null);
    $rentalPinIsHashed = AdminKeypad::isHashedPin($newConfig['login']['rental_pin'] ?? null);

    if ($loginEnabled) {
        $hasPassword = !empty($newConfig['login']['password']);
        $hasKeypad   = $loginKeypad;

        if ($hasKeypad && !$loginPinIsHashed && strlen($newConfig['login']['pin']) !== 4) {
            $logger->debug('Keypad pin invalid; disabling keypad.', $newConfig['login']);
            $newConfig['login']['keypad'] = false;
            $hasKeypad = false;
        }

        if (!$hasPassword && !$hasKeypad) {
            $newConfig['login']['enabled'] = false;
            $logger->debug('Password and keypad missing. Login disabled.', $newConfig['login']);
        }
    } else {
        $newConfig['login']['keypad'] = false;
    }

    // Normalize screensaver boolean values (checkbox submits strings)
    if (isset($newConfig['screensaver']['enabled'])) {
        $newConfig['screensaver']['enabled'] = filter_var($newConfig['screensaver']['enabled'], FILTER_VALIDATE_BOOLEAN);
    }

    if ($rentalKeypad) {
        $rentalPin = $newConfig['login']['rental_pin'] ?? '';
        if ((!$rentalPinIsHashed && strlen($rentalPin) !== 4) || $rentalPin === ($newConfig['login']['pin'] ?? null)) {
            $logger->debug('Rental keypad pin invalid; disabling rental keypad.', $newConfig['login']);
            $newConfig['login']['rental_keypad'] = false;
            $newConfig['login']['rental_pin'] = '';
        }
    }

    if (isset($newConfig['filters']['enabled']) && $newConfig['filters']['enabled'] == true) {
        if (isset($newConfig['picture']['keep_original']) && !$newConfig['picture']['keep_original']) {
            $newConfig['filters']['enabled'] = false;
            $logger->debug('Filters disabled, you must keep original images in tmp folder to use this function.', [$newConfig['filters'], $newConfig['picture']]);
        }
    }

    if (isset($newConfig['filters']['disabled']) && $newConfig['filters']['disabled'] == false) {
        $newConfig['filters']['disabled'] = [];
    }

    if (isset($newConfig['commands']['preview']) && !empty($newConfig['commands']['preview'])) {
        if (strpos($newConfig['commands']['preview'], 'cameracontrol') !== false) {
            $newConfig['preview']['bsm'] = strpos($newConfig['commands']['preview'], '--bsm') !== false;
        }
    }

    if ($newConfig['preview']['camTakesPic'] && $newConfig['preview']['mode'] != 'device_cam' && $newConfig['preview']['mode'] != 'gphoto') {
        $newConfig['preview']['camTakesPic'] = false;
        $logger->debug('Device cam takes picture disabled. Can take images from preview only from gphoto2 and device cam preview.');
    }

    if (Environment::isWindows()) {
        if (!empty($newConfig['remotebuzzer']['enabled'])) {
            $newConfig['remotebuzzer']['enabled'] = false;
            $logger->debug('Remotebuzzer server unsupported on Windows.');
        }
        if (!empty($newConfig['synctodrive']['enabled'])) {
            $newConfig['synctodrive']['enabled'] = false;
            $logger->debug('Sync pictures to USB stick unsupported on Windows.');
        }
    }

    if (isset($newConfig['remotebuzzer']['port']) && empty($newConfig['remotebuzzer']['port'])) {
        $newConfig['remotebuzzer']['port'] = 14711;
    }

    if (isset($newConfig['database']['file']) && empty($newConfig['database']['file'])) {
        $newConfig['database']['file'] = 'db';
    }

    if (isset($newConfig['mail']['file']) && empty($newConfig['mail']['file'])) {
        $newConfig['mail']['file'] = 'mail-adresses';
    }

    if ($newConfig['get_request']['countdown'] || $newConfig['get_request']['processed']) {
        if (isset($newConfig['get_request']['server']) && empty($newConfig['get_request']['server'])) {
            $newConfig['get_request']['countdown'] = false;
            $newConfig['get_request']['processed'] = false;
            $logger->debug('No GET request server entered. Disabled GET request options.');
        }
    }

    // Collage json config
    $newConfig['collage']['limit'] = $newConfig['collage']['limit'] ?? $defaultConfig['collage']['limit'];
    if ($newConfig['collage']['enabled']) {
        $limitData = Collage::calculateLimit($newConfig['collage'], $logger);
        $newConfig['collage']['limit'] = $limitData['limit'];
        $newConfig['collage']['placeholder'] = $limitData['placeholderEnabled'];
        if ($newConfig['collage']['limit'] < 1) {
            $newConfig['collage']['enabled'] = false;
        }
    }

    if ($newConfig['picture']['take_frame'] && $newConfig['picture']['frame'] === '') {
        $newConfig['picture']['take_frame'] = false;
        $logger->debug('Picture frame empty. Disabled picture frame.');
    }

    if ($newConfig['collage']['take_frame'] && $newConfig['collage']['frame'] === '') {
        $newConfig['collage']['take_frame'] = false;
        $logger->debug('Collage frame empty. Disabled collage frame.');
    }

    if ($newConfig['print']['print_frame'] && $newConfig['print']['frame'] === '') {
        $newConfig['print']['print_frame'] = false;
        $logger->debug('Print frame empty. Disabled frame on print.');
    }

    if ($newConfig['textonpicture']['enabled'] && $newConfig['textonpicture']['font'] === '') {
        $newConfig['textonpicture']['enabled'] = false;
        $logger->debug('Picture font is empty. Disabled text on picture.');
    }

    if ($newConfig['textoncollage']['enabled'] && $newConfig['textoncollage']['font'] === '') {
        $newConfig['textoncollage']['enabled'] = false;
        $logger->debug('Collage font is empty. Disabled text on picture.');
    }

    if ($newConfig['textonprint']['enabled'] && $newConfig['textonprint']['font'] === '') {
        $newConfig['textonprint']['enabled'] = false;
        $logger->debug('Print font is empty. Disabled text on print.');
    }

    // Hash password if a plain value slipped through (e.g., kept existing value while login disabled)
    if (!empty($newConfig['login']['password'])) {
        $passwordInfo = password_get_info($newConfig['login']['password']);
        if (($passwordInfo['algo'] ?? 0) === 0) {
            $newConfig['login']['password'] = password_hash($newConfig['login']['password'], PASSWORD_DEFAULT);
        }
    }

    // Hash PINs just before save to ensure storage never keeps plain values
    foreach (['pin', 'rental_pin'] as $pinField) {
        if (!empty($newConfig['login'][$pinField]) && !AdminKeypad::isHashedPin($newConfig['login'][$pinField])) {
            $newConfig['login'][$pinField] = password_hash($newConfig['login'][$pinField], PASSWORD_DEFAULT);
        }
    }

    if ($newConfig['logo']['enabled']) {
        $logoPath = $newConfig['logo']['path'];

        if (empty($logoPath)) {
            $newConfig['logo']['enabled'] = false;
            $logger->debug('Logo path empty. Logo disabled.', $newConfig['logo']);
        } else {
            try {
                $absoluteLogoPath = PathUtility::resolveFilePath($logoPath);
            } catch (\Exception $e) {
                $newConfig['logo']['enabled'] = false;
                $logger->debug('Logo file path does not exist or is not readable. Logo disabled.', [
                    'logo'  => $newConfig['logo'],
                    'error' => $e->getMessage(),
                ]);
                $absoluteLogoPath = null;
            }

            if ($absoluteLogoPath !== null) {
                $newConfig['logo']['path'] = PathUtility::fixFilePath($logoPath);
                $ext                       = pathinfo($absoluteLogoPath, PATHINFO_EXTENSION);

                if ($ext === 'svg') {
                    $logger->debug('Logo file is SVG, path saved.', $newConfig['logo']);
                } else {
                    $imageInfo = @getimagesize($absoluteLogoPath);
                    if ($imageInfo === false) {
                        $newConfig['logo']['enabled'] = false;
                        $logger->debug(
                            'Logo file is not a supported image type [' . $ext . ']. Logo disabled.',
                            $newConfig['logo'],
                        );
                    }
                }
            }
        }
    }

    try {
        $captionSettings = is_array($captionSettings) ? $captionSettings : [];
        $relativePosition = ThemeService::getRelativePictureTextPosition($config['textonpicture'], $newConfig['textonpicture'], $captionSettings);
        if ($relativePosition !== []) {
            $newConfig['textonpicture']['relative_position'] = $relativePosition;
        } else {
            unset($newConfig['textonpicture']['relative_position']);
        }
        $newConfig['textoncollage']['layout_text_positions'] = ThemeService::mergeCollageTextPositions($config['textoncollage']['layout_text_positions'], $captionSettings);
        foreach (['cached_models', 'cached_model_details', 'cached_models_provider', 'cached_models_base_url'] as $aiCacheKey) {
            $newConfig['ai'][$aiCacheKey] = $config['ai'][$aiCacheKey];
        }
        if (!\Photobooth\Configuration\Section\AiConfiguration::isAutoApplySelectionValid(is_array($newConfig['ai'] ?? null) ? $newConfig['ai'] : [])) {
            http_response_code(422);
            echo json_encode([
                'status' => 'error',
                'message' => LanguageService::getInstance()->translate('ai:auto_apply_single_theme_required'),
            ]);
            exit;
        }
        if (!$configurationService->update($newConfig, $expectedRevision)) {
            http_response_code(409);
            echo json_encode([
                'status' => 'conflict',
                'message' => LanguageService::getInstance()->translate('configurationChangedReload'),
            ]);
            exit;
        }
        $oldPreviewUrl = (string) ($config['preview']['url'] ?? '');
        $wasPreloadEnabled = ($config['preview']['mode'] ?? '') === 'url' && (int) ($config['preview']['go2rtc_preload_timeout'] ?? 0) > 0;
        $isPreloadEnabled = ($newConfig['preview']['mode'] ?? '') === 'url' && (int) ($newConfig['preview']['go2rtc_preload_timeout'] ?? 0) > 0;
        if ($wasPreloadEnabled && (!$isPreloadEnabled || (string) ($newConfig['preview']['url'] ?? '') !== $oldPreviewUrl)) {
            Go2rtcUtility::cancelPreload($oldPreviewUrl);
        }
        $cacheStartedAt = microtime(true);
        $cacheFailures = 0;
        foreach (array_keys($iconifyToCache) as $iconifyValue) {
            if ((microtime(true) - $cacheStartedAt) >= 6.0 || $cacheFailures >= 3) {
                break;
            }
            if (EventSymbolUtility::cacheIconifySvg($iconifyValue) === null) {
                $cacheFailures++;
            } else {
                $cacheFailures = 0;
            }
        }
        try {
            $configurationService->load();
            \Photobooth\Ai\AiRuntime::autoThemeService()->triggerIfNeeded($configurationService->getConfiguration());
        } catch (\Throwable $exception) {
            // Never block saving admin settings if background auto-theme trigger fails.
            $logger->warning('Background auto-theme trigger failed.', [
                'error' => $exception->getMessage(),
            ]);
        }
        $logger->debug('New config saved.');
        echo json_encode([
            'status' => 'success',
            'message' => 'New config saved.',
        ]);
    } catch (\Exception $exception) {
        $logger->error('ERROR: Config can not be saved!', ['error' => $exception->getMessage()]);
        echo json_encode([
            'status' => 'error',
            'message' => $exception->getMessage(),
        ]);
    }
} else {
    $logger->error('ERROR: Unknown action.');
    echo json_encode([
        'status' => 'error',
        'message' => 'Unknown action.',
    ]);
    die();
}

// Kill service daemons after config has changed
ProcessService::getInstance()->shutdown();
exit();
