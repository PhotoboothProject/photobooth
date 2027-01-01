$(function () {
    const $inputsContainer = $('#admin-custom-fields-inputs');
    const $presentInput = $('#admin-custom-fields-present');
    const $form = $inputsContainer.closest('form');
    const $viewSelect = $('select[name="adminpanel[view]"]');
    const $toolbar = $('#custom-view-toolbar');
    const $countEl = $('#custom-view-count');
    const $toggleAllBtn = $('#custom-view-toggle-btn');

    if ($inputsContainer.length === 0 || $form.length === 0) {
        return;
    }

    const addTemplate = $form.attr('data-custom-view-add') || 'Add %s to Custom View';
    const removeTemplate = $form.attr('data-custom-view-remove') || 'Remove %s from Custom View';
    const showAllLabel = $form.attr('data-custom-view-show-all') || 'Show all settings';
    const showSelectedLabel = $form.attr('data-custom-view-show-selected') || 'Show custom view only';
    const countTemplate = $form.attr('data-custom-view-count') || 'Custom View: %d selected';
    const countEmptyLabel = $form.attr('data-custom-view-count-empty') || 'Custom View: all settings shown';
    const initialView = String($viewSelect.val() || '');
    const selectedFields = new Set();

    $inputsContainer.find('input[name="adminpanel[custom_fields][]"]').each(function () {
        const val = String($(this).val() || '').trim();
        if (val !== '') {
            selectedFields.add(val);
        }
    });

    let showingAll = false;

    function syncHiddenInputs() {
        $inputsContainer.find('input[name="adminpanel[custom_fields][]"]').remove();
        const sorted = Array.from(selectedFields).sort();
        sorted.forEach(function (fieldId) {
            $('<input>', {
                type: 'hidden',
                name: 'adminpanel[custom_fields][]',
                value: fieldId
            }).appendTo($inputsContainer);
        });
        $presentInput.trigger('change');
    }

    function updateToolbar() {
        const count = selectedFields.size;
        const isCustomSelected = String($viewSelect.val() || '') === 'custom';
        const showToolbar = isCustomSelected || count > 0;
        $toolbar.toggleClass('hidden', !showToolbar);
        $countEl.text(count === 0 ? countEmptyLabel : countTemplate.replace('%d', String(count)));

        const canToggleAll =
            initialView === 'custom' &&
            $('.adminSettingCard[data-default-hidden="1"][data-experimental-hidden="0"]').not(
                '[data-setting-type="hidden"]'
            ).length > 0;
        $toggleAllBtn.toggleClass('hidden', !canToggleAll);
        $toggleAllBtn.attr('aria-pressed', showingAll ? 'true' : 'false');
        $toggleAllBtn.text(showingAll ? showSelectedLabel : showAllLabel);
    }

    function updateButtonState($button, isSelected) {
        const settingLabel = String($button.attr('data-setting-label') || '');
        const label = (isSelected ? removeTemplate : addTemplate).replace('%s', settingLabel);
        $button.toggleClass('isSelected', isSelected);
        $button.attr('aria-pressed', isSelected ? 'true' : 'false');
        $button.attr('aria-label', label);
        $button.attr('title', label);
        const $icon = $button.find('i');
        $icon.toggleClass('fa-solid', isSelected).toggleClass('fa-regular', !isSelected);
    }

    function applyShowAllState() {
        const hasFilter = selectedFields.size > 0;

        $('.adminSettingCard').each(function () {
            const $card = $(this);
            if ($card.attr('data-setting-type') === 'hidden') {
                return;
            }
            const settingId = String($card.attr('data-setting-id') || '');
            const experimentalHidden = $card.attr('data-experimental-hidden') === '1';

            if (showingAll) {
                if (!experimentalHidden) {
                    $card.removeClass('hidden');
                }
                return;
            }

            if (settingId === 'adminpanel.view') {
                $card.removeClass('hidden');
            } else if (!hasFilter) {
                $card.toggleClass('hidden', experimentalHidden);
            } else {
                $card.toggleClass('hidden', !selectedFields.has(settingId));
            }
        });

        $('.adminSection').each(function () {
            const $section = $(this);
            const experimentalHidden = $section.attr('data-experimental-hidden') === '1';
            const sectionKey = $section.attr('data-section');
            const $navItem = sectionKey ? $(document.getElementById('nav-' + sectionKey)) : $();
            const hasVisibleCard = $section.find('.adminSettingCard').not('.hidden').length > 0;
            const isHidden = showingAll ? experimentalHidden : !hasVisibleCard;

            $section.toggleClass('hidden', isHidden).toggleClass('visible', !isHidden);
            if ($navItem.length > 0) {
                $navItem.toggleClass('hidden', isHidden);
            }
        });

        const $activeNav = $('.navItem.isActive');
        if ($activeNav.length === 0 || $activeNav.hasClass('hidden')) {
            const $firstVisible = $('.navItem').not('.hidden').first();
            $('.navItem').removeClass('isActive');
            if ($firstVisible.length > 0) {
                $firstVisible.addClass('isActive');
                $('#activeTabLabel').html($firstVisible.find('.naviLabel').html());
            }
        }
    }

    $(document).on('click', '.adminCustomFieldToggle', function () {
        const $button = $(this);
        const fieldId = String($button.attr('data-custom-field-toggle') || '').trim();
        if (fieldId === '') {
            return;
        }
        const willSelect = !selectedFields.has(fieldId);
        if (willSelect) {
            selectedFields.add(fieldId);
        } else {
            selectedFields.delete(fieldId);
        }
        updateButtonState($button, willSelect);
        syncHiddenInputs();
        updateToolbar();
    });

    $toggleAllBtn.on('click', function () {
        showingAll = !showingAll;
        applyShowAllState();
        updateToolbar();
    });

    $viewSelect.on('change', updateToolbar);
    updateToolbar();
});
