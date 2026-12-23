<?php

/** @var array $config */

use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\QrCodeUtility;

require_once '../lib/boot.php';

$filename = (isset($_GET['filename']) && $_GET['filename']) != '' ? $_GET['filename'] : false;
if ($filename) {
    $filename = basename((string)$filename);
    if ($filename === '' || !preg_match('/^[A-Za-z0-9._-]+$/', $filename)) {
        http_response_code(400);
        echo 'Invalid filename.';
        exit();
    }
    $remoteStorageService = RemoteStorageService::getInstance();
    $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if ($remoteStorageService->hasPublicUrl() && !in_array($extension, ['mp4', 'mov', 'webm'], true)) {
        $url = $remoteStorageService->getPhotoUrl($filename);
    } else {
        $url = $config['qr']['url'];
        if ($config['qr']['append_filename']) {
            $url .= $filename;
        }
    }
    $url = PathUtility::getPublicPath($url, true);
    try {
        $result = QrCodeUtility::create($url);
        header('Content-Type: ' . $result->getMimeType());
        echo $result->getString();
    } catch (\Exception $e) {
        http_response_code(500);
        echo 'Error generating QR Code.';
        if ($config['dev']['loglevel'] > 1) {
            echo $e->getMessage();
        }
    }

} else {
    http_response_code(400);
    echo 'No filename defined.';
}
exit();
