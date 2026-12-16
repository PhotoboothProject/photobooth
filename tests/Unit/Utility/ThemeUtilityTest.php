<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\ThemeUtility;
use PHPUnit\Framework\TestCase;

final class ThemeUtilityTest extends TestCase
{
    public function testEventIdUsesSlugOfCurrentTheme(): void
    {
        $config = [
            'theme' => ['current' => ' 2026 Summer & Friends! '],
            'start_screen' => ['title' => 'Alternative', 'subtitle' => 'Title'],
        ];

        self::assertSame('event-2026-summer-friends', ThemeUtility::getEventId($config));
    }

    public function testEventIdFallsBackToStartScreenTitleAndSubtitle(): void
    {
        $config = [
            'theme' => ['current' => ' '],
            'start_screen' => ['title' => 'Lisa & Tom', 'subtitle' => '01.01.'],
        ];

        self::assertSame('event-lisa-tom-01-01', ThemeUtility::getEventId($config));
    }

    public function testEventIdWorksWithoutSavedTheme(): void
    {
        self::assertSame('event-party', ThemeUtility::getEventId(['start_screen' => ['subtitle' => 'Party']]));
        self::assertSame('event', ThemeUtility::getEventId([]));
    }
}
