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
                if (navigationId !== this.currentNavigationId) {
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
                if (keepOpenProcesses) {
                    for (const details of this.debugContent.querySelectorAll('details[data-process-id]')) {
                        details.open = openProcesses.has(details.dataset.processId);
                    }
                }
                if (['nav-devlog', 'nav-remotebuzzerlog', 'nav-synctodrivelog'].includes(navigationId)) {
                    this.adminContent.scrollTo(0, this.adminContent.scrollHeight);
                } else if (refreshing && ['nav-serverprocesses', 'nav-printdb'].includes(navigationId)) {
                    this.adminContent.scrollTo(scrollLeft, scrollTop);
                } else {
                    this.adminContent.scrollTo(0, 0);
                }
            })
            .catch((error) => {
                if (navigationId === this.currentNavigationId) {
                    this.debugContent.innerHTML = error;
                }
            });
    }
}

// eslint-disable-next-line no-unused-vars
const debugPanel = new DebugPanel();
