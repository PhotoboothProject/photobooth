<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';

use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\AiSchema;
use Photobooth\Ai\ModelListingProviderInterface;
use Photobooth\Ai\PromptGenerator;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;

$config = ConfigurationService::getInstance()->getConfiguration();

/**
 * @param array<string, mixed> $data
 */
function aiAdminRespond(int $status, array $data): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_THROW_ON_ERROR);
    exit;
}

if (!empty($config['login']['enabled']) && (!isset($_SESSION['auth']) || $_SESSION['auth'] !== true)) {
    aiAdminRespond(401, ['ok' => false, 'errorCode' => 'UNAUTHORIZED']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && ($_GET['action'] ?? '') === 'export_themes') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="ai-themes.json"');
    echo json_encode(AiRuntime::configStore()->exportThemes(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    aiAdminRespond(405, ['ok' => false, 'errorCode' => 'METHOD_NOT_ALLOWED']);
}

$raw = file_get_contents('php://input') ?: '';
$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
if (str_contains($contentType, 'application/json')) {
    $decoded = json_decode($raw, true);
    $input = is_array($decoded) ? $decoded : [];
} else {
    $input = $_POST;
}

$csrfToken = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $input['csrf'] ?? '');
$sessionToken = (string) ($_SESSION['csrf'] ?? '');
if ($sessionToken === '' || !hash_equals($sessionToken, $csrfToken)) {
    aiAdminRespond(403, ['ok' => false, 'errorCode' => 'CSRF_INVALID']);
}

$action = (string) ($input['action'] ?? '');
$registry = AiRuntime::registry();
$configStore = AiRuntime::configStore();

/**
 * Allows baseUrl only when it matches saved Admin config or a saved profile (prevents key exfiltration).
 *
 * @param array<string, mixed> $config
 */
function aiAdminValidateBaseUrl(string $rawBaseUrl, array $config, \Photobooth\Ai\AiConfigStore $configStore): ?string
{
    $requestedBase = rtrim(trim($rawBaseUrl), '/');
    if ($requestedBase === '') {
        return '';
    }
    $allowedBases = [];
    $configuredBase = trim((string) ($config['ai']['base_url'] ?? ''));
    if ($configuredBase !== '') {
        $allowedBases[] = rtrim($configuredBase, '/');
    }
    foreach ($configStore->profiles() as $p) {
        if (is_string($p['baseUrl'] ?? null) && trim($p['baseUrl']) !== '') {
            $allowedBases[] = rtrim(trim($p['baseUrl']), '/');
        }
    }

    return in_array($requestedBase, $allowedBases, true) ? $requestedBase : null;
}

if ($action === 'list_models') {
    $driver = (string) ($input['driver'] ?? '');
    if (!$registry->has($driver)) {
        aiAdminRespond(400, ['ok' => false, 'models' => [], 'message' => 'Unknown driver.']);
    }
    $adapter = $registry->get($driver);
    if (!$adapter instanceof ModelListingProviderInterface) {
        aiAdminRespond(200, ['ok' => false, 'models' => [], 'message' => 'Driver does not support model listing.']);
    }
    $profileConfig = ['driver' => $driver];
    if (!empty($input['baseUrl'])) {
        $validatedBase = aiAdminValidateBaseUrl((string) $input['baseUrl'], $config, $configStore);
        if ($validatedBase === null) {
            aiAdminRespond(400, ['ok' => false, 'models' => [], 'message' => 'Base URL must be saved in Admin config first.']);
        }
        $profileConfig['baseUrl'] = $validatedBase;
    }
    $result = $adapter->listModels($profileConfig);
    if ($result['ok'] && $adapter instanceof \Photobooth\Ai\OpenRouterAdapter) {
        $budget = $adapter->getKeyBudget($profileConfig);
        if ($budget['ok']) {
            $result['budgetSummary'] = $budget['message'];
        }
    }
    if ($result['ok'] && $result['models'] !== []) {
        $modelIds = array_values(array_unique(array_filter(array_map('trim', $result['models']), static fn (string $id): bool => $id !== '')));
        $configService = ConfigurationService::getInstance();
        $updatedConfig = $configService->getConfiguration();
        $updatedConfig['ai']['cached_models'] = $modelIds;
        $updatedConfig['ai']['cached_models_provider'] = $driver;
        $updatedConfig['ai']['cached_models_base_url'] = (string) ($profileConfig['baseUrl'] ?? '');
        try {
            $configService->update($updatedConfig);
            $result['configurationRevision'] = $configService->getConfigurationRevision();
            $result['cacheSaved'] = true;
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->warning('AI model cache could not be saved: ' . $e->getMessage());
            $result['cacheSaved'] = false;
        }
    }
    aiAdminRespond(200, $result);
}

if ($action === 'generate_theme_prompt') {
    $topic = trim((string) ($input['topic'] ?? ''));
    $result = (new PromptGenerator())->generate($config, $topic);
    aiAdminRespond(200, $result);
}

if ($action === 'regenerate_auto_theme') {
    $result = AiRuntime::autoThemeService()->regenerate($config);
    aiAdminRespond(200, $result);
}

if ($action === 'reorder_themes') {
    $orderedIds = $input['orderedIds'] ?? null;
    if (!is_array($orderedIds)) {
        aiAdminRespond(400, ['ok' => false, 'errorCode' => 'INVALID_PAYLOAD']);
    }
    $ids = array_values(array_filter(array_map('strval', $orderedIds), static fn (string $s): bool => $s !== ''));
    $configStore->reorderThemes($ids);
    aiAdminRespond(200, ['ok' => true]);
}

if ($action === 'toggle_theme') {
    $themeId = (string) ($input['themeId'] ?? '');
    $enabled = filter_var($input['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $target = null;
    foreach ($configStore->themes() as $theme) {
        if (($theme['id'] ?? null) === $themeId) {
            $target = $theme;
            break;
        }
    }
    if ($target === null) {
        aiAdminRespond(404, ['ok' => false, 'errorCode' => 'THEME_NOT_FOUND']);
    }
    $target['enabled'] = $enabled;
    $isSystem = $themeId === AiSchema::AUTO_THEME_ID;
    $errors = $configStore->saveTheme($target, $isSystem);
    if ($errors !== []) {
        aiAdminRespond(422, ['ok' => false, 'errors' => $errors]);
    }
    $autoTriggered = false;
    if ($isSystem && $enabled) {
        $autoTriggered = AiRuntime::autoThemeService()->triggerIfNeeded($config);
    }
    aiAdminRespond(200, ['ok' => true, 'autoTriggered' => $autoTriggered]);
}

aiAdminRespond(400, ['ok' => false, 'errorCode' => 'UNKNOWN_ACTION']);
