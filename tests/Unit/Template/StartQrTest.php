<?php

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Configuration\PhotoboothConfiguration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class StartQrTest extends TestCase
{
    public function testMissingDisabledAndBlankConfigurationHideTheCard(): void
    {
        self::assertSame('', $this->render([]));
        self::assertSame('', $this->render(['qr_url' => 'https://example.com/gallery']));
        self::assertSame('', $this->render(['qr_visible' => true, 'qr_url' => '  ']));
    }

    public function testCardEscapesUrlAndCaptionAndUsesConfiguredCorner(): void
    {
        $html = $this->render([
            'qr_visible' => true,
            'qr_url' => ' https://example.com/gallery?a=1&b=2 ',
            'qr_text' => '<Fotos> & "Gäste"',
            'qr_position' => 'bottom_left',
        ]);

        self::assertStringContainsString('class="start-qr start-qr--bottom_left"', $html);
        self::assertStringContainsString('src="data:image/png;base64,', $html);
        self::assertStringContainsString('alt="https://example.com/gallery?a=1&amp;b=2"', $html);
        self::assertStringContainsString('&lt;Fotos&gt; &amp; &quot;Gäste&quot;', $html);
    }

    public function testCaptionCanBeOmitted(): void
    {
        $html = $this->render(['qr_visible' => true, 'qr_url' => 'https://example.com/gallery']);

        self::assertStringContainsString('start-qr--top_right', $html);
        self::assertStringNotContainsString('start-qr__text', $html);
    }

    private function render(array $startScreen): string
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['start_screen' => $startScreen]]);
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/template/components/start.qr.php';
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
