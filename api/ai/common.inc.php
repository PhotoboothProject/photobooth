<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';

header('Content-Type: application/json; charset=utf-8');

/**
 * @param array<string, mixed> $data
 */
function aiRespond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

function aiOwner(): string
{
    return hash('sha256', (string) session_id());
}

function aiRequireEnabled(): void
{
    global $config;

    if (empty($config['ai']['enabled'])) {
        aiRespond(404, ['ok' => false, 'errorCode' => 'DISABLED']);
    }

    $allowed = empty($config['login']['enabled'])
        || in_array($_SERVER['REMOTE_ADDR'] ?? '', $config['protect']['ip_whitelist'] ?? [], true)
        || (empty($config['protect']['localhost_index']) && isset($_SERVER['SERVER_ADDR']) && ($_SERVER['REMOTE_ADDR'] ?? '') === $_SERVER['SERVER_ADDR'])
        || (isset($_SESSION['auth']) && $_SESSION['auth'] === true)
        || empty($config['protect']['index']);

    if (!$allowed) {
        aiRespond(401, ['ok' => false, 'errorCode' => 'UNAUTHORIZED']);
    }
}

/**
 * Write endpoint guard: POST with JSON body and CSRF token (header or body).
 *
 * @return array<string, mixed>
 */
function aiReadPost(): array
{
    aiRequireEnabled();
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        aiRespond(405, ['ok' => false, 'errorCode' => 'METHOD_NOT_ALLOWED']);
    }
    $input = json_decode(file_get_contents('php://input') ?: '', true);
    if (!is_array($input)) {
        aiRespond(400, ['ok' => false, 'errorCode' => 'INVALID_JSON']);
    }
    $token = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf'] ?? '');
    $session = (string) ($_SESSION['csrf'] ?? '');
    if ($session === '' || !hash_equals($session, $token)) {
        aiRespond(403, ['ok' => false, 'errorCode' => 'CSRF_INVALID']);
    }

    return $input;
}

/**
 * @return array<string, mixed>
 */
function aiSettings(): array
{
    global $config;

    return [
        'maxJobsPerEvent' => (int) ($config['ai']['max_jobs_per_event'] ?? 0),
    ];
}

