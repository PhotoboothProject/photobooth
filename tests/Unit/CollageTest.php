<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Collage;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class CollageTest extends TestCase
{
    public function testEditorOwnershipFollowsTheLayoutFileActuallyUsed(): void
    {
        $previousRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-layouts-' . bin2hex(random_bytes(6));
        mkdir($root . '/private/collage/layouts/portrait', 0700, true);
        mkdir($root . '/private/collage/layouts/landscape', 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $this->assertTrue(Collage::usesEditorLayout('collage.json', 'landscape'));
            file_put_contents($root . '/private/collage.json', '{"layout":[[0,0,100,100]]}');
            file_put_contents($root . '/private/collage/layouts/landscape/collage.json', 'invalid');
            file_put_contents($root . '/private/collage/layouts/portrait/collage.json', '{"layout":[[0,0,100,100]]}');

            $this->assertTrue(Collage::usesEditorLayout('collage.json', 'landscape'));
            $this->assertTrue(Collage::usesEditorLayout('collage', 'landscape'));
            $this->assertFalse(Collage::usesEditorLayout('collage.json', 'portrait'));
            $this->assertFalse(Collage::usesEditorLayout('other-layout', 'landscape'));
        } finally {
            Collage::reset();
            PathUtility::$rootPathCache = $previousRoot;
            (new Filesystem())->remove($root);
        }
    }
}
