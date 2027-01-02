/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals remoteBuzzerClient csrf virtualKeyboard */
const photoboothTools = (function () {
    // vars
    const notificationTimeout = config.ui.notification_timeout * 1000,
        api = {};

    api.translations = null;
    api.sounds = null;
    api.isPrinting = false;
    api.csrfRefreshPromise = null;
    api.csrfReloadScheduled = false;

    api.hasCsrf = function () {
        return typeof csrf !== 'undefined' && typeof csrf.key === 'string' && typeof csrf.token === 'string';
    };

    api.getCsrfErrorMessage = function () {
        return 'Invalid CSRF token';
    };

    api.isCsrfErrorText = function (text) {
        if (typeof text !== 'string' || text === '') {
            return false;
        }

        return text.toLowerCase().includes(api.getCsrfErrorMessage().toLowerCase());
    };

    const CUSTOM_ICON_PREFIX = 'image:';
    const CUSTOM_ICON_DIR = 'private/images/event-symbols/';
    const CUSTOM_ICON_EXTS = ['svg', 'png', 'jpg', 'jpeg', 'webp', 'gif', 'avif'];
    const FA_STYLE_CLASSES = ['fa-solid', 'fa-regular', 'fa-brands', 'fa-light', 'fa-thin', 'fa-sharp', 'fa-classic'];
    const LEGACY_ICON_TO_LUCIDE = {
        'fa-camera': 'camera',
        'fa-camera-retro': 'camera',
        'fa-birthday-cake': 'cake',
        'fa-gift': 'gift',
        'fa-tree': 'tree-pine',
        'fa-snowflake': 'snowflake',
        'fa-heart-o': 'heart',
        'fa-regular fa-heart': 'heart',
        'fa-solid fa-heart': 'heart',
        'fa-solid fa-heart-pulse': 'heart-pulse',
        'fa-brands fa-apple': 'apple',
        'fa-anchor': 'anchor',
        'fa-light fa-champagne-glasses': 'party-popper',
        'fa-champagne-glasses': 'party-popper',
        'fa-gears': 'cog',
        'fa-cogs': 'cog',
        'fa-users': 'users'
    };

    function escapeIconAttr(value) {
        return String(value ?? '')
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    api.escapeIconAttr = escapeIconAttr;

    function normalizeCustomIconImage(value) {
        let raw = String(value || '').trim();
        if (!raw) {
            return '';
        }
        if (raw.toLowerCase().startsWith(CUSTOM_ICON_PREFIX)) {
            raw = raw.slice(CUSTOM_ICON_PREFIX.length);
        }
        raw = raw
            .replace(/\\/g, '/')
            .replace(/^\/+/, '')
            .replace(/\/{2,}/g, '/');
        if (!raw || raw.includes('..') || raw.includes('\0') || !/^[A-Za-z0-9._/-]+$/.test(raw)) {
            return '';
        }
        if (!raw.toLowerCase().startsWith(CUSTOM_ICON_DIR)) {
            return '';
        }
        const ext = raw.split('.').pop()?.toLowerCase() || '';
        if (!CUSTOM_ICON_EXTS.includes(ext)) {
            return '';
        }
        return CUSTOM_ICON_PREFIX + raw;
    }

    function sanitizeFaClasses(value) {
        const raw = String(value || '')
            .trim()
            .toLowerCase()
            .replace(/^fa:/, '');
        if (!raw) {
            return '';
        }
        const unique = {};
        const classes = [];
        let hasIconClass = false;
        raw.split(/\s+/).forEach((token) => {
            if (!token || !/^fa(?:-[a-z0-9-]+)?$/.test(token) || unique[token]) {
                return;
            }
            unique[token] = true;
            if (token.startsWith('fa-') && !FA_STYLE_CLASSES.includes(token)) {
                hasIconClass = true;
            }
            classes.push(token);
        });
        if (!hasIconClass) {
            return '';
        }
        if (!classes.includes('fa')) {
            classes.unshift('fa');
        }
        return classes.join(' ');
    }

    function normalizeIconifyIcon(value) {
        let raw = String(value || '')
            .trim()
            .toLowerCase();
        if (raw.startsWith('iconify:')) {
            raw = raw.slice(8);
        }
        const idx = raw.indexOf(':');
        if (idx === -1) {
            return '';
        }
        const prefix = raw
            .slice(0, idx)
            .replace(/[^a-z0-9-]+/g, '')
            .replace(/-+/g, '-')
            .replace(/^-|-$/g, '');
        const icon = raw
            .slice(idx + 1)
            .replace(/[^a-z0-9._-]+/g, '-')
            .replace(/-+/g, '-')
            .replace(/^[-._]+|[-._]+$/g, '');
        return prefix && icon ? `${prefix}:${icon}` : '';
    }

    api.normalizeCustomIconImage = normalizeCustomIconImage;
    api.sanitizeFaClasses = sanitizeFaClasses;
    api.normalizeIconifyIcon = normalizeIconifyIcon;

    api.getCachedIconifySvg = function (iconifyName, classes) {
        const normalizedName = normalizeIconifyIcon(iconifyName);
        const cachedMap =
            typeof config !== 'undefined' && config && config._iconifySvgs && typeof config._iconifySvgs === 'object'
                ? config._iconifySvgs
                : null;
        const cachedSvg = cachedMap && normalizedName ? cachedMap[`iconify:${normalizedName}`] : null;
        if (typeof cachedSvg !== 'string' || !cachedSvg.startsWith('<svg')) {
            return null;
        }
        const cls = escapeIconAttr(String(classes || '').trim());
        return cachedSvg.replace(/^<svg\b([^>]*)>/i, (_, attrs) => {
            const cleaned = attrs.replace(/\sclass="[^"]*"/i, '');
            return `<svg class="${cls}"${cleaned}>`;
        });
    };

    api.isFontAwesomeIcon = function (value) {
        const raw = String(value || '')
            .trim()
            .toLowerCase();
        if (!raw || raw.startsWith(CUSTOM_ICON_PREFIX) || raw.startsWith('iconify:')) {
            return false;
        }
        if (raw.replace(/\\/g, '/').replace(/^\/+/, '').startsWith(CUSTOM_ICON_DIR)) {
            return false;
        }
        return Boolean(LEGACY_ICON_TO_LUCIDE[raw]) || /(^|\s)fa($|\s)|fa-[a-z0-9-]+/.test(raw);
    };

    api.renderIcon = function (value, extraClasses = '', options = {}) {
        const rawInput = String(value || '').trim();
        if (!rawInput) {
            return '';
        }
        const spin = Boolean(options && options.spin);
        const extra = String(extraClasses || '').trim();
        const extraSuffix = extra ? ` ${extra}` : '';
        const spinClass = spin ? ' ui-symbol-spin' : '';
        const lowerInput = rawInput.toLowerCase();

        const renderFa = (val) => {
            let faClasses = sanitizeFaClasses(val);
            if (!faClasses) {
                faClasses = 'fa fa-camera';
            }
            if (spin && !/(^|\s)fa-spin(\s|$)/.test(faClasses)) {
                faClasses += ' fa-spin';
            }
            return `<i class="${escapeIconAttr(`${faClasses}${extraSuffix}`)}" aria-hidden="true"></i>`;
        };
        const renderIconify = (val) => {
            const iconifyName = normalizeIconifyIcon(val) || 'mdi:camera';
            const cls = `ui-symbol-icon ui-symbol-iconify${extraSuffix}${spinClass}`;
            const cachedSvg = api.getCachedIconifySvg(iconifyName, cls);
            if (cachedSvg !== null) {
                return cachedSvg;
            }
            return `<iconify-icon class="${escapeIconAttr(cls)}" icon="${escapeIconAttr(iconifyName)}" aria-hidden="true"></iconify-icon>`;
        };
        const renderLucide = (val) => {
            const lucideName =
                String(val || '')
                    .toLowerCase()
                    .replace(/[^a-z0-9-]+/g, '-')
                    .replace(/-+/g, '-')
                    .replace(/^-|-$/g, '') || 'camera';
            return `<i class="${escapeIconAttr(`ui-symbol-icon ui-symbol-lucide${extraSuffix}${spinClass}`)}" data-lucide="${escapeIconAttr(lucideName)}" aria-hidden="true"></i>`;
        };

        if (lowerInput.startsWith('lucide:')) {
            const lucideTarget = rawInput.slice(7).trim();
            return api.isFontAwesomeIcon(lucideTarget) ? renderFa(lucideTarget) : renderLucide(lucideTarget);
        }
        if (lowerInput.startsWith('fa:')) {
            return renderFa(rawInput.slice(3).trim());
        }
        if (lowerInput.startsWith('iconify:')) {
            return renderIconify(rawInput.slice(8).trim());
        }

        if (
            lowerInput.startsWith(CUSTOM_ICON_PREFIX) ||
            rawInput.replace(/\\/g, '/').replace(/^\/+/, '').toLowerCase().startsWith(CUSTOM_ICON_DIR)
        ) {
            const normalizedImage = normalizeCustomIconImage(rawInput);
            if (!normalizedImage) {
                return renderLucide('camera');
            }
            const relPath = normalizedImage.slice(CUSTOM_ICON_PREFIX.length);
            const base =
                typeof environment !== 'undefined' && environment && typeof environment.baseUrl === 'string'
                    ? environment.baseUrl
                    : '/';
            const normalizedBase = base.endsWith('/') ? base : `${base}/`;
            return `<img class="${escapeIconAttr(`ui-symbol-icon ui-symbol-image${extraSuffix}${spinClass}`)}" src="${escapeIconAttr(`${normalizedBase}${relPath}`)}" alt="" aria-hidden="true">`;
        }

        if (api.isFontAwesomeIcon(rawInput)) {
            return renderFa(rawInput);
        }

        if (/^[a-z0-9]+(?:-[a-z0-9]+)*:[a-z0-9][a-z0-9._-]*$/.test(lowerInput)) {
            return renderIconify(lowerInput);
        }

        return renderLucide(lowerInput);
    };

    api.renderLucideIcons = function (root = document) {
        if (!window.lucide || !window.lucide.createIcons || !window.lucide.icons) {
            return;
        }
        const scope = root && typeof root.querySelectorAll === 'function' ? root : document;
        if (!scope.querySelector('[data-lucide]')) {
            return;
        }
        window.lucide.createIcons({
            icons: window.lucide.icons,
            root: scope
        });
        scope.querySelectorAll('.event-symbol-icon.lucide').forEach((svg) => {
            svg.setAttribute('stroke-width', '2.8');
        });
    };

    api.extractErrorMessage = function (payload) {
        if (!payload) {
            return '';
        }

        if (typeof payload === 'string') {
            return payload;
        }

        if (typeof payload.error === 'string') {
            return payload.error;
        }

        return '';
    };

    api.isCsrfErrorResponse = function (xhr) {
        if (!xhr || xhr.status !== 403) {
            return false;
        }

        const jsonMessage = api.extractErrorMessage(xhr.responseJSON);
        const textMessage = typeof xhr.responseText === 'string' ? xhr.responseText : '';

        return api.isCsrfErrorText(jsonMessage) || api.isCsrfErrorText(textMessage);
    };

    api.syncCsrfValue = function (csrfPayload) {
        if (!api.hasCsrf()) {
            return false;
        }

        if (!csrfPayload || typeof csrfPayload !== 'object') {
            return false;
        }

        if (typeof csrfPayload.key === 'string' && csrfPayload.key !== '') {
            csrf.key = csrfPayload.key;
        }

        if (typeof csrfPayload.token === 'string' && csrfPayload.token !== '') {
            csrf.token = csrfPayload.token;
            return true;
        }

        return false;
    };

    const addCsrfToUrl = function (url) {
        if (!api.hasCsrf()) {
            return url;
        }
        const u = new URL(url, window.location.origin);
        u.searchParams.set(csrf.key, csrf.token);
        return u.toString();
    };

    api.addCsrfToPayload = function (payload = {}) {
        if (!api.hasCsrf()) {
            return payload;
        }

        const csrfKey = csrf.key;
        const csrfToken = csrf.token;

        if (payload instanceof FormData) {
            if (typeof payload.set === 'function') {
                payload.set(csrfKey, csrfToken);
            } else {
                if (typeof payload.delete === 'function') {
                    payload.delete(csrfKey);
                }
                payload.append(csrfKey, csrfToken);
            }
            return payload;
        }

        if (payload instanceof URLSearchParams) {
            payload.set(csrfKey, csrfToken);
            return payload;
        }

        if (typeof payload === 'string') {
            const params = new URLSearchParams(payload);
            params.set(csrfKey, csrfToken);
            return params.toString();
        }

        if (payload === null || typeof payload === 'undefined') {
            return { [csrfKey]: csrfToken };
        }

        if (typeof payload === 'object') {
            return {
                ...payload,
                [csrfKey]: csrfToken
            };
        }

        return payload;
    };

    api.refreshCsrfToken = async function () {
        if (!api.hasCsrf()) {
            return false;
        }

        if (api.csrfRefreshPromise) {
            return api.csrfRefreshPromise;
        }

        api.csrfRefreshPromise = fetch(environment.publicFolders.api + '/csrf.php', {
            method: 'GET',
            cache: 'no-store',
            credentials: 'same-origin'
        })
            .then(async (response) => {
                if (!response.ok) {
                    return false;
                }

                const csrfPayload = await response.json();
                return api.syncCsrfValue(csrfPayload);
            })
            .catch(() => false)
            .finally(() => {
                api.csrfRefreshPromise = null;
            });

        return api.csrfRefreshPromise;
    };

    api.handleCsrfMismatch = function (context = '') {
        if (api.csrfReloadScheduled) {
            return;
        }

        api.csrfReloadScheduled = true;
        const message = api.getTranslation('csrf_session_reloading');
        api.console.log('ERROR: CSRF token mismatch', context);
        api.overlay.showWarning(message);
        setTimeout(() => {
            api.reloadPage();
        }, 750);
    };

    api.ajaxWithCsrf = function (ajaxOptions, retryOnCsrf = true) {
        const requestOptions = {
            ...ajaxOptions,
            data: api.addCsrfToPayload(ajaxOptions.data)
        };

        const deferred = $.Deferred();

        $.ajax(requestOptions)
            .done((data, textStatus, jqXHR) => {
                deferred.resolve(data, textStatus, jqXHR);
            })
            .fail((xhr, textStatus, errorThrown) => {
                if (retryOnCsrf && api.isCsrfErrorResponse(xhr)) {
                    api.refreshCsrfToken()
                        .then((refreshed) => {
                            if (!refreshed) {
                                api.handleCsrfMismatch(requestOptions.url || 'unknown');
                                deferred.reject(xhr, textStatus, errorThrown);
                                return;
                            }

                            api.ajaxWithCsrf(ajaxOptions, false)
                                .done((retryData, retryStatus, retryXhr) => {
                                    deferred.resolve(retryData, retryStatus, retryXhr);
                                })
                                .fail((retryErrXhr, retryErrStatus, retryErrThrown) => {
                                    if (api.isCsrfErrorResponse(retryErrXhr)) {
                                        api.handleCsrfMismatch(requestOptions.url || 'unknown');
                                    }
                                    deferred.reject(retryErrXhr, retryErrStatus, retryErrThrown);
                                });
                        })
                        .catch(() => {
                            api.handleCsrfMismatch(requestOptions.url || 'unknown');
                            deferred.reject(xhr, textStatus, errorThrown);
                        });
                    return;
                }

                deferred.reject(xhr, textStatus, errorThrown);
            });

        return deferred.promise();
    };

    api.initialize = async function () {
        const resultTranslations = await fetch(addCsrfToUrl(environment.publicFolders.api + '/translations.php'), {
            cache: 'no-store'
        });
        this.translations = await resultTranslations.json();
        const resultSounds = await fetch(addCsrfToUrl(environment.publicFolders.api + '/sounds.php'), {
            cache: 'no-store'
        });
        this.sounds = await resultSounds.json();
        this.registerEvents();
    };

    api.registerEvents = () => {
        document.querySelectorAll('[data-command]').forEach((button) => {
            button.addEventListener('click', (event) => {
                const target = event.currentTarget;
                const data = target.dataset;

                // Check if command is in list of supported events
                // This can be dropped after all actions are migrated
                if (!['remotebuzzer', 'reload'].includes(data.command)) {
                    return;
                }

                event.preventDefault();
                event.stopImmediatePropagation();

                const name = 'photobooth.' + data.command;
                const detail = {
                    trigger: target,
                    data: Object.assign({}, data)
                };

                api.console.log('dispatch: ' + name);
                const customEvent = new CustomEvent(name, { detail: detail });
                document.dispatchEvent(customEvent);
            });
        });

        document.addEventListener('photobooth.remotebuzzer', (event) => {
            api.getRequest(
                window.location.protocol +
                    '//' +
                    config.remotebuzzer.serverip +
                    ':' +
                    config.remotebuzzer.port +
                    '/commands/' +
                    event.detail.data.action
            );
        });

        document.addEventListener('photobooth.reload', () => {
            api.reloadPage();
        });
    };

    api.console = {
        log: function (...content) {
            console.log('[', new Date().toISOString(), ']: ' + JSON.stringify(content));
        },
        logDev: function (...content) {
            if (config.dev.loglevel > 0) {
                console.log('[', new Date().toISOString(), ']: ' + JSON.stringify(content));
            }
        }
    };

    api.getTranslation = function (key) {
        if (!this.translations[key]) {
            this.console.logDev('translation key not found: ' + key);

            return key;
        }

        return this.translations[key];
    };

    api.getSound = function (key) {
        if (!this.sounds[key]) {
            this.console.logDev('sound key not found: ' + key);

            return null;
        }

        return this.sounds[key];
    };

    api.overlay = {
        element: null,
        show: (message, type = 'default') => {
            if (api.overlay.element === null) {
                const element = document.createElement('div');
                element.classList.add('overlay');
                document.body.append(element);
                api.overlay.element = element;
            }
            api.overlay.element.classList.remove('overlay--interactive');
            api.overlay.element.innerHTML = message;
            api.overlay.element.dataset.type = type;
        },
        showWaiting: (message) => {
            api.overlay.show(
                '<div>' +
                    api.renderIcon(config.icons?.spinner || 'fa fa-spinner fa-spin', '', { spin: true }) +
                    '</div><div>' +
                    message +
                    '</div>',
                'progress'
            );
            api.renderLucideIcons(api.overlay.element);
        },
        showInteractiveWaiting: (message, cancelLabel, onCancel) => {
            if (api.overlay.element === null) {
                const element = document.createElement('div');
                element.classList.add('overlay');
                document.body.append(element);
                api.overlay.element = element;
            }
            const el = api.overlay.element;
            el.dataset.type = 'progress';
            el.classList.add('overlay--interactive');

            let messageEl = el.querySelector('[data-overlay-message]');
            let cancelBtn = el.querySelector('[data-overlay-cancel]');
            if (!messageEl || !cancelBtn) {
                el.textContent = '';

                const iconWrap = document.createElement('div');
                iconWrap.innerHTML = api.renderIcon(config.icons?.spinner || 'fa fa-spinner fa-spin', '', {
                    spin: true
                });
                api.renderLucideIcons(iconWrap);

                messageEl = document.createElement('div');
                messageEl.setAttribute('data-overlay-message', '');

                cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'button rotaryfocus';
                cancelBtn.setAttribute('data-overlay-cancel', '');
                cancelBtn.addEventListener('click', () => {
                    if (typeof el._onCancel === 'function') {
                        el._onCancel();
                    }
                });

                el.append(iconWrap, messageEl, cancelBtn);
            }

            messageEl.textContent = message;
            cancelBtn.textContent = cancelLabel || api.getTranslation('cancel');
            el._onCancel = onCancel;
        },
        showSuccess: (message) => {
            api.overlay.show(message, 'success');
        },
        showWarning: (message) => {
            api.overlay.show(message, 'warning');
        },
        showError: (message) => {
            api.overlay.show(message, 'error');
        },
        close: () => {
            if (api.overlay.element !== null) {
                api.overlay.element.remove();
                api.overlay.element = null;
            }
        }
    };

    api.button = {
        create: (label, iconClass, severity = 'default', prefix = '') => {
            const button = document.createElement('button');
            button.classList.add(prefix + 'button');
            button.classList.add('rotaryfocus');
            button.dataset.severity = severity;

            const iconWrap = document.createElement('span');
            iconWrap.classList.add(prefix + 'button--icon');
            const icon = document.createElement('i');
            icon.classList = iconClass;
            iconWrap.appendChild(icon);
            button.appendChild(iconWrap);

            if (label === '') {
                return button;
            }

            const labelWrap = document.createElement('span');
            labelWrap.classList.add(prefix + 'button--label');
            labelWrap.innerHTML = api.getTranslation(label);
            button.appendChild(labelWrap);

            return button;
        }
    };

    api.modal = {
        element: null,
        open: (type = 'default') => {
            if (api.modal.element === null) {
                const element = document.createElement('div');
                element.dataset.type = type;
                element.classList.add('modal');
                element.classList.add('rotarygroup');

                const inner = document.createElement('div');
                inner.classList.add('modal-inner');
                element.appendChild(inner);

                const body = document.createElement('div');
                body.classList.add('modal-body');
                inner.appendChild(body);

                const buttonbar = document.createElement('div');
                buttonbar.classList.add('modal-buttonbar');
                const closeButton = api.button.create('close', 'fa fa-times', 'default', 'modal-');
                closeButton.addEventListener('click', () => api.modal.close());
                buttonbar.appendChild(closeButton);
                inner.appendChild(buttonbar);

                document.body.append(element);
                api.modal.element = element;
            }
        },
        close: () => {
            if (api.modal.element !== null) {
                api.modal.element.remove();
                api.modal.element = null;
            }
        }
    };

    api.confirm = async (confirmationText) => {
        return new Promise((resolve) => {
            const element = document.createElement('dialog');
            element.classList.add('dialog');
            element.classList.add('rotarygroup');

            const message = document.createElement('div');
            message.classList.add('dialog-message');
            message.textContent = confirmationText;
            element.appendChild(message);

            const buttonbar = document.createElement('div');
            buttonbar.classList.add('dialog-buttonbar');
            element.appendChild(buttonbar);

            // confirm
            const confirmButton = api.button.create('confirm', 'fa fa-check', 'default', 'dialog-');
            confirmButton.addEventListener('click', () => {
                element.close(true);
                element.remove();
                resolve(true);
            });
            buttonbar.appendChild(confirmButton);

            // cancel
            const cancelButton = api.button.create('cancel', 'fa fa-times', 'default', 'dialog-');
            cancelButton.addEventListener('click', () => {
                element.close(false);
                element.remove();
                resolve(false);
            });
            buttonbar.appendChild(cancelButton);

            element.addEventListener('cancel', function () {
                element.close(false);
                element.remove();
                resolve(false);
            });

            document.body.append(element);
            element.showModal();
        });
    };

    api.askCopies = async () => {
        return new Promise((resolve) => {
            const element = document.createElement('dialog');
            element.classList.add('dialog');
            element.classList.add('rotarygroup');

            const message = document.createElement('div');
            message.classList.add('dialog-message');
            message.textContent = api.getTranslation('print:choose_copies');
            element.appendChild(message);

            const inputSection = document.createElement('div');
            inputSection.classList.add('buttonbar--print-copies');
            const minusButton = api.button.create('', 'fa fa-minus', 'default', '');
            const plusButton = api.button.create('', 'fa fa-plus', 'default', '');
            const inputText = document.createElement('input');
            inputText.classList.add('form-input-copies');
            inputText.value = '1';
            minusButton.addEventListener('click', () => {
                const oldValue = parseInt(inputText.value, 10);
                inputText.value = String(Math.max(1, oldValue - 1));
            });
            plusButton.addEventListener('click', () => {
                const oldValue = parseInt(inputText.value, 10);
                inputText.value = String(Math.min(config.print.max_multi, oldValue + 1));
            });
            inputSection.append(minusButton);
            inputSection.append(inputText);
            inputSection.append(plusButton);
            element.append(inputSection);

            const buttonbar = document.createElement('div');
            buttonbar.classList.add('dialog-buttonbar');
            element.appendChild(buttonbar);

            // confirm
            const confirmButton = api.button.create('print', 'fa fa-check', 'default', 'dialog-');
            confirmButton.addEventListener('click', () => {
                element.close(true);
                element.remove();
                resolve(inputText.value);
            });
            buttonbar.appendChild(confirmButton);

            // cancel
            const cancelButton = api.button.create('cancel', 'fa fa-times', 'default', 'dialog-');
            cancelButton.addEventListener('click', () => {
                element.close(false);
                element.remove();
                resolve(false);
            });
            buttonbar.appendChild(cancelButton);

            element.addEventListener('cancel', function () {
                element.close(false);
                element.remove();
                resolve(false);
            });

            document.body.append(element);
            element.showModal();
        });
    };

    api.askPrintUnlockPin = (notice) => {
        return new Promise((resolve) => {
            const dialog = document.createElement('dialog');
            dialog.classList.add('dialog', 'rotarygroup', 'print-pin-dialog');
            dialog.setAttribute('aria-labelledby', 'print-unlock-pin-label');

            const form = document.createElement('form');
            form.method = 'dialog';
            form.autocomplete = 'off';
            const field = document.createElement('div');
            field.className = 'dialog-message';
            const label = document.createElement('label');
            label.id = 'print-unlock-pin-label';
            label.htmlFor = 'print-unlock-pin';
            label.textContent = api.getTranslation('print_unlock_pin_prompt');
            const input = document.createElement('input');
            input.id = label.htmlFor;
            input.className = 'form-input';
            input.type = 'password';
            input.inputMode = 'numeric';
            input.autocomplete = 'off';
            input.setAttribute('data-1p-ignore', '');
            input.pattern = '[0-9]{4}';
            input.maxLength = 4;
            input.required = true;
            input.autofocus = true;

            const keypad = document.createElement('div');
            keypad.id = 'print-unlock-keypad';
            const indicators = document.createElement('div');
            indicators.className = 'print-pin-indicators';
            indicators.setAttribute('aria-hidden', 'true');
            for (let i = 0; i < input.maxLength; i++) {
                indicators.append(document.createElement('span'));
            }
            const updateIndicators = () => {
                Array.from(indicators.children).forEach((indicator, i) => {
                    indicator.classList.toggle('filled', i < input.value.length);
                    indicator.classList.toggle('active', i === input.value.length);
                });
            };
            input.addEventListener('input', updateIndicators);
            keypad.addEventListener('click', updateIndicators);
            updateIndicators();
            keypad.append(indicators);
            field.append(label, input, keypad);
            if (notice) {
                const costNotice = document.createElement('p');
                costNotice.id = 'print-unlock-cost-notice';
                costNotice.textContent = notice;
                field.append(costNotice);
                dialog.setAttribute('aria-describedby', costNotice.id);
            }

            const buttonbar = document.createElement('div');
            buttonbar.className = 'dialog-buttonbar';
            const unlock = api.button.create('reset_lock', 'fa fa-check', 'default', 'dialog-');
            unlock.value = 'unlock';
            const cancel = api.button.create('cancel', 'fa fa-times', 'default', 'dialog-');
            cancel.formNoValidate = true;
            buttonbar.append(unlock, cancel);
            form.append(field, buttonbar);
            dialog.append(form);

            const viewport = window.visualViewport;
            const keyboard = navigator.virtualKeyboard;
            const startHeight = viewport?.height;
            const startWidth = viewport?.width;
            const startScale = viewport?.scale;
            const listeners = new AbortController();
            const updateKeypad = () => {
                const viewportShrank =
                    navigator.maxTouchPoints > 0 &&
                    viewport &&
                    viewport.width === startWidth &&
                    viewport.scale === startScale &&
                    startHeight - viewport.height >= 100;
                const nativeKeyboardVisible = keyboard?.boundingRect.height > 0 || viewportShrank;
                keypad.hidden = nativeKeyboardVisible;
                dialog.classList.toggle('print-pin-dialog--keypad', !keypad.hidden);
            };
            viewport?.addEventListener('resize', updateKeypad, { signal: listeners.signal });
            keyboard?.addEventListener('geometrychange', updateKeypad, { signal: listeners.signal });
            dialog.addEventListener('close', () => {
                listeners.abort();
                const pin = dialog.returnValue === 'unlock' ? input.value : null;
                dialog.remove();
                resolve(pin);
            });
            document.body.append(dialog);
            virtualKeyboard.initialize('numeric', '#print-unlock-pin', '#print-unlock-keypad');
            keypad.querySelectorAll('button').forEach((button) => button.classList.add('rotaryfocus'));
            const backspace = keypad.querySelector('.backspace');
            const chevron = document.createElement('i');
            chevron.className = 'fa fa-chevron-left';
            chevron.setAttribute('aria-hidden', 'true');
            backspace.replaceChildren(chevron);
            backspace.setAttribute('aria-label', api.getTranslation('delete'));
            dialog.showModal();
            updateKeypad();
        });
    };

    api.reloadPage = function () {
        const url = new URL(window.location.href);
        url.searchParams.set('refresh', '1');
        window.location.href = url.toString();
    };

    api.getRequest = function (url) {
        api.console.log('Sending GET request to: ' + url);
        fetch(new Request(addCsrfToUrl(url)), {
            method: 'GET',
            mode: 'cors',
            credentials: 'same-origin'
        })
            .then(function (response) {
                if (response.status === 200) {
                    return response.text();
                } else if (response.status === 403) {
                    return response.text().then((bodyText) => {
                        throw new Error(bodyText || 'Forbidden');
                    });
                } else if (response.status === 404) {
                    throw new Error('No records found');
                } else {
                    throw new Error('Unhandled request status: ' + response.status);
                }
            })
            .then(function (data) {
                api.console.log(data);
            })
            .catch(function (error) {
                if (api.isCsrfErrorText(error.message)) {
                    api.handleCsrfMismatch(url);
                    return;
                }
                api.console.log('Error occurred: ' + error.message);
            });
    };

    api.isVideoFile = function (filename) {
        const extension = api.getFileExtension(filename);

        return extension === 'mp4' || extension === 'gif';
    };

    api.getFileExtension = function (filename) {
        const parts = filename.split('.');

        return parts[parts.length - 1];
    };

    api.resetPrintErrorMessage = function (cb, to) {
        setTimeout(() => {
            api.overlay.close();
            cb();
            api.isPrinting = false;
        }, to);
    };

    let galleryPrintCountRevision = 0;
    let pendingGalleryPrintCountRevision = null;

    function renderGalleryPrintCount(counter, count, locked) {
        counter.find('.gallery-print-count-value').text(count ?? '—');
        counter
            .add('.pswp__button--print')
            .toggleClass('error', locked === true)
            .toggleClass('warning', locked === null);
    }

    api.refreshGalleryPrintCount = function () {
        const counter = $('#gallery-print-count');
        if (!counter.length || pendingGalleryPrintCountRevision === galleryPrintCountRevision) {
            return;
        }

        const revision = ++galleryPrintCountRevision;
        pendingGalleryPrintCountRevision = revision;
        $.ajax({
            method: 'GET',
            url: environment.publicFolders.api + '/printDB.php',
            cache: false,
            data: api.addCsrfToPayload({ action: 'getPrintCount' }),
            success: (data) => {
                if (revision === galleryPrintCountRevision) {
                    renderGalleryPrintCount(counter, data.count, data.locked);
                }
            },
            error: () => {
                if (revision === galleryPrintCountRevision) {
                    renderGalleryPrintCount(counter, null, null);
                }
            },
            complete: () => {
                if (pendingGalleryPrintCountRevision === revision) {
                    pendingGalleryPrintCountRevision = null;
                }
            }
        });
    };

    api.refreshGalleryAiCount = function () {
        const counter = $('#gallery-ai-count');
        if (!counter.length) {
            return;
        }
        $.ajax({
            method: 'GET',
            url: environment.publicFolders.api + '/ai/themes.php',
            cache: false,
            success: (data) => {
                const usage = data && data.usage;
                if (!usage || typeof usage.maxJobsPerEvent !== 'number' || usage.maxJobsPerEvent <= 0) {
                    return;
                }
                counter.find('.gallery-ai-count-value').text(String(usage.eventCount ?? '–'));
                counter
                    .toggleClass('error', usage.limitReached === true)
                    .toggleClass('warning', usage.eventCount === null);
            },
            error: () => {
                counter.addClass('warning').removeClass('error');
            }
        });
    };

    api.printImage = function (imageSrc, copies, cb) {
        if (api.isVideoFile(imageSrc)) {
            api.console.log('ERROR: An error occurred: attempt to print non printable file.');
            api.overlay.showError(api.getTranslation('no_printing'));
            setTimeout(() => api.overlay.close(), notificationTimeout);
        } else if (api.isPrinting) {
            api.console.log('Printing in progress: ' + api.isPrinting);
        } else {
            api.overlay.show(api.getTranslation('printing'));
            api.isPrinting = true;
            if (typeof remoteBuzzerClient !== 'undefined') {
                remoteBuzzerClient.inProgress('print');
            }
            $.ajax({
                method: 'GET',
                url: environment.publicFolders.api + '/print.php',
                data: {
                    filename: imageSrc,
                    copies: copies,
                    [csrf.key]: csrf.token
                },
                success: (data) => {
                    api.console.log('Picture processed: ', data);

                    const counter = $('#gallery-print-count');
                    const locked = data.status === 'locking' || data.locked === true;
                    if (counter.length && (data.status === 'ok' || locked)) {
                        galleryPrintCountRevision++;
                        renderGalleryPrintCount(counter, data.count, locked);
                    }

                    if (data.status == 'locking') {
                        api.overlay.showWarning(
                            config.print.locking_msg + ' (' + api.getTranslation('printed') + ' ' + data.count + ')'
                        );
                        api.resetPrintErrorMessage(cb, config.print.time);
                        $('.print-unlock-button').removeClass('hidden');
                    } else if (data.status == 'queued') {
                        api.overlay.showWarning(api.getTranslation('print_queued'));
                        api.resetPrintErrorMessage(cb, 2000);
                    } else if (data.status == 'error') {
                        if (data.error) {
                            api.console.log('ERROR: An error occurred: ', data.error);
                            api.overlay.showError(data.error);
                        } else {
                            api.console.log('ERROR: An error occurred on print.');
                            api.overlay.showError(api.getTranslation('error'));
                        }
                        api.resetPrintErrorMessage(cb, config.print.time);
                    } else {
                        setTimeout(function () {
                            api.overlay.close();
                            cb();
                            api.isPrinting = false;
                        }, config.print.time);
                    }
                },
                error: (jqXHR, textStatus) => {
                    api.console.log('ERROR: Print failed: ', textStatus);
                    api.overlay.showError(api.getTranslation('error'));
                    api.resetPrintErrorMessage(cb, notificationTimeout);
                }
            });
        }
    };

    api.printPayment = function (imageSrc, copies, cb) {
        if (!config.payments?.enabled || config.payments?.provider !== 'sumup') {
            api.printImage(imageSrc, copies, cb);
            return;
        }
        if (api.isVideoFile(imageSrc)) {
            api.overlay.showError(api.getTranslation('no_printing'));
            setTimeout(() => api.overlay.close(), notificationTimeout);
            return;
        }
        if (api.isPrinting) {
            api.console.log('Printing in progress: ' + api.isPrinting);
            return;
        }

        const priceCents = Number(config.payments?.price_cents || 0);
        let priceValue;
        try {
            priceValue = new Intl.NumberFormat(document.documentElement.lang || undefined, {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2
            }).format(priceCents / 100);
        } catch {
            priceValue = (priceCents / 100).toFixed(2).replace('.', ',');
        }
        const messageTemplate = config.payments?.message || api.getTranslation('payments_message');
        const paymentMessage = String(messageTemplate).replace('%price%', priceValue);
        const paymentQrMsg = api.getTranslation('payments_qr_message');
        const paymentTerminalMsg = api.getTranslation('payments_terminal_message');
        const cancelLabel = api.getTranslation('cancel') || 'Cancel';
        const previousFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;

        const showPlainMessage = (type, message) => {
            if (type === 'error') {
                api.overlay.showError('');
            } else if (type === 'success') {
                api.overlay.showSuccess('');
            } else {
                api.overlay.show('');
            }
            if (api.overlay.element) {
                api.overlay.element.classList.remove('overlay-qr', 'overlay-both', 'overlay--interactive');
                api.overlay.element.removeAttribute('aria-modal');
                api.overlay.element.removeAttribute('aria-label');
                delete api.overlay.element.dataset.paymentJobId;
                delete api.overlay.element.dataset.paymentTimeout;
                api.overlay.element.setAttribute('role', 'status');
                api.overlay.element.setAttribute('aria-live', 'polite');
                api.overlay.element.style.background = 'rgba(18, 18, 18, 0.92)';
                api.overlay.element.style.color =
                    type === 'error' ? '#ff8a95' : type === 'success' ? '#75e0a7' : '#ffffff';
                api.overlay.element.textContent = message;
            }
        };

        const cancelPaymentOnServer = (jobId) => {
            if (!jobId) {
                return;
            }
            $.ajax({
                method: 'POST',
                url: environment.publicFolders.api + '/cancelPayment.php',
                dataType: 'json',
                data: api.addCsrfToPayload({ job_id: String(jobId) })
            });
        };

        showPlainMessage('progress', paymentMessage);
        api.isPrinting = true;
        if (typeof remoteBuzzerClient !== 'undefined') {
            remoteBuzzerClient.inProgress('print');
        }

        $.ajax({
            method: 'POST',
            url: environment.publicFolders.api + '/startPaymentPrint.php',
            dataType: 'json',
            data: api.addCsrfToPayload({ filename: imageSrc, copies: copies }),
            success: (data) => {
                if (!data || typeof data !== 'object') {
                    showPlainMessage('error', api.getTranslation('payments_error'));
                    api.resetPrintErrorMessage(cb, notificationTimeout);
                    return;
                }
                if (data.status === 'disabled') {
                    api.overlay.close();
                    api.isPrinting = false;
                    api.printImage(imageSrc, copies, cb);
                } else if (data.status === 'success') {
                    showPlainMessage('success', api.getTranslation('payments_success'));
                    setTimeout(() => {
                        api.overlay.close();
                        api.isPrinting = false;
                        if (typeof cb === 'function') {
                            cb();
                        }
                    }, 1200);
                } else if (data.status === 'qr' || data.status === 'both') {
                    const qrDataUri = typeof data.qr_data_uri === 'string' ? data.qr_data_uri : '';
                    if (!data.job_id || !qrDataUri.startsWith('data:image/')) {
                        showPlainMessage('error', api.getTranslation('payments_url_missing'));
                        api.resetPrintErrorMessage(cb, notificationTimeout);
                        return;
                    }

                    api.overlay.show('');
                    const overlay = api.overlay.element;
                    if (!overlay) {
                        api.isPrinting = false;
                        if (typeof cb === 'function') {
                            cb();
                        }
                        return;
                    }

                    overlay.classList.remove('overlay-both', 'overlay-qr');
                    overlay.classList.add(
                        data.status === 'both' ? 'overlay-both' : 'overlay-qr',
                        'overlay--interactive'
                    );
                    overlay.style.background = 'rgba(18, 18, 18, 0.92)';
                    overlay.style.color = '#ffffff';
                    overlay.setAttribute('role', 'dialog');
                    overlay.setAttribute('aria-modal', 'true');
                    overlay.setAttribute('aria-label', paymentMessage);
                    overlay.dataset.paymentJobId = String(data.job_id);
                    overlay.dataset.paymentTimeout = String(config.payments?.timeout || 60);
                    overlay._paymentRestoreFocus = previousFocus;
                    overlay._paymentOnDone = cb;
                    overlay.textContent = '';

                    const wrap = document.createElement('div');
                    wrap.style.textAlign = 'center';

                    const msgEl = document.createElement('div');
                    msgEl.style.fontSize = '1.4em';
                    msgEl.style.marginBottom = '12px';
                    msgEl.setAttribute('role', 'status');
                    msgEl.setAttribute('aria-live', 'polite');
                    msgEl.textContent = paymentMessage;
                    wrap.appendChild(msgEl);

                    const qrMsgEl = document.createElement('div');
                    qrMsgEl.style.marginBottom = '10px';
                    qrMsgEl.textContent = paymentQrMsg;
                    wrap.appendChild(qrMsgEl);

                    const imgEl = document.createElement('img');
                    imgEl.src = qrDataUri;
                    imgEl.alt = paymentQrMsg;
                    imgEl.width = 300;
                    imgEl.height = 300;
                    imgEl.style.maxWidth = '300px';
                    imgEl.style.width = '80%';
                    imgEl.style.height = 'auto';
                    imgEl.style.background = '#fff';
                    imgEl.style.padding = '10px';
                    imgEl.style.borderRadius = '12px';
                    wrap.appendChild(imgEl);

                    if (data.status === 'both') {
                        const termEl = document.createElement('div');
                        termEl.style.marginTop = '12px';
                        termEl.textContent = paymentTerminalMsg;
                        wrap.appendChild(termEl);
                    }

                    const cancelBtn = document.createElement('button');
                    cancelBtn.type = 'button';
                    cancelBtn.className = 'button rotaryfocus';
                    cancelBtn.style.marginTop = '16px';
                    cancelBtn.style.width = 'auto';
                    cancelBtn.style.height = 'auto';
                    cancelBtn.style.minWidth = '120px';
                    cancelBtn.style.minHeight = '44px';
                    cancelBtn.style.padding = '0.75rem 1.5rem';
                    cancelBtn.style.borderRadius = '0.75rem';
                    cancelBtn.style.fontSize = '1rem';
                    cancelBtn.style.cursor = 'pointer';
                    cancelBtn.textContent = cancelLabel;

                    const activeJobId = String(data.job_id);
                    const onKeyDown = (ev) => {
                        if (!overlay.isConnected) {
                            document.removeEventListener('keydown', onKeyDown);
                            return;
                        }
                        if (ev.key === 'Escape') {
                            ev.preventDefault();
                            closeQrOverlay();
                        } else if (ev.key === 'Tab') {
                            const focusable = Array.from(
                                overlay.querySelectorAll(
                                    'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])'
                                )
                            );
                            if (focusable.length === 0) {
                                ev.preventDefault();
                                return;
                            }
                            const first = focusable[0];
                            const last = focusable[focusable.length - 1];
                            if (ev.shiftKey && document.activeElement === first) {
                                ev.preventDefault();
                                last.focus();
                            } else if (!ev.shiftKey && document.activeElement === last) {
                                ev.preventDefault();
                                first.focus();
                            } else if (!overlay.contains(document.activeElement)) {
                                ev.preventDefault();
                                first.focus();
                            }
                        }
                    };
                    const cleanupListeners = () => {
                        document.removeEventListener('keydown', onKeyDown);
                    };
                    overlay._paymentCleanupListeners = cleanupListeners;

                    const closeQrOverlay = () => {
                        cleanupListeners();
                        cancelPaymentOnServer(activeJobId);
                        api.overlay.close();
                        api.isPrinting = false;
                        if (typeof cb === 'function') {
                            cb();
                        }
                        if (previousFocus && previousFocus.isConnected) {
                            previousFocus.focus();
                        }
                    };

                    cancelBtn.addEventListener('click', closeQrOverlay);
                    document.addEventListener('keydown', onKeyDown);
                    wrap.appendChild(cancelBtn);

                    overlay.appendChild(wrap);
                    cancelBtn.focus();
                } else if (data.status === 'expired') {
                    showPlainMessage('error', api.getTranslation('payments_expired'));
                    api.resetPrintErrorMessage(cb, notificationTimeout);
                } else {
                    showPlainMessage('error', data.error || api.getTranslation('payments_failed'));
                    api.resetPrintErrorMessage(cb, notificationTimeout);
                }
            },
            error: (jqXHR) => {
                const msg = jqXHR?.responseJSON?.error || api.getTranslation('payments_error');
                showPlainMessage('error', msg);
                api.resetPrintErrorMessage(cb, notificationTimeout);
            }
        });
    };

    // Enter and Escape can close a dialog before their keyup reaches the page shortcuts.
    const keysPressedInDialog = new Set();
    document.addEventListener(
        'keydown',
        (event) => {
            const key = event.code || event.key;
            if (document.querySelector('dialog[open]')) {
                keysPressedInDialog.add(key);
            } else if (!event.repeat) {
                keysPressedInDialog.delete(key);
            }
        },
        true
    );
    document.addEventListener(
        'keyup',
        (event) => {
            if (keysPressedInDialog.delete(event.code || event.key) || document.querySelector('dialog[open]')) {
                event.stopImmediatePropagation();
            }
        },
        true
    );

    $(document).on('keyup', function (ev) {
        if (config.reload.key && parseInt(config.reload.key, 10) === ev.keyCode) {
            api.reloadPage();
        }
    });

    return api;
})();

// Init on domready
$(function () {
    photoboothTools.renderLucideIcons(document);
    photoboothTools.initialize().then(() => {
        photoboothTools.console.log('PhotoboothTools: initialized');
        photoboothTools.console.log('Loglevel: ' + config.dev.loglevel);
    });
});
