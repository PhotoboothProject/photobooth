<?php

declare(strict_types=1);

/** @var array<string, mixed> $config */

require_once dirname(__DIR__) . '/admin_boot.php';

use Photobooth\Ai\AiJob;
use Photobooth\Ai\AiResult;
use Photobooth\Ai\AiRuntime;
use Photobooth\Ai\AiSchema;
use Photobooth\Ai\AutoThemeService;
use Photobooth\Ai\GalleryPublisher;
use Photobooth\Ai\ImageNormalizer;
use Photobooth\Ai\PromptExpander;
use Photobooth\Ai\ThemeSorter;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ApplicationService;
use Photobooth\Service\AssetService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;

const AI_IMPORT_MAX_BYTES = 2 * 1024 * 1024;
const AI_PREVIEW_MAX_PIXELS = 24_000_000;
const AI_ALLOWED_PREVIEW_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
];

function aiAdminEscape(mixed $value): string
{
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    if (!is_scalar($value) && $value !== null) {
        $value = '';
    }

    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * @param array<string, string> $errors
 */
function aiAdminFormatErrors(array $errors): string
{
    $parts = [];
    foreach ($errors as $field => $code) {
        $parts[] = $field . ': ' . $code;
    }

    return implode(', ', $parts);
}

/** @param array<string, mixed> $upload */
function aiAdminPreviewUploadPath(array $upload): ?string
{
    $path = $upload['tmp_name'] ?? null;
    $size = $upload['size'] ?? 0;
    if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)
        || !is_int($size) || $size < 1 || $size > ImageNormalizer::MAX_BYTES) {
        return null;
    }
    $info = @getimagesize($path);

    return $info !== false && isset(AI_ALLOWED_PREVIEW_MIMES[$info['mime']])
        && $info[0] > 0 && $info[1] > 0 && $info[0] * $info[1] <= AI_PREVIEW_MAX_PIXELS ? $path : null;
}

$languageService = LanguageService::getInstance();
$configService = ConfigurationService::getInstance();
$currentSortMode = ThemeSorter::normalizeMode((string) ($config['ai']['sort_mode'] ?? ThemeSorter::MODE_MANUAL));
$activeThemeIds = ThemeSorter::normalizeActiveThemeIds(is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : []);

$configStore = AiRuntime::configStore();
AiRuntime::autoThemeService()->ensureExists();
$currentAutoHash = AutoThemeService::sourceHash($config);
$selfUrl = PathUtility::getPublicPath('admin/ai/');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['edit_theme'])) {
    header('Location: ' . $selfUrl, true, 303);
    exit;
}

$feedback = null;
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_SESSION['ai_admin_flash']) && is_array($_SESSION['ai_admin_flash'])) {
    $feedback = [
        'ok' => (bool) ($_SESSION['ai_admin_flash']['ok'] ?? false),
        'message' => (string) ($_SESSION['ai_admin_flash']['message'] ?? ''),
        'previewSlug' => (string) ($_SESSION['ai_admin_flash']['previewSlug'] ?? ''),
    ];
    unset($_SESSION['ai_admin_flash']);
}
/** @var array<string, mixed>|null $editTheme */
$editTheme = null;
$redirectAfterPost = true;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    checkCsrfOrFail($_POST);
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_theme' || $action === 'save_and_preview') {
        $existingTheme = null;
        $themeId = trim((string) ($_POST['id'] ?? ''));
        $postedSlug = trim((string) ($_POST['slug'] ?? ''));
        if ($themeId === AiSchema::AUTO_THEME_ID || $postedSlug === AiSchema::AUTO_THEME_ID) {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:auto_theme_cannot_edit')];
            $redirectAfterPost = false;
        } else {
            if ($themeId !== '') {
                foreach ($configStore->themes() as $candidate) {
                    if (($candidate['id'] ?? null) === $themeId) {
                        $existingTheme = $candidate;
                        break;
                    }
                }
            }

            $themeInput = [
                'id' => $themeId,
                'name' => trim((string) ($_POST['name'] ?? '')),
                'slug' => trim((string) ($_POST['slug'] ?? '')),
                'prompt' => trim((string) ($_POST['prompt'] ?? '')),
                'negativePrompt' => trim((string) ($_POST['negativePrompt'] ?? '')),
                'profileIds' => is_array($existingTheme['profileIds'] ?? null) ? array_values(array_map('strval', $existingTheme['profileIds'])) : [],
                'modelOverride' => is_string($existingTheme['modelOverride'] ?? null) ? $existingTheme['modelOverride'] : '',
                'previewImage' => (string) ($existingTheme['previewImage'] ?? ''),
                'pinned' => !empty($existingTheme['pinned']),
                'enabled' => true,
            ];
            $errors = $configStore->saveTheme($themeInput);
            if ($errors !== []) {
                $feedback = [
                    'ok' => false,
                    'message' => $languageService->translate('ai:error_validation') . ' ' . aiAdminFormatErrors($errors),
                ];
                $editTheme = $themeInput;
                $redirectAfterPost = false;
            } elseif ($action === 'save_theme') {
                $feedback = ['ok' => true, 'message' => $languageService->translate('ai:theme_saved')];
            } else {
                // save_and_preview: find saved theme (by slug if newly created) and generate preview
                $targetTheme = null;
                foreach ($configStore->themes() as $savedCandidate) {
                    if (($savedCandidate['slug'] ?? null) === $themeInput['slug']) {
                        $targetTheme = $savedCandidate;
                        break;
                    }
                }
                $action = 'generate_preview';
                $_POST['theme_id'] = (string) ($targetTheme['id'] ?? '');
            }
        }
    }

    if ($action === 'delete_theme') {
        $themeId = (string) ($_POST['theme_id'] ?? '');
        if ($themeId === AiSchema::AUTO_THEME_ID) {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:auto_theme_cannot_delete')];
        } elseif ($themeId !== '') {
            $previewToRemove = '';
            foreach ($configStore->themes() as $existingTheme) {
                if (($existingTheme['id'] ?? null) === $themeId) {
                    $previewToRemove = basename((string) ($existingTheme['previewImage'] ?? ''));
                    break;
                }
            }
            $configStore->deleteTheme($themeId);
            if ($previewToRemove !== '') {
                $stillUsed = false;
                foreach ($configStore->themes() as $remainingTheme) {
                    if (basename((string) ($remainingTheme['previewImage'] ?? '')) === $previewToRemove) {
                        $stillUsed = true;
                        break;
                    }
                }
                if (!$stillUsed) {
                    $previewPath = FolderEnum::PRIVATE->absolute() . '/ai/previews/' . $previewToRemove;
                    if (is_file($previewPath)) {
                        @unlink($previewPath);
                    }
                }
            }
            $feedback = ['ok' => true, 'message' => $languageService->translate('ai:theme_deleted')];
        }
    } elseif ($action === 'generate_preview') {
        $themeId = (string) ($_POST['theme_id'] ?? '');
        if ($themeId === AiSchema::AUTO_THEME_ID) {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:auto_theme_use_regenerate')];
            $action = '';
        }
        $targetTheme = null;
        if ($action === 'generate_preview') {
            foreach ($configStore->themes() as $existingTheme) {
                if (($existingTheme['id'] ?? null) === $themeId) {
                    $targetTheme = $existingTheme;
                    break;
                }
            }
            $profiles = AiRuntime::profiles();
            $profile = $profiles[0] ?? null;
            $upload = $_FILES['preview_source'] ?? [];
            $hasUpload = ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
            $sourcePath = $hasUpload ? aiAdminPreviewUploadPath($upload) : null;
            if (!$hasUpload) {
                try {
                    $sourcePath = ImageUtility::getDemoImages(1, true, false)[0] ?? null;
                } catch (\Throwable) {
                    $sourcePath = null;
                }
            }

            if ($targetTheme === null) {
                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_theme_not_found')];
            } elseif ($profile === null || !is_string($profile['driver'] ?? null) || !AiRuntime::registry()->has($profile['driver'])) {
                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_preview_generate') . ' (no provider)'];
                $editTheme = $targetTheme;
            } elseif ($sourcePath === null || !is_file($sourcePath)) {
                $feedback = ['ok' => false, 'message' => $hasUpload
                    ? $languageService->translate('ai:error_preview_upload')
                    : $languageService->translate('ai:error_preview_generate') . ' (no demo image)'];
                $editTheme = $targetTheme;
            } else {
                $profileForCall = $profile;
                if (!empty($targetTheme['modelOverride'])) {
                    $profileForCall['model'] = (string) $targetTheme['modelOverride'];
                }
                $normalizedPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'preview_in_' . bin2hex(random_bytes(6)) . '.jpg';
                try {
                    $inputPath = ImageNormalizer::normalize($sourcePath, $normalizedPath);
                    if ($hasUpload && $inputPath === null) {
                        $result = new AiResult(ok: false, status: 'failed', errorCode: 'INVALID_PREVIEW_SOURCE');
                    } else {
                        $job = new AiJob(
                            jobId: 'preview_' . bin2hex(random_bytes(6)),
                            clientRequestId: 'preview_' . $themeId,
                            sourceImagePath: $inputPath ?? $sourcePath,
                            themeId: $themeId,
                            prompt: PromptExpander::expand((string) ($targetTheme['prompt'] ?? '')),
                            negativePrompt: PromptExpander::expand((string) ($targetTheme['negativePrompt'] ?? '')),
                            timeoutSeconds: max(1, (int) ($profile['timeoutSeconds'] ?? 40)),
                            providerOptions: ['aiOutputDir' => ''],
                        );
                        $result = AiRuntime::transformPreview($job, $profileForCall);
                    }
                } finally {
                    if (is_file($normalizedPath)) {
                        @unlink($normalizedPath);
                    }
                }
                $bytes = $result->outputImageBytes;
                if (!$result->ok || $bytes === null || $bytes === '') {
                    $feedback = [
                        'ok' => false,
                        'message' => $result->errorCode === 'INVALID_PREVIEW_SOURCE'
                            ? $languageService->translate('ai:error_preview_upload')
                            : $languageService->translate('ai:error_preview_generate') . ' (' . ($result->errorCode ?? 'ERROR') . ($result->errorMessage ? ': ' . $result->errorMessage : '') . ')',
                    ];
                    $editTheme = $targetTheme;
                } else {
                    $previewDir = FolderEnum::PRIVATE->absolute() . '/ai/previews';
                    $finfo = new finfo(FILEINFO_MIME_TYPE);
                    $mime = $finfo->buffer($bytes);
                    if (!is_string($mime) || !isset(AI_ALLOWED_PREVIEW_MIMES[$mime])) {
                        $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_preview_invalid')];
                        $editTheme = $targetTheme;
                    } elseif (!is_dir($previewDir) && !mkdir($previewDir, 0775, true) && !is_dir($previewDir)) {
                        $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_preview_generate')];
                        $editTheme = $targetTheme;
                    } else {
                        $ext = AI_ALLOWED_PREVIEW_MIMES[$mime];
                        $newFilename = bin2hex(random_bytes(8)) . '.' . $ext;
                        $destPath = $previewDir . '/' . $newFilename;
                        if (file_put_contents($destPath, $bytes) === false) {
                            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_preview_generate')];
                            $editTheme = $targetTheme;
                        } else {
                            $oldPreview = basename((string) ($targetTheme['previewImage'] ?? ''));
                            $targetTheme['previewImage'] = $newFilename;
                            $saveErrors = $configStore->saveTheme($targetTheme);
                            if ($saveErrors !== []) {
                                @unlink($destPath);
                                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_validation') . ' ' . aiAdminFormatErrors($saveErrors)];
                            } else {
                                if ($oldPreview !== '' && $oldPreview !== $newFilename) {
                                    $stillUsed = false;
                                    foreach ($configStore->themes() as $remainingTheme) {
                                        if (basename((string) ($remainingTheme['previewImage'] ?? '')) === $oldPreview) {
                                            $stillUsed = true;
                                            break;
                                        }
                                    }
                                    if (!$stillUsed && is_file($previewDir . '/' . $oldPreview)) {
                                        @unlink($previewDir . '/' . $oldPreview);
                                    }
                                }
                                $msg = $languageService->translate('ai:preview_generated');
                                if ($result->text !== null && trim($result->text) !== '') {
                                    $msg .= ' ' . trim($result->text);
                                }
                                $feedback = ['ok' => true, 'message' => $msg];
                                $editTheme = $targetTheme;
                            }
                        }
                    }
                }
            }
        }
    } elseif ($action === 'duplicate_theme') {
        $themeId = (string) ($_POST['theme_id'] ?? '');
        if ($themeId === AiSchema::AUTO_THEME_ID) {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:auto_theme_cannot_duplicate')];
        } elseif ($themeId !== '' && $configStore->duplicateTheme($themeId) !== null) {
            $feedback = ['ok' => true, 'message' => $languageService->translate('ai:theme_duplicated')];
        } else {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_theme_not_found')];
        }
    } elseif ($action === 'move_theme') {
        $themeId = (string) ($_POST['theme_id'] ?? '');
        $direction = (string) ($_POST['direction'] ?? '');
        $storedThemes = $configStore->themes();
        $currentIdList = array_values(array_map(static fn (array $th): string => (string) ($th['id'] ?? ''), $storedThemes));
        $postedPreviousRaw = $_POST['previous_ids'] ?? null;
        $postedPrevious = null;
        if (is_string($postedPreviousRaw) && $postedPreviousRaw !== '') {
            try {
                $decodedPrev = json_decode($postedPreviousRaw, true, 16, JSON_THROW_ON_ERROR);
                if (
                    is_array($decodedPrev)
                    && array_is_list($decodedPrev)
                    && array_all($decodedPrev, static fn (mixed $v): bool => is_string($v) && $v !== '')
                    && count($decodedPrev) === count($currentIdList)
                    && count(array_unique($decodedPrev)) === count($currentIdList)
                    && array_diff($currentIdList, $decodedPrev) === []
                ) {
                    $postedPrevious = $decodedPrev;
                }
            } catch (JsonException) {
                $postedPrevious = null;
            }
        }
        if ($postedPrevious !== null) {
            $ids = $postedPrevious;
        } elseif ($currentSortMode === ThemeSorter::MODE_RANDOM) {
            $ids = $currentIdList;
        } else {
            $ids = array_values(array_map(
                static fn (array $th): string => (string) ($th['id'] ?? ''),
                ThemeSorter::sort($storedThemes, $currentSortMode, AiRuntime::themeUsage(), $activeThemeIds),
            ));
        }
        $idx = array_search($themeId, $ids, true);
        if ($idx !== false && in_array($direction, ['up', 'down'], true)) {
            $target = $idx + ($direction === 'up' ? -1 : 1);
            if (isset($ids[$target])) {
                $previousIds = $ids;
                [$ids[$idx], $ids[$target]] = [$ids[$target], $ids[$idx]];
                if ($currentSortMode === ThemeSorter::MODE_MANUAL) {
                    $saved = $configStore->reorderThemes($ids, $previousIds, false);
                    $feedback = ['ok' => $saved, 'message' => $languageService->translate($saved ? 'ai:reorder_saved' : 'ai:error_reorder_conflict')];
                } else {
                    $postedRevision = (string) ($_POST['configuration_revision'] ?? '');
                    if ($postedRevision === '' || !$configService->isCurrentRevision($postedRevision)) {
                        $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_config_conflict')];
                    } else {
                        $previousSortOrders = [];
                        foreach ($storedThemes as $th) {
                            $id = (string) ($th['id'] ?? '');
                            if ($id !== '') {
                                $previousSortOrders[$id] = isset($th['sortOrder']) && is_numeric($th['sortOrder'])
                                    ? (int) $th['sortOrder']
                                    : null;
                            }
                        }
                        if (!$configStore->reorderThemes($ids, $previousIds, true)) {
                            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_reorder_conflict')];
                        } else {
                            $updated = $configService->getProcessedConfiguration();
                            $updated['ai']['sort_mode'] = ThemeSorter::MODE_MANUAL;
                            try {
                                $newRevision = $configService->updateWithRevision($updated, $postedRevision);
                            } catch (\Throwable) {
                                try {
                                    $configStore->restoreSortOrders($previousSortOrders);
                                } catch (\Throwable) {
                                    // Preserve original failure feedback.
                                }
                                $newRevision = false;
                            }
                            if ($newRevision === false) {
                                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_reorder_failed')];
                            } elseif ($newRevision === null) {
                                try {
                                    $configStore->restoreSortOrders($previousSortOrders);
                                } catch (\Throwable) {
                                    // Preserve conflict feedback.
                                }
                                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_config_conflict')];
                            } else {
                                $feedback = ['ok' => true, 'message' => $languageService->translate('ai:reorder_switched_manual')];
                            }
                        }
                    }
                }
            }
        }
    } elseif ($action === 'import_themes') {
        $file = $_FILES['themes_import'] ?? null;
        if (!is_array($file) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_import_upload')];
        } else {
            $tmpName = (string) ($file['tmp_name'] ?? '');
            $size = (int) ($file['size'] ?? 0);
            if ($tmpName === '' || !is_uploaded_file($tmpName) || $size <= 0 || $size > AI_IMPORT_MAX_BYTES) {
                $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_import_upload')];
            } else {
                $rawJson = (string) file_get_contents($tmpName);
                try {
                    $decoded = json_decode($rawJson, true, 512, JSON_THROW_ON_ERROR);
                    if (!is_array($decoded)) {
                        $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_import_invalid_json')];
                    } else {
                        $importErrors = $configStore->importThemes($decoded);
                        if ($importErrors === []) {
                            $feedback = ['ok' => true, 'message' => $languageService->translate('ai:themes_imported')];
                        } else {
                            $summary = [];
                            foreach ($importErrors as $slugKey => $fieldErrors) {
                                $summary[] = $slugKey . ' (' . aiAdminFormatErrors($fieldErrors) . ')';
                            }
                            $feedback = [
                                'ok' => false,
                                'message' => $languageService->translate('ai:error_import_validation') . ' ' . implode('; ', $summary),
                            ];
                        }
                    }
                } catch (JsonException) {
                    $feedback = ['ok' => false, 'message' => $languageService->translate('ai:error_import_invalid_json')];
                }
            }
        }
    }

    if ($redirectAfterPost && $feedback !== null) {
        if ($action === 'generate_preview' && $editTheme !== null) {
            $feedback['previewSlug'] = (string) ($editTheme['slug'] ?? '');
        }
        $_SESSION['ai_admin_flash'] = $feedback;
        header('Location: ' . $selfUrl, true, 303);
        exit;
    }
}

$themes = ThemeSorter::sort($configStore->themes(), $currentSortMode, AiRuntime::themeUsage(), $activeThemeIds);
$renderedThemeIdsJson = json_encode(array_values(array_map(static fn (array $th): string => (string) ($th['id'] ?? ''), $themes)), JSON_THROW_ON_ERROR);
$configRevision = $configService->getConfigurationRevision();
$sortModeLabels = [
    ThemeSorter::MODE_MANUAL => $languageService->translate('ai:sort_mode_manual'),
    ThemeSorter::MODE_NAME => $languageService->translate('ai:sort_mode_name'),
    ThemeSorter::MODE_MOST_USED => $languageService->translate('ai:sort_mode_most_used'),
    ThemeSorter::MODE_LAST_USED => $languageService->translate('ai:sort_mode_last_used'),
    ThemeSorter::MODE_RANDOM => $languageService->translate('ai:sort_mode_random'),
    ThemeSorter::MODE_ENABLED_FIRST => $languageService->translate('ai:sort_mode_enabled_first'),
];
$resultCounts = GalleryPublisher::countResultsBySlug(FolderEnum::IMAGES->absolute());

$csrfToken = (string) ($_SESSION['csrf'] ?? '');
$adminApiUrl = PathUtility::getPublicPath('api/ai/admin.php');
$exportUrl = PathUtility::getPublicPath('api/ai/admin.php?action=export_themes');
$adminHomeUrl = PathUtility::getPublicPath('admin/#ai');
$previewRootDir = FolderEnum::PRIVATE->absolute() . '/ai/previews';

$themeForm = $editTheme ?? [
    'id' => '',
    'name' => '',
    'slug' => '',
    'prompt' => '',
    'negativePrompt' => '',
    'enabled' => true,
];
$isEditingTheme = $editTheme !== null && (string) ($themeForm['id'] ?? '') !== '';
$isReadOnlyTheme = $isEditingTheme && ((string) ($themeForm['id'] ?? '') === AiSchema::AUTO_THEME_ID || !empty($themeForm['system']));
$modalOpen = $editTheme !== null;
$modalPreviewFile = basename((string) ($themeForm['previewImage'] ?? ''));
$modalHasPreview = $modalPreviewFile !== '' && is_file($previewRootDir . '/' . $modalPreviewFile);
$modalPreviewUrl = $modalHasPreview ? PathUtility::getPublicPath('private/ai/previews/' . $modalPreviewFile) : '';

$pageTitle = $languageService->translate('ai:admin_title') . ' - ' . ApplicationService::getInstance()->getTitle();
include PathUtility::getAbsolutePath('admin/components/head.admin.php');
include PathUtility::getAbsolutePath('admin/helper/index.php');
$assetService = AssetService::getInstance();
$secondaryBtnClasses = (string) constant('ADMIN_SECONDARY_BUTTON_CLASSES');
?>
<script src="<?= aiAdminEscape($assetService->getUrl('resources/js/ai-admin.js')) ?>" defer></script>

<div class="w-full h-full flex flex-col bg-brand-1 overflow-hidden fixed top-0 left-0">
    <div class="max-w-[2000px] mx-auto w-full h-full flex flex-col overflow-hidden">
        <div class="w-full h-full flex flex-1 flex-col mt-5 overflow-hidden">
            <div
                id="ai-admin-root"
                class="flex flex-1 flex-col bg-content-1 rounded-xl ml-5 mr-5 mb-5 overflow-hidden"
                data-admin-api="<?= aiAdminEscape($adminApiUrl) ?>"
                data-csrf="<?= aiAdminEscape($csrfToken) ?>"
                data-config-revision="<?= aiAdminEscape($configRevision) ?>"
                data-msg-reorder-saved="<?= aiAdminEscape($languageService->translate('ai:reorder_saved')) ?>"
                data-msg-reorder-switched-manual="<?= aiAdminEscape($languageService->translate('ai:reorder_switched_manual')) ?>"
                data-msg-reorder-error="<?= aiAdminEscape($languageService->translate('ai:error_reorder_failed')) ?>"
                data-msg-reorder-conflict="<?= aiAdminEscape($languageService->translate('ai:error_reorder_conflict')) ?>"
                data-msg-sort-saved="<?= aiAdminEscape($languageService->translate('ai:sort_saved')) ?>"
                data-msg-config-conflict="<?= aiAdminEscape($languageService->translate('ai:error_config_conflict')) ?>"
                data-msg-pin-error="<?= aiAdminEscape($languageService->translate('ai:error_toggle_failed')) ?>"
                data-label-pin="<?= aiAdminEscape($languageService->translate('ai:action_pin')) ?>"
                data-label-unpin="<?= aiAdminEscape($languageService->translate('ai:action_unpin')) ?>"
                data-label-pinned-badge="<?= aiAdminEscape($languageService->translate('ai:pinned_badge')) ?>"
                data-msg-generating="<?= aiAdminEscape($languageService->translate('ai:status_running')) ?>"
                data-msg-prompt-draft-changed="<?= aiAdminEscape($languageService->translate('ai:prompt_draft_changed')) ?>"
                data-msg-prompt-error="<?= aiAdminEscape($languageService->translate('ai:prompt_error')) ?>"
                data-msg-prompt-kept="<?= aiAdminEscape($languageService->translate('ai:prompt_kept')) ?>"
                data-msg-prompt-name-required="<?= aiAdminEscape($languageService->translate('ai:prompt_name_required')) ?>"
                data-msg-prompt-ready="<?= aiAdminEscape($languageService->translate('ai:prompt_ready')) ?>"
                data-msg-prompt-working="<?= aiAdminEscape($languageService->translate('ai:prompt_working')) ?>"
                data-heading-new="<?= aiAdminEscape($languageService->translate('ai:theme_new_heading')) ?>"
                data-heading-edit="<?= aiAdminEscape($languageService->translate('ai:theme_edit_heading')) ?>"
            >
                <!-- Header -->
                <div class="px-4 lg:px-8 py-5 border-b border-gray-300 flex flex-wrap items-center justify-between gap-4">
                    <div>
                        <h1 class="text-2xl font-bold text-brand-1"><?= aiAdminEscape($languageService->translate('ai:admin_title')) ?></h1>
                        <p class="text-sm text-gray-600 mt-1"><?= aiAdminEscape($languageService->translate('ai:admin_subtitle')) ?></p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <a
                            href="<?= aiAdminEscape($exportUrl) ?>"
                            class="<?= aiAdminEscape($secondaryBtnClasses) ?> text-sm"
                        >
                            <i class="fa fa-download mr-2"></i><?= aiAdminEscape($languageService->translate('ai:export_themes')) ?>
                        </a>
                        <a
                            href="<?= aiAdminEscape($adminHomeUrl) ?>"
                            class="h-12 px-5 rounded-full bg-brand-1 text-white flex items-center justify-center font-bold hover:opacity-90 transition text-sm"
                        >
                            <i class="fa fa-arrow-left mr-2"></i><?= aiAdminEscape($languageService->translate('ai:back_to_admin')) ?>
                        </a>
                    </div>
                </div>

                <!-- Scrollable Content -->
                <div class="w-full flex flex-1 flex-col px-4 lg:px-8 py-5 space-y-6 overflow-x-hidden overflow-y-auto">
                    <?php if ($feedback !== null && !$modalOpen): ?>
                        <div id="ai-admin-flash" role="status"
                            data-preview-slug="<?= aiAdminEscape($feedback['previewSlug'] ?? '') ?>"
                            data-ok="<?= $feedback['ok'] ? '1' : '0' ?>"
                            class="p-4 rounded-xl border text-sm font-medium <?= $feedback['ok'] ? 'bg-green-100 border-green-400 text-green-900' : 'bg-red-100 border-red-400 text-red-900' ?>"
                        >
                            <?= aiAdminEscape($feedback['message']) ?>
                        </div>
                    <?php endif; ?>
                    <div id="ai-admin-status" role="status" class="hidden p-4 rounded-xl border text-sm font-medium bg-gray-100 border-gray-300 text-gray-900"></div>

                    <!-- Themes List -->
                    <section class="bg-white shadow-xl rounded-xl p-5 space-y-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <h2 class="text-xl font-semibold text-brand-1"><?= aiAdminEscape($languageService->translate('ai:themes_heading')) ?></h2>
                            <div class="flex flex-wrap items-center gap-3">
                                <label class="flex items-center gap-2 text-xs font-medium text-gray-700" for="ai-sort-mode">
                                    <span><?= aiAdminEscape($languageService->translate('ai:ai_sort_mode')) ?></span>
                                    <select
                                        id="ai-sort-mode"
                                        class="h-10 rounded-md border border-gray-300 bg-white px-3 text-xs font-medium text-gray-800 focus:border-brand-1 focus:outline-none"
                                    >
                                        <?php foreach ($sortModeLabels as $modeValue => $modeLabel): ?>
                                            <option value="<?= aiAdminEscape($modeValue) ?>"<?= $currentSortMode === $modeValue ? ' selected' : '' ?>><?= aiAdminEscape($modeLabel) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <button
                                    type="button"
                                    id="ai-theme-new-btn"
                                    class="h-10 px-5 rounded-full bg-brand-1 text-white text-xs font-bold hover:opacity-90 transition cursor-pointer"
                                >
                                    <i class="fa fa-plus mr-2"></i><?= aiAdminEscape($languageService->translate('ai:theme_new_heading')) ?>
                                </button>
                                <form method="post" action="<?= aiAdminEscape($selfUrl) ?>" enctype="multipart/form-data" class="flex flex-wrap items-center gap-2" data-confirm="<?= aiAdminEscape($languageService->translate('ai:import_themes')) ?>?">
                                    <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
                                    <input type="hidden" name="action" value="import_themes">
                                    <label class="text-xs font-medium text-gray-700 cursor-pointer">
                                        <span class="sr-only"><?= aiAdminEscape($languageService->translate('ai:import_themes')) ?></span>
                                        <input
                                            type="file"
                                            name="themes_import"
                                            accept=".json,application/json"
                                            class="text-xs text-gray-700 file:mr-2 file:py-1.5 file:px-3 file:rounded-full file:border file:border-brand-1 file:text-xs file:font-semibold file:bg-white file:text-brand-1 hover:file:bg-brand-1 hover:file:text-white"
                                            required
                                        >
                                    </label>
                                    <button type="submit" class="px-4 py-1.5 rounded-full border border-brand-1 text-brand-1 text-xs font-bold hover:bg-brand-1 hover:text-white transition cursor-pointer">
                                        <?= aiAdminEscape($languageService->translate('ai:import_themes')) ?>
                                    </button>
                                </form>
                            </div>
                        </div>

                        <?php if ($themes === []): ?>
                            <p class="text-sm text-gray-600"><?= aiAdminEscape($languageService->translate('ai:themes_empty')) ?></p>
                        <?php else: ?>
                            <p id="ai-reorder-status" role="status" class="min-h-4 text-xs text-gray-600"><?= aiAdminEscape($languageService->translate('ai:themes_drag_hint')) ?></p>
                            <div class="overflow-x-auto">
                                <table class="w-full text-sm text-left border-collapse">
                                    <thead>
                                        <tr class="border-b border-gray-300 text-gray-600 text-xs">
                                            <th class="py-2 pr-3 w-24"><?= aiAdminEscape($languageService->translate('ai:col_order')) ?></th>
                                            <th class="py-2 pr-3 w-16"><?= aiAdminEscape($languageService->translate('ai:col_preview')) ?></th>
                                            <th class="py-2 pr-3"><?= aiAdminEscape($languageService->translate('ai:col_name')) ?></th>
                                            <th class="py-2 pr-3"><?= aiAdminEscape($languageService->translate('ai:col_slug')) ?></th>
                                            <th class="py-2 pr-3 text-right" scope="col" title="<?= aiAdminEscape($languageService->translate('ai:col_results_hint')) ?>"><?= aiAdminEscape($languageService->translate('ai:col_results')) ?></th>
                                            <th class="py-2 pr-3 text-right"><?= aiAdminEscape($languageService->translate('ai:col_actions')) ?></th>
                                        </tr>
                                    </thead>
                                    <tbody id="ai-themes-tbody">
                                        <?php foreach ($themes as $idx => $theme): ?>
                                            <?php
                                            $tid = (string) ($theme['id'] ?? '');
                                            $tSlug = (string) ($theme['slug'] ?? '');
                                            $tName = (string) ($theme['name'] ?? '');
                                            $tPrompt = (string) ($theme['prompt'] ?? '');
                                            $tNegative = (string) ($theme['negativePrompt'] ?? '');
                                            $isSystem = $tid === AiSchema::AUTO_THEME_ID || !empty($theme['system']);
                                            $isPinned = !empty($theme['pinned']);
                                            $isAutoActive = $isSystem && AutoThemeService::isActiveInConfig($config);
                                            $autoStatus = (string) ($theme['autoStatus'] ?? 'idle');
                                            $autoError = (string) ($theme['autoError'] ?? '');
                                            $autoHash = (string) ($theme['autoSourceHash'] ?? '');
                                            $tPreview = basename((string) ($theme['previewImage'] ?? ''));
                                            $hasPreview = $tPreview !== '' && is_file($previewRootDir . '/' . $tPreview);
                                            ?>
                                            <tr class="border-b border-gray-200 hover:bg-gray-50 cursor-move" draggable="true" data-theme-id="<?= aiAdminEscape($tid) ?>" data-pinned="<?= $isPinned ? '1' : '0' ?>">
                                                <td class="py-3 pr-3 whitespace-nowrap">
                                                    <form method="post" action="<?= aiAdminEscape($selfUrl) ?>" class="inline" data-move-theme="up">
                                                        <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="move_theme">
                                                        <input type="hidden" name="theme_id" value="<?= aiAdminEscape($tid) ?>">
                                                        <input type="hidden" name="direction" value="up">
                                                        <input type="hidden" name="previous_ids" value="<?= aiAdminEscape($renderedThemeIdsJson) ?>">
                                                        <input type="hidden" name="configuration_revision" value="<?= aiAdminEscape($configRevision) ?>">
                                                        <button
                                                            type="submit"
                                                            aria-label="<?= aiAdminEscape($languageService->translate('ai:move_up')) ?>"
                                                            title="<?= aiAdminEscape($languageService->translate('ai:move_up')) ?>"
                                                            class="w-7 h-7 rounded border border-gray-300 text-gray-700 hover:bg-gray-200 disabled:opacity-40 cursor-pointer"
                                                            <?= $idx === 0 ? 'disabled' : '' ?>
                                                        ><i class="fa fa-arrow-up text-xs" aria-hidden="true"></i></button>
                                                    </form>
                                                    <form method="post" action="<?= aiAdminEscape($selfUrl) ?>" class="inline ml-1" data-move-theme="down">
                                                        <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
                                                        <input type="hidden" name="action" value="move_theme">
                                                        <input type="hidden" name="theme_id" value="<?= aiAdminEscape($tid) ?>">
                                                        <input type="hidden" name="direction" value="down">
                                                        <input type="hidden" name="previous_ids" value="<?= aiAdminEscape($renderedThemeIdsJson) ?>">
                                                        <input type="hidden" name="configuration_revision" value="<?= aiAdminEscape($configRevision) ?>">
                                                        <button
                                                            type="submit"
                                                            aria-label="<?= aiAdminEscape($languageService->translate('ai:move_down')) ?>"
                                                            title="<?= aiAdminEscape($languageService->translate('ai:move_down')) ?>"
                                                            class="w-7 h-7 rounded border border-gray-300 text-gray-700 hover:bg-gray-200 disabled:opacity-40 cursor-pointer"
                                                            <?= $idx === count($themes) - 1 ? 'disabled' : '' ?>
                                                        ><i class="fa fa-arrow-down text-xs" aria-hidden="true"></i></button>
                                                    </form>
                                                </td>
                                                <td class="py-3 pr-3">
                                                    <button
                                                        type="button"
                                                        class="ai-theme-edit-btn cursor-pointer rounded focus:outline-none focus:ring-2 focus:ring-brand-1"
                                                        title="<?= aiAdminEscape($isSystem ? 'Ansehen' : $languageService->translate('ai:action_edit')) ?>"
                                                        aria-label="<?= aiAdminEscape($isSystem ? 'Ansehen' : $languageService->translate('ai:action_edit')) ?>"
                                                        data-id="<?= aiAdminEscape($tid) ?>"
                                                        data-name="<?= aiAdminEscape($tName) ?>"
                                                        data-slug="<?= aiAdminEscape($tSlug) ?>"
                                                        data-prompt="<?= aiAdminEscape($tPrompt) ?>"
                                                        data-negative-prompt="<?= aiAdminEscape($tNegative) ?>"
                                                        data-readonly="<?= $isSystem ? '1' : '0' ?>"
                                                        data-preview-url="<?= $hasPreview ? aiAdminEscape(PathUtility::getPublicPath('private/ai/previews/' . $tPreview)) : '' ?>"
                                                    >
                                                        <?php if ($hasPreview): ?>
                                                            <img
                                                                src="<?= aiAdminEscape(PathUtility::getPublicPath('private/ai/previews/' . $tPreview)) ?>"
                                                                alt="<?= aiAdminEscape($tName) ?>"
                                                                class="w-12 h-12 object-cover rounded border border-gray-300 hover:border-brand-1 transition"
                                                            >
                                                        <?php else: ?>
                                                            <span class="inline-flex items-center justify-center w-12 h-12 rounded bg-gray-100 border border-gray-300 text-gray-400 text-xs hover:border-brand-1 transition">-</span>
                                                        <?php endif; ?>
                                                    </button>
                                                </td>
                                                <td class="py-3 pr-3 font-medium text-gray-900">
                                                    <div class="flex flex-wrap items-center gap-1.5">
                                                        <span><?= aiAdminEscape($tName) ?></span>
                                                        <?php if ($isSystem): ?>
                                                            <span class="px-1.5 py-0.5 rounded bg-blue-100 text-blue-800 text-xs font-semibold">Auto</span>
                                                        <?php endif; ?>
                                                        <span data-pinned-badge class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-800 text-xs font-semibold<?= $isPinned ? '' : ' hidden' ?>"><?= aiAdminEscape($languageService->translate('ai:pinned_badge')) ?></span>
                                                    </div>
                                                    <?php if ($isSystem): ?>
                                                        <?php if ($autoStatus === 'generating'): ?>
                                                            <div class="text-xs text-amber-700 mt-0.5"><i class="fa fa-spinner fa-spin mr-1"></i><?= aiAdminEscape($languageService->translate('ai:auto_theme_generating')) ?></div>
                                                        <?php elseif ($autoStatus === 'error' && $autoError !== ''): ?>
                                                            <div class="text-xs text-red-700 mt-0.5"><?= aiAdminEscape($autoError) ?></div>
                                                        <?php elseif ($autoHash === ''): ?>
                                                            <div class="text-xs text-gray-600 mt-0.5"><?= aiAdminEscape($languageService->translate('ai:auto_theme_not_generated')) ?></div>
                                                        <?php elseif ($isAutoActive && $autoHash !== $currentAutoHash): ?>
                                                            <div class="text-xs text-amber-700 mt-0.5"><?= aiAdminEscape($languageService->translate('ai:auto_theme_outdated')) ?></div>
                                                        <?php endif; ?>
                                                    <?php endif; ?>
                                                </td>
                                                <td class="py-3 pr-3 text-xs text-gray-600"><?= aiAdminEscape($tSlug) ?></td>
                                                <td class="py-3 pr-3 text-right tabular-nums"><?= $resultCounts[$tSlug] ?? 0 ?></td>
                                                <td class="py-3 pr-3 text-right whitespace-nowrap space-x-1">
                                                    <button
                                                        type="button"
                                                        data-pin-theme="<?= aiAdminEscape($tid) ?>"
                                                        aria-pressed="<?= $isPinned ? 'true' : 'false' ?>"
                                                        aria-label="<?= aiAdminEscape($languageService->translate($isPinned ? 'ai:action_unpin' : 'ai:action_pin')) ?>"
                                                        title="<?= aiAdminEscape($languageService->translate($isPinned ? 'ai:action_unpin' : 'ai:action_pin')) ?>"
                                                        class="inline-flex items-center justify-center w-8 h-8 rounded border transition cursor-pointer <?= $isPinned ? 'border-amber-500 bg-amber-100 text-amber-800 hover:bg-amber-200' : 'border-gray-300 text-gray-500 hover:bg-gray-100 hover:text-gray-800' ?>"
                                                    ><i class="fa fa-thumbtack" aria-hidden="true"></i></button>
                                                    <button
                                                        type="button"
                                                        aria-label="<?= aiAdminEscape($isSystem ? 'Ansehen' : $languageService->translate('ai:action_edit')) ?>"
                                                        title="<?= aiAdminEscape($isSystem ? 'Ansehen' : $languageService->translate('ai:action_edit')) ?>"
                                                        class="ai-theme-edit-btn inline-flex items-center justify-center w-8 h-8 rounded border border-brand-1 text-brand-1 hover:bg-brand-1 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand-1 transition cursor-pointer"
                                                        data-id="<?= aiAdminEscape($tid) ?>"
                                                        data-name="<?= aiAdminEscape($tName) ?>"
                                                        data-slug="<?= aiAdminEscape($tSlug) ?>"
                                                        data-prompt="<?= aiAdminEscape($tPrompt) ?>"
                                                        data-negative-prompt="<?= aiAdminEscape($tNegative) ?>"
                                                        data-readonly="<?= $isSystem ? '1' : '0' ?>"
                                                        data-preview-url="<?= $hasPreview ? aiAdminEscape(PathUtility::getPublicPath('private/ai/previews/' . $tPreview)) : '' ?>"
                                                    ><i class="fa <?= $isSystem ? 'fa-eye' : 'fa-edit' ?>" aria-hidden="true"></i></button>
                                                    <?php if ($isSystem): ?>
                                                        <button
                                                            type="button"
                                                            data-regenerate-auto-theme
                                                            aria-label="<?= aiAdminEscape($languageService->translate('ai:action_regenerate')) ?>"
                                                            title="<?= aiAdminEscape($languageService->translate('ai:action_regenerate')) ?>"
                                                            class="inline-flex items-center justify-center w-8 h-8 rounded border border-green-600 text-green-700 hover:bg-green-600 hover:text-white focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-green-600 transition cursor-pointer"
                                                        ><i class="fa fa-sync" aria-hidden="true"></i></button>
                                                    <?php else: ?>
                                                        <form method="post" action="<?= aiAdminEscape($selfUrl) ?>" class="inline">
                                                            <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
                                                            <input type="hidden" name="action" value="duplicate_theme">
                                                            <input type="hidden" name="theme_id" value="<?= aiAdminEscape($tid) ?>">
                                                            <button
                                                                type="submit"
                                                                aria-label="<?= aiAdminEscape($languageService->translate('ai:action_duplicate')) ?>"
                                                                title="<?= aiAdminEscape($languageService->translate('ai:action_duplicate')) ?>"
                                                                class="inline-flex items-center justify-center w-8 h-8 rounded border border-gray-400 text-gray-700 hover:bg-gray-200 transition cursor-pointer"
                                                            ><i class="fa fa-copy" aria-hidden="true"></i></button>
                                                        </form>
                                                        <form method="post" action="<?= aiAdminEscape($selfUrl) ?>" class="inline" data-confirm="<?= aiAdminEscape($languageService->translate('ai:confirm_delete_theme')) ?>">
                                                            <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
                                                            <input type="hidden" name="action" value="delete_theme">
                                                            <input type="hidden" name="theme_id" value="<?= aiAdminEscape($tid) ?>">
                                                            <button
                                                                type="submit"
                                                                aria-label="<?= aiAdminEscape($languageService->translate('ai:action_delete')) ?>"
                                                                title="<?= aiAdminEscape($languageService->translate('ai:action_delete')) ?>"
                                                                class="inline-flex items-center justify-center w-8 h-8 rounded border border-red-500 text-red-600 hover:bg-red-500 hover:text-white transition cursor-pointer"
                                                            ><i class="fa fa-trash" aria-hidden="true"></i></button>
                                                        </form>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Theme Create / Edit Modal -->
<div
    id="ai-theme-modal"
    class="fixed inset-0 z-50 bg-black/50 flex items-center justify-center p-4 <?= $modalOpen ? '' : 'hidden' ?>"
    role="dialog"
    aria-modal="true"
    aria-labelledby="ai-theme-modal-title"
>
    <div class="bg-white shadow-2xl rounded-xl w-full max-w-2xl max-h-[90vh] overflow-y-auto p-6 space-y-4">
        <div class="flex items-center justify-between gap-4 border-b border-gray-200 pb-3">
            <h2 id="ai-theme-modal-title" class="text-xl font-semibold text-brand-1">
                <?= aiAdminEscape($isEditingTheme ? $languageService->translate('ai:theme_edit_heading') : $languageService->translate('ai:theme_new_heading')) ?>
            </h2>
            <button
                type="button"
                id="ai-theme-modal-close"
                aria-label="<?= aiAdminEscape($languageService->translate('ai:action_cancel')) ?>"
                class="w-8 h-8 rounded-full border border-gray-300 text-gray-700 hover:bg-gray-100 cursor-pointer flex items-center justify-center"
            ><i class="fa fa-times"></i></button>
        </div>

        <?php if ($modalOpen && $feedback !== null): ?>
            <div role="status" class="p-3 rounded-lg border text-sm font-medium <?= $feedback['ok'] ? 'bg-green-100 border-green-400 text-green-900' : 'bg-red-100 border-red-400 text-red-900' ?>">
                <?= aiAdminEscape($feedback['message']) ?>
            </div>
        <?php endif; ?>
        <div id="ai-modal-feedback" role="status" class="hidden p-3 rounded-lg border text-sm font-medium"></div>

        <form id="ai-theme-form" method="post" action="<?= aiAdminEscape($selfUrl) ?>" class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <input type="hidden" name="csrf" value="<?= aiAdminEscape($csrfToken) ?>">
            <input type="hidden" id="theme-id" name="id" value="<?= aiAdminEscape($themeForm['id'] ?? '') ?>">

            <div id="theme-preview-wrapper" class="md:col-span-2 <?= $modalHasPreview ? '' : 'hidden' ?>">
                <img
                    id="theme-preview-image"
                    src="<?= aiAdminEscape($modalPreviewUrl) ?>"
                    alt="<?= aiAdminEscape($themeForm['name'] ?? '') ?>"
                    class="w-full max-h-64 object-cover rounded-lg border border-gray-300 bg-gray-100"
                >
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1" for="theme-name"><?= aiAdminEscape($languageService->translate('ai:theme_name')) ?></label>
                <input
                    id="theme-name"
                    type="text"
                    name="name"
                    required
                    maxlength="<?= AiSchema::NAME_MAX ?>"
                    value="<?= aiAdminEscape($themeForm['name'] ?? '') ?>"
                    <?= $isReadOnlyTheme ? 'readonly' : '' ?>
                    class="w-full h-10 px-3 rounded border border-gray-300 <?= $isReadOnlyTheme ? 'bg-gray-100' : 'bg-white' ?> text-gray-900 focus:outline-none focus:border-brand-1"
                >
            </div>

            <div>
                <label class="block text-sm font-medium text-gray-700 mb-1" for="theme-slug"><?= aiAdminEscape($languageService->translate('ai:theme_slug')) ?></label>
                <input
                    id="theme-slug"
                    type="text"
                    name="slug"
                    required
                    pattern="[a-z0-9][a-z0-9-]{0,63}"
                    value="<?= aiAdminEscape($themeForm['slug'] ?? '') ?>"
                    <?= $isReadOnlyTheme ? 'readonly' : '' ?>
                    class="w-full h-10 px-3 rounded border border-gray-300 <?= $isReadOnlyTheme ? 'bg-gray-100' : 'bg-white' ?> text-gray-900 font-mono text-sm focus:outline-none focus:border-brand-1"
                >
            </div>

            <div class="md:col-span-2">
                <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
                    <label class="text-sm font-medium text-gray-700" for="theme-prompt"><?= aiAdminEscape($languageService->translate('ai:theme_prompt')) ?></label>
                    <div class="flex items-center gap-3">
                        <button
                            type="button"
                            id="ai-generate-prompt-btn"
                            title="<?= aiAdminEscape($languageService->translate('ai:prompt_generate_hint')) ?>"
                            class="<?= $isReadOnlyTheme ? 'hidden ' : '' ?>px-2.5 py-1 rounded border border-brand-1 text-brand-1 text-xs font-medium hover:bg-brand-1 hover:text-white transition cursor-pointer inline-flex items-center gap-1.5"
                        >
                            <i class="fa fa-wand-magic-sparkles" aria-hidden="true"></i>
                            <span><?= aiAdminEscape($languageService->translate('ai:action_generate_prompt')) ?></span>
                        </button>
                        <span id="theme-prompt-counter" class="text-xs text-gray-500">0 / <?= AiSchema::PROMPT_MAX ?></span>
                    </div>
                </div>
                <textarea
                    id="theme-prompt"
                    name="prompt"
                    rows="4"
                    required
                    maxlength="<?= AiSchema::PROMPT_MAX ?>"
                    <?= $isReadOnlyTheme ? 'readonly' : '' ?>
                    class="w-full px-3 py-2 rounded border border-gray-300 <?= $isReadOnlyTheme ? 'bg-gray-100' : 'bg-white' ?> text-gray-900 text-sm focus:outline-none focus:border-brand-1"
                ><?= aiAdminEscape($themeForm['prompt'] ?? '') ?></textarea>
                <p class="mt-1 text-xs text-gray-500"><?= aiAdminEscape($languageService->translate('ai:theme_prompt_spintax_hint')) ?></p>
            </div>

            <div class="md:col-span-2">
                <div class="flex items-center justify-between mb-1">
                    <label class="text-sm font-medium text-gray-700" for="theme-negative-prompt"><?= aiAdminEscape($languageService->translate('ai:theme_negative_prompt')) ?></label>
                    <span id="theme-negative-counter" class="text-xs text-gray-500">0 / <?= AiSchema::NEGATIVE_PROMPT_MAX ?></span>
                </div>
                <textarea
                    id="theme-negative-prompt"
                    name="negativePrompt"
                    rows="2"
                    maxlength="<?= AiSchema::NEGATIVE_PROMPT_MAX ?>"
                    <?= $isReadOnlyTheme ? 'readonly' : '' ?>
                    class="w-full px-3 py-2 rounded border border-gray-300 <?= $isReadOnlyTheme ? 'bg-gray-100' : 'bg-white' ?> text-gray-900 text-sm focus:outline-none focus:border-brand-1"
                ><?= aiAdminEscape($themeForm['negativePrompt'] ?? '') ?></textarea>
            </div>

            <div id="theme-preview-source" class="md:col-span-2 <?= $isReadOnlyTheme ? 'hidden' : '' ?>">
                <label class="block text-sm font-medium text-gray-700 mb-1" for="theme-preview-file"><?= aiAdminEscape($languageService->translate('ai:preview_source')) ?></label>
                <input id="theme-preview-file" type="file" name="preview_source" accept="image/jpeg,image/png,image/webp" aria-describedby="theme-preview-file-help" class="block w-full text-sm text-gray-700">
                <p id="theme-preview-file-help" class="mt-1 text-xs text-gray-500"><?= aiAdminEscape($languageService->translate('ai:preview_source_help')) ?></p>
            </div>

            <div class="md:col-span-2 flex flex-wrap items-center justify-end gap-3 pt-2 border-t border-gray-200">
                <button
                    type="submit"
                    name="action"
                    value="save_theme"
                    id="ai-modal-save-btn"
                    class="<?= $isReadOnlyTheme ? 'hidden ' : '' ?>order-3 h-12 px-6 rounded-full bg-brand-1 text-white font-bold hover:opacity-90 transition cursor-pointer"
                ><?= aiAdminEscape($languageService->translate('ai:action_save')) ?></button>
                <button
                    type="submit"
                    name="action"
                    value="save_and_preview"
                    formenctype="multipart/form-data"
                    id="ai-modal-generate-btn"
                    class="<?= $isReadOnlyTheme ? 'hidden ' : '' ?>order-2 h-12 px-5 rounded-full border-2 border-green-600 text-green-700 font-bold hover:bg-green-600 hover:text-white transition cursor-pointer"
                ><?= aiAdminEscape($languageService->translate('ai:action_generate_preview')) ?></button>
                <button
                    type="button"
                    id="ai-theme-modal-cancel"
                    class="order-1 <?= aiAdminEscape($secondaryBtnClasses) ?>"
                ><?= aiAdminEscape($languageService->translate('ai:action_cancel')) ?></button>
            </div>
        </form>
    </div>
</div>
<?php include PathUtility::getAbsolutePath('admin/components/footer.admin.php'); ?>
