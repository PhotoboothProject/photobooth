/* exported rotaryController initRemoteBuzzerFromDOM remoteBuzzerClient */
/* global photoBooth photoboothTools io */

let remoteBuzzerClient;
let rotaryController;
let buttonController;

// eslint-disable-next-line no-unused-vars
function initRemoteBuzzerFromDOM() {
    photoboothTools.console.logDev(
        config.remotebuzzer.usebuttons || config.remotebuzzer.userotary
            ? 'Remote buzzer server is enabled.'
            : 'Remote buzzer server is disabled.'
    );

    /*
     ** Communication with Remote Buzzer Server
     */

    remoteBuzzerClient = (function () {
        photoboothTools.console.log('remoteBuzzerClient init');

        let ioClient;
        let serverReachable = false;
        const api = {};

        api.enabled = function () {
            return config.remotebuzzer.usebuttons || config.remotebuzzer.userotary;
        };

        api.connected = function () {
            return serverReachable && !!ioClient;
        };

        api.init = function () {
            if (!this.enabled()) {
                return;
            }

            if (config.remotebuzzer.serverip) {
                const baseUrl =
                    window.location.protocol + '//' + config.remotebuzzer.serverip + ':' + config.remotebuzzer.port;
                photoboothTools.console.logDev('Remote buzzer connecting to ' + baseUrl);

                ioClient = io(baseUrl, {
                    reconnection: true,
                    reconnectionAttempts: Infinity,
                    reconnectionDelay: 5 * 1000,
                    timeout: 3000
                });

                ioClient.on('photobooth-socket', function (data) {
                    switch (data) {
                        case 'start-picture':
                            buttonController.takePicture();
                            break;

                        case 'start-collage':
                            buttonController.takeCollage();
                            break;

                        case 'start-custom':
                            buttonController.takeCustom();
                            break;

                        case 'start-video':
                            buttonController.takeVideo();
                            break;

                        case 'collage-next':
                            // Need to handle collage process in button handler
                            if (buttonController.waitingToProcessCollage) {
                                buttonController.processCollage();
                            } else {
                                buttonController.takeCollageNext();
                            }
                            break;

                        case 'print':
                            buttonController.print();
                            break;

                        case 'rotary-cw':
                            rotaryController.focusNext();
                            break;

                        case 'rotary-ccw':
                            rotaryController.focusPrev();
                            break;

                        case 'rotary-btn-press':
                            rotaryController.click();
                            break;

                        case 'start-move2usb':
                            buttonController.move2usb();
                            break;

                        default:
                            break;
                    }
                });

                ioClient.on('connect_error', function () {
                    serverReachable = false;
                    photoboothTools.console.log(
                        'ERROR: Remote buzzer client unable to connect to Remote buzzer Server - retrying at ' +
                            baseUrl +
                            '. Please ensure Remote buzzer server is running on ' +
                            config.remotebuzzer.serverip +
                            '. Set Photobooth loglevel to 1 (or above) to create log file for debugging.'
                    );
                });

                ioClient.on('disconnect', function () {
                    serverReachable = false;
                    photoboothTools.console.log('Remote buzzer client disconnected from ' + baseUrl + '.');
                });

                ioClient.on('connect', function () {
                    serverReachable = true;
                    photoboothTools.console.logDev(
                        'Remote buzzer client successfully connected to Remote buzzer Server.'
                    );
                });

                buttonController.init();
                rotaryController.init();

                rotaryController.focusSet('.stage[data-stage="start"]');
            } else {
                photoboothTools.console.log(
                    'ERROR: Remote buzzer client unable to connect - Remote buzzer Server IP not defined in photobooth config!'
                );
            }
        };

        api.inProgress = function (flag) {
            if (this.enabled()) {
                if (flag) {
                    this.emitToServer('in-progress', flag);
                } else {
                    this.emitToServer('completed');
                }
            }
        };

        api.collageWaitForNext = function () {
            if (this.enabled()) {
                this.emitToServer('collage-wait-for-next');
            }
        };

        api.collageWaitForProcessing = function () {
            buttonController.waitingToProcessCollage = true;

            if (this.enabled()) {
                this.emitToServer('collage-wait-for-next');
            }
        };

        api.startPicture = function () {
            if (this.enabled()) {
                this.emitToServer('start-picture');
            }
        };

        api.startCollage = function () {
            if (this.enabled()) {
                this.emitToServer('start-collage');
            }
        };

        api.startCustom = function () {
            if (this.enabled()) {
                this.emitToServer('start-custom');
            }
        };

        api.startVideo = function () {
            if (this.enabled()) {
                this.emitToServer('start-video');
            }
        };

        api.startMove2usb = function () {
            if (this.enabled()) {
                this.emitToServer('start-move2usb');
            }
        };

        api.emitToServer = function (cmd, photoboothAction) {
            if (!this.connected()) {
                photoboothTools.console.logDev('Skip emitting remote buzzer command; server not connected.');
                return;
            }

            switch (cmd) {
                case 'start-picture':
                    ioClient.emit('photobooth-socket', 'start-picture');
                    break;
                case 'start-collage':
                    ioClient.emit('photobooth-socket', 'start-collage');
                    break;
                case 'start-custom':
                    ioClient.emit('photobooth-socket', 'start-custom');
                    break;
                case 'start-video':
                    ioClient.emit('photobooth-socket', 'start-video');
                    break;
                case 'in-progress':
                    ioClient.emit('photobooth-socket', 'in-progress');
                    if (photoboothAction != 'in-progress') {
                        ioClient.emit('photobooth-socket', photoboothAction);
                    }
                    break;
                case 'completed':
                    ioClient.emit('photobooth-socket', 'completed');
                    break;
                case 'collage-wait-for-next':
                    ioClient.emit('photobooth-socket', 'collage-wait-for-next');
                    break;
                case 'start-move2usb':
                    ioClient.emit('photobooth-socket', 'start-move2usb');
                    break;
                default:
                    break;
            }
        };

        return api;
    })();

    /*
     ** Controls PB with hardware BUTTONS
     */
    buttonController = (function () {
        // vars
        const api = {};
        api.waitingToProcessCollage = false;
        api.needsReload = false;
        api.chromaCapture = typeof onCaptureChromaView !== 'undefined';

        api.init = function () {
            // nothing to init
        };

        api.enabled = function () {
            return config.remotebuzzer.usebuttons && typeof onStandaloneGalleryView === 'undefined';
        };

        api.takePicture = function () {
            if (this.enabled() && config.picture.enabled) {
                if (this.chromaCapture) {
                    if (!this.needsReload) {
                        this.needsReload = true;
                        photoBooth.thrill('chroma');
                    }
                } else {
                    photoBooth.thrill('photo');
                }
            }
        };

        api.takeCustom = function () {
            if (this.enabled() && !this.chromaCapture && config.custom.enabled) {
                photoBooth.thrill('custom');
            }
        };

        api.takeVideo = function () {
            if (this.enabled() && !this.chromaCapture && config.video.enabled) {
                photoBooth.thrill('video');
            }
        };

        api.takeCollage = function () {
            if (this.enabled() && !this.chromaCapture && config.collage.enabled) {
                this.waitingToProcessCollage = false;
                photoBooth.thrill('collage');
            }
        };

        api.takeCollageNext = function () {
            $('#btnCollageNext').trigger('click');
        };

        api.processCollage = function () {
            this.waitingToProcessCollage = false;
            $('#btnCollageProcess').trigger('click');
        };

        api.print = function () {
            if ($('.stage[data-stage="result"]').is(':visible')) {
                if (this.chromaCapture) {
                    $('[data-command="print-btn"]').trigger('click');
                    $('[data-command="print-btn"]').trigger('blur');
                } else {
                    $('[data-command="printbtn"]').trigger('click');
                    $('[data-command="printbtn"]').trigger('blur');
                }
            } else if ($('.pswp__button--print').is(':visible')) {
                $('.pswp__button--print').trigger('click');
            } else {
                remoteBuzzerClient.emitToServer('completed');
            }
        };

        api.move2usb = function () {
            if (this.enabled() && !this.chromaCapture) {
                photoBooth.thrill('move2usb');
            }
        };

        return api;
    })();

    /*
     ** Controls PB with ROTARY encoder
     */

    rotaryController = (function () {
        // vars
        const api = {};

        // API functions
        api.enabled = function () {
            return (
                config.remotebuzzer.userotary &&
                (typeof onStandaloneGalleryView === 'undefined' ? true : config.remotebuzzer.enable_standalonegallery)
            );
        };

        api.init = function () {
            if (config.dev.loglevel > 0 && typeof onStandaloneGalleryView !== 'undefined') {
                photoboothTools.console.log(
                    'Rotary controller is ',
                    config.remotebuzzer.enable_standalonegallery ? 'enabled' : 'disabled',
                    ' for standalone gallery view.'
                );
            }
        };

        api.focusSet = function (id) {
            if (this.enabled()) {
                this.focusRemove();
                $(id).find('.rotaryfocus').first().addClass('focused');
            }
        };

        api.focusRemove = function () {
            $('.focused').removeClass('focused');
        };

        function moveDialogFocus(dialog, direction) {
            const buttons = dialog.find('.rotaryfocus:visible:enabled');
            const current = buttons.index(document.activeElement);
            let next = current + direction;
            if (next < 0) {
                next = buttons.length - 1;
            } else if (next >= buttons.length) {
                next = 0;
            }
            dialog.find('.focused').removeClass('focused');
            buttons.eq(next).addClass('focused').focus();
        }

        api.focusNext = function () {
            if (!this.enabled()) {
                return;
            }
            if (typeof photoBooth !== 'undefined' && $('#gallery').hasClass('gallery--open')) {
                photoBooth.resetGalleryCloseTimeout?.();
            }
            const dialog = $('dialog[open]').last();
            if (dialog.length) {
                moveDialogFocus(dialog, 1);
                return;
            }
            if (this.rotationInactive()) {
                return;
            }

            if ($('.pswp.pswp--open').is(':visible')) {
                // photoswipe navigation

                const buttonList = $('.pswp.pswp--open').find('.rotaryfocus:visible');
                let focusIndex = buttonList.index($('.focused'));

                if (buttonList.eq(focusIndex + 1).exists()) {
                    focusIndex += 1;
                } else if (buttonList.eq(0).exists()) {
                    focusIndex = 0;
                }

                $('.focused')
                    .removeClass('focused pswp-rotary-focus')
                    .parents('.pswp.pswp--open')
                    .find('.rotaryfocus:visible')
                    .eq(focusIndex)
                    .addClass('focused pswp-rotary-focus')
                    .find('i.fa')
                    .css('z-index', '1');
            } else {
                const buttonList = $('.focused').parents('.rotarygroup').find('.rotaryfocus:visible');
                let focusIndex = buttonList.index($('.focused'));

                if (buttonList.eq(focusIndex + 1).exists()) {
                    focusIndex += 1;
                } else if (buttonList.eq(0).exists()) {
                    focusIndex = 0;
                }

                $('.focused')
                    .removeClass('focused')
                    .parents('.rotarygroup')
                    .find('.rotaryfocus:visible')
                    .eq(focusIndex)
                    .addClass('focused')
                    .focus();
            }
        };

        api.focusPrev = function () {
            if (!this.enabled()) {
                return;
            }
            if (typeof photoBooth !== 'undefined' && $('#gallery').hasClass('gallery--open')) {
                photoBooth.resetGalleryCloseTimeout?.();
            }
            const dialog = $('dialog[open]').last();
            if (dialog.length) {
                moveDialogFocus(dialog, -1);
                return;
            }
            if (this.rotationInactive()) {
                return;
            }

            if ($('.pswp.pswp--open').is(':visible')) {
                // photoswipe navigation
                const buttonList = $('.pswp.pswp--open').find('.rotaryfocus:visible');
                const focusIndex = buttonList.index($('.focused'));

                if (buttonList.eq(focusIndex - 1).exists()) {
                    $('.focused')
                        .removeClass('focused pswp-rotary-focus')
                        .parents('.pswp.pswp--open')
                        .find('.rotaryfocus:visible')
                        .eq(focusIndex - 1)
                        .addClass('focused pswp-rotary-focus')
                        .find('i.fa')
                        .css('z-index', '1');
                }
            } else {
                const buttonList = $('.focused').parents('.rotarygroup').find('.rotaryfocus:visible');
                const focusIndex = buttonList.index($('.focused'));

                if (buttonList.eq(focusIndex - 1).exists()) {
                    $('.focused')
                        .removeClass('focused')
                        .parents('.rotarygroup')
                        .find('.rotaryfocus:visible')
                        .eq(focusIndex - 1)
                        .addClass('focused')
                        .focus();
                }
            }
        };

        api.rotationInactive = function () {
            if ($('.modal.modal--show').exists()) {
                return true;
            }

            return false;
        };

        api.click = function () {
            if (this.enabled()) {
                if (typeof photoBooth !== 'undefined' && $('#gallery').hasClass('gallery--open')) {
                    photoBooth.resetGalleryCloseTimeout?.();
                }
                const dialog = $('dialog[open]').last();
                if (dialog.length) {
                    const active = document.activeElement;
                    if (dialog.find('.rotaryfocus:visible:enabled').is(active)) {
                        active.click();
                    } else {
                        moveDialogFocus(dialog, 1);
                    }
                    return;
                }
                // click modal if open
                if (photoboothTools.modal.element !== null) {
                    photoboothTools.modal.close();
                } else {
                    const element = document.querySelector('.focused');
                    if (element) {
                        element.click();
                    }
                }
            }
        };

        // private helper functions
        $.fn.exists = function () {
            return this.length !== 0;
        };

        return api;
    })();

    remoteBuzzerClient.init();
}
