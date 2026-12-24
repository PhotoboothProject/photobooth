<?php

declare(strict_types=1);

namespace Photobooth\Ai;

/**
 * Single API key for the active AI provider (configured in Admin config ai.api_key).
 */
final class ApiKey
{
    public const ENV_NAME = 'PHOTOBOOTH_AI_API_KEY';

    public static function get(): ?string
    {
        $value = getenv(self::ENV_NAME);
        if ($value !== false) {
            return trim($value) !== '' ? trim($value) : null;
        }

        if (class_exists(\Photobooth\Service\ConfigurationService::class)) {
            $configured = \Photobooth\Service\ConfigurationService::getInstance()->getConfiguration()['ai']['api_key'] ?? '';
            if (is_string($configured) && trim($configured) !== '') {
                return trim($configured);
            }
        }

        return null;
    }

    public static function isSet(): bool
    {
        return self::get() !== null;
    }
}
