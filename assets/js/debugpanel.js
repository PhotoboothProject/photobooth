/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals csrf */

class DebugPanel {
    constructor() {
        this.autorefresh = false;
        this.autorefreshIntervalId = null;
        this.currentNavigationId = null;

        this.buttons = document.querySelectorAll('.debugNavItem');
        this.buttons.forEach((button) => {
            button.addEventListener('click', async (event) => {
                this.currentNavigationId = event.currentTarget.id;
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

        // The remote storage queue tab is re-rendered on every refresh.
        this.remoteUploadRunning = false;
        this.remoteUploadEntry = undefined;
        this.remoteUploadMessage = '';
        this.debugContent.addEventListener('click', (event) => {
            const button = event.target.closest('[data-remote-queue-action="restart"]');
            if (button && !button.disabled) {
                this.restartRemoteUpload(button.closest('[data-remote-queue-entry]')?.dataset.remoteQueueEntry);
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
        if (this.autorefresh) {
            await this.fetchContent(true);
        }
    }

    async fetchContent(refreshing = false) {
        const navigationId = this.currentNavigationId;
        return fetch(environment.publicFolders.api + '/serverInfo.php?content=' + navigationId)
            .then((response) => {
                if (!response.ok) {
                    throw new Error('Network response was not ok');
                }
                return response.text();
            })
            .then((html) => {
                if (navigationId !== this.currentNavigationId) {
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
                    ['nav-environmentinfo', 'nav-serverprocesses', 'nav-printdb', 'nav-remotestoragequeue'].includes(
                        navigationId
                    )
                ) {
                    content.innerHTML = html;
                } else {
                    content.textContent = html;
                }
                this.debugContent.replaceChildren(content);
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
                    ['nav-serverprocesses', 'nav-printdb', 'nav-remotestoragequeue'].includes(navigationId)
                ) {
                    this.adminContent.scrollTo(scrollLeft, scrollTop);
                } else {
                    this.adminContent.scrollTo(0, 0);
                }
            })
            .catch((error) => {
                if (navigationId === this.currentNavigationId) {
                    this.debugContent.textContent = error.message;
                }
            });
    }

    updateRemoteQueueControls() {
        for (const button of this.debugContent.querySelectorAll('[data-remote-queue-action="restart"]')) {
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
            } else if (result.running && entry === undefined) {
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
