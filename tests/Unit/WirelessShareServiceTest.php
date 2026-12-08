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
        $this->assertCount(25, $ws);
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
    }

    public function testSanitizeFilename(): void
    {
        $this->assertSame('20261208_141059.jpg', WirelessShareService::sanitizeFilename('20261208_141059.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename(''));
        $this->assertNull(WirelessShareService::sanitizeFilename('../secret.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename('sub/20261208.jpg'));
        $this->assertNull(WirelessShareService::sanitizeFilename('bad name.jpg'));
    }

    public function testCheckAccess(): void
    {
        $this->assertNotNull(WirelessShareService::checkAccess('state', ['enabled' => false]));
        $this->assertNull(WirelessShareService::checkAccess('state', ['enabled' => true]));
        $this->assertNotNull(
            WirelessShareService::checkAccess('discovery_start', ['enabled' => true, 'quickshare_enabled' => false])
        );
        $this->assertNotNull(
            WirelessShareService::checkAccess('airdrop_scan', ['enabled' => true, 'airdrop_enabled' => false])
        );
        $this->assertNull(
            WirelessShareService::checkAccess('airdrop_send', ['enabled' => true, 'airdrop_enabled' => true])
        );
    }

    public function testPreparePayload(): void
    {
        $wsConfig = [
            'device_name' => "  Event Booth\n ",
            'prefer_ble' => false,
        ];

        $discPayload = WirelessShareService::preparePayload('discovery_start', [], $wsConfig, ['force' => '1']);
        $this->assertTrue($discPayload['force']);
        $this->assertSame('Event Booth', $discPayload['device_name']);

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
}
