<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Manages the protected system-level Auto-Theme (`event-auto`), which keeps
 * its prompt and preview image in sync with the configured event/start-screen texts.
 */
final class AutoThemeService
{
    public const DEFAULT_NAME = 'Event-Theme (Auto)';
    public const DEFAULT_PROMPT = 'Edit this photo into a fun, festive event portrait. Keep the exact subject(s) from the original photo unchanged in identity, species, face, and pose (never replace an animal or person with someone else). Enhance photo quality with balanced exposure, natural flattering skin tones, clean white balance, crisp facial detail, and rich contrast. No other people in the background.';
    public const DEFAULT_NEGATIVE_PROMPT = 'replaced subject, different person, gender swap, human replacing animal, deformed faces, hidden faces, extra limbs, missing persons, extra people, background people, crowd, bystanders, overexposed, underexposed, harsh flash shadows, muddy lighting, plastic skin, readable text, watermark, cartoon';

    /** @var (\Closure(array<string, mixed>, array<string, mixed>): array{ok: bool, previewImage?: string, message?: string})|null */
    private ?\Closure $previewGenerator;

    /** @var (\Closure(): void)|null */
    private ?\Closure $launcher;

    /**
     * @param (callable(array<string, mixed>, array<string, mixed>): array{ok: bool, previewImage?: string, message?: string})|null $previewGenerator
     * @param (callable(): void)|null $launcher
     */
    public function __construct(
        private readonly AiConfigStore $store,
        private readonly PromptGenerator $promptGenerator,
        ?callable $previewGenerator = null,
        ?callable $launcher = null,
        private readonly ?string $lockFile = null,
    ) {
        $this->previewGenerator = $previewGenerator !== null ? \Closure::fromCallable($previewGenerator) : null;
        $this->launcher = $launcher !== null ? \Closure::fromCallable($launcher) : null;
    }

    /**
     * Deterministic hash over event and start-screen texts + language.
     *
     * @param array<string, mixed> $config
     */
    public static function sourceHash(array $config): string
    {
        $event = is_array($config['event'] ?? null) ? $config['event'] : [];
        $start = is_array($config['start_screen'] ?? null) ? $config['start_screen'] : [];
        $clean = static fn (mixed $v): string => trim(strip_tags(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $payload = json_encode([
            'event_enabled' => !empty($event['enabled']),
            'event_left' => $clean($event['textLeft'] ?? ''),
            'event_right' => $clean($event['textRight'] ?? ''),
            'event_symbol' => $clean($event['symbol'] ?? ''),
            'start_title' => $clean($start['title'] ?? ''),
            'start_subtitle' => $clean($start['subtitle'] ?? ''),
            'language' => (string) ($config['ui']['language'] ?? 'en'),
        ], JSON_THROW_ON_ERROR);

        return sha1($payload);
    }

    /**
     * Returns true when `event-auto` is active according to `ai[active_themes]`
     * (empty list means all themes are active).
     *
     * @param array<string, mixed> $config
     */
    public static function isActiveInConfig(array $config): bool
    {
        $raw = $config['ai']['active_themes'] ?? [];
        if (!is_array($raw)) {
            return true;
        }
        $active = array_values(array_filter(array_map('strval', $raw), static fn (string $v): bool => $v !== ''));
        if ($active === []) {
            return true;
        }

        return in_array(AiSchema::AUTO_THEME_ID, $active, true);
    }

    /**
     * Ensures the protected `event-auto` theme exists in `themes.json`.
     *
     * @return array<string, mixed>
     */
    public function ensureExists(): array
    {
        $existing = $this->find();
        if ($existing !== null) {
            if (empty($existing['enabled'])) {
                $existing['enabled'] = true;
                $this->store->saveTheme($existing, true);
            }

            return $existing;
        }

        $default = [
            'id' => AiSchema::AUTO_THEME_ID,
            'slug' => AiSchema::AUTO_THEME_ID,
            'name' => self::DEFAULT_NAME,
            'enabled' => true,
            'prompt' => self::DEFAULT_PROMPT,
            'negativePrompt' => self::DEFAULT_NEGATIVE_PROMPT,
            'profileIds' => [],
            'sortOrder' => 0,
            'system' => true,
            'autoSourceHash' => '',
            'autoStatus' => 'idle',
            'autoError' => '',
        ];
        $this->store->saveTheme($default, true);

        return $this->find() ?? $default;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function needsRegeneration(array $config, bool $force = false): bool
    {
        $theme = $this->find();
        if ($theme === null) {
            return false;
        }
        if (!$force && (empty($config['ai']['enabled']) || !self::isActiveInConfig($config))) {
            return false;
        }
        if ($force) {
            return true;
        }

        return (string) ($theme['autoSourceHash'] ?? '') !== self::sourceHash($config);
    }

    /**
     * Marks the auto-theme as generating and launches the detached worker when needed.
     *
     * @param array<string, mixed> $config
     */
    public function triggerIfNeeded(array $config, bool $force = false): bool
    {
        $this->ensureExists();
        if (!$this->needsRegeneration($config, $force)) {
            return false;
        }

        $theme = $this->ensureExists();
        $theme['autoStatus'] = 'generating';
        $theme['autoError'] = '';
        $this->store->saveTheme($theme, true);

        if ($this->launcher !== null) {
            ($this->launcher)();
        }

        return true;
    }

    /**
     * Synchronously regenerates prompt and preview image for `event-auto`.
     *
     * @param array<string, mixed> $config
     * @return array{ok: bool, theme?: array<string, mixed>, message?: string}
     */
    public function regenerate(array $config): array
    {
        $lockHandle = null;
        if ($this->lockFile !== null && $this->lockFile !== '') {
            $lockDir = dirname($this->lockFile);
            if (!is_dir($lockDir)) {
                @mkdir($lockDir, 0o775, true);
            }
            $lockHandle = @fopen($this->lockFile, 'c+');
            if ($lockHandle === false || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
                if (is_resource($lockHandle)) {
                    fclose($lockHandle);
                }

                return ['ok' => false, 'message' => 'Auto-theme regeneration is already running.'];
            }
        }

        try {
            $theme = $this->ensureExists();
            $theme['autoStatus'] = 'generating';
            $theme['autoError'] = '';
            $this->store->saveTheme($theme, true);

            $gen = $this->promptGenerator->generate($config, '');
            if (!$gen['ok'] || empty($gen['prompt'])) {
                $msg = (string) ($gen['message'] ?? 'Prompt generation failed.');
                $theme['autoStatus'] = 'error';
                $theme['autoError'] = $msg;
                $this->store->saveTheme($theme, true);

                return ['ok' => false, 'message' => $msg];
            }

            $name = trim((string) ($gen['name'] ?? ''));
            $theme['name'] = $name !== '' ? mb_substr($name, 0, AiSchema::NAME_MAX) : self::DEFAULT_NAME;
            $theme['prompt'] = mb_substr(trim((string) $gen['prompt']), 0, AiSchema::PROMPT_MAX);
            $theme['negativePrompt'] = mb_substr(trim((string) ($gen['negativePrompt'] ?? '')), 0, AiSchema::NEGATIVE_PROMPT_MAX);

            if ($this->previewGenerator !== null) {
                $preview = ($this->previewGenerator)($theme, $config);
                if (!empty($preview['ok']) && !empty($preview['previewImage'])) {
                    $theme['previewImage'] = (string) $preview['previewImage'];
                } else {
                    $msg = (string) ($preview['message'] ?? 'Preview generation failed.');
                    $theme['autoStatus'] = 'error';
                    $theme['autoError'] = $msg;
                    $this->store->saveTheme($theme, true);

                    return ['ok' => false, 'theme' => $theme, 'message' => $msg];
                }
            }

            $theme['autoSourceHash'] = self::sourceHash($config);
            $theme['autoStatus'] = 'idle';
            $theme['autoError'] = '';
            $saveErrors = $this->store->saveTheme($theme, true);
            if ($saveErrors !== []) {
                return ['ok' => false, 'theme' => $theme, 'message' => 'Failed to save auto-theme: ' . implode(', ', $saveErrors)];
            }

            return ['ok' => true, 'theme' => $theme];
        } finally {
            if (is_resource($lockHandle)) {
                flock($lockHandle, LOCK_UN);
                fclose($lockHandle);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(): ?array
    {
        foreach ($this->store->themes() as $theme) {
            if (($theme['id'] ?? null) === AiSchema::AUTO_THEME_ID) {
                return $theme;
            }
        }

        return null;
    }
}
