<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Service\LanguageService;
use Photobooth\Utility\AdminInput;
use Photobooth\Utility\EventSymbolUtility;
use PHPUnit\Framework\TestCase;

final class EventSymbolUtilityTest extends TestCase
{
    public function testNormalizeIconPreservesModifiersAndFallback(): void
    {
        self::assertSame('', EventSymbolUtility::normalizeIcon(''));
        self::assertSame('fa fa-home', EventSymbolUtility::normalizeIcon('', 'fa fa-home'));
        self::assertSame('fa fa-circle-notch fa-spin fa-fw', EventSymbolUtility::normalizeIcon('fa fa-circle-notch fa-spin fa-fw'));
        self::assertSame('iconify:mdi:camera', EventSymbolUtility::normalizeIcon('iconify:mdi:camera'));
        self::assertSame('loader-2', EventSymbolUtility::normalizeIcon('loader-2'));
        self::assertSame('image:private/images/event-symbols/test.svg', EventSymbolUtility::normalizeIcon('image:private/images/event-symbols/test.svg'));
        self::assertSame('camera', EventSymbolUtility::normalizeIcon('image:private/images/event-symbols/../../secret.svg'));
        self::assertSame('fa fa-camera', EventSymbolUtility::normalizeIcon('fa-solid'));
        self::assertSame('fa fa-camera', EventSymbolUtility::normalizeIcon('fa:camera'));
        self::assertSame('fa-camera', EventSymbolUtility::normalizeIcon('lucide:fa-camera'));
        self::assertSame('iconify:mdi:camera', EventSymbolUtility::normalizeIcon('iconify:fa-camera'));
        self::assertSame('', EventSymbolUtility::sanitizeFontAwesomeClasses('fa-a"><img/src=x/onerror=alert(1)>'));
    }

    public function testSanitizeSvgStripsDangerousMarkupAndBlocksDtd(): void
    {
        self::assertNull(EventSymbolUtility::sanitizeSvg('<!DOCTYPE svg [<!ENTITY xxe "boom">]><svg></svg>'));
        self::assertNull(EventSymbolUtility::sanitizeSvg('<svg xmlns="http://evil.example/not-svg"><path d="M0 0"/></svg>'));

        $dirty = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)" viewBox="0 0 24 24">'
            . '<script>alert(1)</script>'
            . '<foreignObject><body onload="alert(1)"></body></foreignObject>'
            . '<use id="a" href="#a"/>'
            . '<svg><path d="M1 1"/></svg>'
            . '<a href="javascript:alert(1)"><circle cx="12" cy="12" r="10"/></a>'
            . '<path d="M0 0h10v10H0z" onclick="alert(2)" fill="currentColor"/>'
            . '</svg>';
        $clean = EventSymbolUtility::sanitizeSvg($dirty);
        self::assertIsString($clean);
        self::assertStringNotContainsString('<script', $clean);
        self::assertStringNotContainsString('<use', $clean);
        self::assertSame(1, substr_count($clean, '<svg'));
        self::assertStringNotContainsString('onload', $clean);
        self::assertStringNotContainsString('onclick', $clean);
        self::assertStringNotContainsString('foreignObject', $clean);
        self::assertStringNotContainsString('javascript:', $clean);
        self::assertStringContainsString('<path', $clean);
    }

    public function testNormalizeIconsConfigSkipsTogglePairs(): void
    {
        $normalized = EventSymbolUtility::normalizeIconsConfig([
            'home' => 'fa-house',
            'spinner' => 'loader-2',
            'password_toggle' => 'fa-eye fa-eye-slash',
            'slideshow_toggle' => 'fa-play fa-pause',
            'close' => '',
        ], [
            'close' => 'fa fa-times',
        ]);

        self::assertSame('fa fa-house', $normalized['home']);
        self::assertSame('loader-2', $normalized['spinner']);
        self::assertSame('fa-eye fa-eye-slash', $normalized['password_toggle']);
        self::assertSame('fa-play fa-pause', $normalized['slideshow_toggle']);
        self::assertSame('fa fa-times', $normalized['close']);
    }

    public function testRenderHtmlCoversAllProvidersAndSpin(): void
    {
        self::assertSame('', EventSymbolUtility::renderHtml(''));

        $fa = EventSymbolUtility::renderHtml('fa fa-cog', 'w-5', true);
        self::assertStringContainsString('<i class="fa fa-cog fa-spin w-5" aria-hidden="true"></i>', $fa);

        $iconify = EventSymbolUtility::renderHtml('iconify:mdi:camera', 'center', true);
        self::assertStringContainsString('<iconify-icon class="ui-symbol-icon ui-symbol-iconify center ui-symbol-spin" icon="mdi:camera"', $iconify);

        $cachedIconify = EventSymbolUtility::renderHtml('iconify:reicon:sparkle-filled', 'center', true);
        self::assertStringStartsWith('<svg ', $cachedIconify);
        self::assertStringContainsString('ui-symbol-spin', $cachedIconify);
        self::assertStringContainsString('currentColor', $cachedIconify);
        $collected = EventSymbolUtility::collectCachedIconifySvgs([
            'event' => ['symbol' => 'iconify:reicon:sparkle-filled'],
            'icons' => ['ai' => 'iconify:reicon:sparkle-filled', 'slideshow_toggle' => 'fa-play fa-pause'],
        ]);
        self::assertArrayHasKey('iconify:reicon:sparkle-filled', $collected);
        self::assertStringStartsWith('<svg ', $collected['iconify:reicon:sparkle-filled']);

        $withDollar = EventSymbolUtility::getCachedIconifySvg('reicon:sparkle-filled', 'ui-symbol-icon $0');
        self::assertIsString($withDollar);
        self::assertStringContainsString('class="ui-symbol-icon $0"', $withDollar);

        $lucide = EventSymbolUtility::renderHtml('loader-2', '', true);
        self::assertStringContainsString('data-lucide="loader-2"', $lucide);
        self::assertStringContainsString('ui-symbol-spin', $lucide);

        $image = EventSymbolUtility::renderHtml('image:private/images/event-symbols/logo.svg', 'ml-2');
        self::assertStringContainsString('<img class="ui-symbol-icon ui-symbol-image ml-2"', $image);
        self::assertStringContainsString('private/images/event-symbols/logo.svg', $image);

        $xss = EventSymbolUtility::renderHtml('"><script>alert(1)</script>');
        self::assertStringNotContainsString('<script>', $xss);
    }

    public function testGetCachedIconifySvgPreservesChildDimensionsAndClasses(): void
    {
        $cacheDir = dirname(__DIR__, 3) . '/private/cache/event-icons/iconify';
        $testFile = $cacheDir . '/test-review--rect-check.svg';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        file_put_contents(
            $testFile,
            '<svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" class="inner-shape" fill="currentColor"/></svg>'
        );

        try {
            $rendered = EventSymbolUtility::getCachedIconifySvg('test-review:rect-check', 'ui-symbol-icon ui-symbol-iconify');
            self::assertIsString($rendered);
            self::assertStringContainsString('<svg class="ui-symbol-icon ui-symbol-iconify" width="1em" height="1em" aria-hidden="true"', $rendered);
            self::assertStringContainsString('width="18"', $rendered);
            self::assertStringContainsString('height="14"', $rendered);
            self::assertStringContainsString('class="inner-shape"', $rendered);
        } finally {
            @unlink($testFile);
        }
    }

    public function testGetCachedIconifySvgScopesDuplicateIds(): void
    {
        $cacheDir = dirname(__DIR__, 3) . '/private/cache/event-icons/iconify';
        $testFile = $cacheDir . '/test-review--id-scope.svg';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        file_put_contents(
            $testFile,
            '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><defs><mask id="mask0"><rect width="24" height="24" fill="white"/></mask></defs><rect width="24" height="24" mask="url(#mask0)"/></svg>'
        );

        try {
            $first = EventSymbolUtility::getCachedIconifySvg('test-review:id-scope');
            $second = EventSymbolUtility::getCachedIconifySvg('test-review:id-scope');
            self::assertIsString($first);
            self::assertIsString($second);
            self::assertNotSame($first, $second);
            $m1 = [];
            $m2 = [];
            self::assertSame(1, preg_match('/id="(uisvg-\d+-mask0)"/', $first, $m1));
            self::assertSame(1, preg_match('/id="(uisvg-\d+-mask0)"/', $second, $m2));
            $id1 = $m1[1] ?? '';
            $id2 = $m2[1] ?? '';
            self::assertNotSame('', $id1);
            self::assertNotSame('', $id2);
            self::assertNotSame($id1, $id2);
            self::assertStringContainsString('mask="url(#' . $id1 . ')"', $first);
            self::assertStringContainsString('mask="url(#' . $id2 . ')"', $second);
        } finally {
            @unlink($testFile);
        }
    }

    public function testRenderSharedIconPickerAssetsHasLocalizedCloseAndLiveStatus(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnCallback(static fn (string $key): string => $key === 'close' ? 'Schliessen' : $key);
        $GLOBALS[LanguageService::class] = $language;

        try {
            $html = AdminInput::renderSharedIconPickerAssets();
            self::assertStringContainsString('aria-label="Schliessen"', $html);
            self::assertStringContainsString('role="status" aria-live="polite"', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testRenderLucideIconUsesSharedModalWithoutCatalogPayload(): void
    {
        $previous = $GLOBALS[LanguageService::class] ?? null;
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnArgument(0);
        $GLOBALS[LanguageService::class] = $language;

        try {
            $html = AdminInput::renderLucideIcon([
                'type' => 'lucide-icon',
                'name' => 'icons[spinner]',
                'value' => 'loader-2',
                'placeholder' => 'fa fa-cog fa-spin',
                'data-icon-spin' => 'true',
            ], 'icons_spinner');

            self::assertStringNotContainsString('adminIconSelection-catalog', $html);
            self::assertStringNotContainsString('adminSharedIconPickerModal', $html);
            self::assertStringContainsString('data-default-icon="fa fa-cog fa-spin"', $html);
            self::assertStringContainsString('data-icon-spin="1"', $html);
            self::assertStringContainsString('ui-symbol-spin', $html);
        } finally {
            if ($previous === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $previous;
            }
        }
    }

    public function testGetLegacyIconListIncludesBundledFontAwesomeIcons(): void
    {
        $icons = EventSymbolUtility::getLegacyIconList();
        $values = array_column($icons, 'value');

        self::assertGreaterThan(1000, count($icons));
        self::assertSame(count($values), count(array_unique($values)));
        self::assertNotContains('fa fa-heart-o', $values);
        self::assertNotContains('fa fa-light fa-champagne-glasses', $values);
        self::assertContains('fa fa-solid fa-sun', $values);
        self::assertContains('fa fa-solid fa-house', $values);
        self::assertContains('fa fa-brands fa-telegram', $values);
        self::assertContains('fa fa-solid fa-wand-magic-sparkles', $values);
    }
}
