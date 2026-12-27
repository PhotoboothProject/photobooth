<?php

namespace Photobooth;

use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

/**
 * Class HealthCheck
 *
 * Performs a health check on the PHP environment.
 */
class HealthCheck
{
    public const MINIMUM_PHP_VERSION = '8.4.1';
    public const MIN_AFFECTED_GO2RTC_VERSION = '1.9.9';
    public const PATCHED_GO2RTC_REVISIONS = [
        'e850b6a', // reloxx13/go2rtc v1.11.1-photobooth
        '2c5ffa3', // reloxx13/go2rtc v1.11.0-photobooth
    ];
    public const GO2RTC_FAQ_PATH = 'faq/faq/go2rtc-troubleshooting/#error-device-is-busy';
    public const REQUIRED_PHP_EXTENSIONS = [
        'curl',
        'fileinfo',
        'gd',
        'mbstring',
        'xml',
        'zip'
    ];

    public bool $healthStatus = true;

    private ?string $go2rtcVersion = null;
    private LanguageService $languageService;

    public function __construct(?string $go2rtcVersion = null)
    {
        if (version_compare(self::phpVersion(), self::MINIMUM_PHP_VERSION, '<')) {
            $this->healthStatus = false;
        }
        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            if (!extension_loaded($extension)) {
                $this->healthStatus = false;
            }
        }

        $this->go2rtcVersion = func_num_args() === 0 ? self::detectGo2rtcVersion() : $go2rtcVersion;
        $this->languageService = LanguageService::getInstance();
    }

    public static function phpVersion(): string
    {
        return \PHP_VERSION;
    }

    public static function parseGo2rtcVersion(string $output): ?string
    {
        if (preg_match('/(?:go2rtc\s+version|version=)\s*v?(\d+\.\d+\.\d+(?:[-+][A-Za-z0-9._-]+)?)/i', $output, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    public static function isBuggyGo2rtcVersion(string $version): bool
    {
        $normalized = strtolower(trim($version));
        if (str_contains($normalized, '-photobooth')) {
            return false;
        }
        foreach (self::PATCHED_GO2RTC_REVISIONS as $revision) {
            if (preg_match('/\+dev\.' . preg_quote($revision, '/') . '(?:[a-f0-9]*)?(?:$|[^a-f0-9])/i', $normalized) === 1) {
                return false;
            }
        }

        if (preg_match('/^v?(\d+\.\d+\.\d+)/i', $normalized, $matches) !== 1) {
            return false;
        }

        return version_compare($matches[1], self::MIN_AFFECTED_GO2RTC_VERSION, '>=');
    }

    public static function detectGo2rtcVersion(): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\' || !function_exists('shell_exec')) {
            return null;
        }

        foreach (['/usr/local/bin/go2rtc', '/usr/bin/go2rtc'] as $bin) {
            if (!is_file($bin) || !is_executable($bin)) {
                continue;
            }
            $output = (string) shell_exec(escapeshellarg($bin) . ' -version 2>&1');
            $parsed = self::parseGo2rtcVersion($output);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return null;
    }

    public function renderReport(): string
    {
        $content = [];

        $content[] = '<div class="w-full p-5 mx-auto mt-2 rounded-lg ' . ($this->healthStatus ? 'bg-green-500' : 'bg-red-500') . ' text-white text-center">';
        $content[] = '<h3 class="font-bold uppercase underline pb-2">' . $this->languageService->translate('healthStatus') . '</h3>';
        $content[] = '<p>';
        $content[] = $this->languageService->translate('currentPhpVersion') . ' ' . self::phpVersion() . '<br>';
        if (version_compare(self::phpVersion(), self::MINIMUM_PHP_VERSION, '>=')) {
            $content[] = '<i class="fa fa-check mr-2"></i> ' . $this->languageService->translate('phpVersionOk');
        } else {
            $content[] = '<i class="fa fa-times mr-2"></i> ' . $this->languageService->translate('phpVersionError') . '<br>';
            $content[] = $this->languageService->translate('phpVersionWarning');
            $content[] = $this->languageService->translate('phpUpdateRequired');
        }
        $content[] = '</p>';
        foreach (self::REQUIRED_PHP_EXTENSIONS as $extension) {
            $content[] = '<p>';
            $content[] = extension_loaded($extension)
                ? '<i class="fa fa-check mr-2"></i> ' . sprintf($this->languageService->translate('php-extension-enabled'), $extension)
                : '<i class="fa fa-times mr-2"></i> ' . sprintf($this->languageService->translate('php-extension-disabled'), $extension);
            $content[] = '</p>';
        }
        $hasWarning = false;
        if ($this->go2rtcVersion !== null && self::isBuggyGo2rtcVersion($this->go2rtcVersion)) {
            $hasWarning = true;
            $faqUrl = htmlspecialchars(PathUtility::getPublicPath(self::GO2RTC_FAQ_PATH), ENT_QUOTES, 'UTF-8');
            $versionText = htmlspecialchars($this->go2rtcVersion, ENT_QUOTES, 'UTF-8');
            $content[] = '<div class="mt-3 p-3 rounded-lg bg-yellow-300 text-sm text-black">';
            $content[] = '<i class="fa fa-triangle-exclamation mr-2"></i>';
            $content[] = sprintf($this->languageService->translate('healthGo2rtcBuggyWarning'), $versionText) . ' ';
            $content[] = '<a class="underline font-bold" href="' . $faqUrl . '" target="_blank" rel="noopener noreferrer">' . $this->languageService->translate('healthGo2rtcFaqLink') . '</a>';
            $content[] = '</div>';
        }
        $summaryKey = !$this->healthStatus ? 'healthError' : ($hasWarning ? 'healthWarnings' : 'healthGood');
        $content[] = '<p><b>' . $this->languageService->translate($summaryKey) . '</b></p>';
        $content[] = '</div>';

        return implode('', $content);
    }
}
