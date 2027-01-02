<?php

declare(strict_types=1);

namespace Photobooth\Utility;

final class AdminPanelViewHelper
{
    public const SETTING_ID_PATTERN = '/^[a-z0-9_]+\.[a-z0-9_]+$/i';
    public const ADMINPANEL_VIEW_ID = 'adminpanel.view';

    /**
     * @param array<string, mixed> $setting
     */
    public static function getSettingId(string $section, string $key, array $setting): string
    {
        $name = $setting['name'] ?? null;
        if (is_string($name) && preg_match('/^([a-z0-9_]+)\[([a-z0-9_]+)\]$/i', $name, $matches) === 1) {
            return $matches[1] . '.' . $matches[2];
        }

        return $section . '.' . $key;
    }

    /**
     * @return list<string>
     */
    public static function normalizeCustomFields(mixed $fields): array
    {
        if (!is_array($fields)) {
            return [];
        }

        $normalized = [];
        foreach ($fields as $field) {
            if (!is_string($field)) {
                continue;
            }
            $value = trim($field);
            if ($value === '' || preg_match(self::SETTING_ID_PATTERN, $value) !== 1) {
                continue;
            }
            $normalized[$value] = $value;
        }

        ksort($normalized, SORT_STRING);

        return array_values($normalized);
    }

    /**
     * @param array<string, mixed> $postedAdminPanel
     * @param array<string, mixed> $existingAdminPanel
     * @return list<string>
     */
    public static function resolveSubmittedCustomFields(array $postedAdminPanel, array $existingAdminPanel): array
    {
        if (array_key_exists('custom_fields_present', $postedAdminPanel) || array_key_exists('custom_fields', $postedAdminPanel)) {
            return self::normalizeCustomFields($postedAdminPanel['custom_fields'] ?? []);
        }

        return self::normalizeCustomFields($existingAdminPanel['custom_fields'] ?? []);
    }

    /**
     * @param array<string, mixed> $setting
     * @param array<string, mixed> $adminPanelConfig
     */
    public static function isSettingVisible(
        string $section,
        string $key,
        array $setting,
        array $adminPanelConfig,
        string $defaultView = 'expert',
        string $sectionView = ''
    ): bool {
        if (($setting['type'] ?? '') === 'hidden') {
            return false;
        }

        $view = (string) ($adminPanelConfig['view'] ?? 'basic');
        $experimentalEnabled = !empty($adminPanelConfig['experimental_settings']);
        $settingView = !empty($setting['view']) ? (string) $setting['view'] : $defaultView;

        if ($view === 'custom') {
            if (self::getSettingId($section, $key, $setting) === self::ADMINPANEL_VIEW_ID) {
                return true;
            }

            $customFields = self::normalizeCustomFields($adminPanelConfig['custom_fields'] ?? []);
            if ($customFields === []) {
                if (($settingView === 'experimental' || $sectionView === 'experimental') && !$experimentalEnabled) {
                    return false;
                }

                return true;
            }

            return in_array(self::getSettingId($section, $key, $setting), $customFields, true);
        }

        if ($sectionView === 'experimental' && !$experimentalEnabled) {
            return false;
        }

        return match ($settingView) {
            'experimental' => $experimentalEnabled,
            'expert' => $view === 'expert',
            'advanced' => $view === 'advanced' || $view === 'expert',
            'basic' => true,
            default => true,
        };
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $adminPanelConfig
     */
    public static function isSectionVisible(
        string $section,
        array $fields,
        array $adminPanelConfig,
        string $defaultView = 'expert'
    ): bool {
        $view = (string) ($adminPanelConfig['view'] ?? 'basic');
        $sectionView = !empty($fields['view']) ? (string) $fields['view'] : $defaultView;
        $experimentalEnabled = !empty($adminPanelConfig['experimental_settings']);

        if ($view === 'custom') {
            foreach ($fields as $key => $setting) {
                if (in_array($key, ['platform', 'view'], true) || !is_array($setting)) {
                    continue;
                }
                if (self::isSettingVisible($section, (string) $key, $setting, $adminPanelConfig, $defaultView, $sectionView)) {
                    return true;
                }
            }

            return false;
        }

        return match ($sectionView) {
            'experimental' => $experimentalEnabled,
            'expert' => $view === 'expert',
            'advanced' => $view === 'advanced' || $view === 'expert',
            'basic' => true,
            default => true,
        };
    }
}
