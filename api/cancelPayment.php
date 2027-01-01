<?php

declare(strict_types=1);

use Photobooth\Utility\PathUtility;

require_once dirname(__DIR__) . '/lib/boot.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'error' => 'Method not allowed']);
    exit;
}

if (empty($_SESSION['csrf'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'error' => 'Invalid CSRF token']);
    exit;
}
checkCsrfOrFail($_POST);
session_write_close();

$jobId = trim((string)($_POST['job_id'] ?? ''));
if (preg_match('/^[a-f0-9]{32}$/', $jobId) !== 1) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'Invalid job_id']);
    exit;
}

$runDir = PathUtility::getAbsolutePath('var/run/payments');
$jobFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.json';
$lockFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.lock';

if (!is_dir($runDir) || !is_file($jobFile)) {
    echo json_encode(['status' => 'missing']);
    exit;
}

$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'error' => 'Unable to lock payment state']);
    exit;
}

try {
    if (!flock($lockHandle, LOCK_EX)) {
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'Unable to lock payment state']);
        exit;
    }

    $raw = is_file($jobFile) ? file_get_contents($jobFile) : false;
    $job = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($job)) {
        echo json_encode(['status' => 'invalid']);
        exit;
    }

    if ((string)($job['job_id'] ?? '') !== $jobId) {
        echo json_encode(['status' => 'mismatch']);
        exit;
    }

    if (!empty($job['paid']) || !empty($job['printed'])) {
        echo json_encode(['status' => 'already_paid']);
        exit;
    }

    $job['payment_status'] = 'cancelled';
    $job['qr_status'] = 'cancelled';
    $job['solo_status'] = 'cancelled';
    $job['cancelled_at'] = date('c');

    $tmpFile = $runDir . DIRECTORY_SEPARATOR . '.job_' . bin2hex(random_bytes(8)) . '.tmp';
    $encoded = json_encode($job, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    if (!is_string($encoded) || file_put_contents($tmpFile, $encoded, LOCK_EX) === false) {
        @unlink($tmpFile);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'Failed to cancel payment job']);
        exit;
    }
    @chmod($tmpFile, 0600);
    if (!@rename($tmpFile, $jobFile)) {
        @unlink($tmpFile);
        http_response_code(500);
        echo json_encode(['status' => 'error', 'error' => 'Failed to cancel payment job']);
        exit;
    }

    echo json_encode(['status' => 'cancelled']);
} finally {
    flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
}
