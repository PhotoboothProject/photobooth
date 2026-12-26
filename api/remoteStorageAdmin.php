<?php

/** @var array $config */

require_once __DIR__ . '/../admin/admin_boot.php';

use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;

header('Content-Type: application/json');

$logger = LoggerService::getInstance()->getLogger('remotestorage');
$queue = RemoteStorageQueueService::getInstance();

// Inspect the upload queue: per-file status plus counts.
if (isset($_GET['list'])) {
    $entries = $queue->getEntries();
    echo json_encode([
        'counts' => $queue->getCounts($entries),
        'entries' => $entries,
    ]);
    exit();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(400);
    echo json_encode(['error' => 'Invalid request.']);
    exit();
}

checkCsrfOrFail($_POST);

$action = $_POST['action'] ?? null;

if ($action === 'retry') {
    $file = null;
    $entry = $_POST['entry'] ?? null;
    if ($entry !== null) {
        if (!is_string($entry) || $entry === '') {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid queue entry.']);
            exit();
        }
        if (!$config['ftp']['enabled'] || !$queue->retryEntry($entry)) {
            http_response_code(409);
            echo json_encode(['error' => 'This queue entry cannot be retried.']);
            exit();
        }
    } elseif (isset($_POST['file']) && $_POST['file'] !== '') {
        $file = $_POST['file'];
        if (!is_string($file) || preg_match('/^[A-Za-z0-9._-]+$/D', $file) !== 1 || $file === '.' || $file === '..') {
            http_response_code(400);
            echo json_encode(['error' => 'Invalid file name provided']);
            exit();
        }
    }
    $count = $entry !== null ? 1 : $queue->retryFailed($file);
    $logger->info('Remote storage jobs reset to pending', ['count' => $count, 'file' => $file, 'entry' => $entry]);
    echo json_encode([
        'status' => 'success',
        'retried' => $count,
        'hint' => 'trigger api/remoteStorageUpload.php to start uploading',
    ]);
    exit();
}

if ($action === 'clear') {
    $count = $queue->clearFinished();
    $logger->info('Finished upload entries cleared', ['count' => $count]);
    echo json_encode(['status' => 'success', 'cleared' => $count]);
    exit();
}

http_response_code(400);
echo json_encode(['error' => 'Unknown action.']);
exit();
