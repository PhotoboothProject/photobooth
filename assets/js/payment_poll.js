/* globals photoboothTools remoteBuzzerClient */
(function () {
    const POLL_INTERVAL_MS = 2000;
    const MAX_CONSECUTIVE_ERRORS = 5;

    let pollTimer = null;
    let activeJobId = null;
    let consecutiveErrors = 0;
    let deadlineMs = 0;
    let inFlight = false;

    function isSumUpEnabled() {
        return Boolean(
            typeof config !== 'undefined' &&
            config.payments &&
            config.payments.enabled &&
            config.payments.provider === 'sumup'
        );
    }

    if (!isSumUpEnabled()) {
        return;
    }

    function showTerminalState(message, isError) {
        stopPolling();
        if (typeof photoboothTools !== 'undefined') {
            if (isError) {
                photoboothTools.overlay.showError('');
            } else {
                photoboothTools.overlay.showSuccess('');
            }
            if (photoboothTools.overlay.element) {
                photoboothTools.overlay.element.setAttribute('role', 'status');
                photoboothTools.overlay.element.setAttribute('aria-live', 'polite');
                photoboothTools.overlay.element.textContent = message;
            }
            photoboothTools.isPrinting = false;
            setTimeout(() => {
                photoboothTools.overlay.close();
                if (typeof remoteBuzzerClient !== 'undefined') {
                    remoteBuzzerClient.inProgress(false);
                }
            }, 1500);
            return;
        }
        const overlay = document.querySelector('.overlay');
        if (overlay) {
            overlay.textContent = message;
            setTimeout(() => overlay.remove(), 1500);
        }
    }

    function getStatusUrl() {
        if (typeof environment !== 'undefined' && environment.publicFolders && environment.publicFolders.api) {
            return environment.publicFolders.api + '/paymentStatus.php';
        }
        return 'api/paymentStatus.php';
    }

    function getTranslation(key, fallback) {
        if (typeof photoboothTools !== 'undefined' && typeof photoboothTools.getTranslation === 'function') {
            const value = photoboothTools.getTranslation(key);
            if (value && value !== key) {
                return value;
            }
        }
        return fallback;
    }

    function stopPolling() {
        if (pollTimer !== null) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
        activeJobId = null;
        consecutiveErrors = 0;
        deadlineMs = 0;
        inFlight = false;
    }

    function pollOnce() {
        if (inFlight || !activeJobId) {
            return;
        }
        if (!document.querySelector('.overlay.overlay-qr, .overlay.overlay-both')) {
            stopPolling();
            return;
        }
        if (deadlineMs > 0 && Date.now() > deadlineMs) {
            showTerminalState(getTranslation('payments_expired', 'Payment timed out.'), true);
            return;
        }

        const payload =
            typeof photoboothTools !== 'undefined' && typeof photoboothTools.addCsrfToPayload === 'function'
                ? photoboothTools.addCsrfToPayload({ job_id: activeJobId })
                : { job_id: activeJobId };

        inFlight = true;
        $.ajax({
            url: getStatusUrl(),
            method: 'GET',
            dataType: 'json',
            data: payload,
            success: function (data) {
                inFlight = false;
                consecutiveErrors = 0;

                if (!data || typeof data !== 'object') {
                    return;
                }
                if (data.status === 'missing' || data.status === 'mismatch' || data.status === 'invalid') {
                    showTerminalState(getTranslation('payments_error', 'Payment error'), true);
                    return;
                }
                if (data.paid && data.printed) {
                    showTerminalState(
                        getTranslation('payments_success_printed', 'Payment successful. Print completed.'),
                        false
                    );
                    return;
                }
                if (data.payment_status === 'print_failed') {
                    showTerminalState(
                        getTranslation('payments_print_failed', 'Payment received, but printing failed.'),
                        true
                    );
                    return;
                }
                if (data.payment_status === 'failed' || data.payment_status === 'cancelled') {
                    showTerminalState(getTranslation('payments_failed', 'Payment failed'), true);
                    return;
                }
                if (data.payment_status === 'expired') {
                    showTerminalState(getTranslation('payments_expired', 'Payment timed out.'), true);
                }
            },
            error: function () {
                inFlight = false;
                consecutiveErrors += 1;
                if (consecutiveErrors >= MAX_CONSECUTIVE_ERRORS) {
                    showTerminalState(getTranslation('payments_error', 'Payment error'), true);
                }
            }
        });
    }

    function startPolling(jobId, timeoutSeconds) {
        if (!jobId || (pollTimer !== null && activeJobId === jobId)) {
            return;
        }
        stopPolling();
        activeJobId = jobId;
        const safeTimeout = Math.max(10, Math.min(300, Number(timeoutSeconds) || 60));
        deadlineMs = Date.now() + (safeTimeout + 20) * 1000;
        pollTimer = setInterval(pollOnce, POLL_INTERVAL_MS);
    }

    const observer = new MutationObserver(() => {
        const overlay = document.querySelector('.overlay');
        if (!overlay) {
            stopPolling();
            return;
        }
        if (overlay.classList.contains('overlay-qr') || overlay.classList.contains('overlay-both')) {
            const jobId = overlay.dataset.paymentJobId || '';
            const timeoutSeconds = overlay.dataset.paymentTimeout || config.payments.timeout || 60;
            startPolling(jobId, timeoutSeconds);
        } else if (pollTimer !== null) {
            stopPolling();
        }
    });

    observer.observe(document.body, {
        childList: true,
        subtree: true,
        attributes: true,
        attributeFilter: ['class', 'data-payment-job-id']
    });
})();
