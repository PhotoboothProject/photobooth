<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Configuration\Section\AiConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class AiConfigurationTest extends TestCase
{
    public function testCachedModelsDefaultsAndValues(): void
    {
        $processor = new Processor();
        $tree = AiConfiguration::getNode()->getNode(true);

        $defaults = $processor->process($tree, []);
        self::assertFalse($defaults['auto_apply']);
        self::assertSame('', $defaults['text_model']);
        self::assertSame([], $defaults['cached_models']);
        self::assertSame('', $defaults['cached_models_provider']);
        self::assertSame('', $defaults['cached_models_base_url']);

        $configured = $processor->process($tree, [[
            'auto_apply' => true,
            'text_model' => 'gemini-2.5-flash',
            'cached_models' => ['gemini-2.5-flash-image', 'gemini-3-pro-image'],
            'cached_models_provider' => 'gemini',
            'cached_models_base_url' => '',
        ]]);
        self::assertTrue($configured['auto_apply']);
        self::assertSame('gemini-2.5-flash', $configured['text_model']);
        self::assertSame(['gemini-2.5-flash-image', 'gemini-3-pro-image'], $configured['cached_models']);
        self::assertSame('gemini', $configured['cached_models_provider']);
    }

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
