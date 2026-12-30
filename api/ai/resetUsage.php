<?php

declare(strict_types=1);

/** @var array $config */

require_once __DIR__ . '/../../lib/boot.php';

use Photobooth\Ai\AiRuntime;
use Photobooth\Utility\LoginMenuUtility;

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed.']);
    exit;
}

if (!empty($config['login']['enabled']) && !LoginMenuUtility::isMenuSessionActive($_SESSION)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized.']);
    exit;
}

checkCsrfOrFail($_POST);

try {
    AiRuntime::store()->resetUsageCounters();
    echo json_encode(['success' => true]);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to reset AI usage counter.']);
}
