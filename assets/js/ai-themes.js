/* global photoBooth, rotaryController, photoboothTools */
(function () {
    'use strict';

    const POLL_MIN_MS = 1500;
    const POLL_MAX_MS = 4000;
    const MAX_WAIT_MS = 60000;
    const MAX_WAIT_COLLAGE_MS = 180000;
    const ERROR_NOTICE_MS = 2000;

    let apiBase = 'api';
    let previewsUrl = '';
    let csrfToken = '';
    let csrfPromise = null;
    let themesCache = null;
    let themesPromise = null;
    let themesRefreshPromise = null;
    let pendingThemesRender = false;

    const knownOutputs = new Set();
    const cacheByOriginal = new Map();

    let barEl = null;
    let stageEl = null;
    let openBtn = null;
    let keepBtn = null;
    let statusEl = null;
    let pickerEl = null;
    let listEl = null;
    let navCloseBtn = null;

    let currentOriginal = '';
    let currentOriginalFiles = [];
    let currentCollageLayout;
    let currentStyle = '';
    let enablePicture = true;
    let enableCollage = false;
    let autoApply = false;
    let autoThemeId = '';
    const autoTriggeredOriginals = new Set();
    let configuredTimeoutSec = 40;
    let activeThemeId = null;
    let activeJobId = null;
    let activePollId = 0;
    let finishAutoPrint = null;
    let gallerySession = null;
    let galleryNoticeTimeout = null;
    let galleryNoticeElement = null;
    let galleryNoticeMessage = '';
    let statusTimeout = null;
    let limitNoticeTimeout = null;
    let limitNoticeElement = null;
    let limitNoticeMessage = '';

    function dismissLimitNotice() {
        window.clearTimeout(limitNoticeTimeout);
        limitNoticeTimeout = null;
        const overlay = typeof photoboothTools !== 'undefined' ? photoboothTools.overlay : null;
        if (
            limitNoticeElement &&
            overlay &&
            overlay.element === limitNoticeElement &&
            limitNoticeElement.dataset.type === 'warning' &&
            limitNoticeElement.innerHTML === limitNoticeMessage
        ) {
            overlay.close();
        }
        limitNoticeElement = null;
        limitNoticeMessage = '';
    }

    function showLimitNotice() {
        setStatus('', false);
        const message = getLabel('limit', getLabel('error', ''));
        const overlay = typeof photoboothTools !== 'undefined' ? photoboothTools.overlay : null;
        if (!overlay || typeof overlay.showWarning !== 'function') {
            setStatus(message, true);
            return;
        }
        overlay.showWarning(message);
        limitNoticeElement = overlay.element;
        limitNoticeMessage = overlay.element.innerHTML;
        limitNoticeTimeout = window.setTimeout(dismissLimitNotice, ERROR_NOTICE_MS);
    }

    function resolveApiBase() {
        if (
            typeof environment !== 'undefined' &&
            environment &&
            environment.publicFolders &&
            environment.publicFolders.api
        ) {
            return String(environment.publicFolders.api).replace(/\/+$/, '');
        }
        return 'api';
    }

    function getLabel(name, fallback) {
        const attr = 'data-label-' + name;
        const value = (barEl && barEl.getAttribute(attr)) || (pickerEl && pickerEl.getAttribute(attr));
        return value && value.trim() !== '' ? value : fallback;
    }

    function basename(raw) {
        const clean = String(raw || '')
            .split('?')[0]
            .split('#')[0];
        const parts = clean.split(/[\\/]/);
        return parts[parts.length - 1] || '';
    }

    let aiLoaderActive = false;
    let awaitingAiRender = false;

    function setProgressVisible(visible, restoreStage = true, clearContent = restoreStage) {
        const loader = document.querySelector('[data-stage="loader"]');
        if (!loader) {
            return;
        }
        const message = loader.querySelector('.stage-message');
        const btnBar = loader.querySelector('.buttonbar');
        if (visible) {
            aiLoaderActive = true;
            loader.classList.remove('showBackgroundImage');
            loader.style.backgroundImage = '';
            if (message) {
                const text = (statusEl && statusEl.textContent) || getLabel('running', '');
                const spinnerIcon =
                    typeof config !== 'undefined' && config && config.icons && config.icons.spinner
                        ? config.icons.spinner
                        : 'fa fa-spinner fa-spin';
                message.textContent = '';
                if (typeof photoboothTools !== 'undefined' && typeof photoboothTools.renderIcon === 'function') {
                    const iconWrap = document.createElement('span');
                    iconWrap.innerHTML = photoboothTools.renderIcon(spinnerIcon, '', { spin: true });
                    while (iconWrap.firstChild) {
                        message.appendChild(iconWrap.firstChild);
                    }
                    photoboothTools.renderLucideIcons(message);
                } else {
                    const icon = document.createElement('i');
                    icon.className = spinnerIcon;
                    message.appendChild(icon);
                }
                message.appendChild(document.createElement('br'));
                message.appendChild(document.createTextNode(text));
            }
            if (btnBar) {
                clearNode(btnBar);
                const cancelBtn = document.createElement('button');
                cancelBtn.type = 'button';
                cancelBtn.className = 'button rotaryfocus';
                cancelBtn.textContent = getLabel('cancel', 'Abbrechen');
                cancelBtn.addEventListener('click', () => handleKeepOriginal());
                btnBar.appendChild(cancelBtn);
            }
            if (stageEl) {
                stageEl.classList.remove('stage--active');
            }
            loader.classList.add('stage--active');
            if (typeof rotaryController !== 'undefined' && typeof rotaryController.focusSet === 'function') {
                rotaryController.focusSet($(loader));
            }
        } else if (aiLoaderActive) {
            aiLoaderActive = false;
            if (clearContent) {
                if (message) {
                    message.textContent = '';
                }
                if (btnBar) {
                    clearNode(btnBar);
                }
            }
            if (!restoreStage) {
                return;
            }
            loader.classList.remove('stage--active');
            if (stageEl && currentOriginal) {
                stageEl.classList.add('stage--active');
                if (typeof rotaryController !== 'undefined' && typeof rotaryController.focusSet === 'function') {
                    rotaryController.focusSet($(stageEl));
                }
            }
        }
    }

    function setStatus(text, isError, options = {}) {
        dismissLimitNotice();
        window.clearTimeout(statusTimeout);
        statusTimeout = null;
        if (!statusEl) {
            return;
        }
        if (!text) {
            statusEl.textContent = '';
            statusEl.classList.add('is-hidden');
            statusEl.classList.remove('ai-theme-status--error');
            if (!options.preserveLoader) {
                setProgressVisible(false);
            }
            return;
        }
        statusEl.textContent = text;
        statusEl.classList.remove('is-hidden');
        statusEl.classList.toggle('ai-theme-status--error', Boolean(isError));
        if (isError) {
            statusTimeout = window.setTimeout(() => setStatus('', false), ERROR_NOTICE_MS);
        }
    }

    function setJobErrorStatus(job) {
        if (job && job.errorCode === 'BUDGET_EXCEEDED') {
            showLimitNotice();
        } else {
            setStatus(getLabel('error', ''), true);
        }
    }

    function keepAlive() {
        const hasResultImage = stageEl && Boolean(stageEl.getAttribute('data-img'));
        if (typeof photoBooth === 'undefined' || typeof photoBooth.resetTimeOut !== 'function') {
            return;
        }
        if (gallerySession) {
            if (
                typeof onStandaloneGalleryView === 'undefined' &&
                typeof photoBooth.isTimeOutPending === 'function' &&
                photoBooth.isTimeOutPending()
            ) {
                photoBooth.resetTimeOut();
            }
            return;
        }
        if (hasResultImage) {
            photoBooth.resetTimeOut();
        }
    }

    function setPickerOpen(open) {
        if (!pickerEl || !openBtn) {
            return;
        }
        const wasOpen = !pickerEl.classList.contains('is-hidden');
        pickerEl.classList.toggle('is-hidden', !open);
        openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (!open && pendingThemesRender && Array.isArray(themesCache)) {
            pendingThemesRender = false;
            renderThemeCards(themesCache, { silentEmpty: true });
        }
        if (open || wasOpen) {
            keepAlive();
        }
        if (typeof rotaryController !== 'undefined' && typeof rotaryController.focusSet === 'function') {
            const target = open ? pickerEl : stageEl;
            if (target) {
                rotaryController.focusSet($(target));
            }
        }
    }

    function updateKeepButton() {
        if (!keepBtn) {
            return;
        }
        const currentImg = stageEl ? stageEl.getAttribute('data-img') || '' : '';
        const showingAi = currentOriginal !== '' && currentImg !== '' && currentImg !== currentOriginal;
        const shouldShow = showingAi || activeJobId !== null || activeThemeId !== null;
        keepBtn.classList.toggle('is-hidden', !shouldShow);
        if (openBtn && isStyleAllowed(currentStyle)) {
            openBtn.classList.toggle('is-hidden', showingAi);
        }
    }

    function updateActiveCardHighlight() {
        if (!pickerEl) {
            return;
        }
        const currentTheme = gallerySession ? gallerySession.activeThemeId : activeThemeId;
        const items = pickerEl.querySelectorAll('.ai-theme-card[data-theme-id]');
        items.forEach((item) => {
            const itemTheme = item.getAttribute('data-theme-id') || '';
            const isActive = currentTheme !== null && itemTheme === currentTheme;
            item.classList.toggle('ai-theme-card--active', isActive);
            item.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
    }

    function renderResultPic(filename, renderOptions = {}) {
        if (!filename) {
            return;
        }
        if (typeof photoBooth !== 'undefined' && typeof photoBooth.renderPic === 'function') {
            const original = currentOriginal;
            const fromAi = knownOutputs.has(filename);
            const files = filename === original && currentOriginalFiles.length > 0 ? currentOriginalFiles : [filename];
            photoBooth.renderPic(filename, files, {
                skipAutoPrint: true,
                skipPostCommand: true,
                fromAi,
                collageLayout: currentCollageLayout,
                cacheKey: renderOptions.cacheKey,
                onReady: renderOptions.onReady,
                onError: renderOptions.onError,
                onDeleted: fromAi ? () => handleDeletedResult(original, filename) : undefined
            });
        }
    }

    function handleDeletedResult(original, filename) {
        knownOutputs.delete(filename);
        const cached = cacheByOriginal.get(original);
        if (cached) {
            for (const [themeId, output] of cached) {
                if (output.filename === filename) {
                    cached.delete(themeId);
                }
            }
        }
        if (
            currentOriginal === original &&
            photoBooth.filename === filename &&
            stageEl.getAttribute('data-img') === filename
        ) {
            handleKeepOriginal();
        }
    }

    function getCacheForOriginal(originalFile) {
        if (!cacheByOriginal.has(originalFile)) {
            cacheByOriginal.set(originalFile, new Map());
        }
        return cacheByOriginal.get(originalFile);
    }

    async function fetchCsrfToken() {
        if (csrfToken !== '') {
            return csrfToken;
        }
        if (csrfPromise) {
            return csrfPromise;
        }
        csrfPromise = (async () => {
            try {
                const res = await fetch(apiBase + '/csrf.php', {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) {
                    return '';
                }
                const data = await res.json();
                if (data && typeof data.token === 'string') {
                    csrfToken = data.token;
                }
            } catch {
                // Keep empty token on transient failure so retry is possible.
            } finally {
                csrfPromise = null;
            }
            return csrfToken;
        })();
        return csrfPromise;
    }

    async function fetchThemes() {
        if (Array.isArray(themesCache)) {
            return themesCache;
        }
        if (themesPromise) {
            return themesPromise;
        }
        themesPromise = (async () => {
            try {
                const res = await fetch(apiBase + '/ai/themes.php', {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) {
                    return [];
                }
                const data = await res.json();
                if (data && data.ok && Array.isArray(data.themes)) {
                    themesCache = data.themes;
                    return themesCache;
                }
                return [];
            } catch {
                return [];
            } finally {
                themesPromise = null;
            }
        })();
        return themesPromise;
    }

    async function refreshThemes() {
        if (themesCache === null) {
            return;
        }
        if (themesRefreshPromise) {
            return themesRefreshPromise;
        }
        themesRefreshPromise = (async () => {
            try {
                const res = await fetch(apiBase + '/ai/themes.php', {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (!res.ok) {
                    return;
                }
                const data = await res.json();
                if (!data || !data.ok || !Array.isArray(data.themes)) {
                    return;
                }
                themesCache = data.themes;
                if (pickerEl && pickerEl.classList.contains('is-hidden')) {
                    pendingThemesRender = false;
                    renderThemeCards(themesCache, { silentEmpty: true });
                } else {
                    pendingThemesRender = true;
                }
            } catch {
                // Keep cached themes on transient refresh failures.
            } finally {
                themesRefreshPromise = null;
            }
        })();
        return themesRefreshPromise;
    }

    function clearNode(node) {
        while (node.firstChild) {
            node.removeChild(node.firstChild);
        }
    }

    function buildPreviewUrl(previewImage) {
        const file = basename(previewImage);
        if (!file || !previewsUrl) {
            return '';
        }
        return previewsUrl.replace(/\/+$/, '') + '/' + encodeURIComponent(file);
    }

    function renderThemeCards(themes, options = {}) {
        const target = listEl || pickerEl;
        if (!target) {
            return;
        }
        clearNode(target);

        if (!Array.isArray(themes) || themes.length === 0) {
            if (!options.silentEmpty) {
                setStatus(getLabel('empty', ''), false);
            }
            return;
        }

        const currentTheme = gallerySession ? gallerySession.activeThemeId : activeThemeId;

        themes.forEach((theme) => {
            if (!theme || !theme.id) {
                return;
            }
            const themeId = String(theme.id);
            const themeName = theme.name ? String(theme.name) : themeId;

            const item = document.createElement('button');
            item.type = 'button';
            item.className = 'ai-theme-card rotaryfocus';
            item.setAttribute('data-theme-id', themeId);
            item.setAttribute('aria-pressed', currentTheme === themeId ? 'true' : 'false');

            if (currentTheme === themeId) {
                item.classList.add('ai-theme-card--active');
            }

            const media = document.createElement('div');
            media.className = 'ai-theme-card__media';
            const previewSrc = buildPreviewUrl(theme.previewImage);
            if (previewSrc) {
                const img = document.createElement('img');
                img.className = 'ai-theme-card__preview';
                img.alt = '';
                img.src = previewSrc;
                media.appendChild(img);
            } else {
                const fallbackIcon =
                    typeof config !== 'undefined' && config && config.icons && config.icons.ai
                        ? config.icons.ai
                        : 'iconify:reicon:sparkle-filled';
                if (typeof photoboothTools !== 'undefined' && typeof photoboothTools.renderIcon === 'function') {
                    media.innerHTML = photoboothTools.renderIcon(fallbackIcon);
                    photoboothTools.renderLucideIcons(media);
                } else {
                    const icon = document.createElement('iconify-icon');
                    icon.className = 'ui-symbol-icon ui-symbol-iconify';
                    icon.setAttribute('icon', 'reicon:sparkle-filled');
                    icon.setAttribute('aria-hidden', 'true');
                    media.appendChild(icon);
                }
            }
            item.appendChild(media);

            const label = document.createElement('span');
            label.className = 'ai-theme-card__label';
            label.textContent = themeName;
            item.appendChild(label);

            item.addEventListener('click', () => {
                if (gallerySession) {
                    const session = gallerySession;
                    pickerEl.classList.add('is-hidden');
                    selectGalleryTheme(session, themeId);
                    return;
                }
                setPickerOpen(false);
                selectTheme(themeId);
            });

            target.appendChild(item);
        });

        const cols = Math.min(4, Math.max(1, target.children.length));
        target.style.setProperty('--ai-cols', String(cols));
    }

    async function cancelRemoteJob(jobId) {
        if (!jobId) {
            return;
        }
        const token = await fetchCsrfToken();
        try {
            const headers = { 'Content-Type': 'application/json' };
            if (token) {
                headers['X-CSRF-Token'] = token;
            }
            await fetch(apiBase + '/ai/cancel.php', {
                method: 'POST',
                headers,
                credentials: 'same-origin',
                body: JSON.stringify({ jobId })
            });
        } catch {
            // Non-blocking cancel failure.
        }
    }

    function cancelActiveJob(options = {}) {
        const restoreStage = options.restoreStage !== false;
        const jobToCancel = activeJobId;
        activeJobId = null;
        if (awaitingAiRender) {
            awaitingAiRender = false;
            if (typeof photoBooth !== 'undefined' && typeof photoBooth.cancelRenderPic === 'function') {
                photoBooth.cancelRenderPic();
            }
        }
        setProgressVisible(false, restoreStage);
        activePollId += 1;
        updateKeepButton();
        if (jobToCancel) {
            cancelRemoteJob(jobToCancel);
        }
    }

    function wait(ms) {
        return new Promise((resolve) => {
            window.setTimeout(resolve, ms);
        });
    }

    async function pollJob(jobId, pollId) {
        let delay = POLL_MIN_MS;
        const started = Date.now();
        const maxWaitMs =
            currentStyle === 'collage'
                ? Math.max(MAX_WAIT_COLLAGE_MS, (configuredTimeoutSec * 4 + 20) * 1000)
                : Math.max(MAX_WAIT_MS, (configuredTimeoutSec + 20) * 1000);

        while (Date.now() - started < maxWaitMs) {
            if (pollId !== activePollId) {
                return null;
            }
            keepAlive();
            try {
                const res = await fetch(apiBase + '/ai/status.php?jobId=' + encodeURIComponent(jobId), {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (pollId !== activePollId) {
                    return null;
                }
                if (res.status >= 500) {
                    delay = Math.min(POLL_MAX_MS, Math.round(delay * 1.5));
                    await wait(delay);
                    continue;
                }
                const data = await res.json();
                const job = data && data.job ? data.job : null;
                const status = job && job.status ? String(job.status) : 'failed';

                if (status === 'queued') {
                    setStatus(getLabel('queued', ''), false);
                    setProgressVisible(true);
                } else if (status === 'running') {
                    const progress =
                        job && job.progress && job.progress.total > 1
                            ? ' (' + job.progress.completed + '/' + job.progress.total + ')'
                            : '';
                    setStatus(getLabel('running', '') + progress, false);
                    setProgressVisible(true);
                }

                if (status === 'completed' || status === 'fallback') {
                    return job;
                }
                if (status === 'failed' || status === 'canceled') {
                    setProgressVisible(false);
                    return job || { status: 'failed' };
                }
                delay = POLL_MIN_MS;
            } catch {
                delay = Math.min(POLL_MAX_MS, Math.round(delay * 1.5));
            }
            await wait(delay);
        }

        return { status: 'timeout' };
    }

    function finishWithOutput(originalFile, themeId, job) {
        const outputFile = job && job.outputFile ? String(job.outputFile) : '';
        if (!outputFile) {
            setProgressVisible(false);
            setStatus(getLabel('error', ''), true);
            return;
        }
        knownOutputs.add(outputFile);
        if (typeof photoBooth !== 'undefined' && typeof photoBooth.triggerRemoteUpload === 'function') {
            photoBooth.triggerRemoteUpload([outputFile]);
        }
        getCacheForOriginal(originalFile).set(themeId, { filename: outputFile, cacheKey: job.jobId });
        activeThemeId = themeId;
        updateActiveCardHighlight();
        const hasRenderPic = typeof photoBooth !== 'undefined' && typeof photoBooth.renderPic === 'function';
        awaitingAiRender = hasRenderPic;
        renderResultPic(outputFile, {
            cacheKey: job.jobId,
            onReady: () => {
                awaitingAiRender = false;
                setProgressVisible(false, false, true);
            },
            onError: () => {
                awaitingAiRender = false;
                setProgressVisible(false, false, false);
            }
        });
        if (!hasRenderPic) {
            setProgressVisible(false);
        }
        if (job.status === 'fallback') {
            setStatus(getLabel('fallback', ''), false);
        } else {
            setStatus('', false, { preserveLoader: hasRenderPic });
        }
        updateKeepButton();
        if (job.status === 'completed') {
            void refreshThemes();
        }
        return job.status === 'completed' ? outputFile : undefined;
    }

    function isResultDeletePending() {
        return typeof photoBooth !== 'undefined' && photoBooth.resultDeletePending;
    }

    async function selectTheme(themeId) {
        if (!currentOriginal || isResultDeletePending()) {
            return;
        }
        const originalFile = currentOriginal;
        const cachedMap = getCacheForOriginal(originalFile);

        if (cachedMap.has(themeId)) {
            cancelActiveJob();
            const cachedOutput = cachedMap.get(themeId);
            activeThemeId = themeId;
            updateActiveCardHighlight();
            setStatus('', false);
            renderResultPic(cachedOutput.filename, { cacheKey: cachedOutput.cacheKey });
            updateKeepButton();
            return;
        }

        cancelActiveJob();
        const myPollId = activePollId;
        setStatus(getLabel('queued', ''), false);
        setProgressVisible(true);
        keepAlive();

        const token = await fetchCsrfToken();
        if (myPollId !== activePollId) {
            return;
        }

        const clientRequestId = 'ai_' + originalFile + '_' + themeId + '_' + Date.now();
        const requestBody = JSON.stringify({
            themeId,
            sourceFile: originalFile,
            sourceStyle: currentStyle || 'photo',
            collageLayout: currentCollageLayout,
            clientRequestId
        });

        let job;
        try {
            const sendTransform = async (currentToken) => {
                const headers = { 'Content-Type': 'application/json' };
                if (currentToken) {
                    headers['X-CSRF-Token'] = currentToken;
                }
                const res = await fetch(apiBase + '/ai/transform.php', {
                    method: 'POST',
                    headers,
                    credentials: 'same-origin',
                    body: requestBody
                });
                let data = null;
                try {
                    data = await res.json();
                } catch {
                    // Non-JSON error body
                }
                return { res, data };
            };

            let { res, data } = await sendTransform(token);
            if (res.status === 403 && data && data.errorCode === 'CSRF_INVALID' && myPollId === activePollId) {
                csrfToken = '';
                const freshToken = await fetchCsrfToken();
                if (myPollId !== activePollId) {
                    return;
                }
                if (freshToken) {
                    ({ res, data } = await sendTransform(freshToken));
                }
            }
            if (myPollId !== activePollId) {
                if (data && data.job && data.job.jobId) {
                    cancelRemoteJob(String(data.job.jobId));
                }
                return;
            }
            if (!res.ok || !data || !data.ok || !data.job || !data.job.jobId || data.job.status === 'failed') {
                setProgressVisible(false);
                setJobErrorStatus(data && data.job);
                updateKeepButton();
                return;
            }
            job = data.job;
        } catch {
            if (myPollId === activePollId) {
                setProgressVisible(false);
                setStatus(getLabel('error', ''), true);
                updateKeepButton();
            }
            return;
        }

        if (job.status === 'completed' || job.status === 'fallback') {
            return finishWithOutput(originalFile, themeId, job);
        }

        activeJobId = String(job.jobId);
        updateKeepButton();

        const finalJob = await pollJob(activeJobId, myPollId);
        if (myPollId !== activePollId || finalJob === null) {
            return;
        }

        const timedOutJobId = activeJobId;
        activeJobId = null;

        if (finalJob.status === 'completed' || finalJob.status === 'fallback') {
            return finishWithOutput(originalFile, themeId, finalJob);
        }
        setProgressVisible(false);
        if (finalJob.status === 'canceled') {
            setStatus(getLabel('canceled', ''), false);
        } else if (finalJob.status === 'timeout') {
            cancelRemoteJob(timedOutJobId);
            setStatus(getLabel('timeout', ''), true);
        } else {
            setJobErrorStatus(finalJob);
        }
        updateKeepButton();
    }

    function isStyleAllowed(style) {
        if (style === 'collage') {
            return enableCollage;
        }
        if (style === '' || style === 'photo') {
            return enablePicture;
        }
        return false;
    }

    function applyAutomaticTheme() {
        const print = typeof photoBooth !== 'undefined' ? photoBooth.resultAiAutoPrint : null;
        const finish = (filename) => {
            if (finishAutoPrint === finish) {
                finishAutoPrint = null;
                print?.(filename);
            }
        };
        finishAutoPrint = finish;
        selectTheme(autoThemeId).then(finish, () => finish());
    }

    function handleStageImageChange() {
        if (!stageEl || !barEl) {
            return;
        }
        const imgName = stageEl.getAttribute('data-img') || '';
        const style = stageEl.getAttribute('data-style') || '';
        if (!imgName) {
            finishAutoPrint?.();
            currentOriginal = '';
            currentOriginalFiles = [];
            currentCollageLayout = undefined;
            currentStyle = '';
            activeThemeId = null;
            cancelActiveJob({ restoreStage: false });
            setPickerOpen(false);
            if (statusEl) {
                setStatus('', false);
            }
            updateActiveCardHighlight();
            updateKeepButton();
            return;
        }
        if (!isStyleAllowed(style)) {
            finishAutoPrint?.();
            cancelActiveJob();
            currentOriginal = imgName;
            currentOriginalFiles = (typeof photoBooth !== 'undefined' && photoBooth.resultFiles) || [];
            currentStyle = style;
            activeThemeId = null;
            setPickerOpen(false);
            setStatus('', false);
            updateActiveCardHighlight();
            barEl.classList.add('is-hidden');
            if (openBtn) {
                openBtn.classList.add('is-hidden');
            }
            if (keepBtn) {
                keepBtn.classList.add('is-hidden');
            }
            return;
        }
        barEl.classList.remove('is-hidden');
        if (openBtn) {
            openBtn.classList.remove('is-hidden');
        }
        if (knownOutputs.has(imgName)) {
            updateKeepButton();
            return;
        }
        if (imgName !== currentOriginal || style !== currentStyle) {
            const isNewOriginal = imgName !== currentOriginal;
            finishAutoPrint?.();
            cancelActiveJob();
            currentOriginal = imgName;
            currentOriginalFiles = (typeof photoBooth !== 'undefined' && photoBooth.resultFiles) || [];
            currentCollageLayout =
                style === 'collage' && typeof photoBooth !== 'undefined' ? photoBooth.resultCollageLayout : undefined;
            currentStyle = style;
            activeThemeId = null;
            setPickerOpen(false);
            setStatus('', false);
            updateActiveCardHighlight();
            if (isNewOriginal && themesCache !== null) {
                void refreshThemes();
            }
            if (autoApply && autoThemeId !== '' && !autoTriggeredOriginals.has(imgName)) {
                autoTriggeredOriginals.add(imgName);
                applyAutomaticTheme();
                return;
            }
        }
        updateKeepButton();
    }

    async function handleTogglePicker() {
        if (!pickerEl || !currentOriginal || !isStyleAllowed(currentStyle) || isResultDeletePending()) {
            return;
        }
        const willOpen = pickerEl.classList.contains('is-hidden');
        if (!willOpen) {
            setPickerOpen(false);
            return;
        }

        const original = currentOriginal;
        if (!Array.isArray(themesCache)) {
            setStatus(getLabel('loading', ''), false);
            const themes = await fetchThemes();
            if (currentOriginal !== original || isResultDeletePending()) {
                return;
            }
            setStatus('', false);
            renderThemeCards(themes);
            if (themes.length > 0) {
                setPickerOpen(true);
            } else {
                setStatus(getLabel('empty', ''), false);
            }
            return;
        }

        if (themesCache.length === 0) {
            setStatus(getLabel('empty', ''), false);
            return;
        }

        if ((listEl || pickerEl).children.length === 0) {
            renderThemeCards(themesCache);
        } else {
            updateActiveCardHighlight();
        }
        setPickerOpen(true);
    }

    function handleKeepOriginal() {
        if (isResultDeletePending()) {
            return;
        }
        cancelActiveJob();
        finishAutoPrint?.();
        activeThemeId = null;
        setPickerOpen(false);
        setStatus('', false);
        updateActiveCardHighlight();

        const currentImg = stageEl ? stageEl.getAttribute('data-img') || '' : '';
        if (currentOriginal && currentImg !== currentOriginal) {
            renderResultPic(currentOriginal);
        }
        updateKeepButton();
    }

    function dismissGalleryNotice() {
        window.clearTimeout(galleryNoticeTimeout);
        galleryNoticeTimeout = null;
        const overlay = typeof photoboothTools !== 'undefined' ? photoboothTools.overlay : null;
        if (
            galleryNoticeElement &&
            overlay &&
            overlay.element === galleryNoticeElement &&
            galleryNoticeElement.innerHTML === galleryNoticeMessage
        ) {
            overlay.close();
        }
        galleryNoticeElement = null;
        galleryNoticeMessage = '';
    }

    function showGalleryNotice(message, isWarning = false) {
        dismissGalleryNotice();
        const overlay = typeof photoboothTools !== 'undefined' ? photoboothTools.overlay : null;
        if (!overlay) {
            return;
        }
        if (isWarning && typeof overlay.showWarning === 'function') {
            overlay.showWarning(message);
        } else if (typeof overlay.showError === 'function') {
            overlay.showError(message);
        } else {
            return;
        }
        galleryNoticeElement = overlay.element;
        galleryNoticeMessage = overlay.element ? overlay.element.innerHTML : '';
        galleryNoticeTimeout = window.setTimeout(dismissGalleryNotice, ERROR_NOTICE_MS);
    }

    function showGalleryError(jobOrStatus) {
        if (jobOrStatus && jobOrStatus.errorCode === 'BUDGET_EXCEEDED') {
            showGalleryNotice(getLabel('limit', getLabel('error', '')), true);
        } else if (jobOrStatus && jobOrStatus.status === 'timeout') {
            showGalleryNotice(getLabel('timeout', getLabel('error', '')), false);
        } else {
            showGalleryNotice(getLabel('error', ''), false);
        }
    }

    function showGalleryWaiting(session, message) {
        dismissGalleryNotice();
        const overlay = typeof photoboothTools !== 'undefined' ? photoboothTools.overlay : null;
        if (!overlay || typeof overlay.showInteractiveWaiting !== 'function') {
            return;
        }
        const wasWaiting = Boolean(session.isWaiting);
        session.isWaiting = true;
        overlay.showInteractiveWaiting(message, getLabel('cancel', 'Abbrechen'), () => cancelGalleryJob(session));
        if (
            !wasWaiting &&
            overlay.element &&
            typeof rotaryController !== 'undefined' &&
            typeof rotaryController.focusSet === 'function'
        ) {
            rotaryController.focusSet($(overlay.element));
        }
    }

    function restoreGalleryFocus() {
        if (typeof rotaryController !== 'undefined' && typeof rotaryController.focusSet === 'function') {
            rotaryController.focusSet('.pswp');
        }
    }

    function closeGalleryPicker(invokeCancel = true, options = {}) {
        if (pickerEl) {
            pickerEl.classList.add('is-hidden');
        }
        const session = gallerySession;
        if (invokeCancel && session) {
            gallerySession = null;
            if (options.restoreFocus !== false) {
                restoreGalleryFocus();
            }
            session.onCancel?.();
            return;
        }
        if (options.restoreFocus !== false) {
            restoreGalleryFocus();
        }
    }

    function cancelGalleryJob(session, options = {}) {
        if (!session || session !== gallerySession || session.canceled) {
            return;
        }
        session.canceled = true;
        session.isWaiting = false;
        session.activePollId += 1;
        const jobToCancel = session.activeJobId;
        session.activeJobId = null;
        gallerySession = null;
        photoboothTools?.overlay?.close?.();
        if (options.restoreFocus !== false) {
            restoreGalleryFocus();
        }
        if (jobToCancel) {
            cancelRemoteJob(jobToCancel);
        }
        if (options.silent !== true) {
            session.onCancel?.();
        }
    }

    async function pollGalleryJob(session, jobId, pollId) {
        let delay = POLL_MIN_MS;
        const started = Date.now();
        const maxWaitMs =
            session.sourceStyle === 'collage'
                ? Math.max(MAX_WAIT_COLLAGE_MS, (configuredTimeoutSec * 4 + 20) * 1000)
                : Math.max(MAX_WAIT_MS, (configuredTimeoutSec + 20) * 1000);

        while (Date.now() - started < maxWaitMs) {
            if (session !== gallerySession || session.canceled || pollId !== session.activePollId) {
                return null;
            }
            keepAlive();
            try {
                const res = await fetch(apiBase + '/ai/status.php?jobId=' + encodeURIComponent(jobId), {
                    cache: 'no-store',
                    credentials: 'same-origin'
                });
                if (session !== gallerySession || session.canceled || pollId !== session.activePollId) {
                    return null;
                }
                if (res.status >= 500) {
                    delay = Math.min(POLL_MAX_MS, Math.round(delay * 1.5));
                    await wait(delay);
                    continue;
                }
                const data = await res.json();
                const job = data && data.job ? data.job : null;
                const status = job && job.status ? String(job.status) : 'failed';

                if (status === 'queued') {
                    showGalleryWaiting(session, getLabel('queued', ''));
                } else if (status === 'running') {
                    const progress =
                        job && job.progress && job.progress.total > 1
                            ? ' (' + job.progress.completed + '/' + job.progress.total + ')'
                            : '';
                    showGalleryWaiting(session, getLabel('running', '') + progress);
                }

                if (status === 'completed' || status === 'fallback' || status === 'failed' || status === 'canceled') {
                    return job || { status: 'failed' };
                }
                delay = POLL_MIN_MS;
            } catch {
                delay = Math.min(POLL_MAX_MS, Math.round(delay * 1.5));
            }
            await wait(delay);
        }

        return { status: 'timeout' };
    }

    function finishGallerySession(session, job) {
        if (session !== gallerySession || session.canceled) {
            return;
        }
        session.isWaiting = false;
        const outputFile = job && job.outputFile ? String(job.outputFile) : '';
        photoboothTools?.overlay?.close?.();
        if (!outputFile) {
            gallerySession = null;
            showGalleryError(job);
            restoreGalleryFocus();
            session.onError?.(new Error('AI_MISSING_OUTPUT'));
            return;
        }
        document.dispatchEvent(new CustomEvent('photobooth.galleryImageAdded', { detail: { filename: outputFile } }));
        gallerySession = null;
        restoreGalleryFocus();
        session.onComplete?.(outputFile, job);
        if (job.status === 'completed') {
            void refreshThemes();
        }
    }

    async function selectGalleryTheme(session, themeId) {
        if (!session || session !== gallerySession || session.canceled) {
            return;
        }
        session.activeThemeId = themeId;
        updateActiveCardHighlight();
        const myPollId = ++session.activePollId;
        showGalleryWaiting(session, getLabel('queued', ''));
        keepAlive();

        const token = await fetchCsrfToken();
        if (session !== gallerySession || session.canceled || myPollId !== session.activePollId) {
            return;
        }

        const clientRequestId = 'ai_gallery_' + session.sourceFile + '_' + themeId + '_' + Date.now();
        const requestBody = JSON.stringify({
            themeId,
            sourceFile: session.sourceFile,
            sourceStyle: session.sourceStyle || 'photo',
            clientRequestId
        });

        let job;
        try {
            const sendTransform = async (currentToken) => {
                const headers = { 'Content-Type': 'application/json' };
                if (currentToken) {
                    headers['X-CSRF-Token'] = currentToken;
                }
                const res = await fetch(apiBase + '/ai/transform.php', {
                    method: 'POST',
                    headers,
                    credentials: 'same-origin',
                    body: requestBody
                });
                let data = null;
                try {
                    data = await res.json();
                } catch {
                    // Non-JSON error body
                }
                return { res, data };
            };

            let { res, data } = await sendTransform(token);
            if (
                res.status === 403 &&
                data &&
                data.errorCode === 'CSRF_INVALID' &&
                session === gallerySession &&
                !session.canceled &&
                myPollId === session.activePollId
            ) {
                csrfToken = '';
                const freshToken = await fetchCsrfToken();
                if (session !== gallerySession || session.canceled || myPollId !== session.activePollId) {
                    return;
                }
                if (freshToken) {
                    ({ res, data } = await sendTransform(freshToken));
                }
            }

            if (session !== gallerySession || session.canceled || myPollId !== session.activePollId) {
                if (data && data.job && data.job.jobId) {
                    cancelRemoteJob(String(data.job.jobId));
                }
                return;
            }

            if (!res.ok || !data || !data.ok || !data.job || !data.job.jobId || data.job.status === 'failed') {
                photoboothTools?.overlay?.close?.();
                gallerySession = null;
                showGalleryError(data && data.job);
                restoreGalleryFocus();
                session.onError?.(new Error((data && (data.job?.errorCode || data.errorCode)) || 'AI_FAILED'));
                return;
            }
            job = data.job;
        } catch (err) {
            if (session === gallerySession && !session.canceled && myPollId === session.activePollId) {
                photoboothTools?.overlay?.close?.();
                gallerySession = null;
                showGalleryError(null);
                restoreGalleryFocus();
                session.onError?.(err instanceof Error ? err : new Error('AI_NETWORK_ERROR'));
            }
            return;
        }

        if (job.status === 'completed' || job.status === 'fallback') {
            finishGallerySession(session, job);
            return;
        }

        session.activeJobId = String(job.jobId);
        const finalJob = await pollGalleryJob(session, session.activeJobId, myPollId);
        if (session !== gallerySession || session.canceled || myPollId !== session.activePollId || finalJob === null) {
            return;
        }

        const timedOutJobId = session.activeJobId;
        session.activeJobId = null;

        if (finalJob.status === 'completed' || finalJob.status === 'fallback') {
            finishGallerySession(session, finalJob);
            return;
        }

        photoboothTools?.overlay?.close?.();
        gallerySession = null;
        if (finalJob.status === 'canceled') {
            showGalleryNotice(getLabel('canceled', ''), false);
            restoreGalleryFocus();
            session.onCancel?.();
        } else if (finalJob.status === 'timeout') {
            cancelRemoteJob(timedOutJobId);
            showGalleryError({ status: 'timeout' });
            restoreGalleryFocus();
            session.onError?.(new Error('TIMEOUT'));
        } else {
            showGalleryError(finalJob);
            restoreGalleryFocus();
            session.onError?.(new Error(finalJob.errorCode || 'AI_FAILED'));
        }
    }

    async function openForGallery(options) {
        if (!pickerEl) {
            init();
        }
        if (!options || !options.sourceFile || !pickerEl) {
            options?.onError?.(new Error('AI_PICKER_UNAVAILABLE'));
            return;
        }
        if (gallerySession) {
            cancelGalleryJob(gallerySession, { silent: true });
        }

        const session = {
            sourceFile: String(options.sourceFile),
            sourceStyle: options.sourceStyle === 'collage' ? 'collage' : 'photo',
            activeThemeId: options.activeThemeId || null,
            activeJobId: null,
            activePollId: 0,
            isWaiting: false,
            onComplete: options.onComplete,
            onCancel: options.onCancel,
            onError: options.onError,
            canceled: false
        };
        gallerySession = session;

        let themes = themesCache;
        if (!Array.isArray(themes)) {
            themes = await fetchThemes();
            if (session !== gallerySession || session.canceled) {
                return;
            }
        }

        if (!Array.isArray(themes) || themes.length === 0) {
            gallerySession = null;
            showGalleryNotice(getLabel('empty', ''), true);
            restoreGalleryFocus();
            session.onError?.(new Error('AI_THEMES_EMPTY'));
            return;
        }

        renderThemeCards(themes);
        updateActiveCardHighlight();
        pickerEl.classList.remove('is-hidden');
        keepAlive();
        if (typeof rotaryController !== 'undefined' && typeof rotaryController.focusSet === 'function') {
            rotaryController.focusSet($(pickerEl));
        }
    }

    function cancelGallery() {
        if (pickerEl && gallerySession) {
            pickerEl.classList.add('is-hidden');
        }
        if (gallerySession) {
            cancelGalleryJob(gallerySession, { silent: true, restoreFocus: false });
        }
        dismissGalleryNotice();
    }

    function isGalleryActive() {
        return gallerySession !== null;
    }

    window.photoboothAi = {
        openForGallery,
        cancelGallery,
        isGalleryActive
    };

    function init() {
        barEl = document.querySelector('[data-ai-theme-bar]');
        stageEl = document.querySelector('.stage--result');
        pickerEl = document.querySelector('[data-ai-theme-picker]');
        if (!pickerEl && (!barEl || !stageEl)) {
            return;
        }

        apiBase = resolveApiBase();
        previewsUrl =
            (barEl && barEl.getAttribute('data-previews-url')) ||
            (pickerEl && pickerEl.getAttribute('data-previews-url')) ||
            '';
        enablePicture = barEl ? barEl.getAttribute('data-enable-picture') !== '0' : true;
        enableCollage = barEl ? barEl.getAttribute('data-enable-collage') === '1' : false;
        autoApply = barEl ? barEl.getAttribute('data-auto-apply') === '1' : false;
        autoThemeId = barEl ? (barEl.getAttribute('data-auto-theme-id') || '').trim() : '';
        const rawTimeout =
            (barEl && barEl.getAttribute('data-timeout-seconds')) ||
            (pickerEl && pickerEl.getAttribute('data-timeout-seconds')) ||
            '40';
        configuredTimeoutSec = Math.max(1, parseInt(rawTimeout, 10) || 40);
        openBtn = stageEl ? stageEl.querySelector('[data-ai-open-picker]') : null;
        keepBtn = stageEl ? stageEl.querySelector('[data-ai-keep-original]') : null;
        statusEl = barEl ? barEl.querySelector('[data-ai-status]') : null;
        listEl = pickerEl ? pickerEl.querySelector('[data-ai-sidenav-list]') : null;
        navCloseBtn = pickerEl ? pickerEl.querySelector('[data-ai-nav-close]') : null;

        if (openBtn) {
            openBtn.addEventListener('click', handleTogglePicker);
        }
        if (keepBtn) {
            keepBtn.addEventListener('click', handleKeepOriginal);
        }
        if (navCloseBtn) {
            navCloseBtn.addEventListener('click', () => {
                if (gallerySession) {
                    closeGalleryPicker(true);
                } else {
                    setPickerOpen(false);
                }
            });
        }
        if (pickerEl) {
            // Restart the auto-reload timer while the user interacts with the picker.
            ['scroll', 'wheel', 'touchstart', 'touchmove', 'pointerdown', 'keydown'].forEach((type) => {
                pickerEl.addEventListener(type, keepAlive, { passive: true, capture: true });
            });
            pickerEl.addEventListener('click', (ev) => {
                if (ev.target === pickerEl) {
                    if (gallerySession) {
                        closeGalleryPicker(true);
                    } else {
                        setPickerOpen(false);
                    }
                }
            });
            const blockedGalleryKeys = new Set(['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'z', 'Z']);
            document.addEventListener(
                'keydown',
                (ev) => {
                    if (gallerySession && blockedGalleryKeys.has(ev.key)) {
                        ev.preventDefault();
                        ev.stopPropagation();
                        ev.stopImmediatePropagation();
                        return;
                    }
                    if (ev.key !== 'Escape') {
                        return;
                    }
                    if (gallerySession) {
                        if (!pickerEl.classList.contains('is-hidden')) {
                            ev.preventDefault();
                            ev.stopPropagation();
                            ev.stopImmediatePropagation();
                            closeGalleryPicker(true);
                        } else if (
                            gallerySession.isWaiting ||
                            gallerySession.activeJobId ||
                            document.querySelector('.overlay.overlay--interactive')
                        ) {
                            ev.preventDefault();
                            ev.stopPropagation();
                            ev.stopImmediatePropagation();
                            cancelGalleryJob(gallerySession);
                        }
                        return;
                    }
                    if (!pickerEl.classList.contains('is-hidden')) {
                        setPickerOpen(false);
                    }
                },
                true
            );
            document.addEventListener(
                'focusin',
                (ev) => {
                    if (!gallerySession) {
                        return;
                    }
                    const target = ev.target;
                    if (
                        target instanceof Element &&
                        (target.closest('#aiThemeModal') || target.closest('.overlay--interactive'))
                    ) {
                        ev.stopPropagation();
                    }
                },
                true
            );
        }

        if (stageEl && barEl) {
            const observer = new MutationObserver((mutations) => {
                for (const mutation of mutations) {
                    if (
                        mutation.type === 'attributes' &&
                        (mutation.attributeName === 'data-img' || mutation.attributeName === 'data-style')
                    ) {
                        handleStageImageChange();
                        break;
                    }
                }
            });
            observer.observe(stageEl, {
                attributes: true,
                attributeFilter: ['data-img', 'data-style']
            });

            handleStageImageChange();
        }
        fetchCsrfToken();
        fetchThemes().then((themes) => {
            if (Array.isArray(themes) && themes.length > 0 && pickerEl) {
                renderThemeCards(themes);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
