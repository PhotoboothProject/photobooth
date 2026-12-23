<?php

declare(strict_types=1);

require_once __DIR__ . '/../../lib/boot.php';

use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\AiSchema;
use Photobooth\Ai\ModelListingProviderInterface;
use Photobooth\Ai\PromptGenerator;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;

$configService = ConfigurationService::getInstance();
$config = $configService->getConfiguration();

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

if ($action === 'list_models') {
    $driver = $config['ai']['provider'];
    $baseUrl = rtrim(trim($config['ai']['base_url']), '/');
    if (($input['driver'] ?? null) !== $driver || !is_string($input['baseUrl'] ?? null) || rtrim(trim($input['baseUrl']), '/') !== $baseUrl) {
        aiAdminRespond(409, ['ok' => false, 'models' => [], 'message' => 'Save the provider settings before loading models.']);
    }
    if (!$registry->has($driver)) {
        aiAdminRespond(400, ['ok' => false, 'models' => [], 'message' => 'Unknown driver.']);
    }
    $adapter = $registry->get($driver);
    if (!$adapter instanceof ModelListingProviderInterface) {
        aiAdminRespond(200, ['ok' => false, 'models' => [], 'message' => 'Driver does not support model listing.']);
    }
    $profileConfig = ['driver' => $driver, 'baseUrl' => $baseUrl];
    $expectedRevision = $input['configurationRevision'] ?? null;
    $result = $adapter->listModels($profileConfig);
    if ($result['ok'] && $adapter instanceof \Photobooth\Ai\OpenRouterAdapter) {
        $budget = $adapter->getKeyBudget($profileConfig);
        if ($budget['ok']) {
            $result['budgetSummary'] = $budget['message'];
        }
    }
    if ($result['ok'] && $result['models'] !== [] && is_string($expectedRevision)) {
        $modelIds = array_values(array_unique(array_filter(array_map('trim', $result['models']), static fn (string $id): bool => $id !== '')));
        $updatedConfig = $config;
        $updatedConfig['ai']['cached_models'] = $modelIds;
        $updatedConfig['ai']['cached_model_details'] = $result['modelDetails'] ?? [];
        $updatedConfig['ai']['cached_models_provider'] = $driver;
        $updatedConfig['ai']['cached_models_base_url'] = $baseUrl;
        try {
            $writtenRevision = $configService->updateWithRevision($updatedConfig, $expectedRevision);
            $result['cacheSaved'] = $writtenRevision !== null;
            if ($writtenRevision !== null) {
                $result['configurationRevision'] = $writtenRevision;
            }
        } catch (\Throwable $e) {
            LoggerService::getInstance()->getLogger('main')->warning('AI model cache could not be saved: ' . $e->getMessage());
            $result['cacheSaved'] = false;
        }
    }
    if (isset($result['modelDetails'])) {
        $result['modelDetails'] = (object) $result['modelDetails'];
    }
    aiAdminRespond(200, $result);
}

if ($action === 'generate_theme_prompt') {
    $topic = $input['topic'] ?? null;
    if (!is_string($topic) || !mb_check_encoding($topic, 'UTF-8') || trim($topic) === '' || mb_strlen(trim($topic)) > AiSchema::NAME_MAX) {
        aiAdminRespond(400, ['ok' => false, 'message' => 'Enter a theme name of up to ' . AiSchema::NAME_MAX . ' characters.']);
    }
    $input += ['prompt' => '', 'negativePrompt' => ''];
    $prompt = $input['prompt'];
    $negativePrompt = $input['negativePrompt'];
    if (!is_string($prompt) || !mb_check_encoding($prompt, 'UTF-8') || mb_strlen($prompt) > AiSchema::PROMPT_MAX) {
        aiAdminRespond(400, ['ok' => false, 'message' => 'Enter a prompt of up to ' . AiSchema::PROMPT_MAX . ' characters.']);
    }
    if (!is_string($negativePrompt) || !mb_check_encoding($negativePrompt, 'UTF-8') || mb_strlen($negativePrompt) > AiSchema::NEGATIVE_PROMPT_MAX) {
        aiAdminRespond(400, ['ok' => false, 'message' => 'Enter a negative prompt of up to ' . AiSchema::NEGATIVE_PROMPT_MAX . ' characters.']);
    }
    $result = (new PromptGenerator())->generate($config, trim($topic), $prompt, $negativePrompt);
    aiAdminRespond(200, $result);
}

if ($action === 'regenerate_auto_theme') {
    $result = AiRuntime::autoThemeService()->regenerate($config);
    aiAdminRespond(200, $result);
}

if ($action === 'reorder_themes') {
    $orderedIds = $input['orderedIds'] ?? null;
    $previousIds = $input['previousIds'] ?? null;
    $validIds = static fn (mixed $ids): bool => is_array($ids) && array_is_list($ids)
        && array_all($ids, static fn (mixed $id): bool => is_string($id) && $id !== '');
    if (!$validIds($orderedIds) || !$validIds($previousIds)) {
        aiAdminRespond(400, ['ok' => false, 'errorCode' => 'INVALID_PAYLOAD']);
    }
    if (!$configStore->reorderThemes($orderedIds, $previousIds)) {
        aiAdminRespond(409, ['ok' => false, 'errorCode' => 'STALE_ORDER']);
    }
    aiAdminRespond(200, ['ok' => true]);
}

aiAdminRespond(400, ['ok' => false, 'errorCode' => 'UNKNOWN_ACTION']);
