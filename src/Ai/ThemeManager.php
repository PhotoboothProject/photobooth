<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use JsonException;
use RuntimeException;

final class ThemeManager
{
    public function __construct(
        private readonly string $themesFilePath,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function loadThemes(bool $onlyEnabled = false): array
    {
        if (!is_file($this->themesFilePath)) {
            return [];
        }

        $raw = file_get_contents($this->themesFilePath);
        if ($raw === false || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Invalid AI themes JSON: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            return [];
        }

        $themes = $decoded['themes'] ?? $decoded;
        if (!is_array($themes)) {
            return [];
        }

        $result = [];
        foreach ($themes as $theme) {
            if (!is_array($theme)) {
                continue;
            }
            if ($onlyEnabled && empty($theme['enabled'])) {
                continue;
            }
            $result[] = $theme;
        }

        usort($result, static function (array $a, array $b): int {
            return ((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0));
        });

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $themeId): ?array
    {
        foreach ($this->loadThemes(false) as $theme) {
            if (($theme['id'] ?? null) === $themeId) {
                return $theme;
            }
        }

        return null;
    }
}
