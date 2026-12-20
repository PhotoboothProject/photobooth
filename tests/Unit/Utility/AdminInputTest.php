<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use PHPUnit\Framework\TestCase;

final class AdminInputTest extends TestCase
{
    public function testSelectEscapesDynamicPrinterNamesAndSelectsNumericQueue(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $name = '\"><script>alert(1)</script>';
            $html = AdminInput::renderSelect([
                'type' => 'select',
                'name' => 'print[printer]',
                'value' => '123',
                'options' => [$name => $name, 123 => '123'],
            ], 'print:printer');
            $this->assertStringNotContainsString('<script>', $html);
            $this->assertStringContainsString(htmlspecialchars($name, ENT_QUOTES), $html);
            $this->assertStringContainsString('selected="selected" value="123"', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testRenderInputDoesNotDoubleEncodeExistingEntities(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $html = AdminInput::renderInput([
                'type' => 'input',
                'name' => 'textonpicture[line1]',
                'value' => htmlentities("Lina\u{2019}s 18th"),
                'placeholder' => htmlentities("Lina\u{2019}s Party"),
            ], 'textonpicture:line1');

            self::assertStringContainsString('value="Lina&rsquo;s 18th"', $html);
            self::assertStringNotContainsString('&amp;rsquo;', $html);
            self::assertStringContainsString('placeholder="Lina&rsquo;s Party"', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testRenderInputStillEscapesRawQuotesAndTags(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $html = AdminInput::renderInput([
                'type' => 'input',
                'name' => 'test[field]',
                'value' => 'a"b<script>',
                'placeholder' => '',
            ], 'test:field');

            self::assertStringContainsString('value="a&quot;b&lt;script&gt;"', $html);
            self::assertStringNotContainsString('<script>', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }
}
