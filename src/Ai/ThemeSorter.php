<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Pure sorting helper shared by admin, API endpoints, frontend picker, and test pages.
 */
final class ThemeSorter
{
    public const MODE_MANUAL = 'manual';
    public const MODE_NAME = 'name';
    public const MODE_MOST_USED = 'most_used';
    public const MODE_LAST_USED = 'last_used';
    public const MODE_RANDOM = 'random';

    public const MODES = [
        self::MODE_MANUAL,
        self::MODE_NAME,
        self::MODE_MOST_USED,
        self::MODE_LAST_USED,
        self::MODE_RANDOM,
    ];

    public static function normalizeMode(string $mode): string
    {
        return in_array($mode, self::MODES, true) ? $mode : self::MODE_MANUAL;
    }

    /**
     * @param array<mixed> $activeThemeIds
     * @return list<string>
     */
    public static function normalizeActiveThemeIds(array $activeThemeIds): array
    {
        $normalized = [];
        foreach ($activeThemeIds as $id) {
            if (!is_string($id)) {
                continue;
            }
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $normalized[] = $trimmed;
            }
        }

        return $normalized;
    }

    /**
     * @param list<array<string, mixed>> $themes
     * @param array<string, array{count: int, lastUsed: int}> $usageStats
     * @param array<mixed> $activeThemeIds
     * @param (callable(list<array<string, mixed>>): list<array<string, mixed>>)|null $shuffler
     * @return list<array<string, mixed>>
     */
    public static function sort(
        array $themes,
        string $sortMode,
        array $usageStats = [],
        array $activeThemeIds = [],
        ?callable $shuffler = null,
    ): array {
        $items = $themes;
        $mode = self::normalizeMode($sortMode);

        if ($mode === self::MODE_RANDOM) {
            $pinned = [];
            $unpinned = [];
            foreach ($items as $item) {
                if (!empty($item['pinned'])) {
                    $pinned[] = $item;
                } else {
                    $unpinned[] = $item;
                }
            }

            return array_merge(
                self::shuffleGroup($pinned, $shuffler),
                self::shuffleGroup($unpinned, $shuffler),
            );
        }

        usort($items, static function (array $a, array $b) use ($mode, $usageStats): int {
            $pinCompare = ((int) !empty($b['pinned'])) <=> ((int) !empty($a['pinned']));
            if ($pinCompare !== 0) {
                return $pinCompare;
            }

            return match ($mode) {
                self::MODE_NAME => self::compareByName($a, $b),
                self::MODE_MOST_USED => self::compareByUsage($a, $b, $usageStats, 'count', 'lastUsed'),
                self::MODE_LAST_USED => self::compareByUsage($a, $b, $usageStats, 'lastUsed', 'count'),
                default => self::compareManualTieBreak($a, $b),
            };
        });

        return $items;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function compareByName(array $a, array $b): int
    {
        $nameA = trim((string) ($a['name'] ?? ''));
        $nameB = trim((string) ($b['name'] ?? ''));
        $idA = (string) ($a['id'] ?? '');
        $idB = (string) ($b['id'] ?? '');

        return strnatcasecmp($nameA !== '' ? $nameA : $idA, $nameB !== '' ? $nameB : $idB)
            ?: (((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0)))
            ?: strcmp($idA, $idB);
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @param array<string, array{count: int, lastUsed: int}> $usageStats
     */
    private static function compareByUsage(array $a, array $b, array $usageStats, string $primary, string $secondary): int
    {
        $idA = (string) ($a['id'] ?? '');
        $idB = (string) ($b['id'] ?? '');
        $primaryA = $usageStats[$idA][$primary] ?? 0;
        $primaryB = $usageStats[$idB][$primary] ?? 0;
        $secondaryA = $usageStats[$idA][$secondary] ?? 0;
        $secondaryB = $usageStats[$idB][$secondary] ?? 0;

        return ($primaryB <=> $primaryA)
            ?: ($secondaryB <=> $secondaryA)
            ?: self::compareManualTieBreak($a, $b);
    }

    /**
     * @param list<array<string, mixed>> $group
     * @param (callable(list<array<string, mixed>>): list<array<string, mixed>>)|null $shuffler
     * @return list<array<string, mixed>>
     */
    private static function shuffleGroup(array $group, ?callable $shuffler): array
    {
        if (count($group) < 2) {
            return $group;
        }
        if ($shuffler !== null) {
            return $shuffler($group);
        }
        for ($i = count($group) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$group[$i], $group[$j]] = [$group[$j], $group[$i]];
        }

        return $group;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function compareManualTieBreak(array $a, array $b): int
    {
        return (((int) ($a['sortOrder'] ?? 0)) <=> ((int) ($b['sortOrder'] ?? 0)))
            ?: strnatcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''))
            ?: strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    }
}
