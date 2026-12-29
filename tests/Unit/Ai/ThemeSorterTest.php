<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Ai\ThemeSorter;

final class ThemeSorterTest extends TestCase
{
    /**
     * @param list<string> $expectedIds
     * @param array<string, array{count: int, lastUsed: int}> $usage
     * @param list<mixed> $activeIds
     */
    #[DataProvider('sortModes')]
    public function testSortModesAndTieBreakers(
        string $mode,
        array $expectedIds,
        array $usage = [],
        array $activeIds = [],
    ): void {
        $themes = [
            ['id' => 'style-10', 'name' => 'Style 10', 'sortOrder' => 20, 'enabled' => true, 'pinned' => false],
            ['id' => 'style-2', 'name' => 'style 2', 'sortOrder' => 10, 'enabled' => true, 'pinned' => false],
            ['id' => 'alpha', 'name' => 'Alpha', 'sortOrder' => 10, 'enabled' => true, 'pinned' => false],
            ['id' => 'zeta', 'name' => '', 'sortOrder' => 30, 'enabled' => false, 'pinned' => false],
        ];

        $sorted = ThemeSorter::sort(
            $themes,
            $mode,
            $usage,
            $activeIds,
            static fn (array $items): array => array_reverse($items),
        );

        self::assertSame($expectedIds, array_column($sorted, 'id'));
    }

    public static function sortModes(): array
    {
        return [
            'manual uses sortOrder then natural name then id' => [
                'mode' => ThemeSorter::MODE_MANUAL,
                'expectedIds' => ['alpha', 'style-2', 'style-10', 'zeta'],
            ],
            'unknown mode falls back to manual' => [
                'mode' => 'non_existent_mode',
                'expectedIds' => ['alpha', 'style-2', 'style-10', 'zeta'],
            ],
            'name uses natural case-insensitive order and id fallback for empty name' => [
                'mode' => ThemeSorter::MODE_NAME,
                'expectedIds' => ['alpha', 'style-2', 'style-10', 'zeta'],
            ],
            'most_used sorts by count desc then lastUsed desc then manual tie break' => [
                'mode' => ThemeSorter::MODE_MOST_USED,
                'expectedIds' => ['style-10', 'zeta', 'style-2', 'alpha'],
                'usage' => [
                    'style-10' => ['count' => 5, 'lastUsed' => 100],
                    'zeta' => ['count' => 3, 'lastUsed' => 200],
                    'style-2' => ['count' => 3, 'lastUsed' => 150],
                ],
            ],
            'last_used sorts by lastUsed desc then count desc then manual tie break' => [
                'mode' => ThemeSorter::MODE_LAST_USED,
                'expectedIds' => ['style-2', 'zeta', 'style-10', 'alpha'],
                'usage' => [
                    'style-10' => ['count' => 10, 'lastUsed' => 100],
                    'zeta' => ['count' => 2, 'lastUsed' => 500],
                    'style-2' => ['count' => 4, 'lastUsed' => 500],
                ],
            ],
            'random delegates to injected shuffler' => [
                'mode' => ThemeSorter::MODE_RANDOM,
                'expectedIds' => ['zeta', 'alpha', 'style-2', 'style-10'],
            ],
            'removed enabled_first mode falls back to manual' => [
                'mode' => 'enabled_first',
                'expectedIds' => ['alpha', 'style-2', 'style-10', 'zeta'],
            ],
        ];
    }

    public function testNameSortTieBreakAndEmptyNameFallback(): void
    {
        $themes = [
            ['id' => 'b', 'name' => 'Same', 'sortOrder' => 20],
            ['id' => 'a', 'name' => 'same', 'sortOrder' => 10],
            ['id' => 'c', 'name' => 'Same', 'sortOrder' => 10],
            ['id' => 'd', 'name' => '', 'sortOrder' => 5],
        ];

        $sorted = ThemeSorter::sort($themes, ThemeSorter::MODE_NAME);
        self::assertSame(['d', 'a', 'c', 'b'], array_column($sorted, 'id'));
    }

    public function testManualTieBreakFallsBackToId(): void
    {
        $themes = [
            ['id' => 'z-id', 'name' => 'Twin', 'sortOrder' => 10],
            ['id' => 'a-id', 'name' => 'Twin', 'sortOrder' => 10],
        ];

        $sorted = ThemeSorter::sort($themes, ThemeSorter::MODE_MANUAL);
        self::assertSame(['a-id', 'z-id'], array_column($sorted, 'id'));
    }

    public function testPinnedThemesAlwaysSortFirstInAllModes(): void
    {
        $themes = [
            ['id' => 'zeta', 'name' => 'Zeta', 'sortOrder' => 10, 'enabled' => true, 'pinned' => false],
            ['id' => 'alpha', 'name' => 'Alpha', 'sortOrder' => 20, 'enabled' => true, 'pinned' => false],
            ['id' => 'pinned-b', 'name' => 'Pinned B', 'sortOrder' => 30, 'enabled' => false, 'pinned' => true],
            ['id' => 'pinned-a', 'name' => 'Pinned A', 'sortOrder' => 40, 'enabled' => true, 'pinned' => true],
        ];
        $usage = [
            'alpha' => ['count' => 10, 'lastUsed' => 500],
            'zeta' => ['count' => 5, 'lastUsed' => 400],
            'pinned-b' => ['count' => 1, 'lastUsed' => 100],
            'pinned-a' => ['count' => 2, 'lastUsed' => 200],
        ];

        self::assertSame(['pinned-b', 'pinned-a', 'zeta', 'alpha'], array_column(ThemeSorter::sort($themes, ThemeSorter::MODE_MANUAL, $usage), 'id'));
        self::assertSame(['pinned-a', 'pinned-b', 'alpha', 'zeta'], array_column(ThemeSorter::sort($themes, ThemeSorter::MODE_NAME, $usage), 'id'));
        self::assertSame(['pinned-a', 'pinned-b', 'alpha', 'zeta'], array_column(ThemeSorter::sort($themes, ThemeSorter::MODE_MOST_USED, $usage), 'id'));
        self::assertSame(['pinned-a', 'pinned-b', 'alpha', 'zeta'], array_column(ThemeSorter::sort($themes, ThemeSorter::MODE_LAST_USED, $usage), 'id'));

        $random = ThemeSorter::sort($themes, ThemeSorter::MODE_RANDOM, $usage, [], static fn (array $items): array => array_reverse($items));
        self::assertSame(['pinned-a', 'pinned-b', 'alpha', 'zeta'], array_column($random, 'id'));

        $calls = 0;
        $singlePinned = [
            ['id' => 'u1', 'name' => 'U1', 'sortOrder' => 10, 'enabled' => true, 'pinned' => false],
            ['id' => 'u2', 'name' => 'U2', 'sortOrder' => 20, 'enabled' => true, 'pinned' => false],
            ['id' => 'p1', 'name' => 'P1', 'sortOrder' => 30, 'enabled' => true, 'pinned' => true],
        ];
        $sortedSingle = ThemeSorter::sort($singlePinned, ThemeSorter::MODE_RANDOM, [], [], static function (array $items) use (&$calls): array {
            $calls++;

            return array_reverse($items);
        });
        self::assertSame(1, $calls);
        self::assertSame(['p1', 'u2', 'u1'], array_column($sortedSingle, 'id'));
    }

    public function testBlankActiveThemeIdsAreNormalizedAsEmptyFilter(): void
    {
        self::assertSame([], ThemeSorter::normalizeActiveThemeIds(['', '  ', 123, null]));
    }

    public function testRandomWithoutShufflerPreservesElementsAndSortOrder(): void
    {
        $themes = [
            ['id' => 'a', 'name' => 'A', 'sortOrder' => 10],
            ['id' => 'b', 'name' => 'B', 'sortOrder' => 20],
            ['id' => 'c', 'name' => 'C', 'sortOrder' => 30],
        ];

        $sorted = ThemeSorter::sort($themes, ThemeSorter::MODE_RANDOM);
        $ids = array_column($sorted, 'id');
        sort($ids);
        self::assertSame(['a', 'b', 'c'], $ids);
        foreach ($sorted as $theme) {
            self::assertSame(
                match ($theme['id']) {
                    'a' => 10,
                    'b' => 20,
                    'c' => 30,
                    default => -1,
                },
                $theme['sortOrder'],
            );
        }
    }
}
