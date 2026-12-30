<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\PromptExpander;
use PHPUnit\Framework\TestCase;

final class PromptExpanderTest extends TestCase
{
    public function testLeavesPlainTextAndPlaceholdersUntouched(): void
    {
        $this->assertSame('Plain prompt text', PromptExpander::expand('Plain prompt text'));
        $this->assertSame('Keep {single} and {{PROMPT}} intact', PromptExpander::expand('Keep {single} and {{PROMPT}} intact'));
        $this->assertSame('', PromptExpander::expand(''));
    }

    public function testExpandsSingleGroupToValidOption(): void
    {
        $template = 'Scene: {saloon | canyon | ranch}';
        for ($i = 0; $i < 20; $i++) {
            $result = PromptExpander::expand($template);
            $this->assertContains($result, ['Scene: saloon', 'Scene: canyon', 'Scene: ranch']);
            $this->assertStringNotContainsString('{', $result);
            $this->assertStringNotContainsString('}', $result);
            $this->assertStringNotContainsString('|', $result);
        }
    }

    public function testCollageRotationProducesDistinctOptionsAndWraps(): void
    {
        $template = 'Set in {saloon|canyon|ranch}';
        $seed = 123456;

        $first = PromptExpander::expand($template, 0, $seed);
        $second = PromptExpander::expand($template, 1, $seed);
        $third = PromptExpander::expand($template, 2, $seed);
        $fourth = PromptExpander::expand($template, 3, $seed);

        $this->assertCount(3, array_unique([$first, $second, $third]));
        $this->assertSame($first, $fourth);
    }

    public function testExpandsMultipleGroupsIndependently(): void
    {
        $template = '{saloon|canyon} with {sunset|lantern} light and {hat|vest}';
        $result = PromptExpander::expand($template, 0, 42);

        $this->assertStringNotContainsString('{', $result);
        $this->assertStringNotContainsString('}', $result);
        $this->assertStringNotContainsString('|', $result);
        $this->assertMatchesRegularExpression('/^(saloon|canyon) with (sunset|lantern) light and (hat|vest)$/', $result);
    }
}
