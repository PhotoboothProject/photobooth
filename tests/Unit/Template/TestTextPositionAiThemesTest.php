<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Ai\AiConfigStore;
use Photobooth\Ai\AiJobStore;
use Photobooth\Service\AssetService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LanguageService;
use Photobooth\Utility\PathUtility;

final class TestTextPositionAiThemesTest extends TestCase
{
    #[DataProvider('positionPages')]
    public function testAiThemeSelectFiltersAndSortsWithoutTypeError(string $positionPage): void
    {
        $root = sys_get_temp_dir() . '/pb_test_pos_ai_' . bin2hex(random_bytes(5));
        $oldRoot = PathUtility::$rootPathCache;
        $oldConfigService = $GLOBALS[ConfigurationService::class] ?? null;
        $oldLanguageService = $GLOBALS[LanguageService::class] ?? null;
        $oldAssetService = $GLOBALS[AssetService::class] ?? null;
        $oldSession = $_SESSION ?? null;
        $oldRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;

        try {
            foreach (['config', 'private/ai', 'var/ai-jobs', 'resources/lang', 'resources/js'] as $dir) {
                mkdir($root . '/' . $dir, 0o775, true);
            }
            copy(dirname(__DIR__, 3) . '/package.json', $root . '/package.json');
            copy(dirname(__DIR__, 3) . '/resources/lang/en.json', $root . '/resources/lang/en.json');

            PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
            unset($GLOBALS[ConfigurationService::class], $GLOBALS[LanguageService::class], $GLOBALS[AssetService::class]);
            $_SESSION = ['csrf' => 'test-csrf'];
            $_SERVER['REQUEST_METHOD'] = 'GET';

            $configService = ConfigurationService::getInstance();
            $config = $configService->getProcessedConfiguration();
            $config['ai']['enabled'] = true;
            $config['ai']['sort_mode'] = 'most_used';
            $config['ai']['active_themes'] = ['beta', 'alpha'];
            $configService->update($config, $configService->getConfigurationRevision());

            file_put_contents($root . '/private/ai/themes.json', json_encode(['themes' => []], JSON_THROW_ON_ERROR));
            $configStore = new AiConfigStore($root . '/private/ai', dirname(__DIR__, 3) . '/config');
            $configStore->saveTheme([
                'id' => 'beta',
                'slug' => 'beta',
                'name' => 'Beta',
                'prompt' => 'Beta prompt',
                'enabled' => true,
                'sortOrder' => 10,
            ]);
            $configStore->saveTheme([
                'id' => 'alpha',
                'slug' => 'alpha',
                'name' => 'Alpha',
                'prompt' => 'Alpha prompt',
                'enabled' => true,
                'sortOrder' => 20,
            ]);
            $configStore->saveTheme([
                'id' => 'hidden',
                'slug' => 'hidden',
                'name' => 'Hidden',
                'prompt' => 'Hidden prompt',
                'enabled' => true,
                'sortOrder' => 5,
            ]);

            $jobStore = new AiJobStore($root . '/var/ai-jobs');
            $jobStore->recordThemeUsage('beta', 1700000100);
            $jobStore->recordThemeUsage('alpha', 1700000500);
            $jobStore->recordThemeUsage('alpha', 1700000600);
            $jobStore->recordThemeUsage('hidden', 1700000700);
            $jobStore->recordThemeUsage('hidden', 1700000800);
            $jobStore->recordThemeUsage('hidden', 1700000900);

            require_once dirname(__DIR__, 3) . '/lib/test-text-position.php';
            require_once dirname(__DIR__, 3) . '/admin/helper/loader.php';
            require_once dirname(__DIR__, 3) . '/admin/helper/menuBtn.php';

            $positionTarget = 'textonpicture';
            $positionEditable = true;
            $positionX = 0;
            $positionY = 0;
            $demoImage = 'demo.jpg';
            $previewDimensions = [100, 100];
            $previewImageUrl = 'demo.jpg';
            $textGeometry = [];
            $textLines = [];
            $textDimensions = [];
            $picture = [
                'extend_by_frame' => false,
                'frame_left_percentage' => 0,
                'frame_right_percentage' => 0,
                'frame_top_percentage' => 0,
                'frame_bottom_percentage' => 0,
            ];
            $languageService = LanguageService::getInstance();
            $assetService = AssetService::getInstance();

            ob_start();
            try {
                include dirname(__DIR__, 3) . '/template/components/test-text-position.php';
                $html = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }

            $document = new DOMDocument();
            $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NOERROR);
            $xpath = new DOMXPath($document);
            $options = $xpath->query('//select[@data-ai-theme]/option');
            self::assertNotFalse($options);

            $values = [];
            foreach ($options as $option) {
                self::assertInstanceOf(\DOMElement::class, $option);
                $values[] = $option->getAttribute('value');
            }

            self::assertSame(['alpha', 'beta'], $values);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            if ($oldConfigService === null) {
                unset($GLOBALS[ConfigurationService::class]);
            } else {
                $GLOBALS[ConfigurationService::class] = $oldConfigService;
            }
            if ($oldLanguageService === null) {
                unset($GLOBALS[LanguageService::class]);
            } else {
                $GLOBALS[LanguageService::class] = $oldLanguageService;
            }
            if ($oldAssetService === null) {
                unset($GLOBALS[AssetService::class]);
            } else {
                $GLOBALS[AssetService::class] = $oldAssetService;
            }
            if ($oldSession === null) {
                unset($_SESSION);
            } else {
                $_SESSION = $oldSession;
            }
            if ($oldRequestMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $oldRequestMethod;
            }
            if (is_dir($root)) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($root);
            }
        }
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function positionPages(): array
    {
        return [
            'photo' => ['photo'],
            'collage' => ['collage'],
        ];
    }
}
