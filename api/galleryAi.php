<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/boot.php';

use Photobooth\Service\GalleryAiService;

header('Content-Type: application/json; charset=utf-8');

$respond = static function (int $status, array $data): never {
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    $respond(405, ['ok' => false, 'errorCode' => 'METHOD_NOT_ALLOWED']);
}

/** @var array<string, mixed> $config */
$allowed = empty($config['login']['enabled'])
    || in_array($_SERVER['REMOTE_ADDR'] ?? '', $config['protect']['ip_whitelist'] ?? [], true)
    || (empty($config['protect']['localhost_index']) && isset($_SERVER['SERVER_ADDR']) && ($_SERVER['REMOTE_ADDR'] ?? '') === $_SERVER['SERVER_ADDR'])
    || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)
    || empty($config['protect']['index']);

if (!$allowed) {
    $respond(401, ['ok' => false, 'errorCode' => 'UNAUTHORIZED']);
}

if (!GalleryAiService::isGalleryAiEnabled($config)) {
    $respond(200, [
        'ok' => true,
        'enabled' => false,
        'available' => false,
        'originalFile' => null,
        'sourceStyle' => 'photo',
    ]);
}

$file = $_GET['file'] ?? null;
if (!is_string($file) || trim($file) === '') {
    $respond(400, ['ok' => false, 'errorCode' => 'INVALID_FILE']);
}

$result = GalleryAiService::resolveOriginalInTmp($file, $config);

$respond(200, [
    'ok' => true,
    'enabled' => $result['enabled'],
    'available' => $result['available'],
    'originalFile' => $result['originalFile'],
    'sourceStyle' => $result['sourceStyle'],
]);
