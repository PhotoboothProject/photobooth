<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Generates structured Photobooth AI Theme prompts from event and start screen texts
 * using the configured AI provider's text model (or Gemini image model fallback).
 */
final class PromptGenerator
{
    private const GEMINI_BASE = 'https://generativelanguage.googleapis.com/v1beta/models/';
    private const OPENAI_URL = 'https://api.openai.com/v1/chat/completions';
    private const OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';

    /** @var \Closure(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool} */
    private \Closure $http;

    /** @var \Closure(string): ?string */
    private \Closure $urlGuard;

    /**
     * @param (callable(string, string, list<string>, array<string, mixed>|string|null, int): array{status: int, body: string, error: ?string, timedOut: bool})|null $http
     * @param (callable(string): ?string)|null $urlGuard
     */
    public function __construct(?callable $http = null, ?callable $urlGuard = null)
    {
        $this->http = $http !== null ? \Closure::fromCallable($http) : static fn (string $m, string $u, array $h, array|string|null $b, int $t): array => HttpClient::request($m, $u, $h, $b, $t);
        $this->urlGuard = $urlGuard !== null ? \Closure::fromCallable($urlGuard) : static fn (string $u): ?string => (new UrlGuard())->check($u);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{ok: bool, name?: string, slug?: string, prompt?: string, negativePrompt?: string, model?: string, message?: string}
     */
    public function generate(array $config, string $topic = ''): array
    {
        $ai = is_array($config['ai'] ?? null) ? $config['ai'] : [];
        $provider = (string) ($ai['provider'] ?? 'gemini');
        $textModel = trim((string) ($ai['text_model'] ?? ''));
        $imageModel = trim((string) ($ai['model'] ?? ''));
        $timeout = max(10, min(120, (int) ($ai['timeout_seconds'] ?? 40)));

        $apiKey = $this->resolveApiKey($ai);
        if ($apiKey === null) {
            return ['ok' => false, 'message' => 'API key is not configured (ai[api_key] or PHOTOBOOTH_AI_API_KEY).'];
        }

        $metaPrompt = $this->buildMetaPrompt($config, $topic);

        return match ($provider) {
            'gemini' => $this->callGemini($metaPrompt, $apiKey, $textModel !== '' ? $textModel : $imageModel, $timeout),
            'openai' => $this->callChatCompletions(self::OPENAI_URL, $metaPrompt, $apiKey, $textModel, $timeout, true),
            'openrouter' => $this->callChatCompletions(self::OPENROUTER_URL, $metaPrompt, $apiKey, $textModel, $timeout, true),
            'openai_compatible' => $this->callOpenAiCompatible($ai, $metaPrompt, $apiKey, $textModel, $timeout),
            default => ['ok' => false, 'message' => 'Configured provider does not support text prompt generation.'],
        };
    }

    /**
     * @param array<string, mixed> $ai
     */
    private function resolveApiKey(array $ai): ?string
    {
        $env = getenv(ApiKey::ENV_NAME);
        if ($env !== false && trim($env) !== '') {
            return trim($env);
        }
        $configured = trim((string) ($ai['api_key'] ?? ''));

        return $configured !== '' ? $configured : null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function buildMetaPrompt(array $config, string $topic): string
    {
        $event = is_array($config['event'] ?? null) ? $config['event'] : [];
        $start = is_array($config['start_screen'] ?? null) ? $config['start_screen'] : [];
        $lang = (string) ($config['ui']['language'] ?? 'en');

        $clean = static fn (mixed $v): string => trim(strip_tags(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        $contextLines = [];
        $topicClean = $clean($topic);
        if ($topicClean !== '') {
            $contextLines[] = 'Requested theme name/topic: ' . $topicClean;
        }
        $eventLeft = $clean($event['textLeft'] ?? '');
        $eventRight = $clean($event['textRight'] ?? '');
        if ($eventLeft !== '' || $eventRight !== '') {
            $contextLines[] = 'Event text: ' . trim($eventLeft . ' ' . $eventRight);
        }
        $symbol = $clean($event['symbol'] ?? '');
        if ($symbol !== '') {
            $contextLines[] = 'Event icon symbol: ' . $symbol;
        }
        $startTitle = $clean($start['title'] ?? '');
        if ($startTitle !== '') {
            $contextLines[] = 'Start screen title: ' . $startTitle;
        }
        $startSubtitle = $clean($start['subtitle'] ?? '');
        if ($startSubtitle !== '') {
            $contextLines[] = 'Start screen subtitle: ' . $startSubtitle;
        }
        $contextBlock = $contextLines !== [] ? implode("\n", $contextLines) : 'General fun photo booth party event';

        return <<<PROMPT
Create a Photobooth AI Theme JSON definition tailored to this event:
{$contextBlock}

Display name language: {$lang}

Return ONLY a valid JSON object (no markdown fences, no commentary) with exactly these keys:
{
  "name": "Short display name (max 40 chars)",
  "slug": "lowercase-slug",
  "prompt": "...",
  "negativePrompt": "..."
}

Rules:
- Write `prompt` and `negativePrompt` in English for best image-model quality.
- Start `prompt` with "Edit this photo into ...".
- Explicitly state: "Keep the exact subject(s) from the original photo unchanged in identity, species, face, and pose (never replace an animal or person with someone else)."
- Include 3 to 4 non-nested spintax groups using `{option A|option B|option C}` syntax (accessories/outfits, scene/background, lighting/mood, fun props/details) with 3 to 5 concrete options each so repeated shots and collage frames look varied.
- Keep faces clearly visible (no closed helmets, no opaque sunglasses covering eyes).
- Include photo-quality enhancement: "Enhance photo quality with balanced exposure, natural flattering skin tones, clean white balance, crisp facial detail, and rich contrast."
- End `prompt` with "No other people in the background."
- Include in `negativePrompt`: replaced subject, different person, gender swap, human replacing animal, deformed faces, hidden faces, extra limbs, missing persons, extra people, background people, crowd, bystanders, overexposed, underexposed, harsh flash shadows, muddy lighting, plastic skin, readable text, watermark, cartoon
- Respect strict limits: name <= 40 chars, prompt <= 1500 chars, negativePrompt <= 500 chars, slug lowercase [a-z0-9-]+.
PROMPT;
    }

    /**
     * @return array{ok: bool, name?: string, slug?: string, prompt?: string, negativePrompt?: string, model?: string, message?: string}
     */
    private function callGemini(string $metaPrompt, string $apiKey, string $model, int $timeout): array
    {
        if ($model === '') {
            return ['ok' => false, 'message' => 'Please select a text model (ai[text_model]) or image model (ai[model]) first.'];
        }
        $url = self::GEMINI_BASE . rawurlencode($model) . ':generateContent';
        $body = json_encode([
            'contents' => [
                ['parts' => [['text' => $metaPrompt]]],
            ],
            'generationConfig' => [
                'temperature' => 0.8,
                'responseMimeType' => 'application/json',
            ],
        ], JSON_THROW_ON_ERROR);

        $guardError = ($this->urlGuard)($url);
        if ($guardError !== null) {
            return ['ok' => false, 'message' => 'Blocked URL: ' . $guardError];
        }

        $res = ($this->http)('POST', $url, [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ], $body, $timeout);

        if ($res['error'] !== null) {
            return ['ok' => false, 'message' => $res['timedOut'] ? 'Request timed out.' : $res['error']];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'message' => 'Provider returned HTTP ' . $res['status'] . '.'];
        }

        $decoded = json_decode($res['body'], true);
        $parts = is_array($decoded) ? ($decoded['candidates'][0]['content']['parts'] ?? null) : null;
        $chunks = [];
        if (is_array($parts)) {
            foreach ($parts as $part) {
                if (!is_array($part) || !empty($part['thought'])) {
                    continue;
                }
                $partText = $part['text'] ?? null;
                if (is_string($partText) && trim($partText) !== '') {
                    $chunks[] = $partText;
                }
            }
        }
        $text = implode("\n", $chunks);
        if (trim($text) === '') {
            return ['ok' => false, 'message' => 'Provider returned no text response.'];
        }

        return $this->parseThemeJson($text, $model);
    }

    /**
     * @param array<string, mixed> $ai
     * @return array{ok: bool, name?: string, slug?: string, prompt?: string, negativePrompt?: string, model?: string, message?: string}
     */
    private function callOpenAiCompatible(array $ai, string $metaPrompt, string $apiKey, string $textModel, int $timeout): array
    {
        $baseUrl = rtrim(trim((string) ($ai['base_url'] ?? '')), '/');
        if ($baseUrl === '') {
            return ['ok' => false, 'message' => 'Base URL (ai[base_url]) is not configured.'];
        }
        $endpoint = str_ends_with($baseUrl, '/v1') ? $baseUrl . '/chat/completions' : $baseUrl . '/v1/chat/completions';

        return $this->callChatCompletions($endpoint, $metaPrompt, $apiKey, $textModel, $timeout, false);
    }

    /**
     * @return array{ok: bool, name?: string, slug?: string, prompt?: string, negativePrompt?: string, model?: string, message?: string}
     */
    private function callChatCompletions(string $url, string $metaPrompt, string $apiKey, string $model, int $timeout, bool $jsonMode): array
    {
        if ($model === '') {
            return ['ok' => false, 'message' => 'Please select a text model (ai[text_model]) in Admin -> AI first.'];
        }

        $guardError = ($this->urlGuard)($url);
        if ($guardError !== null) {
            return ['ok' => false, 'message' => 'Blocked URL: ' . $guardError];
        }

        $payload = [
            'model' => $model,
            'temperature' => 0.8,
            'messages' => [
                ['role' => 'user', 'content' => $metaPrompt],
            ],
        ];
        if ($jsonMode) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $res = ($this->http)('POST', $url, [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $apiKey,
        ], json_encode($payload, JSON_THROW_ON_ERROR), $timeout);

        if ($res['error'] !== null) {
            return ['ok' => false, 'message' => $res['timedOut'] ? 'Request timed out.' : $res['error']];
        }
        if ($res['status'] < 200 || $res['status'] >= 300) {
            return ['ok' => false, 'message' => 'Provider returned HTTP ' . $res['status'] . '.'];
        }

        $decoded = json_decode($res['body'], true);
        $text = is_array($decoded) ? ($decoded['choices'][0]['message']['content'] ?? null) : null;
        if (!is_string($text) || trim($text) === '') {
            return ['ok' => false, 'message' => 'Provider returned no text response.'];
        }

        return $this->parseThemeJson($text, $model);
    }

    /**
     * @return array{ok: bool, name?: string, slug?: string, prompt?: string, negativePrompt?: string, model?: string, message?: string}
     */
    private function parseThemeJson(string $rawText, string $model): array
    {
        $trimmed = trim($rawText);
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        $data = json_decode($trimmed, true);
        if (!is_array($data)) {
            return ['ok' => false, 'message' => 'Provider response was not valid JSON.'];
        }

        $prompt = trim((string) ($data['prompt'] ?? ''));
        if ($prompt === '') {
            return ['ok' => false, 'message' => 'Provider response did not include a prompt.'];
        }

        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, AiSchema::NAME_MAX);
        $negativePrompt = mb_substr(trim((string) ($data['negativePrompt'] ?? '')), 0, AiSchema::NEGATIVE_PROMPT_MAX);
        $prompt = mb_substr($prompt, 0, AiSchema::PROMPT_MAX);

        $rawSlug = trim((string) ($data['slug'] ?? ''));
        $slugSource = $rawSlug !== '' ? $rawSlug : $name;
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '-', $slugSource));
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'ai-theme';
        }
        $slug = substr($slug, 0, 64);

        return [
            'ok' => true,
            'name' => $name,
            'slug' => $slug,
            'prompt' => $prompt,
            'negativePrompt' => $negativePrompt,
            'model' => $model,
        ];
    }
}
