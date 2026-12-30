/* eslint n/no-unsupported-features/node-builtins: "off" */

/* globals photoBooth photoboothTools */

function getPreviewUrlWithCacheBusting() {
    const url = getBasePreviewUrl();
    const timestamp = new Date().getTime();

    if (url.includes('?')) {
        return `${url}&t=${timestamp}`;
    }

    return `${url}?t=${timestamp}`;
}

function getBasePreviewUrl() {
    if (!config.preview || !config.preview.url) {
        return '';
    }

    const raw = config.preview.url;
    //remove url("") if present
    const match = raw.match(/^url\((['"]?)(.+?)\1\)$/);

    return match ? match[2] : raw;
}

const photoboothPreview = (function () {
    // vars
    const CameraDisplayMode = {
            INIT: 1,
            BACKGROUND: 2,
            COUNTDOWN: 3,
            TEST: 4
        },
        PreviewMode = {
            NONE: 'none',
            DEVICE: 'device_cam',
            URL: 'url'
        },
        api = {};

    let pid,
        video,
        loader,
        url,
        pictureFrame,
        collageFrame,
        urlPreviewTimeout = null,
        urlProbeController = null,
        streamAbortController = null,
        activeObjectUrl = null,
        pendingRevokeUrls = [],
        urlPreviewToken = 0,
        retryGetMedia = 3;

    function revokePendingUrls() {
        while (pendingRevokeUrls.length > 0) {
            URL.revokeObjectURL(pendingRevokeUrls.pop());
        }
    }

    function clearPendingUrlPreview() {
        urlPreviewToken += 1;
        if (urlPreviewTimeout !== null) {
            clearTimeout(urlPreviewTimeout);
            urlPreviewTimeout = null;
        }
        if (urlProbeController !== null) {
            urlProbeController.abort();
            urlProbeController = null;
        }
        if (streamAbortController !== null) {
            streamAbortController.abort();
            streamAbortController = null;
        }
    }

    function stopUrlStream() {
        if (streamAbortController !== null) {
            streamAbortController.abort();
            streamAbortController = null;
        }
        revokePendingUrls();
        if (activeObjectUrl !== null) {
            URL.revokeObjectURL(activeObjectUrl);
            activeObjectUrl = null;
        }
        if (!url || !url.length) {
            return;
        }
        url.find('img.preview--ipcam-stream').each(function () {
            this.onload = null;
            this.onerror = null;
            this.removeAttribute('src');
            this.remove();
        });
        url.css('background-image', 'none');
    }

    function findBytes(haystack, needle, from = 0) {
        outer: for (let i = from; i <= haystack.length - needle.length; i++) {
            for (let j = 0; j < needle.length; j++) {
                if (haystack[i + j] !== needle[j]) {
                    continue outer;
                }
            }
            return i;
        }
        return -1;
    }

    function appendBytes(a, b) {
        if (a.length === 0) {
            return b;
        }
        const out = new Uint8Array(a.length + b.length);
        out.set(a, 0);
        out.set(b, a.length);
        return out;
    }

    function isMjpegStreamUrl(streamUrl) {
        try {
            const parsed = new URL(streamUrl, window.location.href);
            return parsed.pathname.includes('/api/stream.mjpeg');
        } catch {
            return false;
        }
    }

    function renderJpegFrame(img, frameBytes) {
        const nextUrl = URL.createObjectURL(new Blob([frameBytes], { type: 'image/jpeg' }));
        if (activeObjectUrl !== null) {
            pendingRevokeUrls.push(activeObjectUrl);
        }
        activeObjectUrl = nextUrl;
        img.onload = function () {
            revokePendingUrls();
        };
        img.onerror = function () {
            revokePendingUrls();
        };
        img.src = nextUrl;
    }

    function startFetchMjpegStream(img, streamUrl, token) {
        const controller = new AbortController();
        streamAbortController = controller;
        const headerSep = new Uint8Array([13, 10, 13, 10]); // \r\n\r\n
        const decoder = new TextDecoder('ascii');
        const maxBufferBytes = 8 * 1024 * 1024;

        fetch(streamUrl, { method: 'GET', cache: 'no-store', signal: controller.signal })
            .then(async (response) => {
                if (!response.ok || !response.body || token !== urlPreviewToken) {
                    if (token === urlPreviewToken && !controller.signal.aborted) {
                        img.src = streamUrl;
                    }
                    return;
                }

                const reader = response.body.getReader();
                let buffer = new Uint8Array(0);
                try {
                    while (token === urlPreviewToken && !controller.signal.aborted) {
                        const { value, done } = await reader.read();
                        if (done || token !== urlPreviewToken || controller.signal.aborted) {
                            break;
                        }
                        buffer = appendBytes(buffer, value);
                        if (buffer.length > maxBufferBytes) {
                            buffer = new Uint8Array(0);
                            continue;
                        }

                        let latestFrame = null;
                        for (;;) {
                            const hdrEnd = findBytes(buffer, headerSep);
                            if (hdrEnd < 0) {
                                break;
                            }
                            const headerText = decoder.decode(buffer.subarray(0, hdrEnd));
                            const match = headerText.match(/content-length:\s*(\d+)/i);
                            if (!match) {
                                // Skip malformed part header and keep scanning for the next one.
                                buffer = buffer.subarray(hdrEnd + 4);
                                continue;
                            }
                            const frameLen = Number(match[1]);
                            const bodyStart = hdrEnd + 4;
                            if (frameLen <= 0 || frameLen > maxBufferBytes) {
                                buffer = buffer.subarray(bodyStart);
                                continue;
                            }
                            if (buffer.length < bodyStart + frameLen) {
                                break;
                            }
                            latestFrame = buffer.slice(bodyStart, bodyStart + frameLen);
                            buffer = buffer.subarray(bodyStart + frameLen);
                        }

                        if (latestFrame !== null && token === urlPreviewToken && !controller.signal.aborted) {
                            renderJpegFrame(img, latestFrame);
                        }
                    }
                } finally {
                    reader.cancel().catch(() => undefined);
                }
            })
            .catch((error) => {
                if (token !== urlPreviewToken || controller.signal.aborted || (error && error.name === 'AbortError')) {
                    return;
                }
                photoboothTools.console.logDev('Preview: fetch MJPEG fallback to img.src: ', error);
                img.src = streamUrl;
            })
            .finally(() => {
                if (streamAbortController === controller) {
                    streamAbortController = null;
                }
            });
    }

    function showUrlStream(streamUrl, token = urlPreviewToken) {
        if (!url || !url.length) {
            return;
        }
        stopUrlStream();
        const img = document.createElement('img');
        img.className = 'preview--ipcam-stream';
        img.alt = '';
        url.append(img);
        url.show();
        url.addClass('streaming');

        if (
            isMjpegStreamUrl(streamUrl) &&
            typeof fetch === 'function' &&
            typeof AbortController === 'function' &&
            typeof TextDecoder === 'function' &&
            typeof URL.createObjectURL === 'function'
        ) {
            startFetchMjpegStream(img, streamUrl, token);
        } else {
            img.src = streamUrl;
        }
    }

    function getGo2rtcProbeUrl(streamUrl) {
        try {
            const parsed = new URL(streamUrl, window.location.href);
            if (parsed.pathname.includes('/api/stream.') || parsed.pathname.includes('/api/frame.')) {
                return parsed.origin + '/api';
            }
        } catch {
            return null;
        }
        return null;
    }

    function startUrlPreview(maxRetry = 3, retry = 0, token = null) {
        if (token === null) {
            clearPendingUrlPreview();
            token = urlPreviewToken;
        }
        const delay = retry === 0 ? config.preview.url_delay : 500;
        const streamUrl = getPreviewUrlWithCacheBusting();
        const probeUrl = getGo2rtcProbeUrl(streamUrl);

        urlPreviewTimeout = setTimeout(function () {
            urlPreviewTimeout = null;
            if (token !== urlPreviewToken) {
                return;
            }
            if (!probeUrl || typeof fetch !== 'function' || typeof AbortController !== 'function') {
                showUrlStream(streamUrl, token);
                return;
            }

            const controller = new AbortController();
            urlProbeController = controller;
            fetch(probeUrl, { method: 'GET', mode: 'no-cors', cache: 'no-store', signal: controller.signal })
                .then(function () {
                    controller.abort();
                    if (urlProbeController === controller) {
                        urlProbeController = null;
                    }
                    if (token !== urlPreviewToken) {
                        return;
                    }
                    showUrlStream(streamUrl, token);
                })
                .catch(function (error) {
                    if (urlProbeController === controller) {
                        urlProbeController = null;
                    }
                    if (token !== urlPreviewToken || (error && error.name === 'AbortError')) {
                        return;
                    }
                    if (retry < maxRetry) {
                        photoboothTools.console.logDev(
                            'Preview: go2rtc API not ready yet, retrying (' + (retry + 1) + ' / ' + maxRetry + ').'
                        );
                        startUrlPreview(maxRetry, retry + 1, token);
                    } else {
                        photoboothTools.console.log('ERROR: Preview: go2rtc API unavailable after retries: ', error);
                        showUrlStream(streamUrl, token);
                    }
                });
        }, delay);
    }

    api.changeVideoMode = function (mode) {
        photoboothTools.console.logDev('Preview: Changing video mode: ' + mode);
        if (mode !== CameraDisplayMode.BACKGROUND) {
            loader.css('--stage-background', 'transparent');
        }
        video.show();
    };

    api.initializeMedia = function (
        cb = () => {
            return;
        },
        retry = 0
    ) {
        photoboothTools.console.logDev('Preview: Trying to initialize media...');
        if (
            !navigator.mediaDevices ||
            config.preview.mode === PreviewMode.NONE.valueOf() ||
            config.preview.mode === PreviewMode.URL.valueOf()
        ) {
            photoboothTools.console.logDev('Preview: No preview from device cam or no webcam available!');

            return;
        }
        const getMedia =
            navigator.mediaDevices.getUserMedia ||
            navigator.mediaDevices.webkitGetUserMedia ||
            navigator.mediaDevices.mozGetUserMedia ||
            false;

        if (!getMedia) {
            photoboothTools.console.logDev('Preview: Could not get media!');

            return;
        }

        const videoWidthDefault = config.preview.videoWidth;
        const videoHeightDefault = config.preview.videoHeight;
        let videoWidth = videoWidthDefault;
        let videoHeight = videoHeightDefault;

        // Support diffrent preview video sizes for collage mode
        if (photoBooth.photoStyle === 'collage') {
            if (config.preview.videoWidth_collage > 0) {
                videoWidth = config.preview.videoWidth_collage;
            }
            if (config.preview.videoHeight_collage > 0) {
                videoHeight = config.preview.videoHeight_collage;
            }
        }

        const webcamConstraints = {
            audio: false,
            video: {
                width: videoWidth,
                height: videoHeight,
                facingMode: config.preview.camera_mode
            }
        };

        getMedia
            .call(navigator.mediaDevices, webcamConstraints)
            .then(function (stream) {
                photoboothTools.console.logDev('Preview: getMedia done!');
                api.stream = stream;
                video.get(0).srcObject = stream;
                cb();
            })
            .catch(function (error) {
                photoboothTools.console.log('ERROR: Preview: Could not get user media: ', error);
                if (retry < retryGetMedia) {
                    photoboothTools.console.logDev(
                        'Preview: Retrying to get user media. Retry ' + retry + ' / ' + retryGetMedia
                    );
                    retry += 1;
                    setTimeout(function () {
                        api.initializeMedia(cb, retry);
                    }, 1000);
                } else {
                    photoboothTools.console.logDev(
                        'ERROR: Preview: Unable to get user media. Failed retries: ' + retry
                    );
                }
            });
    };

    api.getAndDisplayMedia = function (mode) {
        if (api.stream && api.stream.active) {
            api.changeVideoMode(mode);
        } else {
            api.initializeMedia(() => {
                api.changeVideoMode(mode);
            });
        }
    };

    api.runCmd = function (mode) {
        const dataVideo = {
            play: mode,
            pid: pid
        };

        photoboothTools
            .ajaxWithCsrf({
                url: 'api/previewCamera.php',
                method: 'POST',
                data: dataVideo
            })
            .done(function (result) {
                photoboothTools.console.log('Preview: ' + dataVideo.play + ' webcam successfully.');
                pid = result.pid;
            })
            // eslint-disable-next-line no-unused-vars
            .fail(function (xhr, status, result) {
                if (photoboothTools.isCsrfErrorResponse(xhr)) {
                    photoboothTools.handleCsrfMismatch('api/previewCamera.php');
                    return;
                }
                photoboothTools.console.log('ERROR: Preview: Failed to ' + dataVideo.play + ' webcam!');
            });
    };

    api.startVideo = function (mode, retry = 0, maxGetMediaRetry = 3) {
        retryGetMedia = maxGetMediaRetry;
        photoboothTools.console.log('Preview: startVideo mode: ' + mode);
        if (config.preview.mode !== PreviewMode.URL.valueOf()) {
            if (!navigator.mediaDevices || config.preview.mode === PreviewMode.NONE.valueOf()) {
                return;
            }
        }

        switch (mode) {
            case CameraDisplayMode.INIT:
                photoboothTools.console.logDev('Preview: Running preview cmd (INIT).');
                api.runCmd('start');
                break;
            case CameraDisplayMode.BACKGROUND:
                if (
                    config.preview.mode === PreviewMode.DEVICE.valueOf() &&
                    config.commands.preview &&
                    !config.preview.bsm
                ) {
                    photoboothTools.console.logDev('Preview: Running preview cmd (BACKGROUND).');
                    api.runCmd('start');
                }
                api.getAndDisplayMedia(CameraDisplayMode.BACKGROUND);
                break;
            case CameraDisplayMode.COUNTDOWN:
                if (config.commands.preview) {
                    if (
                        config.preview.bsm ||
                        (!config.preview.bsm && retry > 0) ||
                        (typeof photoBooth !== 'undefined' && photoBooth.nextCollageNumber > 0)
                    ) {
                        photoboothTools.console.logDev('Preview: Running preview cmd (COUNTDOWN).');
                        api.runCmd('start');
                    }
                }
                if (config.preview.mode === PreviewMode.DEVICE.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview at countdown from device cam.');
                    api.getAndDisplayMedia(CameraDisplayMode.COUNTDOWN);
                } else if (config.preview.mode === PreviewMode.URL.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview at countdown from URL.');
                    startUrlPreview(Math.max(maxGetMediaRetry, 3));
                }
                break;
            case CameraDisplayMode.TEST:
                if (config.preview.mode === PreviewMode.DEVICE.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview from device cam.');
                    api.getAndDisplayMedia(CameraDisplayMode.TEST);
                } else if (config.preview.mode === PreviewMode.URL.valueOf()) {
                    photoboothTools.console.logDev('Preview: Preview from URL.');
                    startUrlPreview(3);
                }
                break;
            default:
                photoboothTools.console.log('ERROR: Preview: Call for unexpected video mode: ' + mode);
                break;
        }
    };

    api.stopPreview = function () {
        if (config.commands.preview_kill) {
            api.runCmd('stop');
        }
        if (config.preview.mode === PreviewMode.DEVICE.valueOf() || config.preview.mode === PreviewMode.URL.valueOf()) {
            api.stopVideo();
        }
    };

    api.stopVideo = function () {
        clearPendingUrlPreview();
        loader.css('--stage-background', 'var(--background-countdown-color)');
        if (api.stream) {
            const tracks = api.stream.getTracks();
            tracks.forEach((track) => track.stop());
            api.stream = null;
        }
        url.removeClass('streaming');
        url.hide();
        stopUrlStream();
        video.hide();
        pictureFrame.hide();
        collageFrame.hide();
    };

    api.setElements = () => {
        video = $('#preview--video');
        loader = $('.stage[data-stage="loader"]');
        url = $('#preview--ipcam');
        pictureFrame = $('#previewframe--picture');
        collageFrame = $('#previewframe--collage');
    };

    api.init = function () {
        api.setElements();
    };

    return api;
})();

$(function () {
    photoboothPreview.init();
    photoboothTools.console.log('Preview: Preview functions available.');
});
