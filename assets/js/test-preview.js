/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals photoboothTools photoboothPreview csrf */
const photoboothPreviewTest = (function () {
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
        PreviewStyle = {
            FILL: 'fill',
            CONTAIN: 'contain',
            COVER: 'cover',
            NONE: 'none',
            SCALE_DOWN: 'scale-down'
        };

    const api = {},
        previewNone = $('#preview--none'),
        previewIpcam = $('#preview--ipcam'),
        previewVideo = $('#preview--video'),
        previewFramePicture = $('#previewframe--picture'),
        previewFrameCollage = $('#previewframe--collage'),
        buttonStartPreview = $('[data-command="startPreview"]'),
        buttonStopPreview = $('[data-command="stopPreview"]'),
        buttonShowFramePicture = $('[data-command="showPictureFrame"]'),
        buttonShowFrameCollage = $('[data-command="showCollageFrame"]'),
        buttonHideFrame = $('[data-command="hideFrame"]');

    let pid;
    let previewRunning = false;

    api.startPreview = function () {
        photoboothTools.console.log('Starting preview...');
        previewRunning = true;
        buttonStartPreview.hide();
        buttonStopPreview.show();
        previewNone.hide();
        if (config.commands.preview) {
            photoboothTools.console.logDev('Running preview cmd (TEST).');
            api.runCmd('start');
        }
        photoboothPreview.startVideo(CameraDisplayMode.TEST);

        if (config.preview.mode === PreviewMode.DEVICE.valueOf()) {
            setTimeout(() => {
                if (!photoboothPreview.stream) {
                    previewRunning = false;
                    buttonStopPreview.hide();
                    buttonStartPreview.show();
                }
            }, 4000);
        }
    };

    api.stopPreview = function (keepalive = false) {
        if (keepalive && !previewRunning) {
            return;
        }
        photoboothTools.console.log('Stopping preview...');
        previewRunning = false;
        buttonStopPreview.hide();
        previewFrameCollage.hide();
        previewFramePicture.hide();
        previewNone.show();
        photoboothPreview.stopVideo();
        if (!keepalive && typeof window.stop === 'function') {
            window.stop();
        }
        const shouldStopPreload =
            config.preview.mode === PreviewMode.URL.valueOf() && Number(config.preview.go2rtc_preload_timeout) > 0;
        if (config.commands.preview_kill || shouldStopPreload) {
            if (keepalive) {
                const body = new URLSearchParams();
                body.set('play', 'stop');
                if (pid !== undefined) {
                    body.set('pid', String(pid));
                }
                if (typeof csrf !== 'undefined') {
                    body.set(csrf.key, csrf.token);
                }
                fetch('../api/previewCamera.php', {
                    method: 'POST',
                    body,
                    keepalive: true
                }).catch(() => {
                    photoboothTools.console.log('Failed to stop webcam on page exit!');
                });
            } else {
                api.runCmd('stop');
            }
        }

        if (!keepalive) {
            buttonStartPreview.show();
        }
    };

    api.init = function () {
        previewNone.show();
        previewVideo.hide();
        previewIpcam.hide();
        previewFramePicture.hide();
        previewFrameCollage.hide();
        buttonStopPreview.hide();
        buttonHideFrame.hide();

        if (config.preview.mode !== PreviewMode.NONE.valueOf()) {
            api.startPreview();
        }
    };

    api.runCmd = function (mode) {
        const dataVideo = {
            play: mode,
            pid: pid
        };

        photoboothTools
            .ajaxWithCsrf({
                url: '../api/previewCamera.php',
                method: 'POST',
                dataType: 'json',
                data: dataVideo
            })
            .done(function (result) {
                photoboothTools.console.log(dataVideo.play + ' webcam successfully.');
                pid = result.pid;
            })
            // eslint-disable-next-line no-unused-vars
            .fail(function (xhr, status, result) {
                photoboothTools.console.log('Failed to ' + dataVideo.play + ' webcam!');
            });
    };

    buttonStartPreview.on('click', (event) => {
        event.preventDefault();
        api.startPreview();
    });

    buttonStopPreview.on('click', (event) => {
        event.preventDefault();
        api.stopPreview(false);
    });

    window.addEventListener('pagehide', () => {
        api.stopPreview(true);
    });

    buttonShowFramePicture.on('click', (event) => {
        event.preventDefault();
        photoboothTools.console.log('Showing picture frame over the preview...');
        previewFramePicture.show();
        previewFrameCollage.hide();
        buttonShowFramePicture.hide();
        buttonShowFrameCollage.hide();
        buttonHideFrame.show();
    });

    buttonShowFrameCollage.on('click', (event) => {
        event.preventDefault();
        photoboothTools.console.log('Showing collage frame over the preview...');
        previewFrameCollage.show();
        previewFramePicture.hide();
        buttonShowFramePicture.hide();
        buttonShowFrameCollage.hide();
        buttonHideFrame.show();
    });

    buttonHideFrame.on('click', (event) => {
        event.preventDefault();
        photoboothTools.console.log('Hiding frames...');
        previewFrameCollage.hide();
        previewFramePicture.hide();
        buttonShowFramePicture.show();
        buttonShowFrameCollage.show();
        buttonHideFrame.hide();
    });

    previewVideo.on('loadedmetadata', (event) => {
        const videoEl = event.target;
        let newWidth = videoEl.offsetWidth;
        let newHeight = videoEl.offsetHeight;
        if (config.preview.style === PreviewStyle.SCALE_DOWN.valueOf()) {
            newWidth = videoEl.videoWidth;
            newHeight = videoEl.videoHeight;
        }
        if (newWidth !== 0 && newHeight !== 0) {
            previewFramePicture.css('width', newWidth);
            previewFramePicture.css('height', newHeight);
            previewFrameCollage.css('width', newWidth);
            previewFrameCollage.css('height', newHeight);
        }
    });

    return api;
})();

$(function () {
    photoboothPreviewTest.init();
});
