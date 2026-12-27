<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Ai;

use Photobooth\Ai\ThemeSorter;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Configuration\Section\AiConfiguration;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class AiConfigurationTest extends TestCase
{
    public function testCachedModelMetadataPreservesExactIdsAndExistingConfigDefaults(): void
    {
        $processor = new Processor();
        $configuration = new PhotoboothConfiguration();
        $legacy = $processor->processConfiguration($configuration, [['ai' => ['cached_models' => ['owner/model-name']]]]);
        self::assertSame([], $legacy['ai']['cached_model_details']);

        $details = [
            'owner/model-name' => ['name' => 'Provider name', 'kind' => 'image', 'resolutions' => ['1K', '4K']],
            'owner/model_name' => ['kind' => 'text'],
        ];
        $processed = $processor->processConfiguration($configuration, [['ai' => [
            'cached_models' => array_keys($details),
            'cached_model_details' => $details,
        ]]]);
        $details['owner/model_name']['resolutions'] = [];
        self::assertSame($details, $processed['ai']['cached_model_details']);
    }

    public function testAutoApplySelectionValidation(): void
    {
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => false, 'auto_apply' => true, 'active_themes' => []]));
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => false, 'active_themes' => ['a', 'b']]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => []]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['  ', '']]));
        self::assertFalse(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['a', 'b']]));
        self::assertTrue(AiConfiguration::isAutoApplySelectionValid(['enabled' => true, 'auto_apply' => true, 'active_themes' => ['a']]));
    }

    public function testCachedModelIdsSurviveWritingAndLoadingConfiguration(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-models-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        $file = $root . '/config/my.config.inc.php';

        try {
            foreach (['0', "gateway/model's\\version"] as $id) {
                $service = new ConfigurationService();
                $config = $service->getProcessedConfiguration();
                $config['ai']['cached_models'] = [$id];
                $config['ai']['cached_model_details'] = [$id => ['name' => 'Display name', 'resolutions' => []]];
                self::assertTrue($service->update($config, $service->getConfigurationRevision()));
                $stored = (new ConfigurationService())->getProcessedConfiguration()['ai'];
                self::assertSame([$id], $stored['cached_models']);
                self::assertSame($config['ai']['cached_model_details'], $stored['cached_model_details']);
            }
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testSortModeDefaultsToManualValidatesEnumAndPersists(): void
    {
        $processor = new Processor();
        $configuration = new PhotoboothConfiguration();

        self::assertSame('manual', $processor->processConfiguration($configuration, [])['ai']['sort_mode']);
        self::assertSame('manual', $processor->processConfiguration($configuration, [['ai' => ['enabled' => true]]])['ai']['sort_mode']);

        foreach (ThemeSorter::MODES as $mode) {
            self::assertSame($mode, $processor->processConfiguration($configuration, [['ai' => ['sort_mode' => $mode]]])['ai']['sort_mode']);
        }

        try {
            $processor->processConfiguration($configuration, [['ai' => ['sort_mode' => 'invalid_mode']]]);
            self::fail('Invalid sort_mode must be rejected.');
        } catch (InvalidConfigurationException) {
            // Expected
        }

        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-sort-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        $file = $root . '/config/my.config.inc.php';

        try {
            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            $config['ai']['sort_mode'] = 'most_used';
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));
            self::assertSame('most_used', (new ConfigurationService())->getProcessedConfiguration()['ai']['sort_mode']);
            self::assertStringContainsString("'sort_mode' => 'most_used'", (string) file_get_contents($file));

            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            $config['ai']['sort_mode'] = 'manual';
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));
            self::assertSame('manual', (new ConfigurationService())->getProcessedConfiguration()['ai']['sort_mode']);
            self::assertStringNotContainsString('sort_mode', (string) file_get_contents($file));
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testGalleryButtonDefaultsToFalseAndPersistsWhenEnabled(): void
    {
        $processor = new Processor();
        $configuration = new PhotoboothConfiguration();

        $empty = $processor->processConfiguration($configuration, []);
        self::assertFalse($empty['ai']['gallery_button']);

        $legacy = $processor->processConfiguration($configuration, [['ai' => ['enabled' => true]]]);
        self::assertFalse($legacy['ai']['gallery_button']);

        $enabled = $processor->processConfiguration($configuration, [['ai' => ['enabled' => true, 'gallery_button' => true]]]);
        self::assertTrue($enabled['ai']['gallery_button']);

        $oldRoot = PathUtility::$rootPathCache;
        $oldConfig = $GLOBALS[ConfigurationService::class] ?? null;
        $root = sys_get_temp_dir() . '/photobooth-gallery-ai-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        unset($GLOBALS[ConfigurationService::class]);
        $file = $root . '/config/my.config.inc.php';

        try {
            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertFalse($config['ai']['gallery_button']);

            $config['ai']['enabled'] = true;
            $config['ai']['gallery_button'] = true;
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));

            $stored = (new ConfigurationService())->getProcessedConfiguration()['ai'];
            self::assertTrue($stored['enabled']);
            self::assertTrue($stored['gallery_button']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if ($oldConfig === null) {
                unset($GLOBALS[ConfigurationService::class]);
            } else {
                $GLOBALS[ConfigurationService::class] = $oldConfig;
            }
            if (is_file($file)) {
                unlink($file);
            }
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
