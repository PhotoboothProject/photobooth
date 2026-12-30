<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use RuntimeException;

/**
 * Admin-edited provider profiles and themes (private/ai/profiles.json, private/ai/themes.json).
 * Falls back to the versioned config/*.example.json templates until the admin saves something.
 */
final class AiConfigStore
{
    public function __construct(
        private readonly string $dataDir,
        private readonly string $templateDir,
        private readonly ?UrlGuard $guard = null,
    ) {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function profiles(): array
    {
        return $this->load('profiles.json', 'ai-providers.example.json', ['providers', 'profiles']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function themes(): array
    {
        $themes = $this->load('themes.json', 'ai-themes.example.json', ['themes']);
        usort($themes, static fn (array $a, array $b): int => ((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0)));

        return $themes;
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, string> errors (empty on success)
     */
    public function saveProfile(array $profile): array
    {
        $profile = $this->cleanProfile($profile);
        $errors = AiSchema::validateProfile($profile, $this->guard);
        if ($errors !== []) {
            return $errors;
        }

        return $this->withLock(function () use ($profile): array {
            $profiles = $this->profiles();
            $found = false;
            foreach ($profiles as $i => $existing) {
                if (($existing['id'] ?? null) === $profile['id']) {
                    $profiles[$i] = $profile;
                    $found = true;
                }
            }
            if (!$found) {
                $profiles[] = $profile;
            }
            $this->write('profiles.json', ['profiles' => $profiles]);

            return [];
        });
    }

    public function deleteProfile(string $id): void
    {
        $this->withLock(function () use ($id): void {
            $profiles = array_values(array_filter($this->profiles(), static fn (array $p): bool => ($p['id'] ?? null) !== $id));
            $this->write('profiles.json', ['profiles' => $profiles]);
            $themes = $this->themes();
            foreach ($themes as $i => $theme) {
                if (is_array($theme['profileIds'] ?? null)) {
                    $themes[$i]['profileIds'] = array_values(array_filter($theme['profileIds'], static fn ($p): bool => $p !== $id));
                }
            }
            $this->write('themes.json', ['themes' => $themes]);
        });
    }

    /**
     * @param array<string, mixed> $theme
     * @return array<string, string> errors (empty on success)
     */
    public function saveTheme(array $theme, bool $allowSystem = false): array
    {
        $creating = ($theme['id'] ?? '') === '';
        $hasExplicitPinned = array_key_exists('pinned', $theme);
        $theme = $this->cleanTheme($theme);
        if (
            (($theme['id'] ?? null) === AiSchema::AUTO_THEME_ID || ($theme['slug'] ?? null) === AiSchema::AUTO_THEME_ID)
            && !$allowSystem
        ) {
            return ['id' => 'SYSTEM_THEME_READONLY'];
        }

        return $this->withLock(function () use ($theme, $creating, $hasExplicitPinned): array {
            $themes = $this->themes();
            $others = [];
            foreach ($themes as $existing) {
                if (($existing['id'] ?? null) !== $theme['id']) {
                    $others[] = (string) ($existing['slug'] ?? '');
                } elseif ($creating) {
                    // A new slug also becomes the ID, which survives later slug changes.
                    return ['slug' => 'SLUG_NOT_UNIQUE'];
                }
            }
            $errors = AiSchema::validateTheme($theme, $others);
            if ($errors !== []) {
                return $errors;
            }
            $knownProfiles = array_map(static fn (array $p): string => (string) ($p['id'] ?? ''), $this->profiles());
            foreach ($theme['profileIds'] as $profileId) {
                if (!in_array($profileId, $knownProfiles, true)) {
                    return ['profileIds' => 'UNKNOWN_PROFILE'];
                }
            }
            $found = false;
            foreach ($themes as $i => $existing) {
                if (($existing['id'] ?? null) === $theme['id']) {
                    if (!isset($theme['sortOrder']) && isset($existing['sortOrder'])) {
                        $theme['sortOrder'] = (int) $existing['sortOrder'];
                    }
                    if (!$hasExplicitPinned && !empty($existing['pinned'])) {
                        $theme['pinned'] = true;
                    }
                    $themes[$i] = $theme;
                    $found = true;
                }
            }
            if (!$found) {
                if (!isset($theme['sortOrder'])) {
                    $theme['sortOrder'] = $themes === [] ? 10 : max(array_map(static fn (array $t): int => (int) ($t['sortOrder'] ?? 0), $themes)) + 10;
                }
                $themes[] = $theme;
            }
            $this->write('themes.json', ['themes' => $themes]);

            return [];
        });
    }

    public function deleteTheme(string $id): void
    {
        if ($id === AiSchema::AUTO_THEME_ID) {
            return;
        }
        $this->withLock(function () use ($id): void {
            $themes = array_values(array_filter($this->themes(), static fn (array $t): bool => ($t['id'] ?? null) !== $id));
            $this->write('themes.json', ['themes' => $themes]);
        });
    }

    /**
     * Toggles pinned state for any existing theme (including the system auto-theme).
     */
    public function togglePin(string $id, bool $pinned): bool
    {
        return $this->withLock(function () use ($id, $pinned): bool {
            $themes = $this->themes();
            foreach ($themes as $i => $theme) {
                if (($theme['id'] ?? null) !== $id) {
                    continue;
                }
                if ($pinned) {
                    $themes[$i]['pinned'] = true;
                } else {
                    unset($themes[$i]['pinned']);
                }
                $this->write('themes.json', ['themes' => $themes]);

                return true;
            }

            return false;
        });
    }

    /**
     * @param list<string> $orderedIds
     * @param list<string> $previousIds
     */
    public function reorderThemes(array $orderedIds, array $previousIds, bool $allowVisualBaseline = false): bool
    {
        return $this->withLock(function () use ($orderedIds, $previousIds, $allowVisualBaseline): bool {
            $themes = $this->themes();
            $currentIds = array_map(static fn (array $theme): string => (string) ($theme['id'] ?? ''), $themes);
            if (
                count($orderedIds) !== count($currentIds)
                || count(array_unique($orderedIds)) !== count($currentIds)
                || array_diff($currentIds, $orderedIds) !== []
            ) {
                return false;
            }
            if ($allowVisualBaseline) {
                if (
                    count($previousIds) !== count($currentIds)
                    || count(array_unique($previousIds)) !== count($currentIds)
                    || array_diff($currentIds, $previousIds) !== []
                ) {
                    return false;
                }
            } else {
                $manualIds = array_map(
                    static fn (array $theme): string => (string) ($theme['id'] ?? ''),
                    ThemeSorter::sort($themes, ThemeSorter::MODE_MANUAL),
                );
                if ($manualIds !== $previousIds) {
                    return false;
                }
            }
            $positions = array_flip($orderedIds);
            foreach ($themes as $i => $theme) {
                $themes[$i]['sortOrder'] = ($positions[$currentIds[$i]] + 1) * 10;
            }
            $this->write('themes.json', ['themes' => $themes]);

            return true;
        });
    }

    /**
     * Restores only sortOrder per theme ID so concurrent metadata edits stay intact.
     *
     * @param array<string, int|null> $sortOrdersById
     */
    public function restoreSortOrders(array $sortOrdersById): void
    {
        $this->withLock(function () use ($sortOrdersById): void {
            $themes = $this->themes();
            foreach ($themes as $i => $theme) {
                $id = (string) ($theme['id'] ?? '');
                if (!array_key_exists($id, $sortOrdersById)) {
                    continue;
                }
                if ($sortOrdersById[$id] === null) {
                    unset($themes[$i]['sortOrder']);
                } else {
                    $themes[$i]['sortOrder'] = $sortOrdersById[$id];
                }
            }
            $this->write('themes.json', ['themes' => $themes]);
        });
    }

    public function duplicateTheme(string $id): ?string
    {
        if ($id === AiSchema::AUTO_THEME_ID) {
            return null;
        }
        $themes = $this->themes();
        foreach ($themes as $theme) {
            if (($theme['id'] ?? null) !== $id) {
                continue;
            }
            $taken = array_merge(array_column($themes, 'slug'), array_column($themes, 'id'));
            $base = (string) $theme['slug'];
            $n = 2;
            do {
                $suffix = '-' . $n;
                $candidate = rtrim(substr($base, 0, 64 - strlen($suffix)), '-') . $suffix;
                $n++;
            } while (in_array($candidate, $taken, true));
            $copy = $theme;
            $copy['slug'] = $candidate;
            $nameSuffix = ' (' . ($n - 1) . ')';
            $copy['name'] = rtrim(mb_substr((string) $theme['name'], 0, AiSchema::NAME_MAX - mb_strlen($nameSuffix))) . $nameSuffix;
            $copy['enabled'] = true;
            unset($copy['id'], $copy['sortOrder'], $copy['pinned']);

            return $this->saveTheme($copy) === [] ? $candidate : null;
        }

        return null;
    }

    /**
     * Replaces all themes from an export document. Validates everything before writing.
     *
     * @param array<string, mixed> $document
     * @return array<string, array<string, string>> errors per theme slug (empty on success)
     */
    public function importThemes(array $document): array
    {
        $themes = $document['themes'] ?? null;
        if (!is_array($themes)) {
            return ['_' => ['themes' => 'INVALID_DOCUMENT']];
        }

        return $this->withLock(function () use ($themes): array {
            $knownProfiles = array_map(static fn (array $p): string => (string) ($p['id'] ?? ''), $this->profiles());
            $clean = [];
            $errors = [];
            $slugs = [];
            $ids = [];
            foreach ($themes as $theme) {
                if (!is_array($theme)) {
                    return ['_' => ['themes' => 'INVALID_DOCUMENT']];
                }
                $theme = $this->cleanTheme($theme);
                if (($theme['id'] ?? null) === AiSchema::AUTO_THEME_ID || ($theme['slug'] ?? null) === AiSchema::AUTO_THEME_ID) {
                    continue;
                }
                $themeErrors = AiSchema::validateTheme($theme, $slugs);
                if (is_string($theme['id'])) {
                    if (isset($ids[$theme['id']])) {
                        $themeErrors['id'] ??= 'ID_NOT_UNIQUE';
                    }
                    $ids[$theme['id']] = true;
                }
                if (!isset($themeErrors['profileIds'])) {
                    foreach ($theme['profileIds'] as $profileId) {
                        if (!in_array($profileId, $knownProfiles, true)) {
                            $themeErrors['profileIds'] = 'UNKNOWN_PROFILE';
                            break;
                        }
                    }
                }
                if ($themeErrors !== []) {
                    $errors[(string) ($theme['slug'] ?: '?')] = $themeErrors;
                }
                $slugs[] = $theme['slug'];
                $clean[] = $theme;
            }
            if ($errors === []) {
                foreach ($this->themes() as $existing) {
                    if (($existing['id'] ?? null) === AiSchema::AUTO_THEME_ID) {
                        array_unshift($clean, $existing);
                        break;
                    }
                }
                $this->write('themes.json', ['themes' => $clean]);
            }

            return $errors;
        });
    }

    /**
     * @return array{themes: list<array<string, mixed>>}
     */
    public function exportThemes(): array
    {
        return ['themes' => $this->themes()];
    }

    /**
     * @param array<string, mixed> $profile
     * @return array<string, mixed>
     */
    private function cleanProfile(array $profile): array
    {
        $clean = [
            'id' => (string) ($profile['id'] ?? ''),
            'driver' => (string) ($profile['driver'] ?? ''),
            'label' => trim((string) ($profile['label'] ?? '')),
            'enabled' => !empty($profile['enabled']),
            'model' => trim((string) ($profile['model'] ?? '')),
            'timeoutSeconds' => (int) ($profile['timeoutSeconds'] ?? AiSchema::TIMEOUT_MAX),
            'priority' => (int) ($profile['priority'] ?? 10),
        ];
        if (!empty($profile['baseUrl'])) {
            $clean['baseUrl'] = rtrim(trim((string) $profile['baseUrl']), '/');
        }
        if (isset($profile['estimatedCostPerJob']) && $profile['estimatedCostPerJob'] !== '') {
            $clean['estimatedCostPerJob'] = $profile['estimatedCostPerJob'];
        }
        foreach (['editsPath', 'authHeader', 'workflowTemplate'] as $optional) {
            if (isset($profile[$optional]) && is_string($profile[$optional]) && trim($profile[$optional]) !== '') {
                $clean[$optional] = trim($profile[$optional]);
            }
        }
        if (isset($profile['authPrefix']) && is_string($profile['authPrefix']) && $profile['authPrefix'] !== '') {
            $clean['authPrefix'] = $profile['authPrefix'];
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $theme
     * @return array<string, mixed>
     */
    private function cleanTheme(array $theme): array
    {
        $slug = (string) ($theme['slug'] ?? '');
        $rawId = $theme['id'] ?? null;
        $id = is_string($rawId) ? ($rawId !== '' ? $rawId : $slug) : ($rawId === null ? $slug : $rawId);
        $clean = [
            'id' => $id,
            'slug' => $slug,
            'name' => trim((string) ($theme['name'] ?? '')),
            'enabled' => !empty($theme['enabled']),
            'prompt' => trim((string) ($theme['prompt'] ?? '')),
            'negativePrompt' => trim((string) ($theme['negativePrompt'] ?? '')),
            'profileIds' => array_values(array_filter(array_map('strval', is_array($theme['profileIds'] ?? null) ? $theme['profileIds'] : []), static fn (string $s): bool => $s !== '')),
        ];
        foreach (['previewImage', 'modelOverride'] as $optional) {
            if (!empty($theme[$optional])) {
                $clean[$optional] = (string) $theme[$optional];
            }
        }
        if (isset($theme['sortOrder']) && is_numeric($theme['sortOrder'])) {
            $clean['sortOrder'] = (int) $theme['sortOrder'];
        }
        if (!empty($theme['pinned'])) {
            $clean['pinned'] = true;
        }
        if (!empty($theme['system']) || $id === AiSchema::AUTO_THEME_ID) {
            $clean['system'] = true;
            $clean['autoSourceHash'] = is_string($theme['autoSourceHash'] ?? null) ? $theme['autoSourceHash'] : '';
            $clean['autoStatus'] = is_string($theme['autoStatus'] ?? null) ? $theme['autoStatus'] : 'idle';
            $clean['autoError'] = is_string($theme['autoError'] ?? null) ? $theme['autoError'] : '';
        }

        return $clean;
    }

    /**
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    private function load(string $file, string $template, array $keys): array
    {
        $path = $this->dataDir . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) {
            $path = $this->templateDir . DIRECTORY_SEPARATOR . $template;
        }
        try {
            $decoded = json_decode((string) @file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
        if (!is_array($decoded)) {
            return [];
        }
        foreach ($keys as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                return array_values(array_filter($decoded[$key], 'is_array'));
            }
        }

        return [];
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    private function withLock(callable $callback): mixed
    {
        if (!is_dir($this->dataDir) && !mkdir($this->dataDir, 0o775, true) && !is_dir($this->dataDir)) {
            throw new RuntimeException('Unable to create AI data directory.');
        }
        $lock = fopen($this->dataDir . DIRECTORY_SEPARATOR . 'config.lock', 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to lock AI configuration.');
        }
        try {
            return $callback();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function write(string $file, array $data): void
    {
        if (!is_dir($this->dataDir) && !mkdir($this->dataDir, 0o775, true) && !is_dir($this->dataDir)) {
            throw new RuntimeException('Unable to create AI data directory.');
        }
        $path = $this->dataDir . DIRECTORY_SEPARATOR . $file;
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $written = file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($written === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write AI configuration.');
        }
    }
}
