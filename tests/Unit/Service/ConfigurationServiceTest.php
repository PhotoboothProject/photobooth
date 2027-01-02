<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class ConfigurationServiceTest extends TestCase
{
    public function testCustomCssCanBeSavedAndCleared(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            file_put_contents($file, "<?php return ['ui' => ['scale' => 125]];");
            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertSame('', $config['ui']['custom_css']);

            $css = <<<'CSS'
                body::after {
                    content: 'Grüße \2605 & "</style>"';
                }
                CSS;
            $config['ui']['custom_css'] = str_replace("\n", "\r\n", $css);
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));

            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertSame($css, $config['ui']['custom_css']);
            $config['ui']['custom_css'] = '';
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));
            self::assertSame('', (new ConfigurationService())->getConfiguration()['ui']['custom_css']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testStaleFormCannotOverwriteAChangeWithTheSameTimestamp(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $timestamp = 1700000000;
            file_put_contents($file, "<?php return ['textonpicture' => ['rotation' => 15]];");
            touch($file, $timestamp);
            $opened = new ConfigurationService();
            $draft = $opened->getProcessedConfiguration();
            $draft['textonpicture']['rotation'] = 30;

            $changed = "<?php return ['textonpicture' => ['rotation' => 45]];";
            file_put_contents($file, $changed);
            touch($file, $timestamp);

            $this->assertFalse($opened->update($draft, $opened->getConfigurationRevision()));
            $this->assertSame($changed, file_get_contents($file));

            $reloaded = new ConfigurationService();
            $revision = $reloaded->updateWithRevision($draft, $reloaded->getConfigurationRevision());
            $saved = new ConfigurationService();
            $this->assertSame($saved->getConfigurationRevision(), $revision);
            $this->assertSame(30, $saved->getConfiguration()['textonpicture']['rotation']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testAdminPanelCustomViewRoundtripAndClear(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            file_put_contents($file, "<?php return ['adminpanel' => ['view' => 'custom', 'custom_fields' => [' print.qrSize ', 'logo.path', 'logo.path', 'invalid']]];");
            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertSame('custom', $config['adminpanel']['view']);
            self::assertSame(['logo.path', 'print.qrSize'], $config['adminpanel']['custom_fields']);

            $config['adminpanel']['custom_fields'] = [];
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));

            $reloaded = new ConfigurationService();
            self::assertSame('custom', $reloaded->getConfiguration()['adminpanel']['view']);
            self::assertSame([], $reloaded->getConfiguration()['adminpanel']['custom_fields']);
            self::assertStringNotContainsString('custom_fields', (string) file_get_contents($file));
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
