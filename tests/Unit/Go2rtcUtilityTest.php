<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit;

use Photobooth\Utility\Go2rtcUtility;
use PHPUnit\Framework\TestCase;

final class Go2rtcUtilityTest extends TestCase
{
    public function testParsePreloadUrlsForValidGo2rtcStreams(): void
    {
        $mjpeg = Go2rtcUtility::parsePreloadUrls('http://192.168.178.34:1984/api/stream.mjpeg?src=photobooth');
        self::assertSame([
            'api' => 'http://192.168.178.34:1984/api',
            'put' => 'http://192.168.178.34:1984/api/preload?src=photobooth&video',
            'delete' => 'http://192.168.178.34:1984/api/preload?src=photobooth',
        ], $mjpeg);

        $frame = Go2rtcUtility::parsePreloadUrls('https://cam.local:8443/api/frame.jpeg?src=my+cam&foo=bar');
        self::assertSame([
            'api' => 'https://cam.local:8443/api',
            'put' => 'https://cam.local:8443/api/preload?src=my%20cam&video',
            'delete' => 'https://cam.local:8443/api/preload?src=my%20cam',
        ], $frame);

        $ipv6 = Go2rtcUtility::parsePreloadUrls('http://[::1]:1984/api/stream.mjpeg?src=booth');
        self::assertSame([
            'api' => 'http://[::1]:1984/api',
            'put' => 'http://[::1]:1984/api/preload?src=booth&video',
            'delete' => 'http://[::1]:1984/api/preload?src=booth',
        ], $ipv6);
    }

    public function testParsePreloadUrlsRejectsInvalidUrls(): void
    {
        self::assertNull(Go2rtcUtility::parsePreloadUrls(''));
        self::assertNull(Go2rtcUtility::parsePreloadUrls('http://localhost:8081/stream'));
        self::assertNull(Go2rtcUtility::parsePreloadUrls('http://localhost:1984/api/stream.mjpeg'));
        self::assertNull(Go2rtcUtility::parsePreloadUrls('http://localhost:1984/api/stream.mjpeg?src=   '));
        self::assertNull(Go2rtcUtility::parsePreloadUrls('file:///etc/passwd?/api/stream.mjpeg?src=x'));
        self::assertNull(Go2rtcUtility::parsePreloadUrls("http://localhost:1984/api/stream.mjpeg?src=a\nb"));
    }

    public function testSchedulePreloadReturnsFalseWhenDisabledOrInvalid(): void
    {
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:1984/api/stream.mjpeg?src=photobooth', 0));
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:1984/api/stream.mjpeg?src=photobooth', -10));
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:8081/not-go2rtc', 180));
    }
}
