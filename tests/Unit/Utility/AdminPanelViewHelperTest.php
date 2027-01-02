<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\AdminPanelViewHelper;
use PHPUnit\Framework\TestCase;

final class AdminPanelViewHelperTest extends TestCase
{
    public function testGetSettingIdPrefersBracketedFormNameAndFallsBackToSectionKey(): void
    {
        self::assertSame(
            'adminpanel.view',
            AdminPanelViewHelper::getSettingId('general', 'adminpanel_view', ['name' => 'adminpanel[view]'])
        );
        self::assertSame(
            'print.qrSize',
            AdminPanelViewHelper::getSettingId('print', 'print_qrSize', ['name' => 'print[qrSize]'])
        );
        self::assertSame(
            'general.dev_debugpanel',
            AdminPanelViewHelper::getSettingId('general', 'dev_debugpanel', ['name' => 'DEBUGPANEL'])
        );
    }

    public function testNormalizeCustomFieldsTrimsValidatesDeduplicatesAndSorts(): void
    {
        self::assertSame([], AdminPanelViewHelper::normalizeCustomFields(null));
        self::assertSame([], AdminPanelViewHelper::normalizeCustomFields('logo.path'));
        self::assertSame(
            ['logo.path', 'picture.frame', 'print.qrSize'],
            AdminPanelViewHelper::normalizeCustomFields([
                ' print.qrSize ',
                'logo.path',
                'logo.path',
                'invalid',
                'bad.key.extra',
                'bad/key',
                '',
                null,
                1.5,
                123,
                ['nested'],
                'picture.frame',
            ])
        );
    }

    public function testResolveSubmittedCustomFieldsPreservesClearsAndNormalizes(): void
    {
        self::assertSame(
            ['logo.path'],
            AdminPanelViewHelper::resolveSubmittedCustomFields(['view' => 'expert'], ['custom_fields' => ['logo.path']])
        );
        self::assertSame(
            [],
            AdminPanelViewHelper::resolveSubmittedCustomFields(['custom_fields_present' => '1'], ['custom_fields' => ['logo.path']])
        );
        self::assertSame(
            ['logo.path', 'print.qrSize'],
            AdminPanelViewHelper::resolveSubmittedCustomFields(
                ['custom_fields_present' => '1', 'custom_fields' => ['print.qrSize', 'logo.path', 'logo.path', 'bad']],
                ['custom_fields' => ['picture.frame']]
            )
        );
    }

    public function testStandardViewModesAndExperimentalSectionGating(): void
    {
        $basic = ['view' => 'basic', 'experimental_settings' => false];
        $advanced = ['view' => 'advanced', 'experimental_settings' => false];
        $expert = ['view' => 'expert', 'experimental_settings' => false];
        $videoSection = [
            'view' => 'experimental',
            'video_enabled' => ['name' => 'video[enabled]', 'view' => 'advanced'],
        ];

        self::assertTrue(AdminPanelViewHelper::isSettingVisible('logo', 'path', ['name' => 'logo[path]', 'view' => 'basic'], $basic));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('print', 'qrSize', ['name' => 'print[qrSize]', 'view' => 'advanced'], $basic));
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('print', 'qrSize', ['name' => 'print[qrSize]', 'view' => 'advanced'], $advanced));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('commands', 'take', ['name' => 'commands[take]', 'view' => 'expert'], $advanced));
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('commands', 'take', ['name' => 'commands[take]', 'view' => 'expert'], $expert));

        self::assertFalse(AdminPanelViewHelper::isSectionVisible('video', $videoSection, $expert));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('video', 'video_enabled', $videoSection['video_enabled'], $expert, 'expert', 'experimental'));

        $customEmpty = ['view' => 'custom', 'custom_fields' => [], 'experimental_settings' => false];
        self::assertFalse(AdminPanelViewHelper::isSectionVisible('video', $videoSection, $customEmpty));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('video', 'video_enabled', $videoSection['video_enabled'], $customEmpty, 'expert', 'experimental'));

        $customExpEnabled = ['view' => 'custom', 'custom_fields' => [], 'experimental_settings' => true];
        self::assertTrue(AdminPanelViewHelper::isSectionVisible('video', $videoSection, $customExpEnabled));

        $customStarred = ['view' => 'custom', 'custom_fields' => ['video.enabled'], 'experimental_settings' => false];
        self::assertTrue(AdminPanelViewHelper::isSectionVisible('video', $videoSection, $customStarred));
    }

    public function testCustomViewWithEmptyFieldsShowsAllNonExperimentalSettings(): void
    {
        $adminPanel = ['view' => 'custom', 'custom_fields' => [], 'experimental_settings' => false];

        self::assertTrue(AdminPanelViewHelper::isSettingVisible('logo', 'path', ['name' => 'logo[path]', 'view' => 'basic'], $adminPanel));
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('commands', 'take', ['name' => 'commands[take]', 'view' => 'expert'], $adminPanel));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('video', 'test', ['name' => 'video[test]', 'view' => 'experimental'], $adminPanel));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('general', 'webserver_url', ['name' => 'webserver[url]', 'type' => 'hidden'], $adminPanel));

        $adminPanel['experimental_settings'] = true;
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('video', 'test', ['name' => 'video[test]', 'view' => 'experimental'], $adminPanel));
    }

    public function testCustomViewWithSelectedFieldsFiltersAndPreventsLockout(): void
    {
        $adminPanel = [
            'view' => 'custom',
            'custom_fields' => ['logo.path', 'print.qrSize'],
            'experimental_settings' => false,
        ];

        self::assertTrue(AdminPanelViewHelper::isSettingVisible('general', 'adminpanel_view', ['name' => 'adminpanel[view]', 'view' => 'basic'], $adminPanel));
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('logo', 'path', ['name' => 'logo[path]', 'view' => 'expert'], $adminPanel));
        self::assertTrue(AdminPanelViewHelper::isSettingVisible('print', 'qrSize', ['name' => 'print[qrSize]', 'view' => 'advanced'], $adminPanel));
        self::assertFalse(AdminPanelViewHelper::isSettingVisible('picture', 'frame', ['name' => 'picture[frame]', 'view' => 'basic'], $adminPanel));
    }

    public function testSectionVisibilityInCustomViewDependsOnVisibleChildren(): void
    {
        $adminPanel = [
            'view' => 'custom',
            'custom_fields' => ['print.qrSize'],
            'experimental_settings' => false,
        ];

        $generalFields = [
            'view' => 'basic',
            'adminpanel_view' => ['name' => 'adminpanel[view]', 'view' => 'basic'],
        ];
        $printFields = [
            'view' => 'basic',
            'qr_size' => ['name' => 'print[qrSize]', 'view' => 'advanced'],
        ];
        $logoFields = [
            'view' => 'basic',
            'path' => ['name' => 'logo[path]', 'view' => 'basic'],
        ];

        self::assertTrue(AdminPanelViewHelper::isSectionVisible('general', $generalFields, $adminPanel));
        self::assertTrue(AdminPanelViewHelper::isSectionVisible('print', $printFields, $adminPanel));
        self::assertFalse(AdminPanelViewHelper::isSectionVisible('logo', $logoFields, $adminPanel));
    }

    public function testRealConfigsetupHasUniqueSettingIds(): void
    {
        $configsetup = require __DIR__ . '/../../../lib/configsetup.inc.php';
        $seen = [];
        foreach ($configsetup as $section => $fields) {
            foreach ($fields as $key => $setting) {
                if (in_array($key, ['platform', 'view'], true) || !is_array($setting)) {
                    continue;
                }
                $id = AdminPanelViewHelper::getSettingId((string) $section, (string) $key, $setting);
                self::assertMatchesRegularExpression(AdminPanelViewHelper::SETTING_ID_PATTERN, $id, "$section:$key");
                self::assertArrayNotHasKey($id, $seen, "Duplicate setting ID $id ($section:$key vs " . ($seen[$id] ?? '') . ')');
                $seen[$id] = "$section:$key";
            }
        }
        self::assertNotEmpty($seen);
    }
}
