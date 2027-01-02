/* eslint-disable n/no-unsupported-features/node-builtins -- Browser-only script using standard Fetch API. */
(function () {
    'use strict';

    const root = document.getElementById('ai-admin-root');
    if (!root) {
        return;
    }

    const adminApi = root.dataset.adminApi || '';
    const csrfToken = root.dataset.csrf || '';
    const statusBox = document.getElementById('ai-admin-status');

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (ev) => {
            const msg = form.dataset.confirm || '';
            if (msg && !window.confirm(msg)) {
                ev.preventDefault();
            }
        });
    });

    function setStatus(message, kind) {
        if (!statusBox) {
            return;
        }
        statusBox.textContent = message;
        statusBox.className = 'p-4 rounded-xl border text-sm font-medium';
        if (kind === 'ok') {
            statusBox.classList.add('bg-green-100', 'border-green-400', 'text-green-900');
        } else if (kind === 'error') {
            statusBox.classList.add('bg-red-100', 'border-red-400', 'text-red-900');
        } else {
            statusBox.classList.add('bg-gray-100', 'border-gray-300', 'text-gray-900');
        }
    }

    async function postAdminAction(action, payload) {
        const res = await fetch(adminApi, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify(Object.assign({ action, csrf: csrfToken }, payload))
        });
        let data = null;
        try {
            data = await res.json();
        } catch {
            // Non-JSON error body (e.g. 502/504 HTML)
        }
        if (!res.ok) {
            return {
                ok: false,
                message: (data && data.message) || 'HTTP ' + res.status,
                errorCode: data?.errorCode
            };
        }
        return data || { ok: false, message: 'Invalid JSON response.' };
    }

    function bindCounter(inputId, counterId) {
        const input = document.getElementById(inputId);
        const counter = document.getElementById(counterId);
        if (!input || !counter) {
            return;
        }
        const maxLen = input.getAttribute('maxlength') || '';
        const update = () => {
            counter.textContent = input.value.length + ' / ' + maxLen;
        };
        input.addEventListener('input', update);
        update();
    }

    bindCounter('theme-prompt', 'theme-prompt-counter');
    bindCounter('theme-negative-prompt', 'theme-negative-counter');

    // Theme create / edit modal
    const modal = document.getElementById('ai-theme-modal');
    const modalTitle = document.getElementById('ai-theme-modal-title');
    const idInput = document.getElementById('theme-id');
    const nameInput = document.getElementById('theme-name');
    const slugInput = document.getElementById('theme-slug');
    const promptInput = document.getElementById('theme-prompt');
    const negativeInput = document.getElementById('theme-negative-prompt');
    const previewWrapper = document.getElementById('theme-preview-wrapper');
    const previewImage = document.getElementById('theme-preview-image');
    const previewSource = document.getElementById('theme-preview-source');
    const previewFile = document.getElementById('theme-preview-file');
    const modalFeedback = document.getElementById('ai-modal-feedback');
    const generatePromptBtn = document.getElementById('ai-generate-prompt-btn');
    let themeEditorSession = 0;

    function setModalFeedback(message, kind) {
        if (!modalFeedback) {
            return;
        }
        if (!message) {
            modalFeedback.textContent = '';
            modalFeedback.className = 'hidden p-3 rounded-lg border text-sm font-medium';
            return;
        }
        modalFeedback.textContent = message;
        modalFeedback.className = 'p-3 rounded-lg border text-sm font-medium';
        if (kind === 'ok') {
            modalFeedback.classList.add('bg-green-100', 'border-green-400', 'text-green-900');
        } else if (kind === 'error') {
            modalFeedback.classList.add('bg-red-100', 'border-red-400', 'text-red-900');
        } else {
            modalFeedback.classList.add('bg-gray-100', 'border-gray-300', 'text-gray-900');
        }
    }

    if (generatePromptBtn && nameInput && promptInput && negativeInput) {
        generatePromptBtn.addEventListener('click', async () => {
            const topic = nameInput.value.trim();
            if (!topic) {
                setModalFeedback(root.dataset.msgPromptNameRequired, 'error');
                nameInput.focus();
                return;
            }

            const session = themeEditorSession;
            const prompt = promptInput.value;
            const negativePrompt = negativeInput.value;
            const icon = generatePromptBtn.querySelector('i');
            const origIconClass = icon ? icon.className : '';
            generatePromptBtn.disabled = true;
            if (icon) {
                icon.className = 'fa fa-spinner fa-spin';
            }
            setModalFeedback(root.dataset.msgPromptWorking, 'info');
            try {
                const res = await postAdminAction('generate_theme_prompt', { topic, prompt, negativePrompt });
                if (session !== themeEditorSession) {
                    return;
                }
                if (
                    nameInput.value.trim() !== topic ||
                    promptInput.value !== prompt ||
                    negativeInput.value !== negativePrompt
                ) {
                    setModalFeedback(root.dataset.msgPromptDraftChanged, 'info');
                    return;
                }
                if (res?.ok && res.keptExisting) {
                    setModalFeedback(root.dataset.msgPromptKept, 'ok');
                } else if (res?.ok && res.prompt) {
                    if (res.prompt !== prompt) {
                        promptInput.value = String(res.prompt);
                        promptInput.dispatchEvent(new Event('input'));
                    }
                    if (typeof res.negativePrompt === 'string' && res.negativePrompt !== negativePrompt) {
                        negativeInput.value = res.negativePrompt;
                        negativeInput.dispatchEvent(new Event('input'));
                    }
                    setModalFeedback(root.dataset.msgPromptReady, 'ok');
                } else {
                    setModalFeedback(res?.message || root.dataset.msgPromptError, 'error');
                }
            } catch {
                if (session === themeEditorSession) {
                    setModalFeedback(root.dataset.msgPromptError, 'error');
                }
            } finally {
                generatePromptBtn.disabled = false;
                if (icon) {
                    icon.className = origIconClass;
                }
            }
        });
    }

    function openThemeModal(theme, readOnly) {
        if (!modal) {
            return;
        }
        themeEditorSession++;
        const isReadOnly = Boolean(readOnly);
        const isEdit = Boolean(theme && theme.id);
        if (modalTitle) {
            modalTitle.textContent = isReadOnly
                ? (theme && theme.name ? theme.name : 'Auto-Theme') + ' (Auto)'
                : isEdit
                  ? root.dataset.headingEdit || 'Edit theme'
                  : root.dataset.headingNew || 'New theme';
        }
        if (idInput) {
            idInput.value = theme && theme.id ? theme.id : '';
        }
        if (nameInput) {
            nameInput.value = theme && theme.name ? theme.name : '';
        }
        if (slugInput) {
            slugInput.value = theme && theme.slug ? theme.slug : '';
        }
        if (promptInput) {
            promptInput.value = theme && theme.prompt ? theme.prompt : '';
            promptInput.dispatchEvent(new Event('input'));
        }
        if (negativeInput) {
            negativeInput.value = theme && theme.negativePrompt ? theme.negativePrompt : '';
            negativeInput.dispatchEvent(new Event('input'));
        }
        if (previewWrapper && previewImage) {
            const url = theme && theme.previewUrl ? theme.previewUrl : '';
            if (url) {
                previewImage.src = url;
                previewImage.alt = theme && theme.name ? theme.name : '';
                previewWrapper.classList.remove('hidden');
            } else {
                previewImage.src = '';
                previewWrapper.classList.add('hidden');
            }
        }
        if (previewFile) {
            previewFile.value = '';
            previewFile.disabled = isReadOnly;
        }
        previewSource?.classList.toggle('hidden', isReadOnly);
        [nameInput, slugInput, promptInput, negativeInput].forEach((el) => {
            if (el) {
                el.readOnly = isReadOnly;
                el.classList.toggle('bg-gray-100', isReadOnly);
            }
        });
        const saveBtn = document.getElementById('ai-modal-save-btn');
        const genPreviewBtn = document.getElementById('ai-modal-generate-btn');
        if (saveBtn) {
            saveBtn.classList.toggle('hidden', isReadOnly);
        }
        if (genPreviewBtn) {
            genPreviewBtn.classList.toggle('hidden', isReadOnly);
        }
        if (generatePromptBtn) {
            generatePromptBtn.classList.toggle('hidden', isReadOnly);
        }
        setModalFeedback('', 'info');
        modal.classList.remove('hidden');
        if (nameInput && !isReadOnly) {
            nameInput.focus();
        }
    }

    function closeThemeModal() {
        if (modal) {
            themeEditorSession++;
            modal.classList.add('hidden');
        }
    }

    const newBtn = document.getElementById('ai-theme-new-btn');
    if (newBtn) {
        newBtn.addEventListener('click', () => openThemeModal(null));
    }

    const editButtons = Array.from(document.querySelectorAll('.ai-theme-edit-btn'));
    editButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            openThemeModal(
                {
                    id: btn.dataset.id || '',
                    name: btn.dataset.name || '',
                    slug: btn.dataset.slug || '',
                    prompt: btn.dataset.prompt || '',
                    negativePrompt: btn.dataset.negativePrompt || '',
                    previewUrl: btn.dataset.previewUrl || ''
                },
                btn.dataset.readonly === '1'
            );
        });
    });

    document.querySelectorAll('[data-regenerate-auto-theme]').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const icon = btn.querySelector('i');
            const origClass = icon ? icon.className : '';
            btn.disabled = true;
            if (icon) {
                icon.className = 'fa fa-spinner fa-spin';
            }
            setStatus('Auto-Theme (Prompt + Vorschau) wird neu generiert…', 'info');
            try {
                const res = await postAdminAction('regenerate_auto_theme', {});
                if (res && res.ok) {
                    setStatus('Auto-Theme aktualisiert.', 'ok');
                    window.location.reload();
                } else {
                    setStatus(
                        res && res.message ? String(res.message) : 'Auto-Theme-Generierung fehlgeschlagen.',
                        'error'
                    );
                }
            } catch {
                setStatus('Auto-Theme-Generierung fehlgeschlagen (Netzwerkfehler).', 'error');
            } finally {
                btn.disabled = false;
                if (icon) {
                    icon.className = origClass;
                }
            }
        });
    });

    const modalForm = document.getElementById('ai-theme-form');
    const pageLoader = document.querySelector('.pageLoader');
    const previewKey = 'photobooth.ai.preview.' + window.location.pathname;
    if (modalForm) {
        modalForm.addEventListener('submit', (ev) => {
            const submitter = ev.submitter;
            if (submitter && submitter.getAttribute('value') === 'save_and_preview') {
                sessionStorage.setItem(previewKey, slugInput.value.trim());
                if (pageLoader) {
                    const label = pageLoader.querySelector('[data-loader-label], label');
                    if (label) {
                        label.textContent = root.dataset.msgGenerating || 'Generating...';
                    }
                    pageLoader.classList.add('isActive');
                }
                setTimeout(() => {
                    submitter.disabled = true;
                    submitter.classList.add('opacity-50', 'pointer-events-none');
                }, 0);
            }
        });
    }
    window.addEventListener('pageshow', (event) => {
        const previewSlug = sessionStorage.getItem(previewKey);
        sessionStorage.removeItem(previewKey);
        if (!event.persisted && previewSlug && modal?.classList.contains('hidden')) {
            const editButton = editButtons.find((btn) => btn.dataset.slug === previewSlug);
            if (editButton) {
                editButton.click();
                const flash = document.getElementById('ai-admin-flash');
                if (flash?.dataset.previewSlug === previewSlug) {
                    setModalFeedback(flash.textContent.trim(), flash.dataset.ok === '1' ? 'ok' : 'error');
                }
            }
        }
        if (pageLoader) {
            pageLoader.classList.remove('isActive');
        }
        const genBtn = document.getElementById('ai-modal-generate-btn');
        if (genBtn) {
            genBtn.disabled = false;
            genBtn.classList.remove('opacity-50', 'pointer-events-none');
        }
    });

    const closeBtn = document.getElementById('ai-theme-modal-close');
    const cancelBtn = document.getElementById('ai-theme-modal-cancel');
    if (closeBtn) {
        closeBtn.addEventListener('click', closeThemeModal);
    }
    if (cancelBtn) {
        cancelBtn.addEventListener('click', closeThemeModal);
    }
    if (modal) {
        modal.addEventListener('click', (ev) => {
            if (ev.target === modal) {
                closeThemeModal();
            }
        });
        document.addEventListener('keydown', (ev) => {
            if (ev.key === 'Escape' && !modal.classList.contains('hidden')) {
                closeThemeModal();
            }
        });
    }

    // The arrows, drag-and-drop, sort mode, and pin toggle share one in-flight guard.
    const tbody = document.getElementById('ai-themes-tbody');
    if (!tbody) {
        return;
    }

    const themeRows = () => Array.from(tbody.rows);
    const reorderStatus = document.getElementById('ai-reorder-status');
    const sortModeSelect = document.getElementById('ai-sort-mode');
    let currentSortMode = sortModeSelect ? sortModeSelect.value : 'manual';
    let draggedRow = null;
    let dragStartRows = [];
    let mutationInFlight = false;

    function updateHiddenMoveInputs() {
        const idsJson = JSON.stringify(themeRows().map((row) => row.dataset.themeId || ''));
        const rev = root.dataset.configRevision || '';
        tbody.querySelectorAll('form[data-move-theme]').forEach((form) => {
            const prevInput = form.querySelector('input[name="previous_ids"]');
            if (prevInput) {
                prevInput.value = idsJson;
            }
            const revInput = form.querySelector('input[name="configuration_revision"]');
            if (revInput) {
                revInput.value = rev;
            }
        });
    }

    function updateMoveButtons() {
        themeRows().forEach((row) => {
            row.querySelector('[data-move-theme="up"] button').disabled = !row.previousElementSibling;
            row.querySelector('[data-move-theme="down"] button').disabled = !row.nextElementSibling;
        });
    }

    function setBusy(busy) {
        mutationInFlight = busy;
        if (busy) {
            tbody.setAttribute('aria-busy', 'true');
        } else {
            tbody.removeAttribute('aria-busy');
        }
        if (sortModeSelect) {
            sortModeSelect.disabled = busy;
        }
    }

    function applyServerRowOrder(orderedIds) {
        if (!Array.isArray(orderedIds) || orderedIds.length === 0) {
            return;
        }
        const rowsById = new Map(themeRows().map((row) => [row.dataset.themeId || '', row]));
        const reorderedRows = [];
        orderedIds.forEach((id) => {
            const row = rowsById.get(String(id));
            if (row) {
                reorderedRows.push(row);
                rowsById.delete(String(id));
            }
        });
        rowsById.forEach((row) => reorderedRows.push(row));
        // Move existing <tr> nodes in-place so direct listeners on row buttons stay attached.
        tbody.append(...reorderedRows);
        updateMoveButtons();
        updateHiddenMoveInputs();
    }

    function restoreRows(previousRows) {
        const focused = document.activeElement;
        tbody.append(...previousRows);
        updateMoveButtons();
        updateHiddenMoveInputs();
        if (focused instanceof HTMLElement && tbody.contains(focused)) {
            const target = focused.matches(':disabled')
                ? focused.closest('tr').querySelector('[data-move-theme] button:not(:disabled)')
                : focused;
            target?.focus({ preventScroll: true });
        }
    }

    async function saveOrder(previousRows) {
        const rows = themeRows();
        if (rows.every((row, index) => row === previousRows[index])) {
            return;
        }

        const previousSortMode = currentSortMode;
        setBusy(true);
        updateMoveButtons();
        let errorMessage = root.dataset.msgReorderError || 'Reorder failed.';
        try {
            const data = await postAdminAction('reorder_themes', {
                orderedIds: rows.map((row) => row.dataset.themeId),
                previousIds: previousRows.map((row) => row.dataset.themeId),
                configurationRevision: root.dataset.configRevision || ''
            });
            if (data.ok) {
                if (typeof data.configurationRevision === 'string' && data.configurationRevision !== '') {
                    root.dataset.configRevision = data.configurationRevision;
                }
                if (Array.isArray(data.orderedIds)) {
                    applyServerRowOrder(data.orderedIds);
                }
                if (data.switchedFrom && data.switchedFrom !== 'manual') {
                    currentSortMode = 'manual';
                    if (sortModeSelect) {
                        sortModeSelect.value = 'manual';
                    }
                    reorderStatus.textContent =
                        root.dataset.msgReorderSwitchedManual ||
                        root.dataset.msgReorderSaved ||
                        'Switched to manual sorting and saved order.';
                } else {
                    reorderStatus.textContent = root.dataset.msgReorderSaved || 'Saved.';
                }
                updateHiddenMoveInputs();
                return;
            }
            if (data.errorCode === 'STALE_ORDER') {
                errorMessage = root.dataset.msgReorderConflict || 'Style order changed. Reload the page and try again.';
            } else if (data.errorCode === 'CONFIG_CONFLICT') {
                errorMessage =
                    root.dataset.msgConfigConflict ||
                    root.dataset.msgReorderConflict ||
                    'Configuration changed. Reload the page and try again.';
            }
        } catch {
            // Restore the same order for a rejected request or a network failure.
        } finally {
            setBusy(false);
        }
        currentSortMode = previousSortMode;
        if (sortModeSelect) {
            sortModeSelect.value = previousSortMode;
        }
        restoreRows(previousRows);
        reorderStatus.textContent = errorMessage;
    }

    function updatePinButtonVisual(btn, row, pinned) {
        const label = pinned ? root.dataset.labelUnpin || 'Unpin' : root.dataset.labelPin || 'Pin';
        row.dataset.pinned = pinned ? '1' : '0';
        btn.setAttribute('aria-pressed', pinned ? 'true' : 'false');
        btn.setAttribute('aria-label', label);
        btn.setAttribute('title', label);
        btn.classList.toggle('border-amber-500', pinned);
        btn.classList.toggle('bg-amber-100', pinned);
        btn.classList.toggle('text-amber-800', pinned);
        btn.classList.toggle('hover:bg-amber-200', pinned);
        btn.classList.toggle('border-gray-300', !pinned);
        btn.classList.toggle('text-gray-500', !pinned);
        btn.classList.toggle('hover:bg-gray-100', !pinned);
        btn.classList.toggle('hover:text-gray-800', !pinned);
        const badge = row.querySelector('[data-pinned-badge]');
        if (badge) {
            badge.classList.toggle('hidden', !pinned);
        }
    }

    if (sortModeSelect) {
        sortModeSelect.addEventListener('change', async () => {
            if (mutationInFlight || draggedRow) {
                sortModeSelect.value = currentSortMode;
                return;
            }
            const nextMode = sortModeSelect.value;
            const previousMode = currentSortMode;
            setBusy(true);
            let errorMessage = root.dataset.msgReorderError || 'Reorder failed.';
            try {
                const data = await postAdminAction('set_sort_mode', {
                    sortMode: nextMode,
                    configurationRevision: root.dataset.configRevision || ''
                });
                if (data.ok) {
                    currentSortMode = nextMode;
                    if (typeof data.configurationRevision === 'string' && data.configurationRevision !== '') {
                        root.dataset.configRevision = data.configurationRevision;
                    }
                    applyServerRowOrder(data.orderedIds);
                    reorderStatus.textContent = root.dataset.msgSortSaved || root.dataset.msgReorderSaved || 'Saved.';
                    return;
                }
                if (data.errorCode === 'CONFIG_CONFLICT') {
                    errorMessage =
                        root.dataset.msgConfigConflict ||
                        root.dataset.msgReorderConflict ||
                        'Configuration changed. Reload the page and try again.';
                }
            } catch {
                // Revert select on network failure.
            } finally {
                setBusy(false);
            }
            currentSortMode = previousMode;
            sortModeSelect.value = previousMode;
            reorderStatus.textContent = errorMessage;
        });
    }

    tbody.addEventListener('click', async (ev) => {
        if (!(ev.target instanceof Element)) {
            return;
        }
        const pinBtn = ev.target.closest('button[data-pin-theme]');
        if (!pinBtn) {
            return;
        }
        const row = pinBtn.closest('tr[data-theme-id]');
        if (!row || mutationInFlight || draggedRow) {
            return;
        }
        const themeId = pinBtn.dataset.pinTheme || row.dataset.themeId || '';
        const nextPinned = pinBtn.getAttribute('aria-pressed') !== 'true';
        setBusy(true);
        pinBtn.disabled = true;
        try {
            const data = await postAdminAction('toggle_pin', { themeId, pinned: nextPinned });
            if (data.ok) {
                updatePinButtonVisual(pinBtn, row, Boolean(data.pinned));
                if (currentSortMode !== 'random' && Array.isArray(data.orderedIds)) {
                    applyServerRowOrder(data.orderedIds);
                } else if (currentSortMode === 'random' && data.pinned) {
                    tbody.prepend(row);
                    updateMoveButtons();
                    updateHiddenMoveInputs();
                }
                reorderStatus.textContent = root.dataset.msgSortSaved || root.dataset.msgReorderSaved || 'Saved.';
                return;
            }
            reorderStatus.textContent = root.dataset.msgPinError || data.message || 'Failed to update pin status.';
        } catch {
            reorderStatus.textContent = root.dataset.msgPinError || 'Failed to update pin status.';
        } finally {
            pinBtn.disabled = false;
            setBusy(false);
        }
    });

    tbody.addEventListener('submit', (ev) => {
        const form = ev.target;
        if (!(form instanceof HTMLFormElement) || !form.hasAttribute('data-move-theme')) {
            return;
        }
        ev.preventDefault();
        if (mutationInFlight || draggedRow) {
            return;
        }

        const row = form.closest('tr[data-theme-id]');
        const up = form.dataset.moveTheme === 'up';
        const target = up ? row.previousElementSibling : row.nextElementSibling;
        if (!target) {
            return;
        }

        const previousRows = themeRows();
        const hadFocus = form.contains(document.activeElement);
        if (up) {
            target.before(row);
        } else {
            target.after(row);
        }
        void saveOrder(previousRows);
        if (hadFocus) {
            const nextButton =
                form.querySelector('button:not(:disabled)') ||
                row.querySelector('[data-move-theme] button:not(:disabled)');
            nextButton?.focus({ preventScroll: true });
        }
    });

    tbody.addEventListener('dragstart', (ev) => {
        if (mutationInFlight) {
            ev.preventDefault();
            return;
        }
        if (!(ev.target instanceof Element)) {
            return;
        }
        const row = ev.target.closest('tr[data-theme-id]');
        if (!row) {
            return;
        }
        draggedRow = row;
        dragStartRows = themeRows();
        row.classList.add('opacity-50');
        if (ev.dataTransfer) {
            ev.dataTransfer.effectAllowed = 'move';
            ev.dataTransfer.setData('text/plain', row.dataset.themeId || '');
        }
    });

    function finishDrag() {
        draggedRow.classList.remove('opacity-50');
        draggedRow = null;
    }

    tbody.addEventListener('dragend', () => {
        if (draggedRow) {
            finishDrag();
            restoreRows(dragStartRows);
        }
    });

    tbody.addEventListener('dragover', (ev) => {
        if (!draggedRow || !(ev.target instanceof Element)) {
            return;
        }
        ev.preventDefault();
        const target = ev.target.closest('tr[data-theme-id]');
        if (!target || target === draggedRow) {
            return;
        }
        const rect = target.getBoundingClientRect();
        if (ev.clientY - rect.top > rect.height / 2) {
            target.after(draggedRow);
        } else {
            target.before(draggedRow);
        }
    });

    tbody.addEventListener('drop', (ev) => {
        if (!draggedRow) {
            return;
        }
        ev.preventDefault();
        finishDrag();
        void saveOrder(dragStartRows);
    });
})();
