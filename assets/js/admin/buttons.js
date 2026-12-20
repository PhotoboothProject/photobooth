/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools shellCommand csrf */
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
        const msg = photoboothTools.getTranslation('really_delete');
        const really = confirm(msg);
        const elem = $(this);
        elem.addClass('saving');
        if (really) {
            // show loader
            $('.pageLoader').addClass('isActive');
            $('.pageLoader').find('label').html(photoboothTools.getTranslation('saving'));

            const data = new FormData(document.querySelector('form'));
            data.append('type', 'reset');
            if (typeof csrf !== 'undefined') {
                data.append(csrf.key, csrf.token);
            }

            fetch('../api/admin.php', {
                method: 'POST',
                body: data
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.status === 'success') {
                        window.location.reload();
                    } else {
                        photoboothTools.console.logDev(data.message);
                        window.location.reload();
                    }
                })
                .catch((error) => {
                    photoboothTools.console.logDev('Error:', error);
                });
        } else {
            elem.removeClass('saving');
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
        alert(result?.message || form.dataset.saveError);
    });

    $('#screensaver-preview-btn').on('click', function (e) {
        e.preventDefault();
        window.open('../?screensaverPreview=1', '_blank');
        return false;
    });

    $('#layout-generator').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/generator');

        return false;
    });

    $('#ai-manager').on('click', function (ev) {
        ev.preventDefault();
        window.open('../admin/ai/');

        return false;
    });

    // Enhance ai[model] box with inline icon refresh button + real <select> dropdown
    const aiModelInput = document.querySelector('input[name="ai[model]"]');
    if (aiModelInput && aiModelInput.parentElement) {
        const box = aiModelInput.parentElement;
        const labelText = (typeof photoboothTools !== 'undefined' && photoboothTools.translations && photoboothTools.translations['ai:ai_load_models']) || 'Modelle laden';

        const fieldRow = document.createElement('div');
        fieldRow.className = 'flex items-center gap-2 w-full mt-auto';

        const select = document.createElement('select');
        select.id = 'ai-model-select';
        select.className = 'hidden flex-1 min-w-0 h-10 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-2 bg-white text-sm';

        aiModelInput.classList.add('flex-1', 'min-w-0');
        aiModelInput.classList.remove('mt-auto');

        const loadBtn = document.createElement('button');
        loadBtn.type = 'button';
        loadBtn.id = 'ai-load-models';
        loadBtn.title = labelText;
        loadBtn.setAttribute('aria-label', labelText);
        loadBtn.className = 'shrink-0 w-10 h-10 rounded-md border-2 border-brand-1 text-brand-1 flex items-center justify-center hover:bg-brand-1 hover:text-white transition cursor-pointer';
        loadBtn.innerHTML = '<i class="fa fa-sync" aria-hidden="true"></i>';

        const loadIcon = loadBtn.querySelector('i');

        fieldRow.appendChild(aiModelInput);
        fieldRow.appendChild(select);
        fieldRow.appendChild(loadBtn);

        const metaRow = document.createElement('div');
        metaRow.className = 'mt-1 flex items-center justify-between gap-2 min-h-[1rem]';

        const status = document.createElement('span');
        status.className = 'text-xs text-gray-600';

        const toggleBtn = document.createElement('button');
        toggleBtn.type = 'button';
        toggleBtn.className = 'hidden text-xs text-gray-600 underline cursor-pointer shrink-0';
        toggleBtn.textContent = 'Freitext';

        metaRow.appendChild(status);
        metaRow.appendChild(toggleBtn);
        box.appendChild(fieldRow);
        box.appendChild(metaRow);

        function useDropdown(active) {
            select.classList.toggle('hidden', !active);
            aiModelInput.classList.toggle('hidden', active);
            toggleBtn.classList.toggle('hidden', !select.options.length);
            toggleBtn.textContent = active ? 'Freitext' : 'Dropdown';
        }

        select.addEventListener('change', () => {
            aiModelInput.value = select.value;
            aiModelInput.dispatchEvent(new Event('change', { bubbles: true }));
        });

        toggleBtn.addEventListener('click', () => {
            const showingDropdown = !select.classList.contains('hidden');
            useDropdown(!showingDropdown);
        });

        const providerSelect = document.querySelector('select[name="ai[provider]"]');
        const baseUrlInput = document.querySelector('input[name="ai[base_url]"]');
        const aiTextModelInput = document.querySelector('input[name="ai[text_model]"]');
        let textSelect = null;
        let textToggleBtn = null;
        let textLoadBtn = null;
        let textLoadIcon = null;
        let textStatus = null;

        if (aiTextModelInput && aiTextModelInput.parentElement) {
            const textBox = aiTextModelInput.parentElement;
            const textRow = document.createElement('div');
            textRow.className = 'flex items-center gap-2 w-full mt-auto';

            textSelect = document.createElement('select');
            textSelect.id = 'ai-text-model-select';
            textSelect.className = 'hidden flex-1 min-w-0 h-10 border-2 border-solid border-gray-300 focus:border-brand-1 rounded-md px-2 bg-white text-sm';

            aiTextModelInput.classList.add('flex-1', 'min-w-0');
            aiTextModelInput.classList.remove('mt-auto');

            textLoadBtn = document.createElement('button');
            textLoadBtn.type = 'button';
            textLoadBtn.id = 'ai-load-text-models';
            textLoadBtn.title = labelText;
            textLoadBtn.setAttribute('aria-label', labelText);
            textLoadBtn.className = 'shrink-0 w-10 h-10 rounded-md border-2 border-brand-1 text-brand-1 flex items-center justify-center hover:bg-brand-1 hover:text-white transition cursor-pointer';
            textLoadBtn.innerHTML = '<i class="fa fa-sync" aria-hidden="true"></i>';
            textLoadIcon = textLoadBtn.querySelector('i');

            textRow.appendChild(aiTextModelInput);
            textRow.appendChild(textSelect);
            textRow.appendChild(textLoadBtn);

            const textMeta = document.createElement('div');
            textMeta.className = 'mt-1 flex items-center justify-between gap-2 min-h-[1rem]';

            textStatus = document.createElement('span');
            textStatus.className = 'text-xs text-gray-600';

            textToggleBtn = document.createElement('button');
            textToggleBtn.type = 'button';
            textToggleBtn.className = 'hidden text-xs text-gray-600 underline cursor-pointer shrink-0';
            textToggleBtn.textContent = 'Freitext';

            textMeta.appendChild(textStatus);
            textMeta.appendChild(textToggleBtn);
            textBox.appendChild(textRow);
            textBox.appendChild(textMeta);

            const useTextDropdown = (active) => {
                textSelect.classList.toggle('hidden', !active);
                aiTextModelInput.classList.toggle('hidden', active);
                textToggleBtn.classList.toggle('hidden', !textSelect.options.length);
                textToggleBtn.textContent = active ? 'Freitext' : 'Dropdown';
            };

            textSelect.addEventListener('change', () => {
                aiTextModelInput.value = textSelect.value;
                aiTextModelInput.dispatchEvent(new Event('change', { bubbles: true }));
            });

            textToggleBtn.addEventListener('click', () => {
                const showingDropdown = !textSelect.classList.contains('hidden');
                useTextDropdown(!showingDropdown);
            });

            textSelect._useDropdown = useTextDropdown;
        }

        const isImageModel = (id) => /image|imagen|gpt-image|dall/i.test(id);

        const normalizeBaseUrl = (val) => String(val || '').trim().replace(/\/+$/, '');
        let cachedModels = [];
        let cachedProvider = aiModelInput.dataset.cachedModelsProvider || '';
        let cachedBaseUrl = normalizeBaseUrl(aiModelInput.dataset.cachedModelsBaseUrl);
        try {
            const parsed = JSON.parse(aiModelInput.dataset.cachedModels || '[]');
            if (Array.isArray(parsed)) {
                cachedModels = parsed.map((id) => String(id)).filter(Boolean);
            }
        } catch {
            cachedModels = [];
        }

        function readCache() {
            const driver = providerSelect ? String(providerSelect.value || '') : '';
            const baseUrl = baseUrlInput ? normalizeBaseUrl(baseUrlInput.value) : '';
            if (cachedModels.length > 0 && cachedProvider === driver && cachedBaseUrl === baseUrl) {
                return cachedModels;
            }
            return null;
        }

        function writeCache(ids, driver, baseUrl) {
            cachedModels = ids;
            cachedProvider = String(driver || '');
            cachedBaseUrl = normalizeBaseUrl(baseUrl);
            aiModelInput.dataset.cachedModels = JSON.stringify(cachedModels);
            aiModelInput.dataset.cachedModelsProvider = cachedProvider;
            aiModelInput.dataset.cachedModelsBaseUrl = cachedBaseUrl;
        }

        function populateModels(ids, fromCache) {
            const imageIds = ids.filter(isImageModel);
            const otherIds = ids.filter((id) => !isImageModel(id));
            const currentVal = aiModelInput.value.trim();

            select.innerHTML = '';
            if (imageIds.length > 0) {
                const grp = document.createElement('optgroup');
                grp.label = 'Bild-Modelle';
                imageIds.forEach((id) => {
                    const opt = document.createElement('option');
                    opt.value = id;
                    opt.textContent = id;
                    grp.appendChild(opt);
                });
                select.appendChild(grp);
            }
            if (otherIds.length > 0) {
                const grp = document.createElement('optgroup');
                grp.label = 'Weitere Modelle';
                otherIds.forEach((id) => {
                    const opt = document.createElement('option');
                    opt.value = id;
                    opt.textContent = id;
                    grp.appendChild(opt);
                });
                select.appendChild(grp);
            }

            if (currentVal && ids.includes(currentVal)) {
                select.value = currentVal;
                useDropdown(true);
            } else if (!fromCache && !currentVal && imageIds.length > 0) {
                select.value = imageIds[0];
                aiModelInput.value = imageIds[0];
                aiModelInput.dispatchEvent(new Event('change', { bubbles: true }));
                useDropdown(true);
            } else if (!fromCache && !currentVal && select.options.length > 0) {
                aiModelInput.value = select.value;
                aiModelInput.dispatchEvent(new Event('change', { bubbles: true }));
                useDropdown(true);
            } else if (!fromCache) {
                useDropdown(true);
            } else {
                useDropdown(!currentVal);
            }

            if (textSelect && aiTextModelInput) {
                const currentTextVal = aiTextModelInput.value.trim();
                textSelect.innerHTML = '';

                const defaultOpt = document.createElement('option');
                defaultOpt.value = '';
                defaultOpt.textContent = 'Automatisch / Standard';
                textSelect.appendChild(defaultOpt);

                if (otherIds.length > 0) {
                    const grp = document.createElement('optgroup');
                    grp.label = 'Text-Modelle';
                    otherIds.forEach((id) => {
                        const opt = document.createElement('option');
                        opt.value = id;
                        opt.textContent = id;
                        grp.appendChild(opt);
                    });
                    textSelect.appendChild(grp);
                }
                if (imageIds.length > 0) {
                    const grp = document.createElement('optgroup');
                    grp.label = 'Bild-Modelle';
                    imageIds.forEach((id) => {
                        const opt = document.createElement('option');
                        opt.value = id;
                        opt.textContent = id;
                        grp.appendChild(opt);
                    });
                    textSelect.appendChild(grp);
                }
                if (currentTextVal && !ids.includes(currentTextVal)) {
                    const customOpt = document.createElement('option');
                    customOpt.value = currentTextVal;
                    customOpt.textContent = currentTextVal;
                    textSelect.appendChild(customOpt);
                }
                textSelect.value = currentTextVal;
                textSelect._useDropdown(true);
            }

            status.textContent = ids.length + ' Modelle' + (fromCache ? ' (zwischengespeichert)' : ' geladen') + (imageIds.length ? ' (' + imageIds.length + ' Bild-Modelle)' : '');
            status.className = fromCache ? 'text-xs text-gray-600' : 'text-xs text-green-700';
            if (textStatus) {
                textStatus.textContent = ids.length + ' Modelle' + (fromCache ? ' (zwischengespeichert)' : ' geladen') + (otherIds.length ? ' (' + otherIds.length + ' Text-Modelle)' : '');
                textStatus.className = fromCache ? 'text-xs text-gray-600' : 'text-xs text-green-700';
            }
        }

        function setLoadStatus(msg, cls) {
            status.textContent = msg;
            status.className = cls;
            if (textStatus) {
                textStatus.textContent = msg;
                textStatus.className = cls;
            }
        }

        function restoreFromCache() {
            const cached = readCache();
            if (cached) {
                populateModels(cached, true);
            } else {
                select.innerHTML = '';
                useDropdown(false);
                if (textSelect) {
                    textSelect.innerHTML = '';
                    textSelect._useDropdown(false);
                }
                setLoadStatus('', 'text-xs text-gray-600');
            }
        }

        if (providerSelect) {
            providerSelect.addEventListener('change', restoreFromCache);
        }
        if (baseUrlInput) {
            baseUrlInput.addEventListener('change', restoreFromCache);
        }
        restoreFromCache();

        async function fetchAndPopulateModels(ev) {
            ev.preventDefault();
            const driver = $('select[name="ai[provider]"]').val() || '';
            const baseUrl = $('input[name="ai[base_url]"]').val() || '';
            if (!driver) {
                return;
            }
            loadBtn.disabled = true;
            if (textLoadBtn) {
                textLoadBtn.disabled = true;
            }
            if (loadIcon) {
                loadIcon.classList.add('fa-spin');
            }
            if (textLoadIcon) {
                textLoadIcon.classList.add('fa-spin');
            }
            setLoadStatus('', 'text-xs text-gray-600');
            try {
                const payload = {
                    action: 'list_models',
                    driver: String(driver),
                    baseUrl: String(baseUrl),
                };
                if (typeof csrf !== 'undefined') {
                    payload.csrf = csrf.token;
                }
                const headers = { 'Content-Type': 'application/json' };
                if (typeof csrf !== 'undefined') {
                    headers['X-CSRF-Token'] = csrf.token;
                }
                const apiUrl =
                    typeof environment !== 'undefined' && environment && environment.publicFolders && environment.publicFolders.api
                        ? String(environment.publicFolders.api).replace(/\/+$/, '') + '/ai/admin.php'
                        : '../api/ai/admin.php';
                const res = await fetch(apiUrl, {
                    method: 'POST',
                    headers,
                    body: JSON.stringify(payload),
                });
                let data = null;
                try {
                    data = await res.json();
                } catch {
                    // Non-JSON error body
                }
                if (!res.ok) {
                    setLoadStatus((data && data.message) || 'HTTP ' + res.status, 'text-xs text-red-600');
                    return;
                }
                if (!data || !data.ok || !Array.isArray(data.models) || data.models.length === 0) {
                    setLoadStatus((data && data.message) || 'Keine Modelle erhalten.', 'text-xs text-red-600');
                    return;
                }

                const ids = data.models
                    .map((m) => String(m && m.id ? m.id : m))
                    .filter(Boolean);
                writeCache(ids, driver, baseUrl);
                if (typeof data.configurationRevision === 'string' && data.configurationRevision !== '') {
                    const revInput = document.querySelector('input[name="configuration_revision"]');
                    if (revInput) {
                        revInput.value = data.configurationRevision;
                    }
                }
                populateModels(ids, false);
                if (typeof data.budgetSummary === 'string' && data.budgetSummary !== '') {
                    status.textContent += ' · ' + data.budgetSummary;
                    if (textStatus) {
                        textStatus.textContent += ' · ' + data.budgetSummary;
                    }
                }
            } catch {
                setLoadStatus('Modelle konnten nicht geladen werden.', 'text-xs text-red-600');
            } finally {
                loadBtn.disabled = false;
                if (textLoadBtn) {
                    textLoadBtn.disabled = false;
                }
                if (loadIcon) {
                    loadIcon.classList.remove('fa-spin');
                }
                if (textLoadIcon) {
                    textLoadIcon.classList.remove('fa-spin');
                }
            }
        }

        loadBtn.addEventListener('click', fetchAndPopulateModels);
        if (textLoadBtn) {
            textLoadBtn.addEventListener('click', fetchAndPopulateModels);
        }
    }

    // Enforce single active AI theme when ai[auto_apply] is enabled
    const aiAutoApplyCheckbox = document.querySelector('input[type="checkbox"][name="ai[auto_apply]"]');
    const aiActiveThemesSelect = document.querySelector('select[name="ai[active_themes][]"]');
    if (aiAutoApplyCheckbox && aiActiveThemesSelect) {
        const hintText =
            (typeof photoboothTools !== 'undefined' &&
                typeof photoboothTools.getTranslation === 'function' &&
                photoboothTools.getTranslation('ai:auto_apply_single_theme_required')) ||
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
                const formData = $('form').serializeArray();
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
                alert(photoboothTools.getTranslation(resp.message));
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking FTP connection: ', jqXHR.responseText);
            },

            complete: (jqXHR, textStatus) => {
                const status = jqXHR.status;
                let classes = 'isActive isSuccess';
                let findClasses = '.success span';
                if (status != 200 || jqXHR.responseJSON.response != 'success' || textStatus != 'success') {
                    classes = 'isActive isError';
                    findClasses = '.error span';
                }

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass(classes);
                const msg = elem.find(findClasses).html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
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
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

        $.ajax({
            url: '../api/rebuildImageDB.php',
            data: { [csrf.key]: csrf.token },
            // eslint-disable-next-line no-unused-vars
            success: function (resp) {
                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 3000);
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
                if (!data.updateAvailable) {
                    $('#current_version_text').text(photoboothTools.getTranslation('using_latest_version'));
                } else if (/^\d+\.\d+\.\d+$/u.test(data.availableVersion)) {
                    $('#current_version_text').text(photoboothTools.getTranslation('current_version'));
                    $('#current_version').text(data.currentVersion);
                    $('#available_version_text').text(photoboothTools.getTranslation('available_version'));
                    $('#available_version').text(data.availableVersion);
                } else {
                    $('#current_version_text').text(photoboothTools.getTranslation('test_update_available'));
                }

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isSuccess');
                const msg = elem.find('.success span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            },

            error: (jqXHR) => {
                photoboothTools.console.log('Error checking Version: ', jqXHR.responseText);

                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isError');
                const msg = elem.find('.error span').html();
                $('.adminToast').find('.headline').html(msg);

                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            }
        });
    });

    $('#reset-print-lock-btn').on('click', function (e) {
        e.preventDefault();
        const elem = $(this);

        // show loader
        $('.pageLoader').addClass('isActive');
        $('.pageLoader').find('label').html(photoboothTools.getTranslation('busy'));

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
                    $('.adminToast').addClass('isActive isSuccess');
                    const msg = elem.find('.success span').html();
                    $('.adminToast').find('.headline').html(msg);
                } else {
                    $('.adminToast').addClass('isActive isError');
                    const msg = elem.find('.error span').html();
                    $('.adminToast').find('.headline').html(msg);
                }
                setTimeout(function () {
                    $('.adminToast').removeClass('isActive');
                }, 2000);
            },
            error: () => {
                $('.pageLoader').removeClass('isActive');
                $('.adminToast').addClass('isActive isError').find('.headline').html(elem.find('.error span').html());
                setTimeout(() => $('.adminToast').removeClass('isActive'), 2000);
            }
        });
    });

    $('#soundtest-btn').on('click', function (ev) {
        ev.preventDefault();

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

    $('#reboot-btn').on('click', function (ev) {
        ev.preventDefault();
        shellCommand('reboot');

        return false;
    });

    $('#shutdown-btn').on('click', function (ev) {
        ev.preventDefault();
        shellCommand('shutdown');

        return false;
    });
});
