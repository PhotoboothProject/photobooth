<?php

/** @var array $config */

require_once __DIR__ . '/../lib/boot.php';

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RemoteStorageQueueService;
use Photobooth\Service\RemoteStorageService;

header('Content-Type: application/json');

/** @return list<string> */
function sanitizeFileList(mixed $list): array
{
    if (!is_string($list)) {
        return [];
    }

    $files = [];
    foreach (explode(',', $list) as $file) {
        if (preg_match('/^[A-Za-z0-9._-]+$/D', $file) === 1 && $file !== '.' && $file !== '..') {
            $files[] = $file;
            if (count($files) >= 50) {
                break;
            }
        }
    }

    return array_values(array_unique($files));
}

$logger = LoggerService::getInstance()->getLogger('remotestorage');

try {
    $queue = RemoteStorageQueueService::getInstance();
    if (isset($_GET['status'])) {
        session_write_close();
        $files = [];
        foreach ($queue->getStatusForFiles(sanitizeFileList($_GET['files'] ?? null)) as $file => $entry) {
            $files[$file] = ['status' => $entry['status']];
        }
        echo json_encode(['enabled' => (bool) $config['ftp']['enabled'], 'files' => (object) $files]);
        exit();
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid request.']);
        exit();
    }

    checkCsrfOrFail($_POST);
    $selector = $_POST['entry'] ?? null;
    if ($selector !== null && (!is_string($selector) || $selector === '')) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid queue entry.']);
        exit();
    }
    session_write_close();

    $response = ['ok' => true, 'drained' => 0, 'drainedFiles' => 0, 'pending' => 0, 'failed' => 0, 'blocked' => 0, 'running' => false, 'skipped' => false, 'paused' => false, 'more' => false];
    if (!$config['ftp']['enabled']) {
        $response['skipped'] = true;
    } elseif (!$queue->acquireDrainLock()) {
        $response['running'] = true;
    } else {
        ignore_user_abort(true);
        @set_time_limit(max(60, (int) ($config['ftp']['timeout'] ?? 30) + 45));
        try {
            $retry = $queue->getConnectionRetry();
            $response['paused'] = $retry !== null && ($retry['retryAt'] === null || $retry['retryAt'] > time());
            if (!$response['paused']) {
                $queue->recoverInterrupted();
                $remoteStorage = new RemoteStorageService(queueWorker: true);
                $storageFolder = $remoteStorage->getStorageFolder();
                $priority = sanitizeFileList($_POST['files'] ?? null);
                $handled = [];
                $deadline = hrtime(true) + 12_000_000_000;

                while ($selector === null || $handled === []) {
                    if (count($handled) >= 20 || hrtime(true) >= $deadline) {
                        $response['more'] = $selector === null && $queue->getCounts()[RemoteStorageQueueService::STATUS_PENDING] > 0;
                        break;
                    }
                    $entry = $queue->claimNext($priority, $handled, $selector);
                    if ($entry === null) {
                        break;
                    }
                    $handled[] = $entry['id'];
                    $file = $entry['file'];

                    try {
                        if ($entry['operation'] === 'gallery') {
                            $remoteStorage->createWebpage();
                        } elseif ($entry['operation'] === 'delete') {
                            $remoteStorage->delete($storageFolder . '/images/' . $file);
                            $remoteStorage->delete($storageFolder . '/thumbs/' . $file);
                            $remoteStorage->delete($storageFolder . '/originals/' . $file);
                        } elseif ($entry['operation'] === 'original') {
                            $originalPath = FolderEnum::TEMP->absolute() . DIRECTORY_SEPARATOR . $file;
                            $originalHash = is_file($originalPath) ? @hash_file('xxh3', $originalPath) : false;
                            if ($originalHash === false || $originalHash !== $entry['revision']) {
                                $queue->markFailed($entry, 'Local original is missing, unreadable or changed after enqueue.', true);
                                continue;
                            }
                            $originalStream = @fopen($originalPath, 'rb');
                            if ($originalStream === false) {
                                $queue->markFailed($entry, 'Local original is missing, unreadable or changed after enqueue.', true);
                                continue;
                            }
                            try {
                                $remoteStorage->writeStream($storageFolder . '/originals/' . $file, $originalStream);
                            } finally {
                                fclose($originalStream);
                            }
                        } else {
                            $imagePath = FolderEnum::IMAGES->absolute() . DIRECTORY_SEPARATOR . $file;
                            $thumbPath = FolderEnum::THUMBS->absolute() . DIRECTORY_SEPARATOR . $file;
                            $imageHash = is_file($imagePath) ? @hash_file('xxh3', $imagePath) : false;
                            $thumbHash = is_file($thumbPath) ? @hash_file('xxh3', $thumbPath) : false;
                            if ($imageHash === false || $thumbHash === false) {
                                $queue->markFailed($entry, 'Local photo or thumbnail is missing or unreadable.', true);
                                continue;
                            }
                            $revision = $imageHash . '/' . $thumbHash;
                            if ($revision !== $entry['revision']) {
                                $queue->markFailed($entry, 'Local photo or thumbnail changed after enqueue.', true);
                                continue;
                            }
                            $imageStream = @fopen($imagePath, 'rb');
                            $thumbStream = @fopen($thumbPath, 'rb');
                            if ($imageStream === false || $thumbStream === false) {
                                if (is_resource($imageStream)) {
                                    fclose($imageStream);
                                }
                                if (is_resource($thumbStream)) {
                                    fclose($thumbStream);
                                }
                                $queue->markFailed($entry, 'Local photo or thumbnail is missing or unreadable.', true);
                                continue;
                            }
                            try {
                                $remoteStorage->writeStream($storageFolder . '/images/' . $file, $imageStream);
                                $remoteStorage->writeStream($storageFolder . '/thumbs/' . $file, $thumbStream);
                            } finally {
                                fclose($imageStream);
                                fclose($thumbStream);
                            }
                        }
                    } catch (Throwable $error) {
                        $detail = RemoteStorageService::describeException($error);
                        $context = [
                            'operation' => $entry['operation'],
                            'file' => $file,
                            'error' => $detail,
                        ];
                        if ($remoteStorage->isConnectionFailure($error)) {
                            if ($queue->pauseAfterConnectionFailure($entry, $detail)) {
                                $logger->error('Remote storage connection unavailable', $context);
                            }
                            $retry = $queue->getConnectionRetry();
                            $response['paused'] = $retry !== null && ($retry['retryAt'] === null || $retry['retryAt'] > time());
                            break;
                        }
                        $logger->error('Remote storage job failed', $context);
                        $queue->markFailed($entry, $detail);
                        continue;
                    }

                    if (!$queue->markDone($entry)) {
                        continue;
                    }
                    if ($retry !== null) {
                        if ($queue->markConnectionRestored()) {
                            $logger->info('Remote storage connection restored');
                        }
                        $retry = null;
                    }
                    $response['drained']++;
                    if (in_array($entry['operation'], ['upload', 'original'], true)) {
                        $response['drainedFiles']++;
                    }
                }
            }
        } finally {
            $queue->releaseDrainLock();
        }
    }

    $counts = $queue->getCounts();
    $response['pending'] = $counts[RemoteStorageQueueService::STATUS_PENDING];
    $response['failed'] = $counts[RemoteStorageQueueService::STATUS_FAILED];
    $response['blocked'] = $counts['blocked'];

    echo json_encode($response);
} catch (Throwable $error) {
    $logger->error('Remote storage queue unavailable', ['error' => $error->getMessage()]);
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Remote storage queue unavailable.']);
}
