<?php

namespace Photobooth\Tests\Unit;

use Photobooth\Utility\QrCodeUtility;
use PHPUnit\Framework\TestCase;

final class QrCodeUtilityTest extends TestCase
{
    public function testBuildWifiPayloadOpenNetwork(): void
    {
        $this->assertSame('WIFI:T:nopass;S:Fotobox;;', QrCodeUtility::buildWifiPayload('Fotobox'));
    }

    public function testBuildWifiPayloadEscapesSpecialChars(): void
    {
        $this->assertSame(
            'WIFI:T:WPA;S:My\\;Box\\:1;P:a\\,b\\"c\\\\d;;',
            QrCodeUtility::buildWifiPayload('My;Box:1', 'a,b"c\\d')
        );
    }
}
