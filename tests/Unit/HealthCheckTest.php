<?php

namespace Photobooth\Tests\Unit;

use Photobooth\HealthCheck;
use Photobooth\Service\LanguageService;
use PHPUnit\Framework\TestCase;

final class HealthCheckTest extends TestCase
{
    public function testRequirementsMatchComposerJson(): void
    {
        $composerPath = dirname(__DIR__, 2) . '/composer.json';
        $composerRaw = file_get_contents($composerPath);
        self::assertNotFalse($composerRaw);

        $composer = json_decode($composerRaw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);

        $phpConstraint = $composer['require']['php'] ?? '';
        self::assertIsString($phpConstraint);
        self::assertSame('^' . HealthCheck::MINIMUM_PHP_VERSION, $phpConstraint);

        $composerExtensions = [];
        foreach (array_keys($composer['require']) as $package) {
            if (is_string($package) && str_starts_with($package, 'ext-')) {
                $composerExtensions[] = substr($package, 4);
            }
        }
        sort($composerExtensions);

        $healthExtensions = HealthCheck::REQUIRED_PHP_EXTENSIONS;
        sort($healthExtensions);

        self::assertSame($composerExtensions, $healthExtensions);
    }

    public function testGo2rtcVersionParsingAndBugDetection(): void
    {
        self::assertSame('1.9.8', HealthCheck::parseGo2rtcVersion('go2rtc version 1.9.8 linux/arm64'));
        self::assertSame('1.11.4-photobooth', HealthCheck::parseGo2rtcVersion('go2rtc version 1.11.4-photobooth linux/arm64'));
        self::assertSame('1.11.0+dev.e850b6a', HealthCheck::parseGo2rtcVersion('go2rtc version 1.11.0+dev.e850b6a linux/arm64'));
        self::assertSame('1.9.10', HealthCheck::parseGo2rtcVersion('version=1.9.10 revision=abc'));
        self::assertNull(HealthCheck::parseGo2rtcVersion('unknown output'));

        self::assertFalse(HealthCheck::isBuggyGo2rtcVersion('1.9.8'));
        self::assertTrue(HealthCheck::isBuggyGo2rtcVersion('1.9.9'));
        self::assertTrue(HealthCheck::isBuggyGo2rtcVersion('1.10.0'));
        self::assertTrue(HealthCheck::isBuggyGo2rtcVersion('1.11.1'));
        self::assertFalse(HealthCheck::isBuggyGo2rtcVersion('1.11.4-photobooth'));
        self::assertFalse(HealthCheck::isBuggyGo2rtcVersion('1.12.0-photobooth'));
        self::assertTrue(HealthCheck::isBuggyGo2rtcVersion('1.11.0+dev.e850b6a'));
    }

    public function testRenderReportShowsDetectedVersionAndWarnsOnlyForBuggyGo2rtc(): void
    {
        $language = LanguageService::getInstance();
        $versionLabel = $language->translate('healthGo2rtcVersion');
        $healthySummary = $language->translate('healthGood');
        self::assertStringNotContainsString($versionLabel, (new HealthCheck(null))->renderReport());

        $clean = (new HealthCheck('1.11.4-photobooth'))->renderReport();
        self::assertStringContainsString($versionLabel . ' 1.11.4-photobooth', $clean);
        self::assertStringNotContainsString('go2rtc-troubleshooting', $clean);
        self::assertStringContainsString($healthySummary, $clean);

        $buggyCheck = new HealthCheck('1.9.9');
        $buggyReport = $buggyCheck->renderReport();
        self::assertTrue($buggyCheck->healthStatus);
        self::assertStringContainsString($versionLabel . ' 1.9.9', $buggyReport);
        self::assertStringContainsString('faq/faq/go2rtc-troubleshooting/#error-device-is-busy', $buggyReport);
        self::assertStringNotContainsString($healthySummary, $buggyReport);
        self::assertStringContainsString($language->translate('healthWarnings'), $buggyReport);
    }
}
