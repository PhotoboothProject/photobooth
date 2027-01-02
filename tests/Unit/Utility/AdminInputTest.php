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

    public function testRepeatedLabelsWithDifferentNamesProduceUniqueIdsAndValidMarkup(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;
        try {
            $cb0 = AdminInput::renderCheckbox([
                'type' => 'checkbox',
                'name' => 'picture-show-frame-0',
                'value' => 'true',
            ], 'collage:generator:show_single_frame');
            $cb1 = AdminInput::renderCheckbox([
                'type' => 'checkbox',
                'name' => 'picture-show-frame-1',
                'value' => 'false',
            ], 'collage:generator:show_single_frame');

            self::assertStringContainsString('id="picture-show-frame-0-input"', $cb0);
            self::assertStringContainsString('id="picture-show-frame-1-input"', $cb1);
            self::assertStringContainsString('class="sr-only peer"', $cb0);
            self::assertStringContainsString('aria-label="collage:generator:show_single_frame"', $cb0);
            self::assertSame(1, substr_count($cb0, 'for="picture-show-frame-0-input"'));
            self::assertSame(0, self::countNestedLabels($cb0));

            $color = AdminInput::renderColor([
                'type' => 'color',
                'name' => 'fonts[gallery_title_color]',
                'value' => '',
                'placeholder' => '',
            ], 'fonts:fonts_gallery_title_color');
            self::assertStringContainsString('value="#000000"', $color);
            self::assertStringContainsString('id="fonts_gallery_title_color-input"', $color);
            self::assertSame(0, self::countNestedLabels($color));

            $range = AdminInput::renderRange([
                'type' => 'range',
                'name' => 'dev[loglevel]',
                'value' => 1,
                'range_min' => 0,
                'range_max' => 2,
                'range_step' => 1,
                'unit' => 'empty',
                'placeholder' => '1',
            ], 'general:dev_loglevel');
            self::assertStringContainsString('id="dev[loglevel]-value" for="dev_loglevel-input"', $range);
            self::assertStringContainsString('id="dev_loglevel-input"', $range);

            $button = AdminInput::renderButton([
                'type' => 'button',
                'name' => 'RESETBUTTON',
                'value' => 'reset-btn',
                'placeholder' => 'reset',
            ], 'reset:reset_button', 'reset_button');
            self::assertStringNotContainsString('<label', $button);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    private static function countNestedLabels(string $html): int
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<div>' . $html . '</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $nodes = (new \DOMXPath($dom))->query('//label//label');
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes->length;
    }
}
