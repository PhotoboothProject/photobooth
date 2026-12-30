<?php

declare(strict_types=1);

namespace Photobooth\Ai;

use Photobooth\Enum\FolderEnum;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\ImageUtility;

/**
 * Wires the AI services to Photobooth paths and starts the background worker.
 */
final class AiRuntime
{
    public static function profilesFile(): string
    {
        $custom = FolderEnum::PRIVATE->absolute() . '/ai/profiles.json';

        return is_file($custom) ? $custom : dirname(__DIR__, 2) . '/config/ai-providers.example.json';
    }

    public static function themesFile(): string
    {
        $custom = FolderEnum::PRIVATE->absolute() . '/ai/themes.json';

        return is_file($custom) ? $custom : dirname(__DIR__, 2) . '/config/ai-themes.example.json';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function profiles(): array
    {
        $configured = self::profileFromAdminConfig();
        if ($configured !== null) {
            $profiles = [$configured];
            if (($configured['driver'] ?? '') !== 'dry_run') {
                $profiles[] = [
                    'id' => 'dry-run-local',
                    'driver' => 'dry_run',
                    'label' => 'Dry Run / Offline Fallback',
                    'enabled' => true,
                    'model' => 'fixture-copy',
                    'timeoutSeconds' => 5,
                    'priority' => 99,
                ];
            }

            return $profiles;
        }

        $profilesFile = self::profilesFile();
        if (!is_file($profilesFile)) {
            return [];
        }
        $decoded = json_decode((string) @file_get_contents($profilesFile), true);
        $profiles = is_array($decoded) ? ($decoded['providers'] ?? $decoded['profiles'] ?? $decoded) : [];

        return is_array($profiles) ? array_values(array_filter($profiles, 'is_array')) : [];
    }

    /**
     * Builds the primary provider profile from Photobooth's central Admin config ($config['ai']).
     *
     * @return array<string, mixed>|null
     */
    private static function profileFromAdminConfig(): ?array
    {
        if (!class_exists(\Photobooth\Service\ConfigurationService::class)) {
            return null;
        }
        $ai = \Photobooth\Service\ConfigurationService::getInstance()->getConfiguration()['ai'] ?? null;
        if (!is_array($ai)) {
            return null;
        }
        $driver = (string) ($ai['provider'] ?? '');
        $model = trim((string) ($ai['model'] ?? ''));
        if ($driver === '' || !in_array($driver, AiSchema::DRIVERS, true)) {
            return null;
        }
        if ($driver !== 'dry_run' && $model === '') {
            return null;
        }

        $timeout = max(1, (int) ($ai['timeout_seconds'] ?? 40));
        $profile = [
            'id' => 'admin-primary',
            'driver' => $driver,
            'label' => 'Admin Config',
            'enabled' => true,
            'model' => $driver === 'dry_run' ? 'fixture-copy' : $model,
            'timeoutSeconds' => $timeout,
            'priority' => 1,
        ];
        $baseUrl = trim((string) ($ai['base_url'] ?? ''));
        if ($baseUrl !== '') {
            $profile['baseUrl'] = $baseUrl;
        }

        return $profile;
    }

    public static function themeManager(): ThemeManager
    {
        return new ThemeManager(self::themesFile());
    }

    public static function store(): AiJobStore
    {
        return new AiJobStore(FolderEnum::VAR->absolute() . '/ai-jobs');
    }

    public static function configStore(): AiConfigStore
    {
        return new AiConfigStore(
            dataDir: FolderEnum::PRIVATE->absolute() . '/ai',
            templateDir: dirname(__DIR__, 2) . '/config',
        );
    }

    public static function registry(): ProviderRegistry
    {
        $registry = new ProviderRegistry();
        $registry->register(new GeminiImageAdapter());
        $registry->register(new OpenAiImageAdapter());
        $registry->register(new OpenAiCompatibleAdapter());
        $registry->register(new OpenRouterAdapter());
        $registry->register(new ReplicateAdapter());
        $registry->register(new ComfyUiAdapter());
        $registry->register(new DryRunAdapter());

        return $registry;
    }

    /**
     * @return array{day: string, dayCount: int|null, eventCount: int|null}
     */
    public static function usage(): array
    {
        try {
            return self::store()->readUsage();
        } catch (\JsonException | \RuntimeException) {
            return ['day' => date('Y-m-d'), 'dayCount' => null, 'eventCount' => null];
        }
    }

    /**
     * @return array<string, array{count: int, lastUsed: int}>
     */
    public static function themeUsage(): array
    {
        try {
            return self::store()->readThemeUsage();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $profile */
    public static function transformPreview(AiJob $job, array $profile): AiResult
    {
        $adapter = self::registry()->get($profile['driver']);
        $limit = (int) (ConfigurationService::getInstance()->getConfiguration()['ai']['max_jobs_per_event'] ?? 0);
        if (!self::store()->reserveUsage($limit)) {
            return new AiResult(ok: false, status: 'failed', errorCode: 'BUDGET_EXCEEDED');
        }

        return $adapter->transform($job, $profile);
    }

    /**
     * @param array<string, mixed> $settings
     */
    public static function service(array $settings = [], bool $launch = true): AiQueueService
    {
        $aiConfig = ConfigurationService::getInstance()->getConfiguration()['ai'] ?? [];
        $configTimeout = max(1, (int) ($aiConfig['timeout_seconds'] ?? 40));
        if (!array_key_exists('maxJobsPerEvent', $settings)) {
            $settings['maxJobsPerEvent'] = (int) ($aiConfig['max_jobs_per_event'] ?? 0);
        }

        return new AiQueueService(
            store: self::store(),
            sourceRootDir: FolderEnum::TEMP->absolute(),
            providerConfigs: self::profiles(),
            themeManager: self::themeManager(),
            settings: $settings,
            registry: self::registry(),
            launcher: $launch ? [self::class, 'launchWorker'] : null,
            jobDeadlineSeconds: max(AiQueueService::JOB_DEADLINE_SECONDS, $configTimeout + 20),
        );
    }

    public static function autoThemeService(): AutoThemeService
    {
        $previewGenerator = static function (array $theme): array {
            $profiles = self::profiles();
            $profile = $profiles[0] ?? null;
            if ($profile === null || !is_string($profile['driver'] ?? null) || !self::registry()->has($profile['driver'])) {
                return ['ok' => false, 'message' => 'No AI image provider configured for preview generation.'];
            }
            try {
                $demoImages = ImageUtility::getDemoImages(1, true, false);
                $sourcePath = $demoImages[0] ?? '';
            } catch (\Throwable) {
                $sourcePath = '';
            }
            if ($sourcePath === '' || !is_file($sourcePath)) {
                return ['ok' => false, 'message' => 'No demo image found for preview generation.'];
            }

            $profileForCall = $profile;
            if (!empty($theme['modelOverride'])) {
                $profileForCall['model'] = (string) $theme['modelOverride'];
            }
            $normalizedPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'autopreview_in_' . bin2hex(random_bytes(6)) . '.jpg';
            $inputPath = ImageNormalizer::normalize($sourcePath, $normalizedPath) ?? $sourcePath;
            $job = new AiJob(
                jobId: 'autopreview_' . bin2hex(random_bytes(6)),
                clientRequestId: 'autopreview_' . AiSchema::AUTO_THEME_ID,
                sourceImagePath: $inputPath,
                themeId: AiSchema::AUTO_THEME_ID,
                prompt: PromptExpander::expand((string) ($theme['prompt'] ?? '')),
                negativePrompt: PromptExpander::expand((string) ($theme['negativePrompt'] ?? '')),
                timeoutSeconds: max(1, (int) ($profile['timeoutSeconds'] ?? 40)),
                providerOptions: ['aiOutputDir' => ''],
            );
            try {
                $result = self::transformPreview($job, $profileForCall);
            } finally {
                if (is_file($normalizedPath)) {
                    @unlink($normalizedPath);
                }
            }
            $bytes = $result->outputImageBytes;
            if (!$result->ok || $bytes === null || $bytes === '') {
                return ['ok' => false, 'message' => ($result->errorCode ?? 'ERROR') . ($result->errorMessage ? ': ' . $result->errorMessage : '')];
            }

            $allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
            $finfo = new \finfo(FILEINFO_MIME_TYPE);
            $mime = $finfo->buffer($bytes);
            if (!is_string($mime) || !isset($allowed[$mime])) {
                return ['ok' => false, 'message' => 'Unsupported preview image MIME type.'];
            }

            $previewDir = FolderEnum::PRIVATE->absolute() . '/ai/previews';
            if (!is_dir($previewDir) && !@mkdir($previewDir, 0o775, true) && !is_dir($previewDir)) {
                return ['ok' => false, 'message' => 'Preview directory could not be created.'];
            }
            $fileName = bin2hex(random_bytes(8)) . '.' . $allowed[$mime];
            $destPath = $previewDir . '/' . $fileName;
            if (file_put_contents($destPath, $bytes) === false) {
                return ['ok' => false, 'message' => 'Preview image could not be saved.'];
            }

            $oldPreview = basename((string) ($theme['previewImage'] ?? ''));
            if ($oldPreview !== '' && $oldPreview !== $fileName) {
                $oldPath = $previewDir . '/' . $oldPreview;
                if (is_file($oldPath)) {
                    @unlink($oldPath);
                }
            }

            return ['ok' => true, 'previewImage' => $fileName];
        };

        return new AutoThemeService(
            store: self::configStore(),
            promptGenerator: new PromptGenerator(),
            previewGenerator: $previewGenerator,
            launcher: [self::class, 'launchAutoThemeWorker'],
            lockFile: FolderEnum::VAR->absolute() . '/ai-jobs/auto-theme.lock',
        );
    }

    /**
     * Starts bin/ai-worker.php detached (POSIX and Windows).
     */
    public static function launchWorker(string $jobId): void
    {
        if (!AiJobStore::isValidId($jobId)) {
            return;
        }
        self::spawnWorker($jobId);
    }

    public static function launchAutoThemeWorker(): void
    {
        self::spawnWorker('--auto-theme');
    }

    private static function spawnWorker(string $arg): void
    {
        $script = dirname(__DIR__, 2) . '/bin/ai-worker.php';
        if (PHP_SAPI === 'cli') {
            $php = PHP_BINARY;
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $candidate = PHP_BINDIR . '\\php.exe';
            $php = is_file($candidate) ? $candidate : 'php';
        } else {
            $candidate = PHP_BINDIR . '/php';
            $php = is_file($candidate) && is_executable($candidate) ? $candidate : 'php';
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $cmd = 'cmd /c start /B "" ' . escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($arg) . ' > NUL 2>&1';
            $proc = proc_open(
                $cmd,
                [['file', 'NUL', 'r'], ['file', 'NUL', 'w'], ['file', 'NUL', 'w']],
                $pipes,
                null,
                null,
                ['bypass_shell' => true],
            );
            if (is_resource($proc)) {
                proc_close($proc);
            }

            return;
        }

        exec(escapeshellarg($php) . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($arg) . ' < /dev/null > /dev/null 2>&1 &');
    }
}
