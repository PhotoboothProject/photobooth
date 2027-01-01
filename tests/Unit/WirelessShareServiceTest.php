<?php

namespace Photobooth\Tests\Unit;

use InvalidArgumentException;
use Photobooth\Configuration\Section\WirelessShareConfiguration;
use Photobooth\Service\WirelessShareService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Processor;

final class WirelessShareServiceTest extends TestCase
{
    public function testDefaultConfiguration(): void
    {
        $processor = new Processor();
        $tree = new TreeBuilder('photobooth');
        $root = $tree->getRootNode();
        $root->children()->append(WirelessShareConfiguration::getNode());

        $processed = $processor->process($tree->buildTree(), []);
        $ws = $processed['wireless_share'] ?? null;
        $this->assertIsArray($ws);

        $this->assertFalse($ws['enabled']);
        $this->assertTrue($ws['from_result']);
        $this->assertTrue($ws['from_gallery']);
        $this->assertTrue($ws['quickshare_enabled']);
        $this->assertTrue($ws['airdrop_enabled']);
        $this->assertTrue($ws['show_guide_video']);
        $this->assertTrue($ws['prefer_ble']);
        $this->assertSame('Photobooth', $ws['device_name']);
        $this->assertSame('', $ws['button_label']);
        $this->assertSame('http://127.0.0.1:8788', $ws['daemon_url']);
        $this->assertSame('private/videos/wireless-share/quickshare.mp4', $ws['quickshare_video']);
        $this->assertSame('private/videos/wireless-share/airdrop.mp4', $ws['airdrop_video']);
        $this->assertSame('off', $ws['ble_compress']);
        $this->assertCount(26, $ws);
    }

    public function testGetDaemonBaseUrl(): void
    {
        $this->assertSame(
            'http://127.0.0.1:8788',
            WirelessShareService::getDaemonBaseUrl([])
        );
        $this->assertSame(
            'http://127.0.0.1:9000',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'http://127.0.0.1:9000/'])
        );
        $this->assertSame(
            'https://[::1]:8788/api',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'https://[::1]:8788/api/'])
        );
        $this->assertSame(
            'http://127.0.0.1:8788',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'file:///etc/passwd'])
        );
        $this->assertSame(
            'http://127.0.0.1:8788',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'http://169.254.169.254/latest/meta-data/'])
        );
        $this->assertSame(
            'http://127.0.0.1:8788',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'http://127.0.0.1:0'])
        );
        $this->assertSame(
            'http://127.0.0.1:8788',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'http://127.0.0.1:70000'])
        );
        $this->assertSame(
            'http://localhost:8788',
            WirelessShareService::getDaemonBaseUrl(['daemon_url' => 'http://user:pass@localhost:8788?foo=bar#baz'])
        );
    }

    public function testSanitizeFilename(): void
    {
        $this->assertSame('20261208_141059.jpg', WirelessShareService::sanitizeFilename('20261208_141059.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename(''));
        $this->assertNull(WirelessShareService::sanitizeFilename('.'));
        $this->assertNull(WirelessShareService::sanitizeFilename('..'));
        $this->assertNull(WirelessShareService::sanitizeFilename('../secret.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename('sub/20261208.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename('sub\\20261208.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename("photo.jpg\0.png"));
        $this->assertNull(WirelessShareService::sanitizeFilename('bad name.jpg'));
    }

    public function testCheckAccess(): void
    {
        $this->assertNotNull(WirelessShareService::checkAccess('state', []));
        $this->assertNotNull(WirelessShareService::checkAccess('state', ['enabled' => false]));
        $this->assertNull(WirelessShareService::checkAccess('state', ['enabled' => true]));
        $this->assertNotNull(
            WirelessShareService::checkAccess('discovery_start', ['enabled' => true, 'quickshare_enabled' => false])
        );
        $this->assertNotNull(
            WirelessShareService::checkAccess('send', ['enabled' => true, 'quickshare_enabled' => false])
        );
        $this->assertNotNull(
            WirelessShareService::checkAccess('airdrop_scan', ['enabled' => true, 'airdrop_enabled' => false])
        );
        $this->assertNotNull(
            WirelessShareService::checkAccess('airdrop_send', ['enabled' => true, 'airdrop_enabled' => false])
        );
        $this->assertNotNull(
            WirelessShareService::checkAccess('state', ['enabled' => true, 'quickshare_enabled' => false, 'airdrop_enabled' => false])
        );
        $this->assertNull(
            WirelessShareService::checkAccess('airdrop_send', ['enabled' => true, 'airdrop_enabled' => true])
        );
    }

    public function testSanitizeDeviceName(): void
    {
        $this->assertSame('Photobooth', WirelessShareService::sanitizeDeviceName("  \n\t "));
        $this->assertSame('Booth 1', WirelessShareService::sanitizeDeviceName("Booth\x00 1\n"));
    }

    public function testBleCompressBeforeNormalization(): void
    {
        $processor = new Processor();
        $tree = new TreeBuilder('photobooth');
        $tree->getRootNode()->children()->append(WirelessShareConfiguration::getNode());
        $built = $tree->buildTree();

        $this->assertSame('always', $processor->process($built, [['wireless_share' => ['ble_compress' => true]]])['wireless_share']['ble_compress']);
        $this->assertSame('off', $processor->process($built, [['wireless_share' => ['ble_compress' => false]]])['wireless_share']['ble_compress']);
    }

    public function testPreparePayload(): void
    {
        $wsConfig = [
            'device_name' => "  Event Booth\n ",
            'prefer_ble' => false,
            'ble_compress' => 'off',
        ];

        $discPayload = WirelessShareService::preparePayload('discovery_start', [], $wsConfig, ['force' => '1']);
        $this->assertTrue($discPayload['force']);
        $this->assertSame('Event Booth', $discPayload['device_name']);

        $discBodyForce = WirelessShareService::preparePayload('discovery_start', ['force' => true, 'evil' => 'x'], $wsConfig);
        $this->assertTrue($discBodyForce['force']);
        $this->assertArrayNotHasKey('evil', $discBodyForce);

        $spoofed = WirelessShareService::preparePayload(
            'send',
            ['file' => 'photo_1.jpg', 'use_ble_cache' => true, 'ble_fallback' => true, 'source_path' => '/etc/passwd', 'extra' => 1],
            $wsConfig
        );
        $this->assertSame('photo_1.jpg', $spoofed['file']);
        $this->assertArrayNotHasKey('use_ble_cache', $spoofed);
        $this->assertArrayNotHasKey('ble_fallback', $spoofed);
        $this->assertArrayNotHasKey('source_path', $spoofed);
        $this->assertArrayNotHasKey('extra', $spoofed);

        $adPayload = WirelessShareService::preparePayload(
            'airdrop_send',
            ['file' => 'photo_1.jpg', 'to' => 'iphone-1'],
            $wsConfig
        );
        $this->assertSame('photo_1.jpg', $adPayload['file']);
        $this->assertSame('Event Booth', $adPayload['device_name']);
        $this->assertFalse($adPayload['prefer_ble']);

        $this->expectException(InvalidArgumentException::class);
        WirelessShareService::preparePayload('send', ['file' => '../evil.jpg'], $wsConfig);
    }

    public function testProxyRequestDoesNotLeakDaemonUrlOnFailure(): void
    {
        $result = WirelessShareService::proxyRequest('health', [], ['daemon_url' => 'http://127.0.0.1:1']);
        $this->assertSame(503, $result['status']);
        $this->assertStringNotContainsString('127.0.0.1', $result['body']);
        $this->assertStringNotContainsString('http://', $result['body']);
    }

    public function testCompressImageForBleSkipsSmallFilesAndShrinksLargeOnes(): void
    {
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ws-test-' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0755, true);
        $smallSrc = $tmpDir . DIRECTORY_SEPARATOR . 'small.jpg';
        $smallDst = $tmpDir . DIRECTORY_SEPARATOR . 'small_out.jpg';
        file_put_contents($smallSrc, 'small-data');
        $this->assertFalse(WirelessShareService::compressImageForBle($smallSrc, $smallDst, 1024));
        $this->assertFileDoesNotExist($smallDst);

        $corruptSrc = $tmpDir . DIRECTORY_SEPARATOR . 'corrupt.jpg';
        $corruptDst = $tmpDir . DIRECTORY_SEPARATOR . 'corrupt_out.jpg';
        file_put_contents($corruptSrc, str_repeat('not-an-image', 200));
        $this->assertFalse(WirelessShareService::compressImageForBle($corruptSrc, $corruptDst, 100));
        $this->assertFileDoesNotExist($corruptDst);

        $gifSrc = $tmpDir . DIRECTORY_SEPARATOR . 'anim.gif';
        $gifDst = $tmpDir . DIRECTORY_SEPARATOR . 'anim_out.jpg';
        file_put_contents($gifSrc, "GIF89a\x01\x00\x01\x00" . str_repeat("\x00", 200));
        $this->assertFalse(WirelessShareService::compressImageForBle($gifSrc, $gifDst, 100));
        $this->assertFileDoesNotExist($gifDst);

        if (function_exists('imagecreatetruecolor')) {
            $largeSrc = $tmpDir . DIRECTORY_SEPARATOR . 'large.png';
            $largeDst = $tmpDir . DIRECTORY_SEPARATOR . 'large_out.jpg';
            $im = imagecreatetruecolor(800, 600);
            if ($im !== false) {
                for ($y = 0; $y < 600; $y += 4) {
                    for ($x = 0; $x < 800; $x += 4) {
                        $col = imagecolorallocate($im, ($x * 7) % 256, ($y * 11) % 256, (($x + $y) * 5) % 256);
                        if ($col !== false) {
                            imagefilledrectangle($im, $x, $y, $x + 3, $y + 3, $col);
                        }
                    }
                }
                imagepng($im, $largeSrc, 0);
                unset($im);
                $ok = WirelessShareService::compressImageForBle($largeSrc, $largeDst, 120000);
                $this->assertTrue($ok);
                $this->assertFileExists($largeDst);
                $this->assertLessThanOrEqual(120000, (int) filesize($largeDst));
            }
        }

        array_map('unlink', glob($tmpDir . DIRECTORY_SEPARATOR . '*') ?: []);
        if (is_file($tmpDir . DIRECTORY_SEPARATOR . '.compress.lock')) {
            @unlink($tmpDir . DIRECTORY_SEPARATOR . '.compress.lock');
        }
        rmdir($tmpDir);
    }
}
