<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Validation for provider profiles and themes. Returns a list of error codes per field.
 */
final class AiSchema
{
    public const DRIVERS = ['gemini', 'openai', 'openai_compatible', 'openrouter', 'replicate', 'comfyui', 'dry_run'];
    public const AUTO_THEME_ID = 'event-auto';
    public const NAME_MAX = 40;
    public const PROMPT_MAX = 1500;
    public const NEGATIVE_PROMPT_MAX = 500;
    public const TIMEOUT_MIN = 5;
    public const TIMEOUT_MAX = 45;

    private const CUSTOM_URL_DRIVERS = ['openai_compatible', 'comfyui'];

    /**
     * @param array<string, mixed> $profile
     * @return array<string, string> field => error code (empty if valid)
     */
    public static function validateProfile(array $profile, ?UrlGuard $guard = null): array
    {
        $errors = [];
        $id = $profile['id'] ?? null;
        if (!is_string($id) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) !== 1) {
            $errors['id'] = 'INVALID_ID';
        }
        $driver = $profile['driver'] ?? null;
        if (!is_string($driver) || !in_array($driver, self::DRIVERS, true)) {
            $errors['driver'] = 'INVALID_DRIVER';
        }
        $label = $profile['label'] ?? null;
        if (!is_string($label) || trim($label) === '' || mb_strlen($label) > 100) {
            $errors['label'] = 'INVALID_LABEL';
        }
        $driverName = is_string($driver) ? $driver : '';
        if ($driverName !== 'dry_run') {
            $model = $profile['model'] ?? null;
            if (!is_string($model) || trim($model) === '' || mb_strlen($model) > 200) {
                $errors['model'] = 'INVALID_MODEL';
            }
        }
        $timeout = $profile['timeoutSeconds'] ?? self::TIMEOUT_MAX;
        if (!is_int($timeout) || $timeout < self::TIMEOUT_MIN || $timeout > self::TIMEOUT_MAX) {
            $errors['timeoutSeconds'] = 'INVALID_TIMEOUT';
        }
        if (isset($profile['priority']) && !is_int($profile['priority'])) {
            $errors['priority'] = 'INVALID_PRIORITY';
        }
        if (isset($profile['estimatedCostPerJob']) && (!is_numeric($profile['estimatedCostPerJob']) || (float) $profile['estimatedCostPerJob'] < 0)) {
            $errors['estimatedCostPerJob'] = 'INVALID_COST';
        }
        if (isset($profile['editsPath']) && $profile['editsPath'] !== '') {
            $editsPath = $profile['editsPath'];
            if (
                !is_string($editsPath)
                || !str_starts_with($editsPath, '/')
                || str_contains($editsPath, '://')
                || str_contains($editsPath, '\\')
                || preg_match('/[\r\n]/', $editsPath) === 1
            ) {
                $errors['editsPath'] = 'INVALID_EDITS_PATH';
            }
        }
        if (isset($profile['authHeader']) && $profile['authHeader'] !== '') {
            $authHeader = $profile['authHeader'];
            if (!is_string($authHeader) || preg_match('/^[A-Za-z0-9-]+$/', $authHeader) !== 1) {
                $errors['authHeader'] = 'INVALID_AUTH_HEADER';
            }
        }
        if (isset($profile['authPrefix']) && $profile['authPrefix'] !== '') {
            $authPrefix = $profile['authPrefix'];
            if (!is_string($authPrefix) || preg_match('/[\r\n]/', $authPrefix) === 1) {
                $errors['authPrefix'] = 'INVALID_AUTH_PREFIX';
            }
        }
        if (isset($profile['workflowTemplate']) && $profile['workflowTemplate'] !== '') {
            $workflowTemplate = $profile['workflowTemplate'];
            if (
                !is_string($workflowTemplate)
                || str_contains($workflowTemplate, '..')
                || str_contains($workflowTemplate, "\0")
            ) {
                $errors['workflowTemplate'] = 'INVALID_WORKFLOW_TEMPLATE';
            }
        }
        if (in_array($driverName, self::CUSTOM_URL_DRIVERS, true)) {
            $baseUrl = $profile['baseUrl'] ?? null;
            if (!is_string($baseUrl) || ($guard ?? new UrlGuard())->check($baseUrl) !== null) {
                $errors['baseUrl'] = 'INVALID_BASE_URL';
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $theme
     * @param list<string> $existingSlugs Slugs of other themes (uniqueness check).
     * @return array<string, string>
     */
    public static function validateTheme(array $theme, array $existingSlugs = []): array
    {
        $errors = [];
        if (array_key_exists('id', $theme) && $theme['id'] !== '' && $theme['id'] !== null) {
            $id = $theme['id'];
            if (!is_string($id) || preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id) !== 1) {
                $errors['id'] = 'INVALID_ID';
            }
        }
        $slug = $theme['slug'] ?? null;
        if (!is_string($slug) || preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/', $slug) !== 1) {
            $errors['slug'] = 'INVALID_SLUG';
        } elseif (in_array($slug, $existingSlugs, true)) {
            $errors['slug'] = 'SLUG_NOT_UNIQUE';
        }
        $name = $theme['name'] ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'INVALID_NAME';
        }
        $prompt = $theme['prompt'] ?? null;
        if (!is_string($prompt) || trim($prompt) === '' || mb_strlen($prompt) > self::PROMPT_MAX) {
            $errors['prompt'] = 'INVALID_PROMPT';
        }
        $negative = $theme['negativePrompt'] ?? '';
        if (!is_string($negative) || mb_strlen($negative) > self::NEGATIVE_PROMPT_MAX) {
            $errors['negativePrompt'] = 'INVALID_NEGATIVE_PROMPT';
        }
        if (isset($theme['profileIds']) && (!is_array($theme['profileIds']) || array_filter($theme['profileIds'], 'is_string') !== $theme['profileIds'])) {
            $errors['profileIds'] = 'INVALID_PROFILE_IDS';
        }
        if (isset($theme['previewImage'])) {
            $preview = $theme['previewImage'];
            if (
                !is_string($preview)
                || str_contains($preview, '..')
                || str_contains($preview, '/')
                || str_contains($preview, '\\')
                || preg_match('/^[a-z0-9][a-z0-9._-]*\.(jpe?g|png|webp)$/i', $preview) !== 1
            ) {
                $errors['previewImage'] = 'INVALID_PREVIEW';
            }
        }
        if (array_key_exists('modelOverride', $theme) && $theme['modelOverride'] !== '' && $theme['modelOverride'] !== null) {
            $modelOverride = $theme['modelOverride'];
            if (!is_string($modelOverride) || mb_strlen($modelOverride) > 200) {
                $errors['modelOverride'] = 'INVALID_MODEL_OVERRIDE';
            }
        }
        if (isset($theme['sortOrder']) && !is_int($theme['sortOrder'])) {
            $errors['sortOrder'] = 'INVALID_SORT_ORDER';
        }
        if (array_key_exists('pinned', $theme) && !is_bool($theme['pinned'])) {
            $errors['pinned'] = 'INVALID_PINNED';
        }

        return $errors;
    }
}
