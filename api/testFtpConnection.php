<?php

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Service\RemoteStorageService;

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit();
}

checkCsrfOrFail($_POST);
session_write_close();

// Test the values currently entered in the admin form (they may not be
// saved yet), falling back to the saved configuration.
$settings = $config['ftp'];
$form = is_array($_POST['ftp'] ?? null) ? $_POST['ftp'] : [];
foreach (['host', 'username', 'title', 'path', 'url', 'qr_link'] as $key) {
    if (isset($form[$key]) && is_string($form[$key])) {
        $settings[$key] = $form[$key];
    }
}
$missing = [];
$port = filter_var($form['port'] ?? $settings['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
if ($port === false) {
    $missing[] = 'port';
} else {
    $settings['port'] = $port;
}
if (isset($form['timeout'])) {
    $timeout = filter_var($form['timeout'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 5, 'max_range' => 60]]);
    if ($timeout === false) {
        $missing[] = 'timeout';
    } else {
        $settings['timeout'] = $timeout;
    }
}
$type = $form['type'] ?? $settings['type']->value;
$type = is_string($type) ? RemoteStorageTypeEnum::tryFrom($type) : null;
if ($type === null) {
    $missing[] = 'type';
} else {
    $settings['type'] = $type;
}
foreach (['host', 'username'] as $key) {
    if (trim((string) $settings[$key]) === '') {
        $missing[] = $key;
    }
}
if (!empty($missing)) {
    echo json_encode([
        'response' => 'error',
        'message' => 'ftp:missing_parameters',
        'missing' => $missing,
    ]);
    exit();
}

$connectionKeys = array_flip(['host', 'port', 'type', 'username']);
$sameConnection = array_intersect_key($settings, $connectionKeys) === array_intersect_key($config['ftp'], $connectionKeys);
$settings['password'] = is_string($form['password'] ?? null) ? $form['password'] : ($sameConnection ? $config['ftp']['password'] : '');
$settings['private_key'] = is_string($form['private_key'] ?? null) ? $form['private_key'] : ($sameConnection ? ($config['ftp']['private_key'] ?? '') : '');
$samePrivateKey = $sameConnection && $settings['private_key'] === ($config['ftp']['private_key'] ?? '');
$settings['passphrase'] = is_string($form['passphrase'] ?? null) ? $form['passphrase'] : ($samePrivateKey ? ($config['ftp']['passphrase'] ?? '') : '');

$remoteStorage = new RemoteStorageService($settings, queueWorker: true);
if (!$remoteStorage->testConnection()) {
    echo json_encode([
        'response' => 'error',
        'message' => 'ftp:no_connection',
        'missing' => [],
        'detail' => $remoteStorage->getLastError(),
    ]);
    exit();
}

// Show what the path / URL settings resolve to, so the result of the
// placeholders can be checked before the first upload.
echo json_encode([
    'response' => 'success',
    'message' => 'ftp:connected',
    'missing' => [],
    'path' => '/' . $remoteStorage->getStorageFolder(),
    'link' => trim((string) $settings['url']) !== '' ? $remoteStorage->getPhotoUrl('example.jpg') : '',
]);
exit();
