<?php

use Photobooth\Image;
use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;

$positionSaved = ($_SESSION['testTextPositionSaved'] ?? null) === $positionPage;
if ($positionSaved) {
    unset($_SESSION['testTextPositionSaved']);
}
[$imageWidth, $imageHeight] = $previewDimensions ?? getimagesize($vars['tmpFile']);
$previewImageUrl ??= PathUtility::getPublicPath($vars['tmpFile']);
$textNumberLimits ??= TEST_TEXT_NUMBER_LIMITS;
$configurationRevision = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    ? readTestConfigurationRevision()
    : ConfigurationService::getInstance()->getConfigurationRevision();
?>
<form method="post" id="test-text-position"<?=($allowTextOnlyPreview ?? false) ? ' data-text-only-preview' : ''?>>
    <input type="hidden" name="csrf" value="<?=htmlspecialchars($_SESSION['csrf'])?>">
    <input type="hidden" name="target" value="<?=htmlspecialchars($positionTarget)?>">
    <input type="hidden" name="configuration_revision" value="<?=htmlspecialchars($configurationRevision)?>">
    <?php if ($positionPage === 'photo'): ?>
        <input type="hidden" name="demo_image" value="<?=htmlspecialchars($demoImage)?>">
        <input type="hidden" name="preview_width" value="<?=$imageWidth?>">
        <input type="hidden" name="preview_height" value="<?=$imageHeight?>">
        <?php foreach ($textGeometry as $key => $value): ?>
            <input type="hidden" name="preview_text_<?=$key?>" value="<?=$value?>">
        <?php endforeach; ?>
    <?php endif; ?>
    <div class="test-text-position-preview">
        <?php if ($positionEditable): ?>
            <span class="test-text-position-axis test-text-position-axis-y" aria-hidden="true">
                <span>Y</span>
                <span data-axis-value="locationy"><?=$positionY?></span>
            </span>
        <?php endif; ?>
        <div class="test-print-guides relative border border-solid border-black overflow-hidden" style="--print-guide-vertical-bleed: <?=Image::PRINT_GUIDE_VERTICAL_BLEED * 100?>%">
            <img data-preview-image data-x="<?=$positionX?>" data-y="<?=$positionY?>" src="<?=htmlspecialchars($previewImageUrl)?>" alt="<?=htmlspecialchars($languageService->translate($positionPage === 'photo' ? 'pictureTest' : 'collageTest'))?>" draggable="false" style="display:block;<?=$positionEditable ? 'cursor:grab;touch-action:none;' : ''?>">
            <?php if ($positionEditable && isset($previewTextUrl)): ?>
                <img data-preview-text src="<?=htmlspecialchars($previewTextUrl)?>" alt="" style="position:absolute;inset:0;width:100%;height:100%;pointer-events:none">
            <?php endif; ?>
            <?php if ($positionEditable): ?>
                <div class="absolute inset-0 z-20 pointer-events-none" data-preview-loading data-busy="<?=htmlspecialchars($languageService->translate('busy'))?>" data-saving="<?=htmlspecialchars($languageService->translate('saving'))?>" data-loading="<?=htmlspecialchars($languageService->translate('configuration_loading'))?>" hidden>
                    <div class="grid h-full place-items-center bg-black/30">
                        <div class="flex items-center gap-2 rounded-md bg-white px-4 py-2 text-sm text-brand-1">
                            <?=getLoader()?>
                            <span role="status"><?=$languageService->translate('busy')?></span>
                        </div>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($positionEditable): ?>
            <span class="test-text-position-axis test-text-position-axis-x" aria-hidden="true">
                <span>X</span>
                <span data-axis-value="locationx"><?=$positionX?></span>
            </span>
        <?php endif; ?>
    </div>
    <?php if ($positionEditable): ?>
        <?php foreach (['x' => [$positionX, $imageWidth], 'y' => [$positionY, $imageHeight]] as $axis => [$coordinate, $imageSize]): ?>
            <?php [$min, $max] = $textNumberLimits['location' . $axis]; ?>
            <div class="flex gap-2 items-center my-2">
                <label for="test-position-range-<?=$axis?>"><?=strtoupper($axis)?></label>
                <input class="w-full" id="test-position-range-<?=$axis?>" type="range" min="0" max="<?=$imageSize - 1?>" value="<?=$coordinate?>" data-coordinate="location<?=$axis?>">
                <input class="border rounded px-2 py-1 w-24" aria-label="<?=strtoupper($axis)?>" type="number" name="location<?=$axis?>" required min="<?=$min?>" max="<?=$max?>" value="<?=$coordinate?>">
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
    <div class="flex flex-wrap gap-2 my-2">
        <?php if ($positionEditable): ?>
            <?php foreach ([
                'x' => ['Horizontal', 'align_horizontal_center'],
                'y' => ['Vertical', 'align_vertical_center'],
                'xy' => ['Both', 'filter_center_focus'],
                'top' => ['Top', 'vertical_align_top'],
                'bottom' => ['Bottom', 'vertical_align_bottom'],
            ] as $position => [$direction, $icon]): ?>
                <?php $label = htmlspecialchars($languageService->translate('testCenterText' . $direction)); ?>
                <button class="<?=ADMIN_BUTTON_CLASSES?> w-12" type="button" data-center-text="<?=$position?>" aria-label="<?=$label?>" title="<?=$label?>">
                    <span class="material-icons" aria-hidden="true"><?=$icon?></span>
                </button>
            <?php endforeach; ?>
        <?php endif; ?>
        <?php $printGuidesLabel = htmlspecialchars($languageService->translate('testShowPrintGuides')); ?>
        <div>
            <input class="sr-only" type="checkbox" id="test-show-print-guides" autocomplete="off" aria-label="<?=$printGuidesLabel?>">
            <label class="<?=ADMIN_BUTTON_CLASSES?> w-12" for="test-show-print-guides" title="<?=$printGuidesLabel?>">
                <span class="material-icons" aria-hidden="true">grid_on</span>
            </label>
        </div>
    </div>
    <?php if ($positionEditable): ?>
        <?php foreach ($textLines as $index => $line): ?>
            <label class="flex flex-col my-2">
                <?=$languageService->translate('pictures:textonpicture_line' . ($index + 1))?>
                <input class="border rounded px-2 py-1" type="text" name="line<?=$index + 1?>" maxlength="500" value="<?=htmlspecialchars((string) $line)?>">
            </label>
        <?php endforeach; ?>
        <div class="flex flex-wrap gap-2 my-2">
            <?php foreach ($textDimensions as $key => $value): ?>
                <?php [$min, $max] = $textNumberLimits[$key]; ?>
                <label class="flex flex-col">
                    <?=$languageService->translate('pictures:textonpicture_' . $key)?>
                    <?=$key === 'rotation' ? '(°)' : ''?>
                    <input class="border rounded px-2 py-1 w-24" type="number" name="<?=$key?>" required min="<?=$min?>" max="<?=$max?>" value="<?=$value?>">
                </label>
            <?php endforeach; ?>
        </div>
        <?php if ($positionPage === 'photo'): ?>
            <label class="inline-flex items-center gap-2 cursor-pointer my-2">
                <input type="hidden" name="picture[extend_by_frame]" value="false">
                <input class="sr-only peer" type="checkbox" role="switch" name="picture[extend_by_frame]" value="true" data-extend-by-frame <?=$picture['extend_by_frame'] ? 'checked' : ''?>>
                <span class="relative w-11 h-6 rounded-full bg-gray-300 peer-checked:bg-blue-600 peer-focus-visible:ring-2 peer-focus-visible:ring-blue-300 after:content-[''] after:absolute after:top-[2px] after:left-[2px] after:bg-white after:rounded-full after:h-5 after:w-5 after:transition-transform peer-checked:after:translate-x-full" aria-hidden="true"></span>
                <span><?=$languageService->translate('pictures:picture_extend_by_frame')?></span>
            </label>
            <div class="flex flex-wrap gap-2 my-2">
                <?php foreach (TEST_PICTURE_FRAME_SIDES as $side): ?>
                    <?php $key = 'frame_' . $side . '_percentage'; ?>
                    <label class="flex flex-col">
                        <?=$languageService->translate('testPictureFrame' . ucfirst($side))?> (%)
                        <input class="border rounded px-2 py-1 w-24" type="number" name="picture[<?=$key?>]" required min="0" max="<?=max(TEST_PICTURE_FRAME_MAX, $picture[$key])?>" value="<?=$picture[$key]?>">
                    </label>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php
        $aiTestThemes = [];
        if (!empty($config['ai']['enabled'])) {
            $aiActive = \Photobooth\Ai\ThemeSorter::normalizeActiveThemeIds(
                is_array($config['ai']['active_themes'] ?? null) ? $config['ai']['active_themes'] : [],
            );
            foreach (\Photobooth\Ai\AiRuntime::themeManager()->loadThemes(true) as $aiTheme) {
                if ($aiActive === [] || in_array((string) $aiTheme['id'], $aiActive, true)) {
                    $aiTestThemes[] = $aiTheme;
                }
            }
            $aiTestThemes = \Photobooth\Ai\ThemeSorter::sort(
                $aiTestThemes,
                (string) ($config['ai']['sort_mode'] ?? \Photobooth\Ai\ThemeSorter::MODE_MANUAL),
                \Photobooth\Ai\AiRuntime::themeUsage(),
                $aiActive,
            );
        }
        ?>
        <?php if ($aiTestThemes !== []): ?>
            <div class="flex flex-wrap items-center gap-2 mt-4" data-ai-test data-ai-style="<?=htmlspecialchars($positionPage)?>" data-endpoint="<?=htmlspecialchars(PathUtility::getPublicPath('api/ai/test.php'))?>" data-csrf="<?=htmlspecialchars($_SESSION['csrf'])?>" data-error="<?=htmlspecialchars($languageService->translate('error'))?>" data-busy="<?=htmlspecialchars($languageService->translate('busy'))?>">
                <select class="border rounded px-2 py-2" data-ai-theme aria-label="<?=htmlspecialchars($languageService->translate('testAiTheme'))?>">
                    <?php foreach ($aiTestThemes as $aiTheme): ?>
                        <option value="<?=htmlspecialchars((string) $aiTheme['id'])?>"><?=htmlspecialchars((string) $aiTheme['name'])?></option>
                    <?php endforeach; ?>
                </select>
                <button class="<?=ADMIN_BUTTON_CLASSES?> px-4 disabled:opacity-60 disabled:cursor-not-allowed" type="button" data-ai-generate><?=$languageService->translate('testAi')?></button>
                <button class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?> px-4 disabled:opacity-60 disabled:cursor-not-allowed" type="button" data-ai-original><?=$languageService->translate('testAiOriginal')?></button>
            </div>
            <script src="<?=$assetService->getUrl('resources/js/test-ai.js')?>"></script>
        <?php endif; ?>
        <div class="flex flex-wrap gap-2 mt-4">
            <input type="hidden" name="position_action" value="save">
            <a class="<?=ADMIN_SECONDARY_BUTTON_CLASSES?>" data-discard-position href="<?=htmlspecialchars(PathUtility::getPublicPath('test/' . $positionPage . '.php'))?>">
                <?=htmlspecialchars($languageService->translate('configuration_discard_changes'))?>
            </a>
            <button class="<?=ADMIN_BUTTON_CLASSES?> px-4 disabled:opacity-60 disabled:cursor-not-allowed" type="submit" data-save-position><?=$languageService->translate('save')?></button>
        </div>
        <?php if (http_response_code() === 409): ?>
            <p class="mt-2" role="alert">
                <?=$languageService->translate('configurationChangedReload')?>
                <a class="underline" href="<?=htmlspecialchars(PathUtility::getPublicPath('test/' . $positionPage . '.php'))?>"><?=$languageService->translate('reload')?></a>
            </p>
        <?php endif; ?>
        <p class="mt-2" role="status" data-preview-status data-error="<?=htmlspecialchars($languageService->translate('error'))?>" data-no-text="<?=htmlspecialchars($languageService->translate('testCenterTextEmpty'))?>"><?=$positionSaved ? $languageService->translate('testTextPositionSaved') : ''?></p>
        <script src="<?=$assetService->getUrl('resources/js/test-text-position.js')?>"></script>
    <?php endif; ?>
</form>
