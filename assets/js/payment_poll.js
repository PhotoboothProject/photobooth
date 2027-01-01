/* globals photoboothTools remoteBuzzerClient */
(function () {
    const POLL_INTERVAL_MS = 2000;
    const MAX_CONSECUTIVE_ERRORS = 5;

    let pollTimer = null;
    let activeJobId = null;
    let activeXhr = null;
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

    function applyStatusColors(element, isError) {
        element.style.color = isError ? '#ff8a95' : '#75e0a7';
        element.style.background = 'rgba(18, 18, 18, 0.92)';
    }

    function showTerminalState(message, isError) {
        stopPolling();
        const currentOverlay = document.querySelector('.overlay');
        const restoreFocus = currentOverlay && currentOverlay._paymentRestoreFocus;
        const onDone =
            currentOverlay && typeof currentOverlay._paymentOnDone === 'function'
                ? currentOverlay._paymentOnDone
                : null;
        if (currentOverlay && typeof currentOverlay._paymentCleanupListeners === 'function') {
            currentOverlay._paymentCleanupListeners();
        }

        if (typeof photoboothTools !== 'undefined') {
            if (isError) {
                photoboothTools.overlay.showError('');
            } else {
                photoboothTools.overlay.showSuccess('');
            }
            const el = photoboothTools.overlay.element;
            if (el) {
                el.classList.remove('overlay-qr', 'overlay-both', 'overlay--interactive');
                el.removeAttribute('aria-modal');
                el.removeAttribute('aria-label');
                delete el.dataset.paymentJobId;
                delete el.dataset.paymentTimeout;
                el.setAttribute('role', 'status');
                el.setAttribute('aria-live', 'polite');
                applyStatusColors(el, isError);
                el.textContent = message;
            }
            photoboothTools.isPrinting = false;
            setTimeout(() => {
                photoboothTools.overlay.close();
                if (onDone) {
                    onDone();
                } else if (typeof remoteBuzzerClient !== 'undefined') {
                    remoteBuzzerClient.inProgress(false);
                }
                if (restoreFocus && restoreFocus.isConnected && typeof restoreFocus.focus === 'function') {
                    restoreFocus.focus();
                }
            }, 1500);
            return;
        }
        if (currentOverlay) {
            currentOverlay.classList.remove('overlay-qr', 'overlay-both', 'overlay--interactive');
            currentOverlay.removeAttribute('aria-modal');
            currentOverlay.removeAttribute('aria-label');
            delete currentOverlay.dataset.paymentJobId;
            delete currentOverlay.dataset.paymentTimeout;
            currentOverlay.setAttribute('role', 'status');
            currentOverlay.setAttribute('aria-live', 'polite');
            applyStatusColors(currentOverlay, isError);
            currentOverlay.textContent = message;
            setTimeout(() => {
                currentOverlay.remove();
                if (onDone) {
                    onDone();
                }
                if (restoreFocus && restoreFocus.isConnected && typeof restoreFocus.focus === 'function') {
                    restoreFocus.focus();
                }
            }, 1500);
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
        if (activeXhr && typeof activeXhr.abort === 'function') {
            const xhrToAbort = activeXhr;
            activeXhr = null;
            xhrToAbort.abort();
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

        const requestJobId = activeJobId;
        const payload =
            typeof photoboothTools !== 'undefined' && typeof photoboothTools.addCsrfToPayload === 'function'
                ? photoboothTools.addCsrfToPayload({ job_id: requestJobId })
                : { job_id: requestJobId };

        inFlight = true;
        activeXhr = $.ajax({
            url: getStatusUrl(),
            method: 'GET',
            dataType: 'json',
            data: payload,
            success: function (data) {
                if (activeJobId !== requestJobId) {
                    return;
                }
                activeXhr = null;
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
            error: function (_xhr, textStatus) {
                if (textStatus === 'abort' || activeJobId !== requestJobId) {
                    return;
                }
                activeXhr = null;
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
