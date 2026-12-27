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
                const keepOpenProcesses = refreshing && navigationId === 'nav-serverprocesses';
                const openProcesses = new Set();
                if (keepOpenProcesses) {
                    for (const details of this.debugContent.querySelectorAll('details[data-process-id][open]')) {
                        openProcesses.add(details.dataset.processId);
                    }
                }
                const { scrollLeft, scrollTop } = this.adminContent;
                this.debugContent.innerHTML = '<pre class="break-all whitespace-pre-wrap">' + html + '</pre>';
                if (navigationId === 'nav-cupslog' && this.cupsFeedback) {
                    const feedback = this.debugContent.querySelector('.cups-feedback');
                    if (feedback) {
                        feedback.textContent = this.cupsFeedback;
                    }
                }
                if (keepOpenProcesses) {
                    for (const details of this.debugContent.querySelectorAll('details[data-process-id]')) {
                        details.open = openProcesses.has(details.dataset.processId);
                    }
                }
                if (['nav-devlog', 'nav-remotebuzzerlog', 'nav-synctodrivelog'].includes(navigationId)) {
                    this.adminContent.scrollTo(0, this.adminContent.scrollHeight);
                } else if (refreshing && ['nav-serverprocesses', 'nav-printdb', 'nav-cupslog'].includes(navigationId)) {
                    this.adminContent.scrollTo(scrollLeft, scrollTop);
                } else {
                    this.adminContent.scrollTo(0, 0);
                }
            })
            .catch((error) => {
                if (navigationId === this.currentNavigationId && requestSeq === this.requestSeq) {
                    this.debugContent.innerHTML = error;
                }
            });
    }
}

// eslint-disable-next-line no-unused-vars
const debugPanel = new DebugPanel();
