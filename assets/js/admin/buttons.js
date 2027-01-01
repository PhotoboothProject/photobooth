/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools shellCommand csrf openToast */
$(function () {
    // Highlight save button on form changes
    const $saveButton = $('#save-admin-btn');
    const $pageLoader = $('.pageLoader');
    const initialSerialized = $('form').serialize();

    $(document).on('change input', 'form :input', function () {
        const currentSerialized = $('form').serialize();

        if (currentSerialized !== initialSerialized) {
            $saveButton.addClass('isDirty');
        } else {
            $saveButton.removeClass('isDirty');
        }
    });

    $('#discard-admin-btn').on('click', function () {
        if ($saveButton.prop('disabled') || $pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }
        $pageLoader.addClass('isActive').find('label').text(this.form.dataset.loading);
        window.location.reload();
    });

    $('#reset-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);
        if (elem.hasClass('saving')) {
            return;
        }
        const msg = photoboothTools.getTranslation('really_delete');
        const really = confirm(msg);
        if (really) {
            elem.addClass('saving');
            // show loader
            $('.pageLoader').addClass('isActive');
            $('.pageLoader').find('label').text(photoboothTools.getTranslation('loading'));

            const data = new FormData(document.querySelector('form'));
            data.append('type', 'reset');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            fetch('../api/admin.php', {
                method: 'POST',
                body: data
            })
                .then((response) => response.json().then((body) => ({ ok: response.ok, body })))
                .then(({ ok, body }) => {
                    if (ok && body.status === 'success') {
                        window.location.reload();
                    } else {
                        photoboothTools.console.logDev(body.message);
                        $('.pageLoader').removeClass('isActive');
                        elem.removeClass('saving');
                        openToast(body.message || elem.find('.error').text().trim(), 'isError', 5000);
                    }
                })
                .catch((error) => {
                    photoboothTools.console.logDev('Error:', error);
                    $('.pageLoader').removeClass('isActive');
                    elem.removeClass('saving');
                    openToast(
                        photoboothTools.getTranslation('reset:failed') || elem.find('.error').text().trim(),
                        'isError',
                        5000
                    );
                });
        }
    });

    $saveButton.on('click', async function (e) {
        e.preventDefault();

        if ($pageLoader.is('.isActive, [data-loading-config]')) {
            return;
        }

        const form = this.form;
        $pageLoader.addClass('isActive').find('label').text(form.dataset.saving);
        this.disabled = true;

        const request = new AbortController();
        const timeout = window.setTimeout(() => request.abort(), 30000);
        let result;
        try {
            const data = new FormData(form);
            data.append('type', 'config');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            const response = await fetch(environment.publicFolders.api + '/admin.php', {
                method: 'POST',
                body: data,
                signal: request.signal
            });
            result = await response.json();
            if (response.ok && result?.status === 'success') {
                window.location.reload();
                return;
            }
        } catch (error) {
            photoboothTools.console.logDev('Error:', error);
        } finally {
            window.clearTimeout(timeout);
        }

        $pageLoader.removeClass('isActive');
        this.disabled = false;
        openToast(result?.message || form.dataset.saveError, 'isError', 5000);
    });

    $('#screensaver-preview-btn').on('click', function (e) {
        e.preventDefault();
        window.open('../?screensaverPreview=1', '_blank');
        return false;
    });

    $('#qr-preview-btn').on('click', function (e) {
        e.preventDefault();
        window.open('../view.php?preview=1', '_blank', 'noopener');
        return false;
    });

    $('#layout-generator').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/generator');

        return false;
    });

    // keep the default port in sync with the selected connection type
    $('[name="ftp[type]"]').on('change', function () {
        const defaultPorts = { ftp: '21', sftp: '22' };
        const port = $('[name="ftp[port]"]');
        const newPort = defaultPorts[$(this).val()];
        const current = String(port.val());
        if (newPort && (current === '' || Object.values(defaultPorts).includes(current))) {
            port.val(newPort);
        }
    });

    const remotePassword = $('[name="ftp[password]"]');
    const savedRemotePassword = remotePassword.val();
    const remotePassphrase = $('[name="ftp[passphrase]"]');
    const savedRemotePassphrase = remotePassphrase.val();
    $('[name="ftp[host]"], [name="ftp[username]"], [name="ftp[type]"], [name="ftp[port]"]').on('change', () => {
        if (remotePassword.val() === savedRemotePassword) {
            remotePassword.val('');
        }
        if (remotePassphrase.val() === savedRemotePassphrase) {
            remotePassphrase.val('');
        }
    });
    $('[name="ftp[private_key]"]').on('change', () => {
        if (remotePassphrase.val() === savedRemotePassphrase) {
            remotePassphrase.val('');
        }
    });
    $('#ai-manager').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/ai/');

        return false;
    });

    // Model pickers share the provider catalog and preserve the exact ID submitted by the form.
    const aiModelInput = document.querySelector('input[name="ai[model]"]');
    if (aiModelInput) {
        const labels = {
            load: 'Load available models',
            imageLabel: 'Image model',
            textLabel: 'Text model',
            search: 'Search models',
            choose: 'Select a model',
            manual: 'Enter model ID',
            list: 'Choose from list',
            image: 'Image models',
            text: 'Text models',
            other: 'Other models',
            noMatches: 'No matching models',
            available: '{count} models available',
            loadError: 'Could not load models.',
            saveProvider: 'Save the provider settings before loading models.'
        };

        function parseData(value, fallback) {
            try {
                return JSON.parse(value) ?? fallback;
            } catch {
                return fallback;
            }
        }

        Object.assign(labels, parseData(aiModelInput.dataset.modelPickerLabels, {}));

        function modelType(id, details) {
            if (details.kind === 'image' || details.kind === 'text' || details.kind === 'other') {
                return details.kind;
            }
            if (
                /(?:^|[\s/_-])(audio|video|speech|tts|transcribe|embedding|moderation|rerank|realtime)(?:$|[\s/_-])/i.test(
                    id
                )
            ) {
                return 'other';
            }
            if (/(?:^|[\s/_-])(image|images|img2img)(?:$|[\s/_-])/i.test(id)) {
                return 'image';
            }
            return /(?:^|[\s/_-])(text|chat|instruct)(?:$|[\s/_-])/i.test(id) ? 'text' : 'other';
        }

        function createModelPicker(input, selectId, loadId, preferredType) {
            const fieldLabel = preferredType === 'image' ? labels.imageLabel : labels.textLabel;
            const box = input.parentElement;
            let models = [];
            let dropdownVisible = false;

            const row = document.createElement('div');
            row.className = 'flex items-center gap-2 w-full mt-auto';

            const select = document.createElement('select');
            select.id = selectId;
            select.setAttribute('aria-label', fieldLabel);

            const trigger = document.createElement('button');
            trigger.type = 'button';
            trigger.id = selectId + '-trigger';
            trigger.className =
                'hidden flex flex-1 items-center justify-between gap-2 min-w-0 h-10 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-2 bg-white text-sm text-left cursor-pointer';
            trigger.setAttribute('aria-haspopup', 'dialog');
            trigger.setAttribute('aria-expanded', 'false');
            const triggerLabel = document.createElement('span');
            triggerLabel.className = 'truncate';
            const caret = document.createElement('i');
            caret.className = 'fa fa-chevron-down text-xs';
            caret.setAttribute('aria-hidden', 'true');
            trigger.append(triggerLabel, caret);

            const panel = document.createElement('div');
            panel.id = selectId + '-dropdown';
            panel.setAttribute('popover', 'auto');
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-label', fieldLabel);
            panel.className =
                'fixed inset-auto m-0 p-2 rounded-md border border-gray-300 bg-white text-gray-900 shadow-lg overflow-auto';
            const supportsPopup = typeof panel.showPopover === 'function';
            trigger.setAttribute('popovertarget', panel.id);

            const search = document.createElement('input');
            search.type = 'search';
            search.id = selectId + '-search';
            search.placeholder = labels.search;
            search.setAttribute('aria-label', fieldLabel + ' · ' + labels.search);
            search.setAttribute('aria-controls', select.id);
            search.className =
                'w-full h-10 mb-2 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-3 text-sm';

            input.setAttribute('aria-label', fieldLabel);
            input.classList.add('flex-1', 'min-w-0');
            input.classList.remove('mt-auto');

            const load = document.createElement('button');
            load.type = 'button';
            load.id = loadId;
            load.title = labels.load;
            load.setAttribute('aria-label', labels.load);
            load.className =
                'shrink-0 w-10 h-10 rounded-md border-2 border-brand-1 text-brand-1 flex items-center justify-center hover:bg-brand-1 hover:text-white transition cursor-pointer';
            load.innerHTML = '<i class="fa fa-sync" aria-hidden="true"></i>';

            const detail = document.createElement('p');
            detail.id = selectId + '-details';
            detail.className = 'hidden mt-1 text-xs text-gray-600 break-all';
            trigger.setAttribute('aria-describedby', detail.id);

            const footer = document.createElement('div');
            footer.className = 'mt-1 flex items-center justify-between gap-2 min-h-[1rem]';
            const status = document.createElement('span');
            status.className = 'text-xs text-gray-600';
            status.setAttribute('role', 'status');

            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'hidden text-xs text-gray-600 underline cursor-pointer shrink-0';
            footer.append(status, toggle);
            if (supportsPopup) {
                select.size = 8;
                select.className = 'block w-full rounded-md border border-gray-300 text-sm';
                panel.append(search, select);
                row.append(input, trigger, load);
                box.append(row, detail, footer, panel);
            } else {
                select.className =
                    'hidden flex-1 min-w-0 h-10 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-2 bg-white text-sm';
                row.append(input, select, load);
                box.append(row, detail, footer);
            }

            function showDetails() {
                const id = input.value.trim();
                const model = models.find((item) => item.id === id);
                const visibleId = model?.label !== id || select.value !== id ? id : '';
                detail.textContent = [visibleId, model?.resolutions.join(', ')].filter(Boolean).join(' · ');
                detail.classList.toggle('hidden', !dropdownVisible || !detail.textContent);
                triggerLabel.textContent = model?.label || id || labels.choose;
                trigger.title = triggerLabel.textContent;
                trigger.setAttribute('aria-label', fieldLabel + ' · ' + triggerLabel.textContent);
            }

            function renderOptions() {
                const selected = input.value.trim();
                const query = search.value.trim().toLowerCase();
                const matches = models.filter((model) => model.searchText.includes(query));
                const labelCounts = new Map();
                matches.forEach(({ label }) => labelCounts.set(label, (labelCounts.get(label) || 0) + 1));
                select.replaceChildren();
                if (!query) {
                    select.add(new Option(labels.choose, ''));
                }
                const types = preferredType === 'image' ? ['image', 'text', 'other'] : ['text', 'image', 'other'];
                for (const type of types) {
                    const group = document.createElement('optgroup');
                    group.label = labels[type];
                    for (const model of matches) {
                        if (model.type === type) {
                            const label =
                                labelCounts.get(model.label) > 1 ? model.label + ' · ' + model.id : model.label;
                            group.append(new Option(label, model.id));
                        }
                    }
                    if (group.childElementCount > 0) {
                        select.append(group);
                    }
                }
                if (query && matches.length === 0) {
                    const hint = new Option(labels.noMatches, '');
                    hint.disabled = true;
                    select.add(hint);
                }
                if (!query && selected && !matches.some((model) => model.id === selected)) {
                    select.add(new Option(selected, selected));
                }
                select.value = selected;
                if (select.selectedIndex === -1 && !query) {
                    select.value = '';
                }
                showDetails();
            }

            function useDropdown(active) {
                dropdownVisible = active;
                (supportsPopup ? trigger : select).classList.toggle('hidden', !active);
                if (supportsPopup && !active && panel.matches(':popover-open')) {
                    panel.hidePopover();
                }
                input.classList.toggle('hidden', active);
                toggle.classList.toggle('hidden', models.length === 0);
                toggle.textContent = active ? labels.manual : labels.list;
                showDetails();
            }

            function chooseModel() {
                const option = select.options[select.selectedIndex];
                if (!option || option.disabled) {
                    return;
                }
                input.value = select.value;
                input.dispatchEvent(new Event('change', { bubbles: true }));
                showDetails();
                if (supportsPopup && panel.matches(':popover-open')) {
                    panel.hidePopover();
                    trigger.focus();
                }
            }

            if (supportsPopup) {
                let keyboardNavigation = false;
                const navigationKeys = [
                    'ArrowUp',
                    'ArrowDown',
                    'ArrowLeft',
                    'ArrowRight',
                    'Home',
                    'End',
                    'PageUp',
                    'PageDown'
                ];

                function positionDropdown() {
                    if (!panel.matches(':popover-open')) {
                        return;
                    }
                    const rect = trigger.getBoundingClientRect();
                    const width = Math.min(Math.max(rect.width, 280), window.innerWidth - 16);
                    const left = Math.min(rect.left, window.innerWidth - width - 8);
                    const below = window.innerHeight - rect.bottom - 8;
                    const above = rect.top - 8;
                    const openAbove = below < panel.scrollHeight && above > below;
                    panel.style.width = width + 'px';
                    panel.style.left = Math.max(8, left) + 'px';
                    panel.style.maxHeight = Math.max(0, openAbove ? above : below) + 'px';
                    panel.style.top = (openAbove ? rect.top - panel.offsetHeight - 4 : rect.bottom + 4) + 'px';
                }

                panel.addEventListener('toggle', () => {
                    const open = panel.matches(':popover-open');
                    trigger.setAttribute('aria-expanded', String(open));
                    if (open) {
                        search.value = '';
                        renderOptions();
                        positionDropdown();
                        search.focus();
                    }
                });
                window.addEventListener('resize', positionDropdown);
                document.addEventListener('scroll', positionDropdown, true);
                search.addEventListener('input', renderOptions);
                search.addEventListener('keydown', (event) => {
                    if (event.key === 'Enter' || event.key === 'ArrowDown') {
                        event.preventDefault();
                        select.focus();
                    }
                });
                select.addEventListener('change', () => {
                    if (!keyboardNavigation) {
                        chooseModel();
                    }
                });
                select.addEventListener('keydown', (event) => {
                    keyboardNavigation = navigationKeys.includes(event.key);
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        chooseModel();
                    }
                });
                select.addEventListener('keyup', () => {
                    keyboardNavigation = false;
                });
                select.addEventListener('blur', () => {
                    keyboardNavigation = false;
                });
            } else {
                select.addEventListener('change', chooseModel);
            }

            toggle.addEventListener('click', () => {
                const showList = !dropdownVisible;
                if (showList) {
                    search.value = '';
                    renderOptions();
                }
                useDropdown(showList);
                (showList ? (supportsPopup ? trigger : select) : input).focus();
            });

            return {
                load,
                status,
                setLoading(active) {
                    load.disabled = active;
                    load.querySelector('i').classList.toggle('fa-spin', active);
                },
                setModels(nextModels) {
                    models = nextModels;
                    search.value = '';
                    if (models.length > 0) {
                        renderOptions();
                    } else {
                        select.replaceChildren();
                    }
                    useDropdown(models.length > 0);
                }
            };
        }

        const providerSelect = document.querySelector('select[name="ai[provider]"]');
        const baseUrlInput = document.querySelector('input[name="ai[base_url]"]');
        const apiKeyInput = document.querySelector('input[name="ai[api_key]"]');
        const aiTextModelInput = document.querySelector('input[name="ai[text_model]"]');
        let currentProvider = providerSelect?.value;
        let providerChanged = false;
        const pickers = [createModelPicker(aiModelInput, 'ai-model-select', 'ai-load-models', 'image')];
        if (aiTextModelInput) {
            pickers.push(createModelPicker(aiTextModelInput, 'ai-text-model-select', 'ai-load-text-models', 'text'));
        }

        const normalizeBaseUrl = (value) =>
            String(value || '')
                .trim()
                .replace(/\/+$/, '');
        let cached = {
            ids: parseData(aiModelInput.dataset.cachedModels, []),
            details: parseData(aiModelInput.dataset.cachedModelDetails, {}),
            driver: aiModelInput.dataset.cachedModelsProvider || '',
            baseUrl: normalizeBaseUrl(aiModelInput.dataset.cachedModelsBaseUrl)
        };

        function setLoadStatus(message, className = 'text-xs text-gray-600') {
            pickers.forEach(({ status }) => {
                status.textContent = message;
                status.className = className;
            });
        }

        function showCatalog(budget = '') {
            const isCurrent =
                cached.driver === providerSelect?.value && cached.baseUrl === normalizeBaseUrl(baseUrlInput?.value);
            const ids = isCurrent && Array.isArray(cached.ids) ? cached.ids : [];
            const details = cached.details || {};
            const models = ids.map((id) => {
                const entry = Object.prototype.hasOwnProperty.call(details, id) ? details[id] || {} : {};
                const label = typeof entry.name === 'string' && entry.name.trim() ? entry.name.trim() : id;
                const resolutions = Array.isArray(entry.resolutions) ? entry.resolutions : [];
                return {
                    id,
                    label,
                    type: modelType(id, entry),
                    resolutions,
                    searchText: (label + ' ' + id).toLowerCase()
                };
            });
            pickers.forEach((picker) => picker.setModels(models));
            const status = models.length ? labels.available.replace('{count}', String(models.length)) : '';
            setLoadStatus([status, isCurrent ? budget : ''].filter(Boolean).join(' · '));
        }

        providerSelect?.addEventListener('change', () => {
            if (providerSelect.value === currentProvider) {
                return;
            }
            currentProvider = providerSelect.value;
            providerChanged = true;
            [aiModelInput, aiTextModelInput, baseUrlInput, apiKeyInput].forEach((field) => {
                if (field) {
                    field.value = '';
                }
            });
            cached = { ids: [], details: {}, driver: '', baseUrl: '' };
            showCatalog();
            setLoadStatus(labels.saveProvider);
        });
        baseUrlInput?.addEventListener('change', () => showCatalog());
        showCatalog();

        async function loadCatalog() {
            const driver = providerSelect?.value || '';
            const baseUrl = normalizeBaseUrl(baseUrlInput?.value);
            if (!driver) {
                return;
            }
            if (providerChanged) {
                setLoadStatus(labels.saveProvider);
                return;
            }

            pickers.forEach((picker) => picker.setLoading(true));
            setLoadStatus('');
            try {
                const revision = document.querySelector('input[name="configuration_revision"]');
                const configurationRevision = revision?.value;
                const payload = { action: 'list_models', driver, baseUrl, configurationRevision };
                const headers = { 'Content-Type': 'application/json' };
                if (typeof csrf !== 'undefined') {
                    payload.csrf = csrf.token;
                    headers['X-CSRF-Token'] = csrf.token;
                }
                const apiBase = typeof environment !== 'undefined' ? environment?.publicFolders?.api : '';
                const res = await fetch(normalizeBaseUrl(apiBase || '../api') + '/ai/admin.php', {
                    method: 'POST',
                    headers,
                    body: JSON.stringify(payload)
                });
                let data;
                try {
                    data = await res.json();
                } catch {
                    throw new Error('HTTP ' + res.status);
                }
                if (!res.ok || !data?.ok || !Array.isArray(data.models) || data.models.length === 0) {
                    throw new Error(data?.message || labels.loadError);
                }

                if (
                    revision &&
                    revision.value === configurationRevision &&
                    data.cacheSaved === true &&
                    typeof data.configurationRevision === 'string'
                ) {
                    revision.value = data.configurationRevision;
                }
                if (providerChanged) {
                    return;
                }
                const ids = data.models.filter((id) => typeof id === 'string' && id !== '');
                cached = { ids, details: data.modelDetails || {}, driver, baseUrl };
                showCatalog(typeof data.budgetSummary === 'string' ? data.budgetSummary : '');
            } catch (error) {
                if (
                    !providerChanged &&
                    driver === providerSelect?.value &&
                    baseUrl === normalizeBaseUrl(baseUrlInput?.value)
                ) {
                    setLoadStatus(error?.message || labels.loadError, 'text-xs text-red-600');
                }
            } finally {
                pickers.forEach((picker) => picker.setLoading(false));
            }
        }

        pickers.forEach(({ load }) => load.addEventListener('click', loadCatalog));
    }

    // Enforce single active AI theme when ai[auto_apply] is enabled
    const aiAutoApplyCheckbox = document.querySelector('input[type="checkbox"][name="ai[auto_apply]"]');
    const aiActiveThemesSelect = document.querySelector('select[name="ai[active_themes][]"]');
    if (aiAutoApplyCheckbox && aiActiveThemesSelect) {
        const hintText =
            (typeof photoboothTools !== 'undefined' &&
                photoboothTools.translations?.['ai:auto_apply_single_theme_required']) ||
            'Bei aktiviertem Auto-KI muss genau 1 aktives Theme ausgewählt sein.';
        const hintEl = document.createElement('span');
        hintEl.className = 'text-xs text-gray-600 mt-1 hidden';
        hintEl.textContent = hintText;
        aiActiveThemesSelect.insertAdjacentElement('afterend', hintEl);

        const getSelectedValues = () =>
            Array.from(aiActiveThemesSelect.selectedOptions)
                .map((opt) => opt.value)
                .filter((val) => val !== '');

        const keepSingleSelection = (keepValue) => {
            Array.from(aiActiveThemesSelect.options).forEach((opt) => {
                opt.selected = opt.value === keepValue;
            });
        };

        let prevSelected = getSelectedValues();

        const syncAutoApplyState = (preferNew) => {
            const isAuto = Boolean(aiAutoApplyCheckbox.checked);
            hintEl.classList.toggle('hidden', !isAuto);
            const current = getSelectedValues();
            if (isAuto && current.length > 1) {
                const keepValue = preferNew
                    ? current.find((val) => !prevSelected.includes(val)) || current[0]
                    : current[0];
                keepSingleSelection(keepValue);
            }
            prevSelected = getSelectedValues();
        };

        aiAutoApplyCheckbox.addEventListener('change', () => syncAutoApplyState(false));
        aiActiveThemesSelect.addEventListener('change', () => syncAutoApplyState(true));
        syncAutoApplyState(false);
    }

    $('#test-connection').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('checking'));

        $.ajax({
            url: '../api/testFtpConnection.php',
            dataType: 'json',
            data: (function () {
                const formData = $('form [name^="ftp["]').serializeArray();
                if (typeof csrf !== 'undefined') {
                    formData.push({ name: csrf.key, value: csrf.token });
                }
                return formData;
            })(),
            type: 'post',
            success: (resp) => {
                photoboothTools.console.log('resp', resp);

                resp.missing.forEach((el) => {
                    photoboothTools.console.log(el);
                    $('#ftp\\:' + el).addClass('required');
                });
                const isSuccess = resp.response === 'success';
                const translated = resp.message ? photoboothTools.getTranslation(resp.message) : '';
                const toastMessage =
                    translated ||
                    elem
                        .find(isSuccess ? '.success' : '.error')
                        .text()
                        .trim();
                openToast(toastMessage, isSuccess ? 'isSuccess' : 'isError', isSuccess ? 2000 : 5000);
                if (resp.detail || resp.path || resp.link) {
                    let message = toastMessage;
                    if (resp.detail) {
                        message += '\n\n' + resp.detail;
                    }
                    if (resp.path) {
                        message += '\n\n' + photoboothTools.getTranslation('ftp:test_path') + '\n' + resp.path;
                    }
                    if (resp.link) {
                        message += '\n\n' + photoboothTools.getTranslation('ftp:test_link') + '\n' + resp.link;
                    }
                    alert(message);
                }
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking FTP connection: ', jqXHR.responseText);
                const msg =
                    (jqXHR.responseJSON && jqXHR.responseJSON.message
                        ? photoboothTools.getTranslation(jqXHR.responseJSON.message)
                        : '') || elem.find('.error').text().trim();
                openToast(msg, 'isError', 5000);
            },

            complete: () => {
                $('.pageLoader').removeClass('isActive');
            }
        });
    });

    $('#diskusage-btn').on('click', function (e) {
        e.preventDefault();
        location.assign('../admin/diskusage');

        return false;
    });

    $('#databaserebuild-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').text(photoboothTools.getTranslation('loading'));

        $.ajax({
            url: '../api/rebuildImageDB.php',
            data: { [csrf.key]: csrf.token },
            // eslint-disable-next-line no-unused-vars
            success: function (resp) {
                $('.pageLoader').removeClass('isActive');
                openToast(elem.find('.success').text().trim(), 'isSuccess', 3000);
            },
            error: function (jqXHR) {
                photoboothTools.console.log('Error rebuilding image DB: ', jqXHR.responseText);
                $('.pageLoader').removeClass('isActive');
                openToast(elem.find('.error').text().trim(), 'isError', 5000);
            }
        });
    });

    $('#checkversion-btn').on('click', function (ev) {
        ev.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('checking'));

        $.ajax({
            url: '../api/checkVersion.php',
            method: 'GET',
            data: { [csrf.key]: csrf.token },
            success: (data) => {
                $('#checkVersion').empty();
                photoboothTools.console.log('data', data);
                const versionPattern = /^\d+\.\d+\.\d+(?:-(?:alpha|beta|rc)[.-]?\d*)?$/iu;
                const devCommitPattern = /^[0-9a-f]{7,40}-dev(?:\s+\d{4}-\d{2}-\d{2})?$/iu;
                if (!data.updateAvailable) {
                    $('#current_version_text').text(photoboothTools.getTranslation('using_latest_version'));
                    $('#current_version, #available_version_text, #available_version').empty();
                } else if (versionPattern.test(data.availableVersion) || devCommitPattern.test(data.availableVersion)) {
                    $('#current_version_text').text(photoboothTools.getTranslation('current_version'));
                    $('#current_version').text(data.currentVersion);
                    $('#available_version_text').text(photoboothTools.getTranslation('available_version'));
                    $('#available_version').text(data.availableVersion);
                } else {
                    $('#current_version_text').text(photoboothTools.getTranslation('test_update_available'));
                    $('#current_version, #available_version_text, #available_version').empty();
                }

                $('.pageLoader').removeClass('isActive');
                openToast(elem.find('.success').text().trim(), 'isSuccess', 2000);
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking Version: ', jqXHR.responseText);

                $('.pageLoader').removeClass('isActive');
                openToast(elem.find('.error').text().trim(), 'isError', 5000);
            }
        });
    });

    $('#reset-print-lock-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').text(photoboothTools.getTranslation('loading'));

        $.ajax({
            method: 'POST',
            url: '../api/admin.php',
            data: {
                type: 'unlockPrint',
                [csrf.key]: csrf.token
            },
            success: (data) => {
                $('.pageLoader').removeClass('isActive');
                if (data.success) {
                    openToast(elem.find('.success').text().trim(), 'isSuccess', 2000);
                } else {
                    openToast(elem.find('.error').text().trim(), 'isError', 5000);
                }
            },
            error: () => {
                $('.pageLoader').removeClass('isActive');
                openToast(elem.find('.error').text().trim(), 'isError', 5000);
            }
        });
    });

    $('#soundtest-btn').on('click', function (ev) {
        ev.preventDefault();
        const elem = $(this);

        let audioElement = document.getElementById('testaudio');
        if (audioElement === null) {
            audioElement = document.createElement('audio');
            audioElement.id = 'testaudio';
            document.body.append(audioElement);
        }

        let soundfile;
        if ($('[name="sound[voice]"]').val() === 'custom') {
            soundfile =
                '/private/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        } else {
            soundfile =
                '/resources/sounds/' +
                $('[name="sound[voice]"]').val() +
                '/' +
                $('[name="ui[language]"]').val() +
                '/counter-' +
                Math.floor(Math.random() * 10 + 1) +
                '.mp3';
        }
        audioElement.src = soundfile;
        audioElement.play().catch((error) => {
            photoboothTools.console.log('Error with audio.play: ' + error);
            openToast(elem.find('.error').text().trim() || String(error), 'isError', 5000);
        });
        return false;
    });

    $('#debugpanel-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/debug');

        return false;
    });

    $('#translate-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('https://crowdin.com/project/photobooth');

        return false;
    });

    $('#filesupload-btn').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/upload');

        return false;
    });

    $('#cups-reset-btn').on('click', function (ev) {
        ev.preventDefault();
        const elem = $(this);
        if (elem.data('busy')) {
            return false;
        }
        elem.data('busy', true).attr('aria-disabled', 'true');

        const $loader = $('.pageLoader');
        $loader.addClass('isActive').find('label').text(photoboothTools.getTranslation('loading'));

        const url = environment.publicFolders.api + '/shellCommand.php';

        photoboothTools
            .ajaxWithCsrf({
                method: 'POST',
                url,
                dataType: 'json',
                data: { mode: 'cupsenable' }
            })
            .done((data) => {
                if (data && data.success === true) {
                    if (Array.isArray(data.printers) && data.printers.length > 0) {
                        const template = photoboothTools.getTranslation('cups_reset_success');
                        const printerList = data.printers.join(', ');
                        const message = template.includes('%s')
                            ? template.replace('%s', printerList)
                            : template + ': ' + printerList;
                        openToast(message, 'isSuccess', 3000);
                    } else {
                        openToast(photoboothTools.getTranslation('cups_reset_none_disabled'), 'isWarning', 3000);
                    }
                } else {
                    const msg = (data && data.error) || photoboothTools.getTranslation('cups_reset_error');
                    openToast(msg, 'isError', 5000);
                }
            })
            .fail((jqXHR) => {
                if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                    photoboothTools.handleCsrfMismatch(url);
                    return;
                }
                const msg =
                    (jqXHR.responseJSON && jqXHR.responseJSON.error) ||
                    photoboothTools.getTranslation('cups_reset_error');
                openToast(msg, 'isError', 5000);
            })
            .always(() => {
                $loader.removeClass('isActive');
                elem.data('busy', false).removeAttr('aria-disabled');
            });

        return false;
    });

    const bindMenuAction = (selector, apiPath, payload) => {
        $(selector).on('click', function (ev) {
            ev.preventDefault();
            const $btn = $(this);
            const url = environment.publicFolders.api + apiPath;
            $('.pageLoader').addClass('isActive').find('label').text(photoboothTools.getTranslation('loading'));
            photoboothTools
                .ajaxWithCsrf({
                    method: 'POST',
                    url,
                    dataType: 'json',
                    data: payload
                })
                .done((data) => {
                    if (data && data.success) {
                        if (data.alreadyUnlocked) {
                            openToast(photoboothTools.getTranslation('print_not_locked'), 'isWarning', 3000);
                        } else {
                            openToast(photoboothTools.getTranslation('success'), 'isSuccess', 2000);
                        }
                        $btn.hide();
                    } else {
                        openToast((data && data.error) || photoboothTools.getTranslation('error'), 'isError', 5000);
                    }
                })
                .fail((jqXHR) => {
                    if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                        photoboothTools.handleCsrfMismatch(url);
                        return;
                    }
                    const msg =
                        (jqXHR.responseJSON && jqXHR.responseJSON.error) || photoboothTools.getTranslation('error');
                    openToast(msg, 'isError', 5000);
                })
                .always(() => {
                    $('.pageLoader').removeClass('isActive');
                });

            return false;
        });
    };

    bindMenuAction('#menu-unlock-print-btn', '/printDB.php', { action: 'unlockPrint' });
    bindMenuAction('#menu-reset-ai-btn', '/ai/resetUsage.php', {});

    $('#menu-ftp-upload-btn').on('click', async function (ev) {
        ev.preventDefault();
        const elem = $(this);
        if (elem.data('busy')) {
            return false;
        }
        const setBusy = (busy) => {
            elem.data('busy', busy).prop('disabled', busy).toggleClass('opacity-60 cursor-wait', busy);
            if (busy) {
                elem.attr('data-busy', 'true');
            } else {
                elem.removeAttr('data-busy');
            }
        };

        setBusy(true);
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').text(photoboothTools.getTranslation('remotestoragequeue:scanning'));

        const postApi = async (endpoint, fields, timeoutMs) => {
            const payload = { ...fields };
            if (typeof csrf !== 'undefined') {
                payload[csrf.key] = csrf.token;
            }
            const response = await $.ajax({
                type: 'POST',
                url: environment.publicFolders.api + '/' + endpoint,
                dataType: 'json',
                data: payload,
                timeout: timeoutMs
            });
            return response;
        };

        const extractError = (jqXHR, fallbackKey) => {
            if (jqXHR && photoboothTools.isCsrfErrorResponse(jqXHR)) {
                photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/remoteStorageAdmin.php');
                return null;
            }
            return (
                (jqXHR && jqXHR.responseJSON && jqXHR.responseJSON.error) || photoboothTools.getTranslation(fallbackKey)
            );
        };

        const ajaxTimeoutMs = Math.max(60000, ((Number(config.ftp?.timeout) || 30) + 30) * 1000);
        let scan;
        try {
            scan = await postApi(
                'remoteStorageAdmin.php',
                { action: 'sync_missing' },
                Math.max(60000, ajaxTimeoutMs * 3)
            );
        } catch (jqXHR) {
            const msg = extractError(jqXHR, 'remotestoragequeue:sync_failed');
            if (msg !== null) {
                openToast(msg, 'isError', 5000);
            }
            $('.pageLoader').removeClass('isActive');
            setBusy(false);
            return false;
        }

        const totalToUpload = (Number(scan?.queued) || 0) + (Number(scan?.alreadyQueued) || 0);
        if (totalToUpload === 0) {
            openToast(photoboothTools.getTranslation('remotestoragequeue:sync_none'), 'isSuccess', 3000);
            $('.pageLoader').removeClass('isActive');
            setBusy(false);
            return false;
        }

        const formatUploadProgress = (key, uploaded, total) =>
            photoboothTools
                .getTranslation(key)
                .replace('%uploaded%', String(uploaded))
                .replace('%total%', String(Math.max(total, uploaded)));

        const loaderLabel = $('.pageLoader').find('label');
        loaderLabel.text(formatUploadProgress('remotestoragequeue:uploading', 0, totalToUpload));
        try {
            let result;
            let uploaded = 0;
            let zeroDrains = 0;
            let lockRetries = 0;
            do {
                result = await postApi('remoteStorageUpload.php', {}, ajaxTimeoutMs);
                if (result?.running && !result?.paused && !result?.skipped && lockRetries < 2) {
                    lockRetries += 1;
                    await new Promise((resolve) => window.setTimeout(resolve, 1500));
                    continue;
                }
                lockRetries = 0;
                uploaded += Number(result?.drainedFiles ?? result?.drained) || 0;
                loaderLabel.text(formatUploadProgress('remotestoragequeue:uploading', uploaded, totalToUpload));
                if (result?.more && !result?.paused && !result?.running && !result?.skipped) {
                    zeroDrains = result?.drained > 0 ? 0 : zeroDrains + 1;
                } else {
                    break;
                }
            } while (zeroDrains < 2);

            const remaining =
                (Number(result?.pending) || 0) + (Number(result?.failed) || 0) + (Number(result?.blocked) || 0);
            if (result?.skipped) {
                openToast(photoboothTools.getTranslation('remotestoragequeue:disabled'), 'isWarning', 4000);
            } else if (result?.paused) {
                openToast(photoboothTools.getTranslation('remotestoragequeue:paused'), 'isWarning', 5000);
            } else if (result?.running) {
                openToast(photoboothTools.getTranslation('remotestoragequeue:running'), 'isWarning', 4000);
            } else if (uploaded === 0 && !result?.more && remaining === 0) {
                openToast(photoboothTools.getTranslation('remotestoragequeue:sync_none'), 'isSuccess', 3000);
            } else {
                const complete = !result?.more && remaining === 0;
                openToast(
                    formatUploadProgress('remotestoragequeue:sync_finished', uploaded, totalToUpload),
                    complete ? 'isSuccess' : 'isWarning',
                    4000
                );
            }
        } catch (jqXHR) {
            const msg = extractError(jqXHR, 'remotestoragequeue:restart_failed');
            if (msg !== null) {
                openToast(msg, 'isError', 5000);
            }
        } finally {
            $('.pageLoader').removeClass('isActive');
            setBusy(false);
        }

        return false;
    });

    let systemActionInProgress = false;
    const triggerSystemAction = async function (action) {
        if (systemActionInProgress) {
            return;
        }
        if (!window.confirm(photoboothTools.getTranslation(action + '_confirm'))) {
            return;
        }
        const $powerButtons = $('#reboot-btn, #shutdown-btn');
        systemActionInProgress = true;
        $powerButtons.prop('disabled', true).attr('aria-busy', 'true');
        try {
            if (config.get_request?.processed && config.get_request?.server) {
                await photoboothTools.sendGetRequest(action, { timeoutMs: 2000 });
            }
            try {
                await shellCommand(action);
            } catch {
                // shellCommand.fail already logs and displays an error toast
            }
        } finally {
            $powerButtons.prop('disabled', false).removeAttr('aria-busy');
            systemActionInProgress = false;
        }
    };

    $('#reboot-btn').on('click', function (ev) {
        ev.preventDefault();
        triggerSystemAction('reboot');

        return false;
    });

    $('#shutdown-btn').on('click', function (ev) {
        ev.preventDefault();
        triggerSystemAction('shutdown');

        return false;
    });
});
