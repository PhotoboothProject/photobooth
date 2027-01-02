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

    public function testBuildWifiPayloadTreatsZeroAndWhitespaceAsPasswords(): void
    {
        $this->assertSame('WIFI:T:WPA;S:Fotobox;P:0;;', QrCodeUtility::buildWifiPayload('Fotobox', '0'));
        $this->assertSame('WIFI:T:WPA;S:Fotobox;P:   ;;', QrCodeUtility::buildWifiPayload('Fotobox', '   '));
    }

    public function testBuildWifiPayloadRejectsControlCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QrCodeUtility::buildWifiPayload("Fotobox\r\n", 'secret');
    }

    public function testBuildWifiPayloadRejectsNullByteInPassword(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QrCodeUtility::buildWifiPayload('Fotobox', "sec\0ret");
    }
}
