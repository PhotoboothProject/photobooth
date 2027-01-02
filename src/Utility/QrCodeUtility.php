<?php

namespace Photobooth\Utility;

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Label\Margin\Margin;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\Result\ResultInterface;

class QrCodeUtility
{
    public static function buildWifiPayload(string $ssid, string $password = ''): string
    {
        if (strpbrk($ssid . $password, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('WiFi SSID and password must not contain control characters.');
        }

        $escape = static fn (string $v): string => str_replace(
            ['\\', ';', ',', '"', ':'],
            ['\\\\', '\\;', '\\,', '\\"', '\\:'],
            $v
        );
        $escapedSsid = $escape($ssid);
        if ($password === '') {
            return 'WIFI:T:nopass;S:' . $escapedSsid . ';;';
        }

        return 'WIFI:T:WPA;S:' . $escapedSsid . ';P:' . $escape($password) . ';;';
    }

    public static function create(string $text, string $labelText = '', int $size = 300, int $margin = 15): ResultInterface
    {
        $builder = new Builder(
            writer: new PngWriter(),
            writerOptions: [],
            validateResult: false,
            data: $text,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size - (2 * $margin),
            margin: $margin,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            labelText: $labelText,
            labelMargin: new Margin(0, $margin, $margin, $margin)
        );

        $result = $builder->build();

        return $result;
    }
}
