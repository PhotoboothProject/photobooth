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
        urlPreviewToken = 0,
        urlReadyPromise = null,
        urlReadyResolve = null,
        urlReadyTimer = null,
        urlReadyPoll = null,
        retryGetMedia = 3;

    function resolveUrlPreviewReady() {
        if (urlReadyTimer !== null) {
            clearTimeout(urlReadyTimer);
            urlReadyTimer = null;
        }
        if (urlReadyPoll !== null) {
            clearInterval(urlReadyPoll);
            urlReadyPoll = null;
        }
        if (urlReadyResolve !== null) {
            const done = urlReadyResolve;
            urlReadyResolve = null;
            urlReadyPromise = null;
            done();
        } else {
            urlReadyPromise = null;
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
        resolveUrlPreviewReady();
    }

    function stopUrlStream(keepFrame = false) {
        if (urlReadyPoll !== null) {
            clearInterval(urlReadyPoll);
            urlReadyPoll = null;
        }
        if (!url || !url.length) {
            return false;
        }
        let keptFrame = false;
        if (keepFrame) {
            const img = url.find('img.preview--ipcam-stream').get(0);
            if (img && img.naturalWidth > 0 && img.naturalHeight > 0) {
                try {
                    const canvas = document.createElement('canvas');
                    canvas.className = 'preview--ipcam-freeze';
                    canvas.width = img.naturalWidth;
                    canvas.height = img.naturalHeight;
                    canvas.style.cssText = 'display:block;width:100%;height:100%;object-fit:inherit;';
                    const ctx = canvas.getContext('2d');
                    if (ctx) {
                        ctx.drawImage(img, 0, 0);
                        url.find('canvas.preview--ipcam-freeze').remove();
                        url.append(canvas);
                        keptFrame = true;
                    }
                } catch {
                    keptFrame = false;
                }
            }
        }
        if (!keptFrame) {
            url.find('canvas.preview--ipcam-freeze').remove();
        }
        url.find('img.preview--ipcam-stream').each(function () {
            this.removeAttribute('src');
            this.remove();
        });
        if (!keptFrame) {
            url.css('background-image', 'none');
        }
        return keptFrame;
    }

    function showUrlStream(streamUrl, token = urlPreviewToken) {
        if (!url || !url.length) {
            if (token === urlPreviewToken) {
                resolveUrlPreviewReady();
            }
            return;
        }
        stopUrlStream();
        const img = document.createElement('img');
        img.className = 'preview--ipcam-stream';
        img.alt = '';
        if (token === urlPreviewToken && urlReadyResolve !== null) {
            const onReady = function () {
                if (token === urlPreviewToken) {
                    resolveUrlPreviewReady();
                }
            };
            img.addEventListener('load', onReady, { once: true });
            img.addEventListener('error', onReady, { once: true });
            urlReadyPoll = setInterval(function () {
                if (token !== urlPreviewToken || img.naturalWidth > 0) {
                    onReady();
                }
            }, 50);
        }
        img.src = streamUrl;
        url.append(img);
        url.show();
        url.addClass('streaming');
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

    function startUrlPreview(maxRetry = 3, retry = 0, token = null, trackReady = false) {
        if (token === null) {
            clearPendingUrlPreview();
            token = urlPreviewToken;
            if (trackReady) {
                urlReadyPromise = new Promise((resolve) => {
                    urlReadyResolve = resolve;
                });
            }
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
                        startUrlPreview(maxRetry, retry + 1, token, trackReady);
                    } else {
                        photoboothTools.console.log('ERROR: Preview: go2rtc API unavailable after retries: ', error);
                        showUrlStream(streamUrl, token);
                    }
                });
        }, delay);
    }

    api.waitForUrlPreview = function (timeoutMs = 3000) {
        if (urlReadyPromise === null) {
            return Promise.resolve();
        }
        if (urlReadyTimer !== null) {
            clearTimeout(urlReadyTimer);
        }
        const delayMs = Math.max(parseInt(config.preview.url_delay, 10) || 0, 0);
        urlReadyTimer = setTimeout(resolveUrlPreviewReady, delayMs + timeoutMs);
        return urlReadyPromise;
    };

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

    api.startVideo = function (mode, retry = 0, maxGetMediaRetry = 3, trackUrlReady = false) {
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
                    startUrlPreview(Math.max(maxGetMediaRetry, 3), 0, null, trackUrlReady);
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

    api.stopPreview = function (keepFrame = false) {
        if (config.preview.mode === PreviewMode.DEVICE.valueOf() || config.preview.mode === PreviewMode.URL.valueOf()) {
            api.stopVideo(keepFrame);
        }
        if (config.commands.preview_kill) {
            api.runCmd('stop');
        }
    };

    api.stopVideo = function (keepFrame = false) {
        clearPendingUrlPreview();
        if (api.stream) {
            const tracks = api.stream.getTracks();
            tracks.forEach((track) => track.stop());
            api.stream = null;
        }
        const keptFrame = stopUrlStream(keepFrame);
        if (!keptFrame) {
            loader.css('--stage-background', 'var(--background-countdown-color)');
            url.removeClass('streaming');
            url.hide();
            pictureFrame.hide();
            collageFrame.hide();
        }
        video.hide();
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
