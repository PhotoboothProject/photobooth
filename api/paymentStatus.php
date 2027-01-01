<?php

declare(strict_types=1);

use Photobooth\Utility\PathUtility;

require_once dirname(__DIR__) . '/lib/boot.php';

header('Content-Type: application/json');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['status' => 'error', 'error' => 'Method not allowed']);
    exit;
}

if (empty($_SESSION['csrf'])) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'error' => 'Invalid CSRF token']);
    exit;
}
checkCsrfOrFail($_GET);
session_write_close();

$requestedJobId = trim((string)($_GET['job_id'] ?? ''));
if ($requestedJobId !== '' && preg_match('/^[a-f0-9]{32}$/', $requestedJobId) !== 1) {
    http_response_code(400);
    echo json_encode(['status' => 'error', 'error' => 'Invalid job_id']);
    exit;
}

$runDir = PathUtility::getAbsolutePath('var/run/payments');
$jobFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.json';
$lockFile = $runDir . DIRECTORY_SEPARATOR . 'current_print.lock';

if (!is_dir($runDir) || !is_file($jobFile)) {
    echo json_encode([
        'status' => 'missing',
        'paid' => false,
        'printed' => false,
        'payment_status' => 'missing',
    ]);
    exit;
}

$lockHandle = @fopen($lockFile, 'c+');
if ($lockHandle === false) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'error' => 'Unable to lock payment state']);
    exit;
}

try {
    flock($lockHandle, LOCK_SH);
    $raw = is_file($jobFile) ? file_get_contents($jobFile) : false;
    flock($lockHandle, LOCK_UN);
} finally {
    fclose($lockHandle);
}

$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) {
    echo json_encode([
        'status' => 'invalid',
        'paid' => false,
        'printed' => false,
        'payment_status' => 'invalid',
    ]);
    exit;
}

$jobId = (string)($data['job_id'] ?? '');
if ($requestedJobId !== '' && $jobId !== $requestedJobId) {
    echo json_encode([
        'status' => 'mismatch',
        'paid' => false,
        'printed' => false,
        'payment_status' => 'mismatch',
    ]);
    exit;
}

$paid = (bool)($data['paid'] ?? false);
$printed = (bool)($data['printed'] ?? false);
$paymentStatus = (string)($data['payment_status'] ?? 'pending');
$expiresAt = isset($data['expires_at']) ? (int)$data['expires_at'] : 0;

if (!$paid && !$printed && $paymentStatus === 'pending' && $expiresAt > 0 && time() > $expiresAt) {
    $paymentStatus = 'expired';
}

echo json_encode([
    'status' => 'ok',
    'paid' => $paid,
    'printed' => $printed,
    'payment_status' => $paymentStatus,
    'mode' => (string)($data['mode'] ?? ''),
    'qr_status' => (string)($data['qr_status'] ?? ''),
    'solo_status' => (string)($data['solo_status'] ?? ''),
    'job_id' => $jobId,
    'filename' => (string)($data['filename'] ?? ''),
]);
