<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\FileDelete;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;

header('Content-Type: application/json');
checkCsrfOrFail($_POST);

$logger = LoggerService::getInstance()->getLogger('main');
$logger->debug(basename($_SERVER['PHP_SELF']));

try {
    if (empty($_POST['file'])) {
        throw new \Exception('No file provided');
    }
    $file = basename((string)$_POST['file']);
    if ($file === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $file)) {
        throw new \Exception('Invalid file name provided');
    }
} catch (\Exception $e) {
    // Handle the exception
    $logger->error($e->getMessage(), $_POST);
    echo json_encode(['error' => $e->getMessage()]);
    die();
}

$fileBaseName = pathinfo($file, PATHINFO_FILENAME);
$filesToDelete = [$file];
$imagesDir = FolderEnum::IMAGES->absolute();
$paths = [
    $imagesDir,
    FolderEnum::THUMBS->absolute(),
    FolderEnum::KEYING->absolute(),
];

$paths[] = FolderEnum::TEMP->absolute();

// Collect possible single images belonging to the collage
// Catch any single images that match the base pattern, even if keep_single_images is off or limit changed
foreach ($paths as $path) {
    $matches = glob($path . DIRECTORY_SEPARATOR . $fileBaseName . '-*.jpg');
    if ($matches !== false) {
        foreach ($matches as $matchedFile) {
            $filesToDelete[] = basename($matchedFile);
        }
    }
    if ($path === FolderEnum::TEMP->absolute() && preg_match('/^(.+)_ai_([a-z0-9-]+)$/', $fileBaseName, $aiMatch) === 1) {
        $pattern = '/^' . preg_quote($aiMatch[1], '/') . '-\d+_ai_' . preg_quote($aiMatch[2], '/') . '\.jpg$/';
        $aiMatches = glob($path . DIRECTORY_SEPARATOR . $aiMatch[1] . '-*_ai_' . $aiMatch[2] . '.jpg');
        if ($aiMatches !== false) {
            foreach ($aiMatches as $matchedFile) {
                $base = basename($matchedFile);
                if (preg_match($pattern, $base) === 1) {
                    $filesToDelete[] = $base;
                }
            }
        }
    }
}

$filesToDelete = array_values(array_unique($filesToDelete));

$logData = [
    'success' => true,
    'file' => $file,
    'files' => [],
    'deletedImages' => [],
];

// Remove cached metadata for this file and its thumb, if present
ImageMetadataCacheService::getInstance()->remove(FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $file);
ImageMetadataCacheService::getInstance()->remove(FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $file);

foreach ($filesToDelete as $fileName) {
    $delete = new FileDelete($fileName, $paths, (bool) $config['picture']['keep_original']);
    $delete->deleteFiles();
    $wsCacheFile = \Photobooth\Service\WirelessShareService::getBleCacheDir() . DIRECTORY_SEPARATOR . $fileName;
    if (is_file($wsCacheFile) || is_link($wsCacheFile)) {
        @unlink($wsCacheFile);
    }
    $singleLogData = $delete->getLogData();
    $logData['files'][$fileName] = $singleLogData;
    if (!is_file($imagesDir . DIRECTORY_SEPARATOR . $fileName)) {
        $logData['deletedImages'][] = $fileName;
    }
    if (!$singleLogData['success']) {
        $logData['success'] = false;
        continue;
    }

    if ($config['database']['enabled']) {
        $database = DatabaseManagerService::getInstance();
        $database->deleteContentFromDB($fileName);
    }
}

try {
    RemoteStorageQueueService::getInstance()->delete($logData['deletedImages'], $config['ftp']['enabled'] && $config['ftp']['delete']);
} catch (\Throwable $e) {
    $logger->error('Failed to update remote storage queue after local deletion', ['error' => $e->getMessage()]);
}

if (!$logData['success'] || $config['dev']['loglevel'] > 1) {
    $logger->debug('data', $logData);
}

$logString = json_encode($logData);
echo $logString;
exit();
