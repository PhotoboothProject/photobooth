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

    public function testSelectionWidgetsConstrainLayoutAndRenderFullWidthHeadline(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            AdminInput::setThemeFieldFlag(true);
            $cases = [
                'image' => AdminInput::renderImageSelect([
                    'type' => 'image',
                    'name' => 'picture[bg]',
                    'value' => 'resources/img/background/very-long-background-filename-without-spaces.png',
                ], 'picture:bg'),
                'font' => AdminInput::renderFontSelect([
                    'type' => 'font',
                    'name' => 'textonpicture[font]',
                    'value' => 'resources/fonts/VeryLongCustomFontFamilyName-Regular.ttf',
                ], 'textonpicture:font'),
                'video' => AdminInput::renderVideoSelect([
                    'type' => 'video',
                    'name' => 'screensaver[video]',
                    'value' => 'private/videos/very-long-screensaver-video-filename.mp4',
                ], 'screensaver:video'),
            ];

            foreach ($cases as $kind => $html) {
                self::assertStringContainsString('flex-1 min-w-0 flex flex-col', $html, $kind);
                self::assertStringNotContainsString('class="w-full flex flex-col"', $html, $kind);
                self::assertStringContainsString('break-all', $html, $kind);
                self::assertStringContainsString('min-w-0 break-words', $html, $kind);
                self::assertStringContainsString('shrink-0 text-[10px]', $html, $kind);

                $headlinePos = strpos($html, 'adminSettingCard-header');
                $previewPos = strpos($html, 'w-24 flex shrink-0');
                self::assertNotFalse($headlinePos, $kind);
                self::assertNotFalse($previewPos, $kind);
                self::assertLessThan($previewPos, $headlinePos, $kind);
            }
        } finally {
            AdminInput::setThemeFieldFlag(false);
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }
}
