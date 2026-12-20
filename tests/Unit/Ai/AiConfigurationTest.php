<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Configuration\Section\AiConfiguration;
use PHPUnit\Framework\TestCase;

final class AiConfigurationTest extends TestCase
{
    public function testAutoApplySelectionValidation(): void
    {
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => false, 'auto_apply' => true, 'active_themes' => []]));
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => false, 'active_themes' => ['a', 'b']]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => []]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['  ', '']]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['a', 'b']]));
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['a']]));
    }
}
