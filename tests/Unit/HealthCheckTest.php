<?php

namespace Photobooth\Tests\Unit;

use Photobooth\HealthCheck;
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
}
