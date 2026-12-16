<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class ConfigurationServiceTest extends TestCase
{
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
            $this->assertTrue($reloaded->update($draft, $reloaded->getConfigurationRevision()));
            $this->assertSame(30, (new ConfigurationService())->getConfiguration()['textonpicture']['rotation']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
