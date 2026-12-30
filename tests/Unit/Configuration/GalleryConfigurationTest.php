<?php

namespace Photobooth\Tests\Unit\Configuration;

use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class GalleryConfigurationTest extends TestCase
{
    public function testAutoCloseTimeDefaultsToZeroAndNormalizesStrings(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();

        $defaults = $processor->processConfiguration($definition, []);
        self::assertSame(0, $defaults['gallery']['auto_close_time']);

        $fromString = $processor->processConfiguration($definition, [['gallery' => ['auto_close_time' => '15']]]);
        self::assertSame(15, $fromString['gallery']['auto_close_time']);
    }

    public function testAutoCloseTimeRejectsNegativeValues(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();

        $this->expectException(InvalidConfigurationException::class);
        $processor->processConfiguration($definition, [['gallery' => ['auto_close_time' => -1]]]);
    }
}
