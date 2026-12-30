<?php

/** @var array $config */

require_once '../lib/boot.php';

use Photobooth\Service\PrintManagerService;
use Photobooth\Utility\LoginMenuUtility;

header('Content-Type: application/json');

$action = $_POST['action'] ?? $_GET['action'] ?? null;

// Validate action
$validActions = ['getPrintCount', 'unlockPrint'];
if (!in_array($action, $validActions, true)) {
    $LogData = [
        'error' => 'Invalid action.',
    ];
    http_response_code(400);
    die(json_encode($LogData));
}

if ($action === 'unlockPrint') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        http_response_code(405);
        die(json_encode(['error' => 'Method not allowed.']));
    }

    checkCsrfOrFail($_POST);
    $userPin = $_POST['pin'] ?? '';
    try {
        if (LoginMenuUtility::isMenuSessionActive($_SESSION)) {
            $printManager = PrintManagerService::getInstance();
            if (!$printManager->isPrintLocked()) {
                echo json_encode(['success' => true, 'alreadyUnlocked' => true, 'action' => $action]);
                exit();
            }
            $success = $printManager->unlockPrint();
        } else {
            $success = PrintManagerService::getInstance()->unlockPrintWithPin(
                is_string($userPin) ? $userPin : '',
                $config['login']['rental_pin'],
                $config['login']['pin']
            );
        }
        echo json_encode(['success' => $success, 'action' => $action]);
    } catch (\DomainException $e) {
        http_response_code($e->getCode());
        echo json_encode(['error' => $e->getMessage()]);
    } catch (\Exception $e) {
        http_response_code(500);
        echo json_encode(['error' => 'Internal server error.']);
    }
    exit();
}

$csrfKey = 'csrf';
$csrfToken = $_SESSION[$csrfKey] ?? '';
$rateLimitWindow = 60;
$rateLimitMax = 10;

// CSRF protection
$incomingToken = $_GET[$csrfKey] ?? ($_POST[$csrfKey] ?? '');
if (!hash_equals((string)$csrfToken, (string)$incomingToken)) {
    http_response_code(403);
    die(json_encode(['error' => 'Invalid CSRF token']));
}

// Simple per-session rate limit
$now = time();
if (!isset($_SESSION['printdb']) || !is_array($_SESSION['printdb'])) {
    $_SESSION['printdb'] = ['count' => 0, 'window' => $now];
}
if (($now - ($_SESSION['printdb']['window'] ?? 0)) > $rateLimitWindow) {
    $_SESSION['printdb'] = ['count' => 0, 'window' => $now];
}
if (($_SESSION['printdb']['count'] ?? 0) >= $rateLimitMax) {
    http_response_code(429);
    die(json_encode(['error' => 'Rate limit exceeded, please wait']));
}

$printManager = PrintManagerService::getInstance();

try {
    $LogData = [
        'count' => $printManager->getPrintCountFromCounter(),
        'locked' => $printManager->isPrintLocked(),
    ];
    $_SESSION['printdb']['count'] = ($_SESSION['printdb']['count'] ?? 0) + 1;
} catch (\Exception $e) {
    $LogData = [
        'error' => 'Internal server error.',
    ];
    http_response_code(500);
    die(json_encode($LogData));
}

// Add action to log data
$LogData['action'] = $action;

// Output response
echo json_encode($LogData);
exit();
