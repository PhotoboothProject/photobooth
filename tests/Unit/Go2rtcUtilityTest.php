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
            'put' => 'http://192.168.178.34:1984/api/preload?src=photobooth&video&persist=false',
            'delete' => 'http://192.168.178.34:1984/api/preload?src=photobooth&persist=false',
        ], $mjpeg);

        $wrapped = Go2rtcUtility::parsePreloadUrls('url("http://192.168.178.34:1984/api/stream.mjpeg?src=photobooth")');
        self::assertSame($mjpeg, $wrapped);

        $wrappedUpper = Go2rtcUtility::parsePreloadUrls("URL('http://192.168.178.34:1984/api/stream.mjpeg?src=photobooth')");
        self::assertSame($mjpeg, $wrappedUpper);

        $withAuth = Go2rtcUtility::parsePreloadUrls('http://user:secret@192.168.178.34:1984/api/stream.mjpeg?src=photobooth');
        self::assertSame($mjpeg, $withAuth);

        $basePath = Go2rtcUtility::parsePreloadUrls('https://proxy.local/go2rtc/api/stream.mjpeg?src=first&src=second');
        self::assertSame([
            'api' => 'https://proxy.local/go2rtc/api',
            'put' => 'https://proxy.local/go2rtc/api/preload?src=first&video&persist=false',
            'delete' => 'https://proxy.local/go2rtc/api/preload?src=first&persist=false',
        ], $basePath);

        $frame = Go2rtcUtility::parsePreloadUrls('https://cam.local:8443/api/frame.jpeg?src=my+cam&foo=bar');
        self::assertSame([
            'api' => 'https://cam.local:8443/api',
            'put' => 'https://cam.local:8443/api/preload?src=my%20cam&video&persist=false',
            'delete' => 'https://cam.local:8443/api/preload?src=my%20cam&persist=false',
        ], $frame);

        $ipv6 = Go2rtcUtility::parsePreloadUrls('http://[::1]:1984/api/stream.mjpeg?src=booth');
        self::assertSame([
            'api' => 'http://[::1]:1984/api',
            'put' => 'http://[::1]:1984/api/preload?src=booth&video&persist=false',
            'delete' => 'http://[::1]:1984/api/preload?src=booth&persist=false',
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

    public function testScheduleAndCancelReturnFalseWhenDisabledOrInvalid(): void
    {
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:1984/api/stream.mjpeg?src=photobooth', 0));
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:1984/api/stream.mjpeg?src=photobooth', -10));
        self::assertFalse(Go2rtcUtility::schedulePreload('http://localhost:8081/not-go2rtc', 180));
    }
}
