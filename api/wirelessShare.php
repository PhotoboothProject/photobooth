<?php

/** @var array<string, mixed> $config */

require_once '../lib/boot.php';

use Photobooth\Service\WirelessShareService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$wsConfig = (isset($config['wireless_share']) && is_array($config['wireless_share']))
    ? $config['wireless_share']
    : [];

$action = is_string($_GET['action'] ?? null) ? $_GET['action'] : '';
$accessError = WirelessShareService::checkAccess($action, $wsConfig);
if ($accessError !== null) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code(403);
    echo json_encode([
        'ok'    => false,
        'error' => $accessError,
    ]);
    exit();
}

$route = WirelessShareService::getRoute($action);
if ($route === null) {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    http_response_code(400);
    echo json_encode([
        'ok'    => false,
        'error' => 'Invalid action',
    ]);
    exit();
}

$rawBody = file_get_contents('php://input', false, null, 0, 16384);
$decoded = is_string($rawBody) && $rawBody !== '' ? json_decode($rawBody, true) : null;
$decoded = is_array($decoded) ? $decoded : [];

[$upstreamMethod] = $route;
if ($upstreamMethod === 'POST') {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        http_response_code(405);
        echo json_encode([
            'ok'    => false,
            'error' => 'Method not allowed',
        ]);
        exit();
    }

    $csrfKey = 'csrf';
    $incomingCsrf = '';
    foreach ([$decoded[$csrfKey] ?? null, $_POST[$csrfKey] ?? null, $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null] as $candidate) {
        if (is_string($candidate) && $candidate !== '') {
            $incomingCsrf = $candidate;
            break;
        }
    }
    checkCsrfOrFail([$csrfKey => $incomingCsrf], $csrfKey);
    unset($decoded['csrf']);
}

if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

try {
    $payload = WirelessShareService::preparePayload($action, $decoded, $wsConfig, $_GET);
} catch (InvalidArgumentException $e) {
    http_response_code(400);
    echo json_encode([
        'ok'    => false,
        'error' => $e->getMessage(),
    ]);
    exit();
}

$result = WirelessShareService::proxyRequest($action, $payload, $wsConfig);
$body = $result['body'];
if ($body === '' || json_decode($body) === null && json_last_error() !== JSON_ERROR_NONE) {
    http_response_code(502);
    echo '{"ok":false,"error":"Invalid response from wireless share service."}';
    exit();
}

http_response_code($result['status']);
echo $body;
