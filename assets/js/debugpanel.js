/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals csrf openToast photoboothTools */

class DebugPanel {
    constructor() {
        this.autorefresh = false;
        this.autorefreshIntervalId = null;
        this.currentNavigationId = null;
        this.requestSeq = 0;

        this.buttons = document.querySelectorAll('.debugNavItem');
        this.buttons.forEach((button) => {
            button.addEventListener('click', async (event) => {
                this.currentNavigationId = event.currentTarget.id;
                this.requestSeq++;
                this.cupsFeedback = '';
                this.updateMenu();
                await this.fetchContent();
            });
        });

        this.autoRefreshInput = document.querySelector('#autorefreshInput');
        this.autoRefreshInput.addEventListener('change', (event) => {
            this.autorefresh = event.target.checked;
            if (event.target.checked) {
                if (this.autorefreshIntervalId !== null) {
                    clearInterval(this.autorefreshIntervalId);
                }
                this.autorefreshIntervalId = setInterval(() => {
                    this.refreshContent();
                }, 1000);
            } else {
                if (this.autorefreshIntervalId !== null) {
                    clearInterval(this.autorefreshIntervalId);
                    this.autorefreshIntervalId = null;
                }
            }
        });

        this.adminContent = document.querySelector('.adminContent');
        this.debugContent = document.querySelector('.debugcontent');
        this.cupsEnabling = false;
        this.cupsFeedback = '';
        this.debugContent.addEventListener('click', async (event) => {
            const btn = event.target.closest('.cups-enable-btn');
            if (!btn || this.cupsEnabling) {
                return;
            }
            const navigationId = this.currentNavigationId;
            const requestSeq = ++this.requestSeq;
            this.cupsEnabling = true;
            this.cupsFeedback = '';
            btn.disabled = true;
            const body = new URLSearchParams();
            body.set('action', 'cupsenable');
            body.set('printer', btn.dataset.printer || '');
            body.set(csrf.key, csrf.token);
            try {
                const response = await fetch(environment.publicFolders.api + '/serverInfo.php', {
                    method: 'POST',
                    body
                });
                const html = await response.text();
                if (navigationId !== this.currentNavigationId || requestSeq !== this.requestSeq) {
                    return;
                }
                if (!response.ok) {
                    let message = html || 'cupsenable failed';
                    try {
                        const parsed = JSON.parse(html);
                        if (parsed && typeof parsed.error === 'string' && parsed.error !== '') {
                            message = parsed.error;
                        }
                    } catch {
                        // Use raw response text when not JSON.
                    }
                    throw new Error(message);
                }
                const { scrollLeft, scrollTop } = this.adminContent;
                this.debugContent.innerHTML = '<pre class="break-all whitespace-pre-wrap">' + html + '</pre>';
                this.adminContent.scrollTo(scrollLeft, scrollTop);
                if (typeof openToast === 'function') {
                    const printer = btn.dataset.printer || '';
                    const template =
                        typeof photoboothTools !== 'undefined' && typeof photoboothTools.getTranslation === 'function'
                            ? photoboothTools.getTranslation('cups_reset_success')
                            : 'Printer queue %s reset';
                    const message = template.includes('%s')
                        ? template.replace('%s', printer)
                        : template + (printer ? ': ' + printer : '');
                    openToast(message, 'isSuccess', 3000);
                }
            } catch (error) {
                if (navigationId !== this.currentNavigationId || requestSeq !== this.requestSeq) {
                    return;
                }
                if (btn.isConnected) {
                    btn.disabled = false;
                }
                const message = error instanceof Error ? error.message : String(error);
                this.cupsFeedback = 'Failed: ' + message;
                const feedback = this.debugContent.querySelector('.cups-feedback');
                if (feedback) {
                    feedback.textContent = this.cupsFeedback;
                } else {
                    this.debugContent.textContent = this.cupsFeedback;
                }
                if (typeof openToast === 'function') {
                    openToast(this.cupsFeedback, 'isError', 5000);
                }
            } finally {
                this.cupsEnabling = false;
            }
        });

        // The remote storage queue tab is re-rendered on every refresh.
        this.remoteUploadRunning = false;
        this.remoteUploadEntry = undefined;
        this.remoteUploadMessage = '';
        this.debugContent.addEventListener('click', (event) => {
            const restartButton = event.target.closest('[data-remote-queue-action="restart"]');
            if (restartButton && !restartButton.disabled) {
                this.restartRemoteUpload(restartButton.closest('[data-remote-queue-entry]')?.dataset.remoteQueueEntry);
                return;
            }
            const syncButton = event.target.closest('[data-remote-queue-action="sync-missing"]');
            if (syncButton && !syncButton.disabled) {
                this.syncMissingRemoteUploads();
            }
        });

        if (this.buttons.length) {
            this.buttons[0].click();
        }
    }

    async updateMenu() {
        this.buttons.forEach((button) => {
            button.classList.remove('isActive');
        });
        const button = Array.from(this.buttons).find((button) => button.id === this.currentNavigationId);
        if (button) {
            button.classList.add('isActive');
        }
    }

    async refreshContent() {
        if (this.autorefresh && !(this.cupsEnabling && this.currentNavigationId === 'nav-cupslog')) {
            await this.fetchContent(true);
        }
    }

    async fetchContent(refreshing = false) {
        const navigationId = this.currentNavigationId;
        const requestSeq = ++this.requestSeq;
        return fetch(
            environment.publicFolders.api +
                '/serverInfo.php?content=' +
                navigationId +
                '&' +
                csrf.key +
                '=' +
                csrf.token
        )
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.text();
            })
            .then((html) => {
                if (navigationId !== this.currentNavigationId || requestSeq !== this.requestSeq) {
                    return;
                }
                const detailsAttribute =
                    navigationId === 'nav-remotestoragequeue' ? 'data-queue-entry' : 'data-process-id';
                const detailsSelector = 'details[' + detailsAttribute + ']';
                const openDetails = refreshing
                    ? new Set(
                          Array.from(this.debugContent.querySelectorAll(detailsSelector + '[open]'), (details) =>
                              details.getAttribute(detailsAttribute)
                          )
                      )
                    : null;
                const { scrollLeft, scrollTop } = this.adminContent;
                const content = document.createElement('pre');
                content.className = 'break-all whitespace-pre-wrap';
                if (
                    [
                        'nav-environmentinfo',
                        'nav-serverprocesses',
                        'nav-printdb',
                        'nav-remotestoragequeue',
                        'nav-cupslog'
                    ].includes(navigationId)
                ) {
                    content.innerHTML = html;
                } else {
                    content.textContent = html;
                }
                this.debugContent.replaceChildren(content);
                if (navigationId === 'nav-cupslog' && this.cupsFeedback) {
                    const feedback = this.debugContent.querySelector('.cups-feedback');
                    if (feedback) {
                        feedback.textContent = this.cupsFeedback;
                    }
                }
                if (openDetails) {
                    for (const details of this.debugContent.querySelectorAll(detailsSelector)) {
                        details.open = openDetails.has(details.getAttribute(detailsAttribute));
                    }
                }
                this.updateRemoteQueueControls();
                if (
                    ['nav-devlog', 'nav-remotebuzzerlog', 'nav-synctodrivelog', 'nav-remotestoragelog'].includes(
                        navigationId
                    )
                ) {
                    this.adminContent.scrollTo(0, this.adminContent.scrollHeight);
                } else if (
                    refreshing &&
                    ['nav-serverprocesses', 'nav-printdb', 'nav-remotestoragequeue', 'nav-cupslog'].includes(
                        navigationId
                    )
                ) {
                    this.adminContent.scrollTo(scrollLeft, scrollTop);
                } else {
                    this.adminContent.scrollTo(0, 0);
                }
            })
            .catch((error) => {
                if (navigationId === this.currentNavigationId && requestSeq === this.requestSeq) {
                    this.debugContent.textContent = error.message;
                }
            });
    }

    updateRemoteQueueControls() {
        for (const button of this.debugContent.querySelectorAll(
            '[data-remote-queue-action="restart"], [data-remote-queue-action="sync-missing"]'
        )) {
            button.disabled = this.remoteUploadRunning || button.hasAttribute('data-remote-queue-disabled');
            button.style.opacity = button.disabled ? '0.5' : '';
            button.style.cursor = this.remoteUploadRunning ? 'wait' : button.disabled ? 'not-allowed' : 'pointer';
        }
        const status = this.debugContent.querySelector('[data-remote-queue-status]');
        if (status) {
            status.textContent = this.remoteUploadEntry === undefined ? this.remoteUploadMessage : '';
        }
        for (const row of this.debugContent.querySelectorAll('[data-remote-queue-entry]')) {
            const state = row.querySelector('[data-remote-queue-entry-status]');
            const message = row.querySelector('[data-remote-queue-entry-message]');
            if (!state || !message) {
                continue;
            }
            const selected = row.dataset.remoteQueueEntry === this.remoteUploadEntry;
            const retrying = selected && this.remoteUploadRunning;
            state.hidden = retrying && state.dataset.remoteQueueEntryStatus !== 'uploading';
            message.textContent = state.hidden
                ? (status?.dataset.retrying ?? '')
                : selected && !retrying && this.remoteUploadMessage
                  ? ' · ' + this.remoteUploadMessage
                  : '';
        }
    }

    async postRemoteStorage(endpoint, fields) {
        const data = new FormData();
        Object.entries(fields).forEach(([key, value]) => data.append(key, value));
        data.append(csrf.key, csrf.token);
        const response = await fetch(environment.publicFolders.api + '/' + endpoint, { method: 'POST', body: data });
        if (!response.ok) {
            throw new Error('HTTP ' + response.status);
        }

        return response.json();
    }

    async syncMissingRemoteUploads() {
        if (this.remoteUploadRunning) {
            return;
        }
        const { dataset: messages } = this.debugContent.querySelector('[data-remote-queue-status]');
        this.remoteUploadRunning = true;
        this.remoteUploadEntry = undefined;
        this.remoteUploadMessage = messages.scanning;
        this.updateRemoteQueueControls();

        const refreshIntervalId = setInterval(() => {
            if (this.currentNavigationId === 'nav-remotestoragequeue' && !this.autorefresh) {
                this.fetchContent(true);
            }
        }, 2000);

        try {
            const scan = await this.postRemoteStorage('remoteStorageAdmin.php', { action: 'sync_missing' });
            if ((scan.queued ?? 0) === 0) {
                this.remoteUploadMessage = messages.syncNone;
                return;
            }
            this.remoteUploadMessage = messages.running;
            this.updateRemoteQueueControls();
            let result;
            do {
                result = await this.postRemoteStorage('remoteStorageUpload.php', {});
            } while (result.more && result.drained > 0 && !result.paused && !result.running && !result.skipped);
            if (result.skipped) {
                this.remoteUploadMessage = messages.disabled;
            } else if (result.paused) {
                this.remoteUploadMessage = messages.paused;
            } else if (result.running) {
                this.remoteUploadMessage = messages.running;
            } else {
                this.remoteUploadMessage = messages.finished;
            }
        } catch (error) {
            this.remoteUploadMessage = messages.syncFailed + ' ' + error.message;
        } finally {
            clearInterval(refreshIntervalId);
            this.remoteUploadRunning = false;
            if (this.currentNavigationId === 'nav-remotestoragequeue') {
                await this.fetchContent(true);
            } else {
                this.updateRemoteQueueControls();
            }
        }
    }

    async restartRemoteUpload(entry) {
        if (this.remoteUploadRunning) {
            return;
        }
        const { dataset: messages } = this.debugContent.querySelector('[data-remote-queue-status]');
        this.remoteUploadRunning = true;
        this.remoteUploadEntry = entry;
        this.remoteUploadMessage = entry === undefined ? messages.running : '';
        this.updateRemoteQueueControls();

        // Keep the table current during each bounded upload batch.
        const refreshIntervalId = setInterval(() => {
            if (this.currentNavigationId === 'nav-remotestoragequeue' && !this.autorefresh) {
                this.fetchContent(true);
            }
        }, 2000);

        try {
            const fields = entry === undefined ? {} : { entry };
            await this.postRemoteStorage('remoteStorageAdmin.php', { action: 'retry', ...fields });
            let result;
            do {
                result = await this.postRemoteStorage('remoteStorageUpload.php', fields);
            } while (entry === undefined && result.more);
            if (result.skipped) {
                this.remoteUploadMessage = messages.disabled;
            } else if (result.paused) {
                this.remoteUploadMessage = messages.paused;
            } else if (result.running) {
                this.remoteUploadMessage = messages.running;
            } else {
                this.remoteUploadMessage = entry === undefined ? messages.finished : '';
            }
        } catch (error) {
            this.remoteUploadMessage = messages.restartFailed + ' ' + error.message;
        } finally {
            clearInterval(refreshIntervalId);
            this.remoteUploadRunning = false;
            if (this.currentNavigationId === 'nav-remotestoragequeue') {
                await this.fetchContent(true);
            } else {
                this.updateRemoteQueueControls();
            }
        }
    }
}

// eslint-disable-next-line no-unused-vars
const debugPanel = new DebugPanel();
