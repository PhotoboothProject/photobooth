/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools csrf rotaryController */

// eslint-disable-next-line no-unused-vars
const photoboothWirelessShare = (function () {
    'use strict';

    const DEFAULT_TEXTS = {
        modalTitle: 'Send Photo Wirelessly',
        selectPrompt: 'Which phone do you have?',
        androidTitle: 'Android',
        androidSub: 'Quick Share',
        iphoneTitle: 'iPhone',
        iphoneSub: 'AirDrop',
        androidHint: 'Open Quick Share on your phone and set visibility to Everyone.',
        iphoneHint: 'On iPhone, open Settings > General > AirDrop and choose Everyone for 10 minutes.',
        scanning: 'Searching for nearby phones...',
        idle: 'Scan paused',
        showGuide: 'Guide',
        hideGuide: 'Hide video',
        guideCaption: 'Video guide',
        back: 'Back',
        rescan: 'Rescan',
        noAndroid: 'No Android phones found yet.\nOpen Quick Share on your phone and set it to Everyone.',
        noIphone: 'No iPhones found yet.\nTap Rescan while AirDrop is set to Everyone.',
        send: 'Send',
        connecting: 'Connecting...',
        waitingAccept: 'Tap Accept on your phone',
        sending: 'Sending photo...',
        finished: 'Photo sent!',
        rejected: 'Declined on phone',
        cancelled: 'Transfer cancelled',
        failed: 'Transfer failed',
        pinLabel: 'Verify PIN on phone',
        cancel: 'Cancel',
        sendAnother: 'Send to another phone',
        done: 'Done',
        close: 'Close',
        serviceOffline: 'Wireless sharing is currently unavailable.'
    };

    function boolSetting(obj, key, fallback) {
        if (!obj || !Object.prototype.hasOwnProperty.call(obj, key)) {
            return fallback;
        }
        return Boolean(obj[key]);
    }

    function strSetting(obj, key, fallback) {
        if (!obj || !Object.prototype.hasOwnProperty.call(obj, key)) {
            return fallback;
        }
        return typeof obj[key] === 'string' ? obj[key].trim() : fallback;
    }

    function readWsSettings() {
        const raw =
            typeof config !== 'undefined' &&
            config &&
            config.wireless_share &&
            typeof config.wireless_share === 'object'
                ? config.wireless_share
                : {};
        const quickshareEnabled = boolSetting(raw, 'quickshare_enabled', true);
        const airdropEnabled = boolSetting(raw, 'airdrop_enabled', true);
        const enabled = boolSetting(raw, 'enabled', false) && (quickshareEnabled || airdropEnabled);
        return {
            enabled: enabled,
            quickshareEnabled: quickshareEnabled,
            airdropEnabled: airdropEnabled,
            showGuideVideo: boolSetting(raw, 'show_guide_video', true),
            bleCompress:
                raw.ble_compress === true
                    ? 'always'
                    : raw.ble_compress === false
                      ? 'off'
                      : strSetting(raw, 'ble_compress', 'off'),
            quickshareVideo: strSetting(raw, 'quickshare_video', 'private/videos/wireless-share/quickshare.mp4'),
            airdropVideo: strSetting(raw, 'airdrop_video', 'private/videos/wireless-share/airdrop.mp4'),
            texts: {
                modalTitle: strSetting(raw, 'modal_title', ''),
                selectPrompt: strSetting(raw, 'select_prompt', ''),
                androidHint: strSetting(raw, 'android_hint', ''),
                iphoneHint: strSetting(raw, 'iphone_hint', ''),
                guideCaption: strSetting(raw, 'guide_caption', ''),
                androidTitle: strSetting(raw, 'android_title', ''),
                androidSub: strSetting(raw, 'android_sub', ''),
                iphoneTitle: strSetting(raw, 'iphone_title', ''),
                iphoneSub: strSetting(raw, 'iphone_sub', ''),
                noAndroidText: strSetting(raw, 'no_android_text', ''),
                noIphoneText: strSetting(raw, 'no_iphone_text', ''),
                waitingAcceptText: strSetting(raw, 'waiting_accept_text', ''),
                finishedText: strSetting(raw, 'finished_text', '')
            }
        };
    }

    const wsSettings = readWsSettings();
    const singlePlatform =
        wsSettings.quickshareEnabled && !wsSettings.airdropEnabled
            ? 'android'
            : !wsSettings.quickshareEnabled && wsSettings.airdropEnabled
              ? 'iphone'
              : null;

    function escHtml(str) {
        return String(str === null || str === undefined ? '' : str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function tr(key, fallback) {
        if (typeof photoboothTools !== 'undefined' && photoboothTools && photoboothTools.translations) {
            const val = photoboothTools.translations['wireless_share:' + key];
            if (typeof val === 'string' && val.trim() !== '') {
                return val;
            }
        }
        return fallback;
    }

    function formatSafeMultiline(str) {
        return escHtml(str).replace(/\r?\n/g, '<br>');
    }

    function buildTextTable() {
        const ct = wsSettings.texts;
        const table = {
            modalTitle: tr('ui_modal_title', DEFAULT_TEXTS.modalTitle),
            selectPrompt: tr('ui_select_prompt', DEFAULT_TEXTS.selectPrompt),
            androidTitle: tr('ui_android_title', DEFAULT_TEXTS.androidTitle),
            androidSub: tr('ui_android_sub', DEFAULT_TEXTS.androidSub),
            iphoneTitle: tr('ui_iphone_title', DEFAULT_TEXTS.iphoneTitle),
            iphoneSub: tr('ui_iphone_sub', DEFAULT_TEXTS.iphoneSub),
            androidHint: tr('ui_android_hint', DEFAULT_TEXTS.androidHint),
            iphoneHint: tr('ui_iphone_hint', DEFAULT_TEXTS.iphoneHint),
            scanning: tr('ui_scanning', DEFAULT_TEXTS.scanning),
            idle: tr('ui_idle', DEFAULT_TEXTS.idle),
            showGuide: tr('ui_show_guide', DEFAULT_TEXTS.showGuide),
            hideGuide: tr('ui_hide_guide', DEFAULT_TEXTS.hideGuide),
            guideCaption: tr('ui_guide_caption', DEFAULT_TEXTS.guideCaption),
            back: tr('ui_back', DEFAULT_TEXTS.back),
            rescan: tr('ui_rescan', DEFAULT_TEXTS.rescan),
            noAndroid: tr('ui_no_android', DEFAULT_TEXTS.noAndroid),
            noIphone: tr('ui_no_iphone', DEFAULT_TEXTS.noIphone),
            send: tr('ui_send', DEFAULT_TEXTS.send),
            connecting: tr('ui_connecting', DEFAULT_TEXTS.connecting),
            waitingAccept: tr('ui_waiting_accept', DEFAULT_TEXTS.waitingAccept),
            sending: tr('ui_sending', DEFAULT_TEXTS.sending),
            finished: tr('ui_finished', DEFAULT_TEXTS.finished),
            rejected: tr('ui_rejected', DEFAULT_TEXTS.rejected),
            cancelled: tr('ui_cancelled', DEFAULT_TEXTS.cancelled),
            failed: tr('ui_failed', DEFAULT_TEXTS.failed),
            pinLabel: tr('ui_pin_label', DEFAULT_TEXTS.pinLabel),
            cancel: tr('ui_cancel', DEFAULT_TEXTS.cancel),
            sendAnother: tr('ui_send_another', DEFAULT_TEXTS.sendAnother),
            done: tr('ui_done', DEFAULT_TEXTS.done),
            close: tr('ui_close', DEFAULT_TEXTS.close),
            serviceOffline: tr('ui_service_offline', DEFAULT_TEXTS.serviceOffline)
        };

        if (ct.modalTitle) {
            table.modalTitle = ct.modalTitle;
        }
        if (ct.selectPrompt) {
            table.selectPrompt = ct.selectPrompt;
        }
        if (ct.guideCaption) {
            table.guideCaption = ct.guideCaption;
        }
        if (ct.androidTitle) {
            table.androidTitle = ct.androidTitle;
        }
        if (ct.androidSub) {
            table.androidSub = ct.androidSub;
        }
        if (ct.iphoneTitle) {
            table.iphoneTitle = ct.iphoneTitle;
        }
        if (ct.iphoneSub) {
            table.iphoneSub = ct.iphoneSub;
        }
        if (ct.waitingAcceptText) {
            table.waitingAccept = ct.waitingAcceptText;
        }
        if (ct.finishedText) {
            table.finished = ct.finishedText;
        }
        table.androidHint = formatSafeMultiline(ct.androidHint || table.androidHint);
        table.iphoneHint = formatSafeMultiline(ct.iphoneHint || table.iphoneHint);
        table.noAndroid = formatSafeMultiline(ct.noAndroidText || table.noAndroid);
        table.noIphone = formatSafeMultiline(ct.noIphoneText || table.noIphone);

        return table;
    }

    let T = buildTextTable();

    const uiState = {
        open: false,
        filename: '',
        platform: null,
        pollTimer: null,
        keepAliveCounter: 0,
        lastOpenAt: 0,
        lastAutoStartAt: 0,
        clearedGen: -1,
        lastRenderKey: '',
        pollError: '',
        actionError: '',
        cachedCsrf: null,
        csrfFetched: false,
        daemonState: null,
        airdropScanPending: false,
        showGuide: true,
        videoFailed: {},
        pollSeq: 0,
        pollAbort: null,
        pollPending: false,
        modalEpoch: 0,
        activeTriggerEl: null,
        lastUserSendFile: '',
        bleFallbackSentForFile: ''
    };

    function logDev(msg, err) {
        if (typeof photoboothTools !== 'undefined' && photoboothTools && photoboothTools.console) {
            photoboothTools.console.logDev(msg, err ? err.message || String(err) : '');
        }
    }

    function getPublicFolders() {
        const isGallerySubdir = window.location.pathname.indexOf('/gallery') !== -1;
        const prefix = isGallerySubdir ? '../' : '';
        if (typeof environment !== 'undefined' && environment && environment.publicFolders) {
            return {
                api: (environment.publicFolders.api || prefix + 'api').replace(/\/+$/, ''),
                thumbs: (environment.publicFolders.thumbs || prefix + 'data/thumbs').replace(/\/+$/, ''),
                images: (environment.publicFolders.images || prefix + 'data/images').replace(/\/+$/, '')
            };
        }
        return {
            api: prefix + 'api',
            thumbs: prefix + 'data/thumbs',
            images: prefix + 'data/images'
        };
    }

    function getBasePrefix() {
        if (
            typeof environment !== 'undefined' &&
            environment &&
            typeof environment.baseUrl === 'string' &&
            environment.baseUrl !== ''
        ) {
            return environment.baseUrl.replace(/\/+$/, '') + '/';
        }
        return window.location.pathname.indexOf('/gallery') !== -1 ? '../' : '';
    }

    function resolveGuideVideoUrl(platform) {
        const rawPath = platform === 'iphone' ? wsSettings.airdropVideo : wsSettings.quickshareVideo;
        if (!rawPath) {
            return '';
        }
        if (/^https?:\/\//i.test(rawPath) || (rawPath.charAt(0) === '/' && rawPath.charAt(1) !== '/')) {
            return rawPath;
        }
        if (rawPath.indexOf('//') === 0) {
            return '';
        }
        return getBasePrefix() + rawPath.replace(/^\.?\//, '');
    }

    function hasGuideVideo(platform) {
        return Boolean(
            wsSettings.showGuideVideo && platform && !uiState.videoFailed[platform] && resolveGuideVideoUrl(platform)
        );
    }

    function apiUrl(action, extraQuery) {
        const folders = getPublicFolders();
        return folders.api + '/wirelessShare.php?action=' + encodeURIComponent(action) + (extraQuery || '');
    }

    async function ensureCsrfToken() {
        if (typeof csrf !== 'undefined' && csrf && csrf.key && csrf.token) {
            return csrf;
        }
        if (uiState.csrfFetched) {
            return uiState.cachedCsrf;
        }
        uiState.csrfFetched = true;
        try {
            const folders = getPublicFolders();
            const res = await fetch(folders.api + '/csrf.php', {
                method: 'GET',
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            });
            if (res.ok) {
                const data = await res.json();
                if (data && data.key && data.token) {
                    uiState.cachedCsrf = data;
                    return data;
                }
            }
        } catch (err) {
            logDev('csrf fetch skipped', err);
        }
        return null;
    }

    async function callApi(action, method, payload, extraQuery, signal) {
        const headers = { Accept: 'application/json' };
        const init = {
            method: method || 'GET',
            credentials: 'same-origin',
            headers: headers
        };
        if (signal) {
            init.signal = signal;
        }
        if ((method || 'GET').toUpperCase() === 'POST') {
            const bodyObj = Object.assign({}, payload || {});
            const tokenObj = await ensureCsrfToken();
            if (tokenObj && tokenObj.key && tokenObj.token) {
                bodyObj[tokenObj.key] = tokenObj.token;
                headers['X-CSRF-Token'] = tokenObj.token;
            }
            headers['Content-Type'] = 'application/json';
            init.body = JSON.stringify(bodyObj);
        }
        const res = await fetch(apiUrl(action, extraQuery), init);
        const text = await res.text();
        let data;
        try {
            data = JSON.parse(text);
        } catch (parseErr) {
            throw new Error('Invalid server response (' + res.status + '): ' + (parseErr.message || 'parse error'), {
                cause: parseErr
            });
        }
        if (!res.ok || data.ok === false) {
            throw new Error(data.error || 'Request failed (' + res.status + ')');
        }
        return data;
    }

    function formatBytes(n) {
        if (!n || n <= 0) {
            return '0 KB';
        }
        if (n < 1024 * 1024) {
            return Math.round(n / 1024) + ' KB';
        }
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function deviceIconClass(type) {
        if (type === 'tablet') {
            return 'fa fa-tablet';
        }
        if (type === 'laptop') {
            return 'fa fa-laptop';
        }
        return 'fa fa-mobile';
    }

    function ensureModalDom() {
        let backdrop = document.getElementById('ws-modal-backdrop');
        if (backdrop) {
            return backdrop;
        }

        backdrop = document.createElement('div');
        backdrop.id = 'ws-modal-backdrop';
        backdrop.className = 'modal rotarygroup';
        backdrop.dataset.type = 'wireless-share';
        backdrop.innerHTML =
            '<div class="modal-inner ws-modal-inner" role="dialog" aria-modal="true" aria-labelledby="ws-modal-title" tabindex="-1">' +
            '<div class="modal-body ws-modal-body">' +
            '<div class="ws-header">' +
            '<img class="ws-thumb" id="ws-thumb" alt="">' +
            '<div class="ws-title-wrap">' +
            '<h3 class="ws-title" id="ws-modal-title">' +
            escHtml(T.modalTitle) +
            '</h3>' +
            '<div class="ws-subtitle" id="ws-filename-label"></div>' +
            '</div>' +
            '</div>' +
            '<div class="ws-stage-layout" id="ws-stage-layout">' +
            '<div class="ws-guide-pane" id="ws-guide-pane" hidden>' +
            '<div class="ws-guide-frame">' +
            '<video id="ws-guide-video" class="ws-guide-video" loop muted playsinline controls preload="auto"></video>' +
            '</div>' +
            '<div class="ws-guide-caption" id="ws-guide-caption"></div>' +
            '</div>' +
            '<div class="ws-body" id="ws-body"></div>' +
            '</div>' +
            '</div>' +
            '<div class="modal-buttonbar" id="ws-buttonbar"></div>' +
            '</div>';

        const videoEl = backdrop.querySelector('#ws-guide-video');
        if (videoEl) {
            videoEl.muted = true;
            videoEl.defaultMuted = true;
            videoEl.addEventListener('error', () => {
                if (uiState.platform) {
                    uiState.videoFailed[uiState.platform] = true;
                    renderModal();
                }
            });
        }

        backdrop.addEventListener('click', (ev) => {
            if (ev.target === backdrop) {
                const tr = uiState.daemonState && uiState.daemonState.transfer;
                if (!tr || !tr.active) {
                    closeModal();
                }
            }
        });

        document.body.appendChild(backdrop);
        return backdrop;
    }

    function openModal(filename) {
        if (!wsSettings.enabled || !filename) {
            return;
        }
        const now = Date.now();
        if (now - uiState.lastOpenAt < 350) {
            return;
        }
        uiState.lastOpenAt = now;
        T = buildTextTable();

        uiState.open = true;
        uiState.modalEpoch += 1;
        uiState.activeTriggerEl = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        uiState.filename = filename;
        uiState.platform = singlePlatform;
        const prefersReducedMotion =
            typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        uiState.showGuide = wsSettings.showGuideVideo && window.innerWidth >= 600 && !prefersReducedMotion;
        uiState.videoFailed = {};
        uiState.lastUserSendFile = '';
        uiState.bleFallbackSentForFile = '';
        uiState.lastRenderKey = '';
        uiState.pollError = '';
        uiState.actionError = '';
        uiState.lastAutoStartAt = now;

        const backdrop = ensureModalDom();
        const titleEl = backdrop.querySelector('#ws-modal-title');
        if (titleEl) {
            titleEl.textContent = T.modalTitle;
        }
        const folders = getPublicFolders();
        const thumbEl = backdrop.querySelector('#ws-thumb');
        if (thumbEl) {
            thumbEl.src = folders.thumbs + '/' + encodeURIComponent(filename);
            thumbEl.onerror = () => {
                thumbEl.onerror = null;
                thumbEl.src = folders.images + '/' + encodeURIComponent(filename);
            };
        }
        const nameEl = backdrop.querySelector('#ws-filename-label');
        if (nameEl) {
            nameEl.textContent = filename;
        }
        backdrop.style.display = 'flex';

        if (singlePlatform) {
            selectPlatform(singlePlatform);
        } else {
            renderModal();
        }
        if (
            typeof rotaryController !== 'undefined' &&
            rotaryController &&
            typeof rotaryController.focusSet === 'function'
        ) {
            rotaryController.focusSet('#ws-modal-backdrop');
        }
        const dialog = backdrop.querySelector('.ws-modal-inner');
        if (dialog && typeof dialog.focus === 'function') {
            dialog.focus();
        }
        startPolling();
    }

    function closeModal() {
        uiState.open = false;
        uiState.modalEpoch += 1;
        uiState.pollSeq += 1;
        uiState.airdropScanPending = false;
        stopPolling();
        syncGuideVideo(false);
        const backdrop = document.getElementById('ws-modal-backdrop');
        if (backdrop) {
            backdrop.style.display = 'none';
        }
        if (
            typeof rotaryController !== 'undefined' &&
            rotaryController &&
            typeof rotaryController.focusSet === 'function'
        ) {
            const pswpEl = document.querySelector('.pswp.pswp--open');
            const galleryEl = document.getElementById('gallery');
            const targetSelector = pswpEl
                ? '.pswp'
                : galleryEl && galleryEl.classList.contains('gallery--open')
                  ? '#gallery'
                  : '.stage--active';
            rotaryController.focusSet(targetSelector);
        }
        const trigger = uiState.activeTriggerEl;
        uiState.activeTriggerEl = null;
        if (trigger && document.body.contains(trigger) && typeof trigger.focus === 'function') {
            trigger.focus();
        }
        const tr = uiState.daemonState && uiState.daemonState.transfer;
        if (!tr || !tr.active) {
            callApi('discovery_stop', 'POST', {}).catch((err) => {
                logDev('discovery_stop ignored', err);
            });
        }
    }

    function selectPlatform(platform) {
        const epoch = ++uiState.modalEpoch;
        uiState.platform = platform;
        uiState.actionError = '';
        uiState.lastRenderKey = '';
        renderModal();

        if (platform === 'android') {
            uiState.lastAutoStartAt = Date.now();
            callApi('discovery_start', 'POST', {})
                .then(() => {
                    if (!uiState.open || epoch !== uiState.modalEpoch) {
                        return null;
                    }
                    uiState.actionError = '';
                    return pollOnce();
                })
                .catch((err) => {
                    if (!uiState.open || epoch !== uiState.modalEpoch) {
                        return;
                    }
                    uiState.actionError = err.message || T.serviceOffline;
                    renderModal();
                });
        } else if (platform === 'iphone') {
            callApi('discovery_stop', 'POST', {}).catch((err) => {
                logDev('discovery_stop ignored', err);
            });
            triggerAirDropScan(false);
        }
    }

    function goBackToSelect() {
        uiState.modalEpoch += 1;
        uiState.airdropScanPending = false;
        uiState.platform = null;
        uiState.actionError = '';
        uiState.lastRenderKey = '';
        renderModal();
        const tr = uiState.daemonState && uiState.daemonState.transfer;
        if (!tr || !tr.active) {
            callApi('discovery_stop', 'POST', {}).catch((err) => {
                logDev('discovery_stop ignored', err);
            });
        }
    }

    function startPolling() {
        stopPolling();
        pollOnce();
    }

    function scheduleNextPoll(seq) {
        if (!uiState.open || seq !== uiState.pollSeq) {
            return;
        }
        if (uiState.pollTimer !== null) {
            window.clearTimeout(uiState.pollTimer);
        }
        uiState.pollTimer = window.setTimeout(() => {
            uiState.pollTimer = null;
            pollOnce();
        }, 500);
    }

    function stopPolling() {
        uiState.pollPending = false;
        if (uiState.pollTimer !== null) {
            window.clearTimeout(uiState.pollTimer);
            uiState.pollTimer = null;
        }
        if (uiState.pollAbort) {
            uiState.pollAbort.abort();
            uiState.pollAbort = null;
        }
    }

    async function pollOnce() {
        if (!uiState.open) {
            return;
        }
        if (uiState.pollAbort) {
            uiState.pollPending = true;
            return;
        }
        const seq = ++uiState.pollSeq;
        const epoch = uiState.modalEpoch;
        const controller = typeof AbortController === 'function' ? new AbortController() : null;
        uiState.pollAbort = controller;
        try {
            const st = await callApi('state', 'GET', null, '', controller ? controller.signal : undefined);
            if (!uiState.open || seq !== uiState.pollSeq) {
                return;
            }
            uiState.daemonState = st;
            uiState.pollError = '';
            if (!(st.transfer && st.transfer.active) && uiState.platform === 'android' && st.discovering === false) {
                const now = Date.now();
                if (now - uiState.lastAutoStartAt >= 3000) {
                    uiState.lastAutoStartAt = now;
                    callApi('discovery_start', 'POST', {})
                        .then(() => {
                            if (uiState.open && epoch === uiState.modalEpoch) {
                                uiState.actionError = '';
                            }
                        })
                        .catch((err) => {
                            if (uiState.open && epoch === uiState.modalEpoch) {
                                uiState.actionError = err.message || T.serviceOffline;
                                renderModal();
                            }
                        });
                }
            }
            if (
                uiState.platform === 'android' &&
                wsSettings.bleCompress === 'on_demand' &&
                uiState.lastUserSendFile === uiState.filename &&
                uiState.bleFallbackSentForFile !== uiState.filename &&
                st.transfer &&
                st.transfer.file === uiState.filename &&
                st.transfer.protocol === 'quickshare' &&
                !st.transfer.active &&
                st.transfer.status === 'error' &&
                Number(st.transfer.ack_bytes || 0) === 0 &&
                Number(st.transfer.total_bytes || 0) > 950000 &&
                st.transfer.target_id
            ) {
                uiState.bleFallbackSentForFile = uiState.filename;
                uiState.clearedGen = st.transfer.generation;
                callApi('send', 'POST', {
                    file: uiState.filename,
                    endpoint_id: st.transfer.target_id,
                    ble_fallback: true
                }).catch((err) => {
                    if (uiState.open && epoch === uiState.modalEpoch) {
                        uiState.actionError = err.message || T.failed;
                        renderModal();
                    }
                });
            }
            renderModal();
        } catch (err) {
            if (err && err.name === 'AbortError') {
                return;
            }
            if (!uiState.open || seq !== uiState.pollSeq) {
                return;
            }
            uiState.pollError = err.message || T.serviceOffline;
            renderModal();
        } finally {
            if (uiState.pollAbort === controller) {
                uiState.pollAbort = null;
            }
            if (uiState.open && seq === uiState.pollSeq && uiState.pollPending) {
                uiState.pollPending = false;
                pollOnce();
            } else {
                scheduleNextPoll(seq);
            }
        }
    }

    async function sendToDevice(proto, targetId, targetName) {
        uiState.actionError = '';
        uiState.clearedGen = -1;
        uiState.lastUserSendFile = uiState.filename;
        uiState.bleFallbackSentForFile = '';
        try {
            if (proto === 'airdrop') {
                await callApi('airdrop_send', 'POST', {
                    file: uiState.filename,
                    to: targetId,
                    name: targetName
                });
            } else {
                await callApi('send', 'POST', {
                    file: uiState.filename,
                    endpoint_id: targetId
                });
            }
            await pollOnce();
        } catch (err) {
            uiState.actionError = err.message || T.failed;
            renderModal();
        }
    }

    async function triggerAirDropScan(silent) {
        if (uiState.airdropScanPending) {
            return;
        }
        const epoch = uiState.modalEpoch;
        uiState.airdropScanPending = true;
        if (!silent) {
            uiState.actionError = '';
            renderModal();
        }
        try {
            const ad = await callApi('airdrop_scan', 'POST', {});
            if (!uiState.open || epoch !== uiState.modalEpoch) {
                return;
            }
            if (!uiState.daemonState) {
                uiState.daemonState = {};
            }
            uiState.daemonState.airdrop = ad;
        } catch (err) {
            if (!silent && uiState.open && epoch === uiState.modalEpoch) {
                uiState.actionError = err.message || T.failed;
            }
        } finally {
            if (epoch === uiState.modalEpoch) {
                uiState.airdropScanPending = false;
                if (uiState.open) {
                    renderModal();
                }
            }
        }
    }

    async function resetTransferView() {
        const epoch = ++uiState.modalEpoch;
        const tr = uiState.daemonState && uiState.daemonState.transfer;
        if (tr && typeof tr.generation === 'number') {
            uiState.clearedGen = tr.generation;
        }
        uiState.platform = singlePlatform;
        uiState.actionError = '';
        uiState.lastRenderKey = '';
        try {
            await callApi('transfer_clear', 'POST', {});
            if (!uiState.open || epoch !== uiState.modalEpoch) {
                return;
            }
            if (singlePlatform) {
                selectPlatform(singlePlatform);
                await pollOnce();
            } else {
                await callApi('discovery_stop', 'POST', {}).catch((err) => {
                    logDev('discovery_stop ignored', err);
                });
                if (uiState.open && epoch === uiState.modalEpoch) {
                    await pollOnce();
                }
            }
        } catch (err) {
            logDev('resetTransferView failed', err);
            if (uiState.open && epoch === uiState.modalEpoch) {
                uiState.actionError = err.message || T.failed;
                renderModal();
            }
        }
    }

    function computeRenderKey(ds, tr, showTransfer) {
        const errText = uiState.pollError || uiState.actionError;
        if (showTransfer && tr) {
            return [
                'tx',
                tr.generation,
                tr.active,
                tr.status,
                tr.pin || '',
                tr.ack_bytes || 0,
                tr.total_bytes || 0,
                tr.error || '',
                errText
            ].join('|');
        }
        if (!uiState.platform) {
            return 'select|' + errText;
        }
        const canToggleGuide = hasGuideVideo(uiState.platform) ? 1 : 0;
        const guideKey = canToggleGuide && uiState.showGuide ? 1 : 0;
        if (!ds) {
            return (
                'nods|' +
                uiState.platform +
                '|' +
                guideKey +
                '|' +
                canToggleGuide +
                '|' +
                errText +
                '|' +
                uiState.airdropScanPending
            );
        }
        if (uiState.platform === 'android') {
            const eps = (ds.endpoints || []).map((e) => e.id + ':' + e.name).join(',');
            return ['android', ds.discovering ? 1 : 0, guideKey, canToggleGuide, eps, errText].join('|');
        }
        const ad = ds.airdrop || {};
        const devs = (ad.devices || []).map((d) => d.id + ':' + d.name).join(',');
        return [
            'iphone',
            ad.available ? 1 : 0,
            uiState.airdropScanPending || ad.scanning ? 1 : 0,
            guideKey,
            canToggleGuide,
            ad.message || '',
            devs,
            errText
        ].join('|');
    }

    function syncGuideVideo(showTransfer) {
        const backdrop = document.getElementById('ws-modal-backdrop');
        if (!backdrop) {
            return;
        }
        const inner = backdrop.querySelector('.ws-modal-inner');
        const layout = backdrop.querySelector('#ws-stage-layout');
        const pane = backdrop.querySelector('#ws-guide-pane');
        const videoEl = backdrop.querySelector('#ws-guide-video');
        const captionEl = backdrop.querySelector('#ws-guide-caption');
        if (!pane || !videoEl) {
            return;
        }

        const platform = uiState.platform;
        const targetSrc = resolveGuideVideoUrl(platform);
        const shouldShow = Boolean(
            uiState.open && !showTransfer && hasGuideVideo(platform) && uiState.showGuide && targetSrc
        );

        if (inner) {
            inner.classList.toggle('has-guide', shouldShow);
        }
        if (layout) {
            layout.classList.toggle('has-guide', shouldShow);
        }
        pane.hidden = !shouldShow;

        if (!shouldShow) {
            if (!videoEl.paused) {
                videoEl.pause();
            }
            return;
        }

        if (videoEl.getAttribute('data-ws-src') !== targetSrc) {
            videoEl.setAttribute('data-ws-src', targetSrc);
            videoEl.src = targetSrc;
            videoEl.load();
        }
        if (captionEl) {
            captionEl.textContent = T.guideCaption;
        }
        const playPromise = videoEl.play();
        if (playPromise && typeof playPromise.catch === 'function') {
            playPromise.catch((err) => {
                logDev('video autoplay deferred', err);
            });
        }
    }

    function modalButtonMarkup(id, iconClass, label, disabled) {
        return (
            '<button type="button" class="modal-button rotaryfocus" id="' +
            escHtml(id) +
            '"' +
            (disabled ? ' disabled' : '') +
            '>' +
            '<span class="modal-button--icon"><i class="' +
            escHtml(iconClass) +
            '" aria-hidden="true"></i></span>' +
            '<span class="modal-button--label">' +
            escHtml(label) +
            '</span>' +
            '</button>'
        );
    }

    function renderButtonBar(ds, tr, showTransfer) {
        if (showTransfer && tr) {
            if (tr.active) {
                return modalButtonMarkup('ws-cancel-btn', 'fa fa-times', T.cancel, false);
            }
            return (
                modalButtonMarkup('ws-another-btn', 'fa fa-share-alt', T.sendAnother, false) +
                modalButtonMarkup('ws-done-btn', 'fa fa-check', T.done, false)
            );
        }
        if (!uiState.platform) {
            return modalButtonMarkup('ws-close-btn', 'fa fa-times', T.close, false);
        }
        const scanningAd =
            uiState.platform === 'iphone' &&
            (uiState.airdropScanPending || Boolean(ds && ds.airdrop && ds.airdrop.scanning));
        return (
            (singlePlatform ? '' : modalButtonMarkup('ws-back-btn', 'fa fa-arrow-left', T.back, false)) +
            modalButtonMarkup('ws-rescan-btn', 'fa fa-sync', T.rescan, scanningAd) +
            modalButtonMarkup('ws-close-btn', 'fa fa-times', T.close, false)
        );
    }

    function renderPlatformSelect() {
        return (
            '<div class="ws-select-prompt">' +
            escHtml(T.selectPrompt) +
            '</div>' +
            '<div class="ws-platform-grid">' +
            '<button type="button" class="ws-platform-card rotaryfocus" data-ws-pick-platform="android">' +
            '<span class="ws-platform-icon">' +
            '<i class="fa-brands fa-android" aria-hidden="true"></i>' +
            '</span>' +
            '<span class="ws-platform-title">' +
            escHtml(T.androidTitle) +
            '</span>' +
            '<span class="ws-platform-sub">' +
            escHtml(T.androidSub) +
            '</span>' +
            '</button>' +
            '<button type="button" class="ws-platform-card rotaryfocus" data-ws-pick-platform="iphone">' +
            '<span class="ws-platform-icon">' +
            '<i class="fa-brands fa-apple" aria-hidden="true"></i>' +
            '</span>' +
            '<span class="ws-platform-title">' +
            escHtml(T.iphoneTitle) +
            '</span>' +
            '<span class="ws-platform-sub">' +
            escHtml(T.iphoneSub) +
            '</span>' +
            '</button>' +
            '</div>'
        );
    }

    function renderToolbar(scanning, platform) {
        const canToggle = hasGuideVideo(platform);
        let out =
            '<div class="ws-toolbar">' +
            '<div class="ws-scan-indicator">' +
            '<span class="ws-pulse-dot ' +
            (scanning ? '' : 'is-idle') +
            '"></span>' +
            '<span>' +
            escHtml(scanning ? T.scanning : T.idle) +
            '</span>' +
            '</div>';
        if (canToggle) {
            out +=
                '<button type="button" class="ws-guide-toggle rotaryfocus" id="ws-guide-toggle">' +
                '<i class="fa fa-play-circle" aria-hidden="true"></i> ' +
                escHtml(uiState.showGuide ? T.hideGuide : T.showGuide) +
                '</button>';
        }
        out += '</div>';
        return out;
    }

    function renderAndroidList(ds) {
        const scanning = Boolean(ds && ds.discovering);
        const devices = ((ds && ds.endpoints) || []).slice().sort((a, b) =>
            String(a.name || '')
                .toLowerCase()
                .localeCompare(String(b.name || '').toLowerCase())
        );

        let out = '<div class="ws-hint-banner"><p class="ws-hint-text">' + T.androidHint + '</p></div>';
        out += renderToolbar(scanning, 'android');

        if (devices.length === 0) {
            out += '<div class="ws-empty">' + T.noAndroid + '</div>';
        } else {
            out += '<div class="ws-device-list">';
            devices.forEach((ep) => {
                const name = ep.name || 'Android';
                out +=
                    '<button type="button" class="ws-device-card rotaryfocus" ' +
                    'data-ws-proto="quickshare" ' +
                    'data-ws-target-id="' +
                    escHtml(ep.id) +
                    '" ' +
                    'data-ws-target-name="' +
                    escHtml(name) +
                    '">' +
                    '<span class="ws-device-icon"><i class="' +
                    deviceIconClass(ep.device_type) +
                    '"></i></span>' +
                    '<span class="ws-device-meta">' +
                    '<div class="ws-device-name">' +
                    escHtml(name) +
                    '</div>' +
                    '</span>' +
                    '<span class="ws-send-cta">' +
                    escHtml(T.send) +
                    '</span>' +
                    '</button>';
            });
            out += '</div>';
        }
        return out;
    }

    function renderIphoneList(ds) {
        const ad = (ds && ds.airdrop) || {};
        const scanning = uiState.airdropScanPending || Boolean(ad.scanning);
        const devices = (ad.devices || []).slice().sort((a, b) =>
            String(a.name || '')
                .toLowerCase()
                .localeCompare(String(b.name || '').toLowerCase())
        );

        let out = '<div class="ws-hint-banner"><p class="ws-hint-text">' + T.iphoneHint + '</p></div>';
        out += renderToolbar(scanning, 'iphone');

        if (ad.message && ad.available === false) {
            out += '<div class="ws-empty">' + escHtml(ad.message) + '</div>';
            return out;
        }

        if (devices.length === 0) {
            out +=
                '<div class="ws-empty">' + (ad.message ? escHtml(ad.message) + '<br><br>' : '') + T.noIphone + '</div>';
        } else {
            out += '<div class="ws-device-list">';
            devices.forEach((dev) => {
                const name = dev.name || 'iPhone';
                out +=
                    '<button type="button" class="ws-device-card rotaryfocus" ' +
                    'data-ws-proto="airdrop" ' +
                    'data-ws-target-id="' +
                    escHtml(dev.id) +
                    '" ' +
                    'data-ws-target-name="' +
                    escHtml(name) +
                    '">' +
                    '<span class="ws-device-icon"><i class="fa fa-mobile"></i></span>' +
                    '<span class="ws-device-meta">' +
                    '<div class="ws-device-name">' +
                    escHtml(name) +
                    '</div>' +
                    '</span>' +
                    '<span class="ws-send-cta">' +
                    escHtml(T.send) +
                    '</span>' +
                    '</button>';
            });
            out += '</div>';
        }
        return out;
    }

    function renderTransferBox(tr) {
        let iconHtml = '';
        let statusLabel = T.connecting;
        if (tr.status === 'waiting_accept') {
            statusLabel = T.waitingAccept;
        } else if (tr.status === 'sending') {
            statusLabel = T.sending;
        } else if (tr.status === 'finished') {
            iconHtml = '<div class="ws-badge-ok"><i class="fa fa-check-circle"></i></div>';
            statusLabel = T.finished;
        } else if (tr.status === 'rejected') {
            iconHtml = '<div class="ws-badge-err"><i class="fa fa-times-circle"></i></div>';
            statusLabel = T.rejected;
        } else if (tr.status === 'cancelled') {
            iconHtml = '<div class="ws-badge-err"><i class="fa fa-ban"></i></div>';
            statusLabel = T.cancelled;
        } else if (tr.status === 'error') {
            iconHtml = '<div class="ws-badge-err"><i class="fa fa-exclamation-circle"></i></div>';
            statusLabel = tr.error || T.failed;
        }

        let pct = 0;
        if (tr.status === 'finished') {
            pct = 100;
        } else if (tr.total_bytes > 0) {
            pct = Math.min(100, Math.round((tr.ack_bytes / tr.total_bytes) * 100));
        }

        let out = '<div class="ws-transfer-box">';
        out += iconHtml;
        out += '<div class="ws-transfer-target">' + escHtml(tr.target_name || 'Device') + '</div>';
        out += '<div class="ws-transfer-status">' + escHtml(statusLabel) + '</div>';

        if (tr.pin && (tr.active || tr.status === 'connecting' || tr.status === 'waiting_accept')) {
            out +=
                '<div class="ws-pin-box">' +
                '<div class="ws-pin-label">' +
                escHtml(T.pinLabel) +
                '</div>' +
                '<div class="ws-pin-code">' +
                escHtml(tr.pin) +
                '</div>' +
                '</div>';
        }

        if (tr.active || tr.status === 'finished') {
            out +=
                '<div class="ws-progress-track"><div class="ws-progress-fill' +
                (tr.status === 'finished' ? ' is-finished' : '') +
                '" style="width:' +
                pct +
                '%"></div></div>';
            if (tr.total_bytes > 0) {
                out +=
                    '<div class="ws-progress-caption">' +
                    formatBytes(tr.status === 'finished' ? tr.total_bytes : tr.ack_bytes) +
                    ' / ' +
                    formatBytes(tr.total_bytes) +
                    ' (' +
                    pct +
                    '%)' +
                    '</div>';
            }
        }

        out += '</div>';
        return out;
    }

    function bindBodyEvents(body) {
        const guideToggleBtn = body.querySelector('#ws-guide-toggle');
        if (guideToggleBtn) {
            guideToggleBtn.addEventListener('click', () => {
                uiState.showGuide = !uiState.showGuide;
                renderModal();
            });
        }

        body.querySelectorAll('[data-ws-pick-platform]').forEach((card) => {
            card.addEventListener('click', () => {
                selectPlatform(card.getAttribute('data-ws-pick-platform'));
            });
        });

        body.querySelectorAll('.ws-device-card').forEach((card) => {
            card.addEventListener('click', () => {
                sendToDevice(
                    card.getAttribute('data-ws-proto'),
                    card.getAttribute('data-ws-target-id'),
                    card.getAttribute('data-ws-target-name')
                );
            });
        });
    }

    function bindFooterEvents(buttonbar) {
        const backBtn = buttonbar.querySelector('#ws-back-btn');
        if (backBtn) {
            backBtn.addEventListener('click', () => {
                goBackToSelect();
            });
        }

        const rescanBtn = buttonbar.querySelector('#ws-rescan-btn');
        if (rescanBtn) {
            rescanBtn.addEventListener('click', () => {
                uiState.actionError = '';
                if (uiState.platform === 'iphone') {
                    triggerAirDropScan(false);
                } else {
                    uiState.lastAutoStartAt = Date.now();
                    callApi('discovery_start', 'POST', { force: true })
                        .then(() => pollOnce())
                        .catch((err) => {
                            uiState.actionError = err.message || T.failed;
                            renderModal();
                        });
                }
            });
        }

        const closeBtn = buttonbar.querySelector('#ws-close-btn');
        if (closeBtn) {
            closeBtn.addEventListener('click', () => {
                closeModal();
            });
        }

        const cancelBtn = buttonbar.querySelector('#ws-cancel-btn');
        if (cancelBtn) {
            cancelBtn.addEventListener('click', () => {
                callApi('cancel', 'POST', {})
                    .then(() => pollOnce())
                    .catch((err) => {
                        logDev('cancel failed', err);
                    });
            });
        }

        const anotherBtn = buttonbar.querySelector('#ws-another-btn');
        if (anotherBtn) {
            anotherBtn.addEventListener('click', () => {
                resetTransferView();
            });
        }

        const doneBtn = buttonbar.querySelector('#ws-done-btn');
        if (doneBtn) {
            doneBtn.addEventListener('click', () => {
                closeModal();
            });
        }
    }

    function renderModal() {
        const backdrop = document.getElementById('ws-modal-backdrop');
        if (!backdrop || !uiState.open) {
            return;
        }

        const body = backdrop.querySelector('#ws-body');
        const buttonbar = backdrop.querySelector('#ws-buttonbar');
        const ds = uiState.daemonState;
        const tr = ds && ds.transfer;
        const showTransfer = Boolean(
            tr &&
            tr.status &&
            tr.status !== 'idle' &&
            tr.generation !== uiState.clearedGen &&
            (tr.active || tr.file === uiState.filename)
        );

        const renderKey = computeRenderKey(ds, tr, showTransfer);
        if (renderKey === uiState.lastRenderKey) {
            return;
        }
        uiState.lastRenderKey = renderKey;
        syncGuideVideo(showTransfer);

        const errText = uiState.pollError || uiState.actionError;
        let html = '';
        if (errText) {
            html +=
                '<div class="ws-alert-err" role="alert"><i class="fa fa-exclamation-triangle" aria-hidden="true"></i> ' +
                escHtml(errText) +
                '</div>';
        }

        if (showTransfer) {
            html += renderTransferBox(tr);
        } else if (!uiState.platform) {
            html += renderPlatformSelect();
        } else if (uiState.platform === 'android') {
            html += renderAndroidList(ds);
        } else {
            html += renderIphoneList(ds);
        }

        const activeEl = document.activeElement;
        let focusMatch = null;
        if (activeEl && backdrop.contains(activeEl)) {
            if (activeEl.id) {
                focusMatch = { attr: 'id', value: activeEl.id };
            } else if (activeEl.getAttribute('data-ws-pick-platform')) {
                focusMatch = {
                    attr: 'data-ws-pick-platform',
                    value: activeEl.getAttribute('data-ws-pick-platform')
                };
            } else if (activeEl.getAttribute('data-ws-target-id')) {
                focusMatch = {
                    attr: 'data-ws-target-id',
                    value: activeEl.getAttribute('data-ws-target-id')
                };
            }
        }

        if (body) {
            body.innerHTML = html;
            bindBodyEvents(body);
        }
        if (buttonbar) {
            buttonbar.innerHTML = renderButtonBar(ds, tr, showTransfer);
            bindFooterEvents(buttonbar);
        }
        if (focusMatch) {
            const restored = Array.from(backdrop.querySelectorAll('[' + focusMatch.attr + ']')).find(
                (el) => el.getAttribute(focusMatch.attr) === focusMatch.value
            );
            if (restored && typeof restored.focus === 'function') {
                restored.focus();
                if (
                    typeof rotaryController !== 'undefined' &&
                    rotaryController &&
                    typeof rotaryController.focusSet === 'function'
                ) {
                    backdrop.querySelectorAll('.focused').forEach((el) => el.classList.remove('focused'));
                    restored.classList.add('focused');
                }
            } else {
                const dialog = backdrop.querySelector('.ws-modal-inner');
                if (dialog && typeof dialog.focus === 'function') {
                    dialog.focus();
                }
            }
        }
    }

    document.addEventListener(
        'keydown',
        (ev) => {
            if (!uiState.open) {
                return;
            }
            if (ev.key === 'Escape') {
                ev.preventDefault();
                ev.stopPropagation();
                const tr = uiState.daemonState && uiState.daemonState.transfer;
                if (!tr || !tr.active) {
                    closeModal();
                }
                return;
            }
            if (ev.key === 'Tab') {
                const dialog = document.querySelector('#ws-modal-backdrop .ws-modal-inner');
                if (!dialog) {
                    return;
                }
                const focusables = Array.from(
                    dialog.querySelectorAll('button:not([disabled]), [href], [tabindex]:not([tabindex="-1"])')
                );
                if (focusables.length === 0) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (!dialog.contains(document.activeElement) || document.activeElement === dialog) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    (ev.shiftKey ? last : first).focus();
                } else if (ev.shiftKey && document.activeElement === first) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    last.focus();
                } else if (!ev.shiftKey && document.activeElement === last) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    first.focus();
                } else {
                    ev.stopPropagation();
                }
            }
        },
        { capture: true }
    );

    return {
        open: openModal,
        close: closeModal,
        isOpen: () => uiState.open,
        isTransferActive: () =>
            Boolean(uiState.daemonState && uiState.daemonState.transfer && uiState.daemonState.transfer.active)
    };
})();
