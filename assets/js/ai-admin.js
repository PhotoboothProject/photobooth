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
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-Token': csrfToken,
            },
            body: JSON.stringify(Object.assign({ action, csrf: csrfToken }, payload)),
        });
        return res.json();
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
    const enabledInput = document.getElementById('theme-enabled');
    const previewWrapper = document.getElementById('theme-preview-wrapper');
    const previewImage = document.getElementById('theme-preview-image');
    const modalFeedback = document.getElementById('ai-modal-feedback');
    const generatePromptBtn = document.getElementById('ai-generate-prompt-btn');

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

    if (generatePromptBtn) {
        generatePromptBtn.addEventListener('click', async () => {
            const icon = generatePromptBtn.querySelector('i');
            const origIconClass = icon ? icon.className : '';
            generatePromptBtn.disabled = true;
            if (icon) {
                icon.className = 'fa fa-spinner fa-spin';
            }
            setModalFeedback('Generiere Prompt aus Event- und Startseiten-Texten…', 'info');
            try {
                const topic = nameInput ? nameInput.value.trim() : '';
                const res = await postAdminAction('generate_theme_prompt', { topic });
                if (res && res.ok && res.prompt) {
                    if (promptInput) {
                        promptInput.value = String(res.prompt);
                        promptInput.dispatchEvent(new Event('input'));
                    }
                    if (negativeInput && typeof res.negativePrompt === 'string') {
                        negativeInput.value = res.negativePrompt;
                        negativeInput.dispatchEvent(new Event('input'));
                    }
                    if (nameInput && nameInput.value.trim() === '' && res.name) {
                        nameInput.value = String(res.name);
                        if (slugInput && slugInput.value.trim() === '' && res.slug) {
                            slugInput.value = String(res.slug);
                        }
                    }
                    setModalFeedback('Prompt generiert' + (res.model ? ' (' + res.model + ')' : '') + '.', 'ok');
                } else {
                    setModalFeedback((res && res.message) ? String(res.message) : 'Prompt-Generierung fehlgeschlagen.', 'error');
                }
            } catch {
                setModalFeedback('Prompt-Generierung fehlgeschlagen (Netzwerkfehler).', 'error');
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
        const isReadOnly = Boolean(readOnly);
        const isEdit = Boolean(theme && theme.id);
        if (modalTitle) {
            modalTitle.textContent = isReadOnly
                ? ((theme && theme.name ? theme.name : 'Auto-Theme') + ' (Auto)')
                : (isEdit
                    ? root.dataset.headingEdit || 'Edit theme'
                    : root.dataset.headingNew || 'New theme');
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
        if (enabledInput) {
            enabledInput.checked = theme ? Boolean(theme.enabled) : true;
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
        [nameInput, slugInput, promptInput, negativeInput].forEach((el) => {
            if (el) {
                el.readOnly = isReadOnly;
                el.classList.toggle('bg-gray-100', isReadOnly);
            }
        });
        if (enabledInput) {
            enabledInput.disabled = isReadOnly;
        }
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
            modal.classList.add('hidden');
        }
    }

    const newBtn = document.getElementById('ai-theme-new-btn');
    if (newBtn) {
        newBtn.addEventListener('click', () => openThemeModal(null));
    }

    document.querySelectorAll('.ai-theme-edit-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            openThemeModal({
                id: btn.dataset.id || '',
                name: btn.dataset.name || '',
                slug: btn.dataset.slug || '',
                prompt: btn.dataset.prompt || '',
                negativePrompt: btn.dataset.negativePrompt || '',
                enabled: btn.dataset.enabled === '1',
                previewUrl: btn.dataset.previewUrl || '',
            }, btn.dataset.readonly === '1');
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
                    setStatus((res && res.message) ? String(res.message) : 'Auto-Theme-Generierung fehlgeschlagen.', 'error');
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
    if (modalForm) {
        modalForm.addEventListener('submit', (ev) => {
            const submitter = ev.submitter;
            if (submitter && submitter.getAttribute('value') === 'save_and_preview') {
                if (pageLoader) {
                    const label = pageLoader.querySelector('label');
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
    window.addEventListener('pageshow', () => {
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

    // Theme enabled toggle
    document.querySelectorAll('.ai-theme-toggle').forEach((checkbox) => {
        checkbox.addEventListener('change', async () => {
            const themeId = checkbox.dataset.themeId || '';
            const enabled = checkbox.checked;
            try {
                const data = await postAdminAction('toggle_theme', { themeId, enabled });
                if (!data || !data.ok) {
                    checkbox.checked = !enabled;
                    setStatus(root.dataset.msgToggleError || 'Toggle failed.', 'error');
                } else if (data.autoTriggered) {
                    setStatus('Auto-Theme wird im Hintergrund aktualisiert…', 'info');
                }
            } catch {
                checkbox.checked = !enabled;
                setStatus(root.dataset.msgToggleError || 'Toggle failed.', 'error');
            }
        });
    });

    // Drag-and-drop theme reordering
    const tbody = document.getElementById('ai-themes-tbody');
    let draggedRow = null;
    let previousOrder = [];

    function restoreRows() {
        if (!tbody || previousOrder.length === 0) {
            return;
        }
        const byId = new Map();
        tbody.querySelectorAll('tr[data-theme-id]').forEach((row) => {
            byId.set(row.dataset.themeId || '', row);
        });
        previousOrder.forEach((id) => {
            const row = byId.get(id);
            if (row) {
                tbody.appendChild(row);
            }
        });
    }

    if (tbody) {
        tbody.addEventListener('dragstart', (ev) => {
            if (!(ev.target instanceof Element)) {
                return;
            }
            const row = ev.target.closest('tr[data-theme-id]');
            if (!row) {
                return;
            }
            draggedRow = row;
            previousOrder = Array.from(tbody.querySelectorAll('tr[data-theme-id]')).map(
                (r) => r.dataset.themeId || ''
            );
            row.classList.add('opacity-50');
            if (ev.dataTransfer) {
                ev.dataTransfer.effectAllowed = 'move';
                ev.dataTransfer.setData('text/plain', row.dataset.themeId || '');
            }
        });

        tbody.addEventListener('dragend', () => {
            if (draggedRow) {
                draggedRow.classList.remove('opacity-50');
                draggedRow = null;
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
            const after = ev.clientY - rect.top > rect.height / 2;
            if (after) {
                target.after(draggedRow);
            } else {
                target.before(draggedRow);
            }
        });

        tbody.addEventListener('drop', async (ev) => {
            if (!draggedRow) {
                return;
            }
            ev.preventDefault();
            const ids = Array.from(tbody.querySelectorAll('tr[data-theme-id]')).map(
                (row) => row.dataset.themeId || ''
            );
            if (ids.join('\0') === previousOrder.join('\0')) {
                return;
            }
            try {
                const data = await postAdminAction('reorder_themes', { orderedIds: ids });
                if (data && data.ok) {
                    setStatus(root.dataset.msgReorderSaved || 'Saved.', 'ok');
                } else {
                    restoreRows();
                    setStatus(root.dataset.msgReorderError || 'Reorder failed.', 'error');
                }
            } catch {
                restoreRows();
                setStatus(root.dataset.msgReorderError || 'Reorder failed.', 'error');
            }
        });
    }
})();
