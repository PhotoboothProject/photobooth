<?php

namespace Photobooth\Tests\Unit\Configuration;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class TextOnCollageConfigurationTest extends TestCase
{
    public function testTextPositionsKeepTheirLayoutAndOrientation(): void
    {
        $processor = new Processor();
        $definition = new PhotoboothConfiguration();
        $layout = '2x4-1';
        $positions = [];

        foreach (['landscape', 'portrait'] as $orientation) {
            $config = $processor->processConfiguration($definition, [['collage' => [
                'layout' => $layout,
                'orientation' => $orientation,
            ]]]);
            $key = Collage::getTextPositionKey($config['collage']['layout'], $config['collage']['orientation']);
            $positions[$key] = ['locationx' => 0, 'locationy' => $orientation === 'landscape' ? 200 : 300];
        }

        $this->assertCount(2, $positions);
        $positions['portrait:2x4-1'] += [
            'line1' => 'Lina’s Foto & Collage',
            'line2' => '',
            'line3' => '0',
            'font_size' => 80,
            'linespace' => 0,
            'rotation' => -45,
        ];
        $config = $processor->processConfiguration($definition, [['textoncollage' => ['layout_text_positions' => $positions]]]);
        $this->assertSame($positions, $config['textoncollage']['layout_text_positions']);
    }
}
