<?php

namespace Photobooth\Tests\Unit\Template;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

final class GalleryPrintCountTest extends TestCase
{
    public function testCountIsBelowTheGalleryControlsWhenPrintingIsLimited(): void
    {
        $gallery = $this->render(true, 10);

        self::assertSame(1.0, $gallery->evaluate(
            'count(//button[@data-command="gallery__close"]/following-sibling::span[@role="status"])'
        ));
    }

    public function testCountIsHiddenWithoutGalleryPrintingOrWithoutALimit(): void
    {
        self::assertSame(0.0, $this->render(false, 10)->evaluate('count(//span[@role="status"])'));
        self::assertSame(0.0, $this->render(true, 0)->evaluate('count(//span[@role="status"])'));
    }

    private function render(bool $printFromGallery, int $printLimit): DOMXPath
    {
        $config = [
            'print' => ['from_gallery' => $printFromGallery, 'limit' => $printLimit],
            'icons' => ['close' => 'fa fa-times', 'refresh' => 'fa fa-refresh'],
        ];

        ob_start();
        try {
            include dirname(__DIR__, 3) . '/template/components/gallery.php';
            $document = new DOMDocument();
            $document->loadHTML('<meta charset="UTF-8">' . ob_get_contents(), LIBXML_NOERROR);

            return new DOMXPath($document);
        } finally {
            ob_end_clean();
        }
    }
}
