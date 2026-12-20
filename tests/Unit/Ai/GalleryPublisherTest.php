<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\GalleryPublisher;
use PHPUnit\Framework\TestCase;

final class GalleryPublisherTest extends TestCase
{
    public function testComputeTextScaleAccountsForRotation(): void
    {
        self::assertSame(0.5, GalleryPublisher::computeTextScale(1000, 2000, 1500, 0));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(1000, 2000, 1500, 180));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, 90));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, 270));
        self::assertSame(0.5, GalleryPublisher::computeTextScale(750, 2000, 1500, -90));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(1000, 0, 1500, 0));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(1000, 2000, 0, 90));
        self::assertSame(1.0, GalleryPublisher::computeTextScale(0, 2000, 1500, 0));
    }
}
