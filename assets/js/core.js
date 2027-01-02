/* eslint n/no-unsupported-features/node-builtins: "off" */
/* globals initPhotoSwipeFromDOM initRemoteBuzzerFromDOM processChromaImage remoteBuzzerClient rotaryController globalGalleryHandle photoboothTools photoboothPreview virtualKeyboard csrf */

/* global createScreensaver */
const photoBooth = (function () {
    const PhotoStyle = {
            PHOTO: 'photo',
            COLLAGE: 'collage',
            CHROMA: 'chroma',
            VIDEO: 'video',
            CUSTOM: 'custom'
        },
        CameraDisplayMode = {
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
        },
        CollageFrameMode = {
            OFF: 'off',
            ALWAYS: 'always',
            ONCE: 'once'
        };

    const pendingGalleryImages = new Map();
    const api = {},
        startPage = $('.stage[data-stage="start"]'),
        loader = $('.stage[data-stage="loader"]'),
        loaderButtonBar = loader.find('.buttonbar'),
        loaderMessage = loader.find('.stage-message'),
        loaderImage = loader.find('.stage-image'),
        resultPage = $('.stage[data-stage="result"]'),
        screensaverOverlay = $('#screensaver-overlay'),
        screensaverVideo = $('#screensaver-video'),
        screensaverImage = $('#screensaver-image'),
        screensaverTextTop = $('#screensaver-text-top'),
        screensaverTextCenter = $('#screensaver-text-center'),
        screensaverTextBottom = $('#screensaver-text-bottom'),
        previewIpcam = $('#preview--ipcam'),
        previewVideo = $('#preview--video'),
        previewFramePicture = $('#previewframe--picture'),
        previewFrameCollage = $('#previewframe--collage'),
        videoBackground = $('#video-background'),
        videoSensor = $('#video--sensor'),
        buttonDelete = $('[data-command="deletebtn"]'),
        buttonPrint = $('[data-command="printbtn"]'),
        gallery = $('#gallery'),
        filternav = $('#filternav'),
        galimages = $('#galimages'),
        videoAnimation = $('#videoAnimation'),
        resultVideo = $('#resultVideo'),
        resultVideoQR = $('#resultVideoQR'),
        usesBackgroundPreview =
            config.preview.asBackground &&
            config.preview.mode === PreviewMode.DEVICE.valueOf() &&
            ((config.commands.preview && !config.preview.bsm) || !config.commands.preview),
        timeToLive = parseInt(config.picture.time_to_live, 10) * 1000,
        continuousCollageTime = config.collage.continuous_time * 1000,
        retryTimeout = config.picture.retry_timeout * 1000,
        notificationTimeout = config.ui.notification_timeout * 1000,
        screensaverMode = config.screensaver.mode,
        screensaverEnabled =
            config.screensaver.enabled &&
            config.screensaver.timeout_minutes > 0 &&
            (screensaverMode === 'gallery' ||
                screensaverMode === 'folder' ||
                (screensaverMode === 'video' ? !!config.screensaver.video_source : !!config.screensaver.image_source)),
        screensaverTimeoutMs = (config.screensaver.timeout_minutes || 0) * 60000,
        screensaverSwitchMs = (config.screensaver.switch_seconds || 60) * 1000,
        urlSafe = (src) => (src ? encodeURI(src) : '');

    let timeOut,
        chromaFile = '',
        currentCollageFile = '',
        collagePhotos = [],
        collageLayoutCache = {},
        collageAssemblyEl = null,
        collageAssemblyToken = 0,
        imgFilter = config.filters.defaults,
        isProcessingEffects = false,
        command,
        startTime,
        endTime,
        totalTime;

    api.takingPic = false;
    api.nextCollageNumber = 0;
    api.chromaimage = '';
    api.filename = '';
    api.photoStyle = '';
    api.collageLayout = config.collage.layout;
    api.collageLimit = config.collage.limit;
    api.remoteUploadFiles = [];
    let remoteUploadRequest = null;
    let pendingRemoteUpload = null;

    api.isTimeOutPending = function () {
        return typeof timeOut !== 'undefined';
    };

    api.resetTimeOut = function () {
        if (timeToLive === 0) {
            return;
        }
        clearTimeout(timeOut);

        photoboothTools.console.log('Timeout for auto reload cleared.');

        if (!api.takingPic) {
            photoboothTools.console.logDev('Timeout for auto reload set to ' + timeToLive + ' milliseconds.');
            timeOut = setTimeout(function () {
                photoboothTools.reloadPage();
            }, timeToLive);
        }
    };

    let galleryCloseTimeout;
    let pendingMailRequests = 0;
    const galleryAutoCloseEvents = ['click', 'touchstart', 'pointerdown', 'keydown', 'input', 'wheel', 'scroll'];
    const maxGalleryAutoCloseSeconds = 2147483;

    const getGalleryAutoCloseMs = function () {
        const seconds = parseInt(config.gallery?.auto_close_time, 10) || 0;
        return seconds > 0 ? Math.min(seconds, maxGalleryAutoCloseSeconds) * 1000 : 0;
    };

    const isGalleryBusy = function () {
        return (
            Boolean(photoboothTools.isPrinting) ||
            pendingMailRequests > 0 ||
            Boolean(typeof globalGalleryHandle !== 'undefined' && globalGalleryHandle?.isSlideshowRunning?.()) ||
            photoboothTools.overlay?.element?.dataset?.type === 'progress'
        );
    };

    const resetGalleryCloseTimeout = function () {
        clearTimeout(galleryCloseTimeout);
        const autoCloseMs = getGalleryAutoCloseMs();
        if (typeof onStandaloneGalleryView !== 'undefined' || autoCloseMs <= 0 || !gallery.hasClass('gallery--open')) {
            return;
        }
        galleryCloseTimeout = setTimeout(() => {
            if (isGalleryBusy()) {
                resetGalleryCloseTimeout();
                return;
            }
            api.closeGallery();
        }, autoCloseMs);
    };

    api.resetGalleryCloseTimeout = resetGalleryCloseTimeout;

    const stopGalleryAutoClose = function () {
        clearTimeout(galleryCloseTimeout);
        galleryAutoCloseEvents.forEach((eventName) => {
            document.removeEventListener(eventName, resetGalleryCloseTimeout, { capture: true });
        });
    };

    const startGalleryAutoClose = function () {
        stopGalleryAutoClose();
        if (typeof onStandaloneGalleryView !== 'undefined' || getGalleryAutoCloseMs() <= 0) {
            return;
        }
        galleryAutoCloseEvents.forEach((eventName) => {
            document.addEventListener(eventName, resetGalleryCloseTimeout, { capture: true, passive: true });
        });
        resetGalleryCloseTimeout();
    };

    api.reset = function () {
        api.clearLoaderImage();
        loader.css('--stage-background', 'var(--background-countdown-color)');
        loader.removeClass('stage--active');
        loaderButtonBar.empty();
        loaderMessage.empty();
        loaderMessage.removeClass('stage-message--error');
        resultPage.removeAttr('style data-img data-style');
        resultPage.removeClass('stage--active');
        document.getElementById('resultQR')?.remove();
        stopGalleryAutoClose();
        gallery.removeClass('gallery--open');
        gallery.find('.gallery__inner').hide();
        previewVideo.hide();
        previewFrameCollage.hide();
        previewFramePicture.hide();
        previewVideo.css('z-index', 0);
        videoSensor.hide();
        previewIpcam.hide();

        photoboothTools.overlay.close();
        photoboothTools.modal.close();
    };

    api.init = function () {
        if (config.ftp.enabled && typeof onStandaloneGalleryView === 'undefined') {
            api.triggerRemoteUpload();
            setInterval(api.triggerRemoteUpload, 30000);
        }
        api.reset();
        startPage.addClass('stage--active');
        if (window.photoboothTools && typeof photoboothTools.renderLucideIcons === 'function') {
            photoboothTools.renderLucideIcons(document);
        }
        if (usesBackgroundPreview) {
            photoboothPreview.startVideo(CameraDisplayMode.BACKGROUND);
            photoboothTools.console.logDev('Preview: core: start video (BACKGROUND) from api.init.');
        } else if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video (INIT) from api.init.');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        initRemoteBuzzerFromDOM();
        rotaryController.focusSet(startPage);

        initPhotoSwipeFromDOM('#galimages');

        api.screensaver.resetTimer();

        const params = new URLSearchParams(window.location.search);
        if (params.has('screensaverPreview')) {
            api.screensaver.show(true);
        }
    };

    api.screensaver = createScreensaver({
        config,
        environment,
        startPage,
        overlay: screensaverOverlay,
        videoEl: screensaverVideo,
        imageEl: screensaverImage,
        textTop: screensaverTextTop,
        textCenter: screensaverTextCenter,
        textBottom: screensaverTextBottom,
        screensaverEnabled,
        screensaverMode,
        screensaverTimeoutMs,
        screensaverSwitchMs,
        urlSafe,
        photoboothTools
    });

    api.navbar = {
        open: function () {
            filternav.addClass('sidenav--open');
            rotaryController.focusSet(filternav);
        },
        close: function () {
            filternav.removeClass('sidenav--open');
        },
        toggle: function () {
            filternav.toggleClass('sidenav--open');

            if (filternav.hasClass('sidenav--open')) {
                rotaryController.focusSet(filternav);
            }
        }
    };

    const setFiltersEnabled = (enabled) => {
        isProcessingEffects = !enabled;
        filternav.css('pointer-events', enabled ? '' : 'none');
        filternav.toggleClass('filters--disabled', !enabled);
    };

    api.stopPreviewAndCaptureFromVideo = () => {
        if (config.preview.camTakesPic) {
            if (photoboothPreview.stream) {
                videoSensor.get(0).width = previewVideo.get(0).videoWidth;
                videoSensor.get(0).height = previewVideo.get(0).videoHeight;
                videoSensor.get(0).getContext('2d').drawImage(previewVideo.get(0), 0, 0);
            }
        }
        if (!config.commands.preview_kill || config.preview.camTakesPic) {
            photoboothTools.console.logDev('Preview: core: stopping preview from stopPreviewAndCaptureFromVideo.');
            photoboothPreview.stopPreview();
        }
    };

    api.countdown = {
        element: null,
        audioElement: null,
        create: () => {
            if (api.countdown.element === null) {
                const element = document.createElement('div');
                element.classList.add('countdown');
                document.body.append(element);
                api.countdown.element = element;
            }

            if (api.countdown.audioElement === null) {
                const audioElement = document.createElement('audio');
                document.body.append(audioElement);
                api.countdown.audioElement = audioElement;
            }
        },
        destroy: () => {
            if (api.countdown.element !== null) {
                api.countdown.element.remove();
                api.countdown.element = null;
            }
            if (api.countdown.audioElement !== null) {
                api.countdown.audioElement.remove();
                api.countdown.audioElement = null;
            }
        },
        start: (seconds) => {
            photoboothTools.console.log('Countdown started. Set to ' + seconds + ' seconds.');
            api.countdown.create();

            return new Promise((resolve) => {
                const stop =
                    parseInt(config.preview.stop_time, 10) > seconds ? 0 : parseInt(config.preview.stop_time, 10);
                photoboothTools.console.logDev('Preview: core: stop at ' + stop);
                const startTime = performance.now();
                const targetTime = startTime + seconds * 1000;
                let lastSecondShown = null;

                const tick = () => {
                    const now = performance.now();
                    const remainingSeconds = Math.ceil((targetTime - now) / 1000);

                    // Only update when we moved to the next integer second
                    if (remainingSeconds !== lastSecondShown) {
                        lastSecondShown = remainingSeconds;
                        photoboothTools.console.logDev('Preview: core: countdown seconds ' + remainingSeconds);
                        api.countdown.element.innerHTML = '';
                        if (remainingSeconds > 0) {
                            // dont show the 0 as countdown number
                            const numberElement = document.createElement('div');
                            numberElement.classList.add('countdown-number');
                            numberElement.textContent = Number(remainingSeconds).toString();
                            api.countdown.element.appendChild(numberElement);
                        }
                        if (config.sound.enabled && config.sound.countdown_enabled) {
                            const soundfile = photoboothTools.getSound(
                                'counter-' + Number(remainingSeconds).toString()
                            );
                            if (soundfile !== null) {
                                api.countdown.audioElement.src = soundfile;
                                api.countdown.audioElement.play().catch((error) => {
                                    photoboothTools.console.log('Error with audio.play: ' + error);
                                });
                            }
                        }

                        // stop second hit
                        if (remainingSeconds === stop && !config.preview.camTakesPic) {
                            photoboothTools.console.logDev('Preview: core: stopping preview at countdown.');
                            photoboothPreview.stopPreview(
                                config.preview.mode === PreviewMode.URL.valueOf() && stop > 0
                            );
                        }

                        // after 1 is faded out, on second 0
                        if (remainingSeconds <= 0) {
                            photoboothTools.console.log('Countdown finished.');
                            api.countdown.destroy();
                            resolve();

                            return;
                        }
                    }

                    if (remainingSeconds > 0) {
                        if (typeof window.requestAnimationFrame === 'function') {
                            window.requestAnimationFrame(tick);
                        } else {
                            setTimeout(tick, 50);
                        }
                    }
                };

                tick();
            });
        }
    };

    api.cheese = {
        element: null,
        audioElement: null,
        create: () => {
            if (api.cheese.audioElement === null) {
                const audioElement = document.createElement('audio');
                document.body.append(audioElement);
                api.cheese.audioElement = audioElement;
            }

            if (api.cheese.element === null) {
                const element = document.createElement('div');
                element.classList.add('cheese');

                if (config.ui.shutter_cheese_img != null && config.ui.shutter_cheese_img !== '') {
                    const image = document.createElement('img');
                    image.src = config.ui.shutter_cheese_img;
                    const imageElement = document.createElement('div');
                    imageElement.classList.add('cheese-image');
                    imageElement.appendChild(image);
                    element.appendChild(imageElement);
                } else if (api.photoStyle === PhotoStyle.VIDEO) {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.textContent = config.video.cheese;
                    element.appendChild(labelElement);
                } else if (api.photoStyle === PhotoStyle.COLLAGE) {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.innerHTML =
                        photoboothTools.getTranslation('cheese') +
                        '<br>' +
                        (api.nextCollageNumber + 1) +
                        ' / ' +
                        api.collageLimit;
                    labelElement.style.textAlign = 'center';
                    element.appendChild(labelElement);
                } else {
                    const labelElement = document.createElement('div');
                    labelElement.classList.add('cheese-label');
                    labelElement.textContent = photoboothTools.getTranslation('cheese');
                    element.appendChild(labelElement);
                }

                document.body.append(element);
                api.cheese.element = element;
            }
        },
        destroy: () => {
            if (api.cheese.audioElement !== null) {
                api.cheese.audioElement.remove();
                api.cheese.audioElement = null;
            }
            if (api.cheese.element !== null) {
                api.cheese.element.remove();
                api.cheese.element = null;
            }
        },
        start: () => {
            photoboothTools.console.log('Cheese: Start');
            api.cheese.create();

            return new Promise((resolve) => {
                if (config.sound.enabled && config.sound.cheese_enabled) {
                    const soundfile = photoboothTools.getSound('cheese');
                    if (soundfile !== null) {
                        api.cheese.audioElement.src = soundfile;
                        api.cheese.audioElement.play().catch((error) => {
                            photoboothTools.console.log('Error with audio.play: ' + error);
                        });
                    }
                }
                setTimeout(() => {
                    photoboothTools.console.log('Cheese: End');
                    resolve();
                }, config.picture.cheese_time);
            });
        }
    };

    api.shutter = {
        element: null,
        create: () => {
            if (api.shutter.element === null) {
                const flash = document.createElement('div');
                flash.classList.add('shutter-flash');
                const aperture = document.createElement('div');
                aperture.classList.add('shutter-aperture');
                const element = document.createElement('div');
                element.classList.add('shutter');
                element.appendChild(flash);
                element.appendChild(aperture);
                document.body.append(element);
                api.shutter.element = element;
            }
        },
        destroy: () => {
            if (api.shutter.element !== null) {
                api.shutter.element.remove();
                api.shutter.element = null;
            }
        },
        start: () => {
            api.shutter.create();

            return new Promise((resolve) => {
                photoboothTools.console.log('Shutter: Start');
                const flash = api.shutter.element.querySelector('.shutter-flash');
                flash.style.transition = 'opacity 0.5s';
                const flashAnimation = flash.animate([{}, { opacity: 1 }], {
                    duration: 500,
                    fill: 'forwards'
                });
                flashAnimation.onfinish = () => {
                    resolve();
                };
            });
        },
        stop: () => {
            api.shutter.create();

            return new Promise((resolve) => {
                photoboothTools.console.log('Shutter: Stop');
                const aperture = api.shutter.element.querySelector('.shutter-aperture');
                aperture.style.transition = 'width 0.5s, padding-bottom 0.5s';
                const apertureAnimation = aperture.animate(
                    [
                        {},
                        {
                            width: 0,
                            paddingBottom: 0
                        }
                    ],
                    {
                        duration: 500,
                        fill: 'forwards'
                    }
                );
                apertureAnimation.onfinish = () => {
                    api.shutter.destroy();
                    resolve();
                };
            });
        }
    };

    const SVG_NS = 'http://www.w3.org/2000/svg';

    const parseCollageLayoutSvg = (svgEl) => {
        if (!svgEl) {
            return null;
        }
        const viewBox = svgEl.getAttribute('viewBox') || '0 0 180 120';
        const rawBg = (svgEl.getAttribute('data-background-color') || '').trim();
        const backgroundColor = /^#[0-9a-fA-F]{3,8}$/.test(rawBg) ? rawBg : '';
        const background = (svgEl.getAttribute('data-background') || '').trim();
        const frame = (svgEl.getAttribute('data-frame') || '').trim();
        const applyFrame = (svgEl.getAttribute('data-apply-frame') || '').trim();
        const placeholder = (svgEl.getAttribute('data-placeholder') || '').trim();
        const placeholderPosition = parseInt(svgEl.getAttribute('data-placeholder-position'), 10) || 0;
        const slots = [];
        svgEl.querySelectorAll('rect').forEach((rect) => {
            if (rect.getAttribute('fill') === 'none' || rect.getAttribute('data-role') === 'background') {
                return;
            }
            const dataNum = parseInt(rect.getAttribute('data-num'), 10);
            const nextEl = rect.nextElementSibling;
            const parsedNum =
                Number.isFinite(dataNum) && dataNum > 0
                    ? dataNum
                    : nextEl && nextEl.tagName.toLowerCase() === 'text'
                      ? parseInt(nextEl.textContent, 10)
                      : NaN;
            let rotation = parseFloat(rect.getAttribute('data-rotation'));
            if (!Number.isFinite(rotation)) {
                const transformMatch = (rect.getAttribute('transform') || '').match(/rotate\(\s*(-?[\d.]+)/i);
                rotation = transformMatch ? parseFloat(transformMatch[1]) : 0;
            }
            slots.push({
                x: parseFloat(rect.getAttribute('data-x') ?? rect.getAttribute('x')) || 0,
                y: parseFloat(rect.getAttribute('data-y') ?? rect.getAttribute('y')) || 0,
                w: parseFloat(rect.getAttribute('data-w') ?? rect.getAttribute('width')) || 0,
                h: parseFloat(rect.getAttribute('data-h') ?? rect.getAttribute('height')) || 0,
                num: Number.isFinite(parsedNum) && parsedNum > 0 ? parsedNum : slots.length + 1,
                rot: Number.isFinite(rotation) ? rotation : 0
            });
        });
        if (!slots.length) {
            return null;
        }
        const cuts = Array.from(svgEl.querySelectorAll('line')).map((line) => ({
            x1: line.getAttribute('x1') || '0',
            y1: line.getAttribute('y1') || '0',
            x2: line.getAttribute('x2') || '0',
            y2: line.getAttribute('y2') || '0'
        }));
        return {
            viewBox,
            slots,
            cuts,
            backgroundColor,
            background,
            frame,
            applyFrame,
            placeholder,
            placeholderPosition
        };
    };

    const getCollageLayoutGeometry = async (layoutId) => {
        const key = String(layoutId || '').replace(/\.json$/i, '');
        if (!key) {
            return null;
        }
        if (Object.prototype.hasOwnProperty.call(collageLayoutCache, key)) {
            return collageLayoutCache[key];
        }

        const selectorOption = document.querySelector(
            `.collageSelector__option[data-layout="${CSS.escape(layoutId)}"] svg, .collageSelector__option[data-layout="${CSS.escape(key)}"] svg`
        );
        if (selectorOption) {
            const parsed = parseCollageLayoutSvg(selectorOption);
            if (parsed) {
                collageLayoutCache[key] = parsed;
                return parsed;
            }
        }

        try {
            const orientation = config.collage.orientation || 'landscape';
            const layouts = await $.getJSON(
                environment.publicFolders.api + '/getCollageLayouts.php?orientation=' + encodeURIComponent(orientation)
            );
            if (Array.isArray(layouts)) {
                const parser = new DOMParser();
                layouts.forEach((entry) => {
                    if (!entry || !entry.id || !entry.preview) {
                        return;
                    }
                    const doc = parser.parseFromString(entry.preview, 'image/svg+xml');
                    const parsed = parseCollageLayoutSvg(doc.querySelector('svg'));
                    if (parsed) {
                        collageLayoutCache[String(entry.id).replace(/\.json$/i, '')] = parsed;
                    }
                });
            }
        } catch (error) {
            photoboothTools.console.logDev('collageAssembly: failed to fetch layouts:', error);
        }

        return collageLayoutCache[key] || null;
    };

    const renderCollageAssembly = async (layoutId, photos, justTakenIndex, token) => {
        const geometry = await getCollageLayoutGeometry(layoutId);
        if (token !== collageAssemblyToken) {
            return true;
        }
        if (!geometry) {
            return false;
        }

        const animate = config.collage.preview_animation !== false;
        const flipClass = config.picture.flip || '';
        const vbParts = geometry.viewBox.split(/\s+/).map(Number);
        const vbWidth = vbParts[2] || 180;
        const vbHeight = vbParts[3] || 120;

        const svg = document.createElementNS(SVG_NS, 'svg');
        svg.setAttribute('viewBox', geometry.viewBox);
        svg.setAttribute('class', 'collage-assembly__svg' + (animate ? '' : ' collage-assembly__svg--static'));
        svg.setAttribute('aria-hidden', 'true');
        if (geometry.backgroundColor) {
            svg.style.background = geometry.backgroundColor;
        }

        const defs = document.createElementNS(SVG_NS, 'defs');
        svg.appendChild(defs);

        if (geometry.backgroundColor) {
            const bgRect = document.createElementNS(SVG_NS, 'rect');
            bgRect.setAttribute('x', '0');
            bgRect.setAttribute('y', '0');
            bgRect.setAttribute('width', String(vbWidth));
            bgRect.setAttribute('height', String(vbHeight));
            bgRect.setAttribute('fill', geometry.backgroundColor);
            svg.appendChild(bgRect);
        }
        if (geometry.background) {
            const bgImg = document.createElementNS(SVG_NS, 'image');
            bgImg.setAttribute('href', geometry.background);
            bgImg.setAttribute('x', '0');
            bgImg.setAttribute('y', '0');
            bgImg.setAttribute('width', String(vbWidth));
            bgImg.setAttribute('height', String(vbHeight));
            bgImg.setAttribute('preserveAspectRatio', 'xMidYMid slice');
            svg.appendChild(bgImg);
        }

        const hasPlaceholder = Boolean(geometry.placeholder && geometry.placeholderPosition > 0);

        geometry.slots.forEach((slot, idx) => {
            const isPlaceholderSlot = hasPlaceholder && slot.num === geometry.placeholderPosition;
            const photoIndex = hasPlaceholder && slot.num > geometry.placeholderPosition ? slot.num - 2 : slot.num - 1;
            const photoSrc = isPlaceholderSlot ? geometry.placeholder : photos[photoIndex];
            const isNew = !isPlaceholderSlot && photoIndex === justTakenIndex;
            const cx = slot.x + slot.w / 2;
            const cy = slot.y + slot.h / 2;

            // Wrap rotated slots so pop-in scale animation never overrides SVG rotation
            const slotParent = slot.rot ? document.createElementNS(SVG_NS, 'g') : svg;
            if (slot.rot) {
                slotParent.setAttribute('transform', `rotate(${slot.rot} ${cx} ${cy})`);
                svg.appendChild(slotParent);
            }

            const group = document.createElementNS(SVG_NS, 'g');
            if (photoSrc) {
                group.setAttribute(
                    'class',
                    'collage-assembly__slot' + (isNew && animate ? ' collage-assembly__slot--new' : '')
                );
                const clipId = `collage-slot-clip-${token}-${idx}`;
                const clipPath = document.createElementNS(SVG_NS, 'clipPath');
                clipPath.setAttribute('id', clipId);
                const clipRect = document.createElementNS(SVG_NS, 'rect');
                clipRect.setAttribute('x', slot.x);
                clipRect.setAttribute('y', slot.y);
                clipRect.setAttribute('width', slot.w);
                clipRect.setAttribute('height', slot.h);
                clipPath.appendChild(clipRect);
                defs.appendChild(clipPath);

                const img = document.createElementNS(SVG_NS, 'image');
                img.setAttribute('href', photoSrc);
                img.setAttribute('x', slot.x);
                img.setAttribute('y', slot.y);
                img.setAttribute('width', slot.w);
                img.setAttribute('height', slot.h);
                img.setAttribute('preserveAspectRatio', 'xMidYMid slice');
                img.setAttribute('clip-path', `url(#${clipId})`);
                img.setAttribute(
                    'class',
                    (isPlaceholderSlot ? 'collage-assembly__photo' : `collage-assembly__photo ${flipClass}`).trim()
                );
                group.appendChild(img);

                if (geometry.frame && geometry.applyFrame === 'always') {
                    const slotFrame = document.createElementNS(SVG_NS, 'image');
                    slotFrame.setAttribute('href', geometry.frame);
                    slotFrame.setAttribute('x', slot.x);
                    slotFrame.setAttribute('y', slot.y);
                    slotFrame.setAttribute('width', slot.w);
                    slotFrame.setAttribute('height', slot.h);
                    slotFrame.setAttribute('preserveAspectRatio', 'none');
                    slotFrame.setAttribute('clip-path', `url(#${clipId})`);
                    group.appendChild(slotFrame);
                }
            } else {
                group.setAttribute('class', 'collage-assembly__slot collage-assembly__slot--empty');
                const rect = document.createElementNS(SVG_NS, 'rect');
                rect.setAttribute('x', slot.x);
                rect.setAttribute('y', slot.y);
                rect.setAttribute('width', slot.w);
                rect.setAttribute('height', slot.h);
                rect.setAttribute('class', 'collage-assembly__placeholder');
                group.appendChild(rect);

                const label = document.createElementNS(SVG_NS, 'text');
                label.setAttribute('x', cx);
                label.setAttribute('y', cy + 1);
                label.setAttribute('text-anchor', 'middle');
                label.setAttribute('dominant-baseline', 'middle');
                label.setAttribute('class', 'collage-assembly__label');
                label.textContent = String(photoIndex + 1);
                group.appendChild(label);
            }
            slotParent.appendChild(group);
        });

        if (geometry.frame && geometry.applyFrame === 'once') {
            const fullFrame = document.createElementNS(SVG_NS, 'image');
            fullFrame.setAttribute('href', geometry.frame);
            fullFrame.setAttribute('x', '0');
            fullFrame.setAttribute('y', '0');
            fullFrame.setAttribute('width', String(vbWidth));
            fullFrame.setAttribute('height', String(vbHeight));
            fullFrame.setAttribute('preserveAspectRatio', 'none');
            svg.appendChild(fullFrame);
        }

        geometry.cuts.forEach((cut) => {
            const line = document.createElementNS(SVG_NS, 'line');
            line.setAttribute('x1', cut.x1);
            line.setAttribute('y1', cut.y1);
            line.setAttribute('x2', cut.x2);
            line.setAttribute('y2', cut.y2);
            line.setAttribute('class', 'collage-assembly__cut');
            svg.appendChild(line);
        });

        if (collageAssemblyEl) {
            collageAssemblyEl.remove();
        }
        const container = document.createElement('div');
        container.className = 'collage-assembly';
        container.appendChild(svg);
        loader.find('.stage-inner').append(container);
        collageAssemblyEl = container;
        loaderImage.hide();
        return true;
    };

    api.clearLoaderImage = () => {
        collageAssemblyToken++;
        loaderImage.css({ display: 'none', 'background-image': '' });
        loaderImage.removeAttr('data-img');
        if (collageAssemblyEl) {
            collageAssemblyEl.remove();
            collageAssemblyEl = null;
        }
    };

    api.shellCommand = function (cmd, file = '') {
        command = {
            mode: cmd,
            filename: file
        };
        photoboothTools.console.log('Run', cmd);

        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/shellCommand.php',
                method: 'POST',
                data: command
            })
            .done(function (result) {
                photoboothTools.console.log(cmd, 'result: ', result);
            })
            .fail(function (xhr, status, errorThrown) {
                if (photoboothTools.isCsrfErrorResponse(xhr)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/shellCommand.php');
                    return;
                }
                photoboothTools.console.log(cmd, 'result: ', errorThrown);
            });
    };

    api.thrill = async (photoStyle, retry = 0) => {
        if (api.takingPic) {
            photoboothTools.console.logDev('ERROR: Taking picture in progress already!');

            return;
        }

        if (config.selfie_mode) {
            photoboothTools.console.logDev('ERROR: Taking picture unsupported on selfie mode!');

            return;
        }

        try {
            api.navbar.close();
            api.reset();
            api.closeGallery();
            api.clearLoaderImage();

            remoteBuzzerClient.inProgress(photoStyle);
            api.takingPic = true;
            photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

            if (api.isTimeOutPending()) {
                api.resetTimeOut();
            }

            if (config.commands.pre_photo) {
                api.shellCommand('pre-command');
            }

            if (currentCollageFile && api.nextCollageNumber) {
                photoStyle = PhotoStyle.COLLAGE;
            }

            if (chromaFile) {
                photoStyle = PhotoStyle.CHROMA;
            }
            api.photoStyle = photoStyle;
            photoboothTools.console.log('PhotoStyle: ' + api.photoStyle);

            let countdownTime;
            switch (api.photoStyle) {
                case PhotoStyle.COLLAGE:
                    countdownTime = config.collage.cntdwn_time;
                    break;
                case PhotoStyle.VIDEO:
                    countdownTime = config.video.cntdwn_time;
                    break;
                case PhotoStyle.CUSTOM:
                    countdownTime = config.custom.cntdwn_time;
                    break;
                case PhotoStyle.PHOTO:
                default:
                    countdownTime = config.picture.cntdwn_time;
                    break;
            }

            let maxGetMediaRetry = Math.max(countdownTime - 1, 0);
            if (config.commands.preview_kill && maxGetMediaRetry > 0) {
                maxGetMediaRetry = Math.max(countdownTime - parseInt(config.preview.stop_time, 10), 0);
            }
            photoboothPreview.startVideo(
                CameraDisplayMode.COUNTDOWN,
                retry,
                maxGetMediaRetry,
                api.photoStyle !== PhotoStyle.VIDEO
            );

            if (
                config.preview.mode !== PreviewMode.NONE.valueOf() &&
                (config.preview.style === PreviewStyle.CONTAIN.valueOf() ||
                    config.preview.style === PreviewStyle.SCALE_DOWN.valueOf()) &&
                config.preview.showFrame
            ) {
                if (
                    (api.photoStyle === PhotoStyle.PHOTO || api.photoStyle === PhotoStyle.CUSTOM) &&
                    config.picture.take_frame
                ) {
                    previewFramePicture.show();
                } else if (
                    api.photoStyle === PhotoStyle.COLLAGE &&
                    config.collage.take_frame === CollageFrameMode.ALWAYS.valueOf()
                ) {
                    previewFrameCollage.show();
                }
            }

            videoBackground.hide();
            startPage.removeClass('stage--active');
            loader.addClass('stage--active');
            api.screensaver.hide();

            if (config.get_request.countdown) {
                let getMode;
                switch (api.photoStyle) {
                    case PhotoStyle.COLLAGE:
                        getMode = config.get_request.collage;
                        break;
                    case PhotoStyle.VIDEO:
                        getMode = config.get_request.video;
                        break;
                    case PhotoStyle.CUSTOM:
                        getMode = config.get_request.custom;
                        break;
                    case PhotoStyle.PHOTO:
                    default:
                        getMode = config.get_request.picture;
                        break;
                }
                const getUrl = config.get_request.server + '/' + getMode;
                photoboothTools.getRequest(getUrl);
            }

            if (config.preview.mode === PreviewMode.URL.valueOf() && api.photoStyle !== PhotoStyle.VIDEO) {
                await photoboothPreview.waitForUrlPreview(3000);
            }

            await api.countdown.start(countdownTime);
            if (config.preview.mode === PreviewMode.URL.valueOf()) {
                photoboothPreview.stopVideo(false);
            }
            await api.cheese.start();

            if (config.preview.camTakesPic && !photoboothPreview.stream && !config.dev.demo_images) {
                api.errorPic({
                    error: 'No preview by device cam available!'
                });
            } else if (api.photoStyle === PhotoStyle.VIDEO) {
                api.takeVideo(retry);
            } else {
                api.takePic(retry);
            }
        } catch (error) {
            photoboothTools.console.log('thrill: unexpected error:', error);
            api.errorPic({ error: error.message || 'Unexpected error in thrill' });
        }
    };

    api.takeVideo = function (retry) {
        remoteBuzzerClient.inProgress('in-progress');
        const data = {
            style: api.photoStyle
        };
        api.callTakeVideoApi(data, retry);
    };

    api.takePic = function (retry) {
        try {
            remoteBuzzerClient.inProgress('in-progress');

            api.stopPreviewAndCaptureFromVideo();

            const data = {
                filter: imgFilter,
                style: api.photoStyle,
                canvasimg: videoSensor.get(0).toDataURL('image/jpeg')
            };

            if (api.photoStyle === PhotoStyle.COLLAGE) {
                data.file = currentCollageFile;
                data.collageNumber = api.nextCollageNumber;
                data.collageLimit = api.collageLimit;
            }

            if (api.photoStyle === PhotoStyle.CHROMA) {
                data.file = chromaFile;
            }

            loader.css('--stage-background', 'var(--background-countdown-color)');

            api.callTakePicApi(data, retry);
        } catch (error) {
            photoboothTools.console.log('takePic: unexpected error:', error);
            api.errorPic({ error: error.message || 'Unexpected error in takePic' });
        }
    };

    api.retryTakePic = function (retry) {
        api.takingPic = false;
        retry += 1;
        loaderMessage.text(
            photoboothTools.getTranslation('retry_message') + ' ' + retry + '/' + config.picture.retry_on_error
        );
        photoboothTools.console.logDev('Retry to capture image: ' + retry);
        setTimeout(() => {
            api.thrill(api.photoStyle, retry);
        }, retryTimeout);
    };

    api.callTakePicApi = async (data, retry = 0) => {
        startTime = new Date().getTime();
        photoboothTools.console.logDev('Capture image.');
        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/capture.php',
                method: 'POST',
                data: data,
                timeout: 25000
            })
            .done(async (result) => {
                try {
                    api.cheese.destroy();
                    if (config.ui.shutter_animation) {
                        await api.shutter.start();
                        await api.shutter.stop();
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Taking picture took ' + totalTime + 'ms');
                    imgFilter = config.filters.defaults;
                    $('#filternav .sidenav-list-item--active').removeClass('sidenav-list-item--active');
                    $('.sidenav-list-item[data-filter="' + imgFilter + '"]').addClass('sidenav-list-item--active');
                    previewFrameCollage.hide();
                    previewFramePicture.hide();
                    if (result.error) {
                        photoboothTools.console.logDev('Error while taking picture.');
                        if (config.picture.retry_on_error > 0 && retry < config.picture.retry_on_error) {
                            api.retryTakePic(retry);
                        } else {
                            api.errorPic(result);
                        }
                    } else if (result.success === PhotoStyle.COLLAGE) {
                        currentCollageFile = result.file;
                        api.nextCollageNumber = result.current + 1;
                        if (result.current === 0) {
                            collagePhotos = [];
                        }

                        loaderButtonBar.empty();
                        loaderMessage.empty();
                        videoSensor.hide();
                        previewVideo.hide();

                        let imageUrl = environment.publicFolders.tmp + '/' + result.collage_file;
                        const preloadImage = new Image();
                        const picdate = Date.now().toString();
                        const photoUrl = `${imageUrl}?filter=${imgFilter}&v=${picdate}`;
                        const assemblyToken = ++collageAssemblyToken;
                        collagePhotos[result.current] = photoUrl;
                        preloadImage.onload = () => {
                            if (assemblyToken !== collageAssemblyToken) {
                                return;
                            }
                            renderCollageAssembly(api.collageLayout, collagePhotos, result.current, assemblyToken).then(
                                (rendered) => {
                                    if (!rendered && assemblyToken === collageAssemblyToken) {
                                        loaderImage.attr('data-img', picdate);
                                        loaderImage.css('background-image', `url(${photoUrl})`);
                                        loaderImage.show();
                                    }
                                }
                            );
                        };
                        preloadImage.onerror = () => {
                            if (assemblyToken !== collageAssemblyToken) {
                                return;
                            }
                            loaderImage.attr('data-img', picdate);
                            loaderImage.css('background-image', `url(${photoUrl})`);
                            loaderImage.show();
                        };
                        preloadImage.src = photoUrl;

                        photoboothTools.console.logDev(
                            'Taken collage photo number: ' + (result.current + 1) + ' / ' + api.collageLimit
                        );

                        if (result.current + 1 < api.collageLimit) {
                            photoboothTools.console.logDev('core: initialize Media.');
                            photoboothPreview.initializeMedia();
                            api.takingPic = false;
                        }

                        if (config.collage.continuous) {
                            const messageKey =
                                result.current + 1 < api.collageLimit ? 'collage_wait_message' : 'wait_message';
                            loaderMessage.append($('<p>').text(photoboothTools.getTranslation(messageKey)));
                            setTimeout(() => {
                                api.clearLoaderImage();
                                imageUrl = '';
                                if (result.current + 1 < api.collageLimit) {
                                    api.thrill(PhotoStyle.COLLAGE);
                                } else {
                                    currentCollageFile = '';
                                    api.nextCollageNumber = 0;
                                    collagePhotos = [];
                                    api.processPic(result);
                                }
                            }, continuousCollageTime);
                        } else {
                            // collage with interruption
                            if (result.current + 1 < api.collageLimit) {
                                const takePictureButton = $(
                                    '<button type="button" class="button collageNext rotaryfocus" id="btnCollageNext">'
                                );
                                takePictureButton.append(
                                    '<span class="button--icon">' +
                                        photoboothTools.renderIcon(config.icons.take_picture) +
                                        '</span>'
                                );
                                takePictureButton.append(
                                    '<span class="button--label">' +
                                        photoboothTools.getTranslation('nextPhoto') +
                                        '</span>'
                                );
                                takePictureButton.appendTo(loaderButtonBar).on('click', (event) => {
                                    event.stopPropagation();
                                    event.preventDefault();
                                    imageUrl = '';
                                    api.thrill(PhotoStyle.COLLAGE);
                                });
                                remoteBuzzerClient.collageWaitForNext();
                            } else {
                                const collageProcessButton = $(
                                    '<button type="button" class="button collageProcess rotaryfocus" id="btnCollageProcess">'
                                );
                                collageProcessButton.append(
                                    '<span class="button--icon">' +
                                        photoboothTools.renderIcon(config.icons.save) +
                                        '</span>'
                                );
                                collageProcessButton.append(
                                    '<span class="button--label">' +
                                        photoboothTools.getTranslation('processPhoto') +
                                        '</span>'
                                );
                                collageProcessButton.appendTo(loaderButtonBar).on('click', (event) => {
                                    event.stopPropagation();
                                    event.preventDefault();
                                    api.clearLoaderImage();
                                    imageUrl = '';
                                    currentCollageFile = '';
                                    api.nextCollageNumber = 0;
                                    collagePhotos = [];
                                    api.processPic(result);
                                });
                                remoteBuzzerClient.collageWaitForProcessing();
                            }

                            const retakeButton = $('<button type="button" class="button collageRetake rotaryfocus">');
                            retakeButton.append(
                                '<span class="button--icon">' +
                                    photoboothTools.renderIcon(config.icons.refresh) +
                                    '</span>'
                            );
                            retakeButton.append(
                                '<span class="button--label">' +
                                    photoboothTools.getTranslation('retakePhoto') +
                                    '</span>'
                            );
                            retakeButton.appendTo(loaderButtonBar).on('click', (event) => {
                                event.stopPropagation();
                                event.preventDefault();
                                loaderButtonBar.find('button').prop('disabled', true);
                                api.clearLoaderImage();
                                imageUrl = '';
                                api.deleteImage(result.collage_file, () => {
                                    setTimeout(function () {
                                        collagePhotos.splice(result.current);
                                        api.nextCollageNumber = result.current;
                                        api.thrill(PhotoStyle.COLLAGE);
                                    }, notificationTimeout);
                                });
                            });

                            const abortButton = $('<button type="button" class="button collageAbort rotaryfocus">');
                            abortButton.append(
                                '<span class="button--icon">' +
                                    photoboothTools.renderIcon(config.icons.delete) +
                                    '</span>'
                            );
                            abortButton.append(
                                '<span class="button--label">' + photoboothTools.getTranslation('abort') + '</span>'
                            );
                            abortButton.appendTo(loaderButtonBar).on('click', () => {
                                location.assign('./');
                            });

                            rotaryController.focusSet(loader);
                            photoboothTools.renderLucideIcons(loaderButtonBar[0]);
                        }
                    } else if (result.success === PhotoStyle.CHROMA) {
                        collagePhotos = [];
                        chromaFile = result.file;
                        api.processPic(result);
                    } else {
                        currentCollageFile = '';
                        api.nextCollageNumber = 0;
                        collagePhotos = [];

                        api.processPic(result);
                    }
                } catch (error) {
                    photoboothTools.console.log('callTakePicApi.done: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing capture result' });
                }
            })
            .fail(async (xhr, status, result) => {
                try {
                    if (photoboothTools.isCsrfErrorResponse(xhr)) {
                        photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/capture.php');
                        return;
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    api.cheese.destroy();
                    if (result === null || result === undefined || typeof result === 'string') {
                        result = { error: result || 'Unexpected error: result is null or undefined' };
                    } else if (!result.error) {
                        result.error = 'Unknown error occurred';
                    }
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Failed after ' + totalTime + 'ms');
                    if (config.picture.retry_on_error > 0 && retry < config.picture.retry_on_error) {
                        photoboothTools.console.logDev(
                            'ERROR: Taking picture failed. Retrying. Retry: ' +
                                retry +
                                ' / ' +
                                config.picture.retry_on_error
                        );
                        api.retryTakePic(retry);
                    } else {
                        api.errorPic(result);
                    }
                } catch (error) {
                    photoboothTools.console.log('Unexpected error in .fail block', error);
                    api.errorPic({ error: error.message || 'An unexpected error occurred during failure handling' });
                }
            });
    };

    api.callTakeVideoApi = function (data) {
        if (config.video.animation) {
            videoAnimation.show();
        }
        startTime = new Date().getTime();
        photoboothTools
            .ajaxWithCsrf({
                url: environment.publicFolders.api + '/capture.php',
                method: 'POST',
                data: data,
                timeout: 25000
            })
            .done(async (result) => {
                try {
                    api.cheese.destroy();
                    if (config.video.animation) {
                        videoAnimation.hide();
                    }
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.log('Took ' + data.style, result);
                    photoboothTools.console.logDev('Taking video took ' + totalTime + 'ms');
                    imgFilter = config.filters.defaults;
                    $('#filternav .sidenav-list-item--active').removeClass('sidenav-list-item--active');
                    $('.sidenav-list-item[data-filter="' + imgFilter + '"]').addClass('sidenav-list-item--active');

                    if (result.error) {
                        api.errorPic(result);
                    } else {
                        api.processVideo(result);
                    }
                } catch (error) {
                    photoboothTools.console.log('callTakeVideoApi.done: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing video result' });
                }
            })
            .fail(function (xhr, status, result) {
                try {
                    if (photoboothTools.isCsrfErrorResponse(xhr)) {
                        photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/capture.php');
                        return;
                    }
                    api.cheese.destroy();
                    if (result === null || result === undefined || typeof result === 'string') {
                        result = { error: result || 'Unexpected error: result is null or undefined' };
                    } else if (!result.error) {
                        result.error = 'Unknown error occurred';
                    }
                    api.errorPic(result);
                } catch (error) {
                    photoboothTools.console.log('Unexpected error in .fail block', error);
                    api.errorPic({ error: error.message || 'An unexpected error occurred during failure handling' });
                }
            });
    };

    api.errorPic = function (data) {
        setTimeout(function () {
            try {
                api.cheese.destroy();
                api.shutter.destroy();
                setFiltersEnabled(true);

                loaderMessage.empty();
                loaderButtonBar.empty();
                photoboothPreview.stopVideo(false);
                previewVideo.hide();
                videoSensor.hide();
                previewFrameCollage.hide();
                previewFramePicture.hide();
                if (config.video.animation) {
                    videoAnimation.hide();
                }
                loaderMessage.addClass('stage-message--error');
                loaderMessage.append($('<p>').text(photoboothTools.getTranslation('error')));
                photoboothTools.console.log('An error occurred:', data.error);
                if (config.dev.loglevel > 1) {
                    loaderMessage.append($('<p>').text(data.error));
                }
                api.takingPic = false;
                remoteBuzzerClient.inProgress(false);
                photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);
            } catch (e) {
                photoboothTools.console.log('errorPic: exception during cleanup:', e);
                api.takingPic = false;
            }

            if (config.dev.reload_on_error) {
                try {
                    loaderMessage.append($('<p>').text(photoboothTools.getTranslation('auto_reload')));
                } catch {
                    // ignore UI update failure
                }
                setTimeout(function () {
                    photoboothTools.reloadPage();
                }, notificationTimeout || 5000);
            } else {
                const reloadButton = $('<button type="button" class="button rotaryfocus">');
                reloadButton.append(
                    '<span class="button--icon">' + photoboothTools.renderIcon(config.icons.refresh) + '</span>'
                );
                photoboothTools.renderLucideIcons(reloadButton[0]);
                reloadButton.append(
                    '<span class="button--label">' + photoboothTools.getTranslation('reload') + '</span>'
                );
                reloadButton.appendTo(loaderButtonBar).on('click', () => {
                    photoboothTools.reloadPage();
                });
            }
        }, 500);
    };

    api.processPic = function (result) {
        const collageLayout = api.collageLayout;
        startTime = new Date().getTime();
        loader.addClass('stage--active');
        startPage.removeClass('stage--active');
        resultPage.removeClass('stage--active');
        setFiltersEnabled(false);
        loaderMessage.html(
            photoboothTools.renderIcon(config.icons.spinner, '', { spin: true }) +
                '<br>' +
                (api.photoStyle === PhotoStyle.COLLAGE
                    ? photoboothTools.getTranslation('busyCollage')
                    : photoboothTools.getTranslation('busy'))
        );
        photoboothTools.renderLucideIcons(loaderMessage[0]);

        if (
            (api.photoStyle === PhotoStyle.PHOTO || api.photoStyle === PhotoStyle.CUSTOM) &&
            config.picture.preview_before_processing
        ) {
            const tempImageUrl = environment.publicFolders.tmp + '/' + result.file;
            const preloadImage = new Image();
            preloadImage.onload = () => {
                loader.css('background-image', `url(${tempImageUrl})`);
                loader.addClass('showBackgroundImage');
            };
            preloadImage.src = tempImageUrl;
        }

        photoboothTools
            .ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/applyEffects.php',
                data: {
                    file: result.file,
                    filter: imgFilter,
                    style: api.photoStyle,
                    collageLayout,
                    collageLimit: api.collageLimit
                }
            })
            .done((data) => {
                try {
                    setFiltersEnabled(true);
                    photoboothTools.console.log(api.photoStyle + ' processed', data);
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.logDev(
                        'Processing ' + api.photoStyle + ' took ' + totalTime + 'ms for filter `' + imgFilter + '`'
                    );
                    photoboothTools.console.logDev('Images:', data.images);

                    if (config.get_request.processed) {
                        const getUrl = config.get_request.server + '/' + api.photoStyle;
                        photoboothTools.getRequest(getUrl);
                    }

                    api.remoteUploadFiles = data.error ? [] : data.remoteUploads || [];
                    if (api.remoteUploadFiles.length > 0) {
                        api.triggerRemoteUpload(api.remoteUploadFiles);
                    }

                    if (data.error) {
                        api.errorPic(data);
                    } else if (api.photoStyle === PhotoStyle.CHROMA) {
                        api.renderChroma(data.file);
                    } else {
                        api.renderPic(data.file, data.images, { collageLayout });
                    }
                } catch (error) {
                    photoboothTools.console.log('processPic.success: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing picture' });
                }
            })
            .fail((jqXHR, textStatus) => {
                if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/applyEffects.php');
                    return;
                }
                setFiltersEnabled(true);
                api.errorPic({
                    error: 'Request failed: ' + textStatus
                });
            });
    };

    api.processVideo = function (result) {
        startTime = new Date().getTime();
        // videos are not uploaded to the remote storage
        api.remoteUploadFiles = [];

        videoSensor.hide();
        previewVideo.hide();
        videoBackground.hide();
        loader.css('--stage-background', 'var(--background-countdown-color)');
        loaderMessage.html(
            photoboothTools.renderIcon(config.icons.spinner, '', { spin: true }) +
                '<br>' +
                photoboothTools.getTranslation('busyVideo')
        );
        photoboothTools.renderLucideIcons(loaderMessage[0]);

        photoboothTools
            .ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/applyVideoEffects.php',
                data: {
                    file: result.file
                }
            })
            .done((data) => {
                try {
                    photoboothTools.console.log('video processed', data);
                    endTime = new Date().getTime();
                    totalTime = endTime - startTime;
                    photoboothTools.console.logDev('Processing video took ' + totalTime + 'ms');
                    photoboothTools.console.logDev('Video:', data.file);

                    if (config.get_request.processed) {
                        const getUrl = config.get_request.server + '/video';
                        photoboothTools.getRequest(getUrl);
                    }

                    if (data.error) {
                        api.errorPic(data);
                    } else {
                        // if collage exists: render the result for the collage image and overlay the video over the image
                        const collage = data.file + '-collage.jpg';
                        const filename = data.images.includes(collage) ? collage : data.file;
                        api.renderPic(filename, data.images);
                        const file = environment.publicFolders.images + '/' + data.file;
                        if (!config.video.collage_only) {
                            if (config.video.gif) {
                                resultVideo.attr('src', file);
                            } else {
                                const source = document.createElement('source');
                                source.setAttribute('src', file);
                                source.setAttribute('type', 'video/mp4');
                                resultVideo.append(source);
                                resultVideo.get(0).play();
                            }
                            resultVideo.show();
                            if (config.video.qr) {
                                resultVideoQR.attr(
                                    'src',
                                    environment.publicFolders.api + '/qrcode.php?filename=' + data.file
                                );
                                resultVideoQR.show();
                            }
                        }
                    }
                } catch (error) {
                    photoboothTools.console.log('processVideo.success: unexpected error:', error);
                    api.errorPic({ error: error.message || 'Unexpected error processing video' });
                }
            })
            .fail((jqXHR, textStatus) => {
                if (photoboothTools.isCsrfErrorResponse(jqXHR)) {
                    photoboothTools.handleCsrfMismatch(environment.publicFolders.api + '/applyVideoEffects.php');
                    return;
                }
                api.errorPic({
                    error: 'Request failed: ' + textStatus
                });
            });
    };

    api.renderChroma = function (filename) {
        api.filename = filename;

        if (config.keying.show_all) {
            api.addImage(filename);
        }

        startPage.removeClass('stage--active');
        loader.removeClass('stage--active');
        resultPage.addClass('stage--active');

        const chromaimage = environment.publicFolders.keying + '/' + filename;
        processChromaImage(chromaimage, true, filename);
        rotaryController.focusSet(resultPage);

        api.takingPic = false;
        remoteBuzzerClient.inProgress(false);
        photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

        api.resetTimeOut();
    };

    api.showMailForm = function (image) {
        photoboothTools.modal.open('mail');
        const body = photoboothTools.modal.element.querySelector('.modal-body');
        const buttonbar = photoboothTools.modal.element.querySelector('.modal-buttonbar');

        // Text
        const text = document.createElement('p');
        text.textContent = config.mail.send_all_later
            ? photoboothTools.getTranslation('insertMailToDB')
            : photoboothTools.getTranslation('insertMail');
        body.appendChild(text);

        // Form
        const form = document.createElement('form');
        form.id = 'send-mail-form';
        form.classList.add('form');
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            const existingMessage = form.querySelector('#send-mail-message');
            if (existingMessage) {
                existingMessage.remove();
            }
            const message = document.createElement('div');
            message.id = 'send-mail-message';
            message.classList.add('form-message');
            form.appendChild(message);
            if (submitButton && submitButton.isConnected) {
                submitButton.disabled = true;
            }
            const fd = new FormData(form);
            if (typeof csrf !== 'undefined') {
                fd.append(csrf.key, csrf.token);
            }
            pendingMailRequests++;
            fetch(environment.publicFolders.api + '/sendPic.php', {
                method: 'post',
                body: fd
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.success) {
                        if (recipientInput && recipientInput.isConnected) {
                            recipientInput.value = '';
                        }
                        if (message && message.isConnected) {
                            message.classList.add('text-success');
                            if (data.saved) {
                                message.textContent = photoboothTools.getTranslation('mailSaved');
                            } else {
                                message.textContent = photoboothTools.getTranslation('mailSent');
                            }
                        }
                    } else if (message && message.isConnected) {
                        message.classList.add('text-danger');
                        message.textContent = data.error;
                    }
                })
                .catch(() => {
                    if (message && message.isConnected) {
                        message.classList.add('text-danger');
                        message.textContent = photoboothTools.getTranslation('mailError');
                    }
                })
                .finally(() => {
                    pendingMailRequests = Math.max(0, pendingMailRequests - 1);
                    if (submitButton && submitButton.isConnected) {
                        submitButton.disabled = false;
                    }
                });
        });
        body.appendChild(form);

        // Image
        const imageInput = document.createElement('input');
        imageInput.type = 'hidden';
        imageInput.name = 'image';
        imageInput.value = image;
        form.appendChild(imageInput);

        // Recipient
        const recipientInput = document.createElement('input');
        recipientInput.classList.add('form-input');
        recipientInput.id = 'send-mail-recipient';
        recipientInput.type = 'text';
        recipientInput.name = 'recipient';
        recipientInput.addEventListener('focusin', (event) => {
            // workaround for photoswipe blocking input
            event.stopImmediatePropagation();
        });
        form.appendChild(recipientInput);

        if (config.mail.virtualKeyboard) {
            virtualKeyboard.initialize(config.mail.keyboardLayout, '#send-mail-recipient', '#send-mail-form');
        }

        // Submit
        const submitLabel = config.mail.send_all_later
            ? photoboothTools.getTranslation('add')
            : photoboothTools.getTranslation('send');
        const submitButton = photoboothTools.button.create(submitLabel, 'fa fa-check', 'primary', 'modal-');
        submitButton.id = 'send-mail-submit';
        submitButton.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();

            if (typeof form.requestSubmit === 'function') {
                form.requestSubmit();
            } else {
                const tmpSubmit = document.createElement('button');
                tmpSubmit.type = 'submit';
                tmpSubmit.style.display = 'none';
                form.appendChild(tmpSubmit);
                tmpSubmit.click();
                form.removeChild(tmpSubmit);
            }
        });
        buttonbar.insertBefore(submitButton, buttonbar.firstChild);
    };

    api.showQrCode = function (filename) {
        if (!config.qr.enabled) {
            return;
        }

        photoboothTools.modal.open();
        const body = photoboothTools.modal.element.querySelector('.modal-body');

        const image = document.createElement('img');
        image.src = environment.publicFolders.api + '/qrcode.php?filename=' + filename;
        body.appendChild(image);

        const qrHelpText = config.qr.custom_text
            ? config.qr.text
            : photoboothTools.getTranslation('qrHelp') + '<br><b>' + config.webserver.ssid + '</b>';
        const text = document.createElement('p');
        text.innerHTML = qrHelpText;
        body.appendChild(text);

        if (config.ftp.enabled && config.ftp.url.trim()) {
            const uploadStatus = document.createElement('p');
            uploadStatus.setAttribute('role', 'status');
            body.appendChild(uploadStatus);
            pollRemoteUpload(filename, uploadStatus, (status) => {
                uploadStatus.textContent = status ? photoboothTools.getTranslation(status) : '';
            });
        }
    };

    let renderToken = 0;

    api.cancelRenderPic = function () {
        renderToken += 1;
    };

    api.renderPic = function (filename, files, options = {}) {
        const currentRenderToken = ++renderToken;
        api.filename = filename;

        const aiBar = document.querySelector('[data-ai-theme-bar]');
        const aiAutoForStyle =
            aiBar !== null &&
            aiBar.getAttribute('data-auto-apply') === '1' &&
            ((api.photoStyle === 'collage' && aiBar.getAttribute('data-enable-collage') === '1') ||
                ((api.photoStyle === '' || api.photoStyle === 'photo') &&
                    aiBar.getAttribute('data-enable-picture') !== '0'));
        const deferAutoPrintForAi = !options.fromAi && aiAutoForStyle && !photoboothTools.isVideoFile(filename);

        const shouldAutoPrint = config.print.auto && config.filters.enabled === false && !options.skipAutoPrint;
        const printResult = (printFile = filename) => {
            setTimeout(function () {
                photoboothTools.printImage(printFile, 1, () => {
                    remoteBuzzerClient.inProgress(false);
                });
            }, config.print.auto_delay);
        };
        if (shouldAutoPrint && !deferAutoPrintForAi) {
            printResult();
        }

        buttonPrint.off('click').on('click', async (event) => {
            event.preventDefault();
            event.stopPropagation();

            const copies = config.print.max_multi === 1 ? 1 : await photoboothTools.askCopies();

            if (copies && !isNaN(copies)) {
                photoboothTools.printImage(filename, copies, () => {
                    remoteBuzzerClient.inProgress(false);
                    buttonPrint.trigger('blur');
                });
            }
        });

        resultPage
            .find('[data-command="qrbtn"]')
            .off('click')
            .on('click', (event) => {
                event.preventDefault();
                api.showQrCode(filename);
            });

        let deletePending = false;
        resultPage
            .find('.deletebtn')
            .off('click')
            .on('click', async (ev) => {
                ev.preventDefault();
                if (deletePending || api.resultDeletePending) {
                    return;
                }
                deletePending = true;

                const really = config.delete.no_request
                    ? true
                    : await photoboothTools.confirm(
                          filename + ' ' + photoboothTools.getTranslation('really_delete_image')
                      );
                if (!really || api.filename !== filename || resultPage.attr('data-img') !== filename) {
                    deletePending = false;
                    buttonDelete.trigger('blur');
                    return;
                }
                if (options.onDeleted) {
                    api.resultDeletePending = true;
                    api.resetTimeOut();
                    api.deleteImage(
                        filename,
                        (data) => {
                            deletePending = false;
                            api.resultDeletePending = false;
                            if (data.success || data.deletedImages?.includes(filename)) {
                                const href = new URL(
                                    environment.publicFolders.images + '/' + filename,
                                    document.baseURI
                                ).href;
                                galimages
                                    .children('a')
                                    .filter((_, tile) => tile.href === href)
                                    .remove();
                                options.onDeleted();
                            }
                        },
                        { stayOnPage: true }
                    );
                } else {
                    files.forEach(function (file, index, array) {
                        photoboothTools.console.logDev('Index:', index);
                        photoboothTools.console.logDev('Array:', array);
                        api.deleteImage(file, () => {
                            return;
                        });
                    });
                    setTimeout(function () {
                        photoboothTools.reloadPage();
                    }, notificationTimeout);
                }
            });

        const isVideo = photoboothTools.isVideoFile(filename);
        const cacheQuery = options.cacheKey ? '&v=' + encodeURIComponent(options.cacheKey) : '';
        const imageUrl = isVideo
            ? environment.publicFolders.api + '/qrcode.php?filename=' + filename
            : environment.publicFolders.images + '/' + filename + '?filter=' + imgFilter + cacheQuery;

        const preloadImage = new Image();
        const finishRender = () => {
            if (currentRenderToken !== renderToken) {
                return;
            }
            startPage.removeClass('stage--active');

            resultPage.css({
                '--stage-background-image': `url(${imageUrl})`
            });
            api.resultFiles = files;
            api.resultCollageLayout = options.collageLayout;
            api.resultAiAutoPrint = shouldAutoPrint && deferAutoPrintForAi ? printResult : null;
            resultPage.attr('data-img', filename);
            resultPage.attr('data-style', api.photoStyle || '');
            resultPage.addClass('stage--active');

            loader.removeClass('stage--active showBackgroundImage');
            loader.css('background-image', '');
            options.onReady?.();

            if (config.qr.enabled && config.qr.result != 'hidden') {
                if (document.getElementById('resultQR')) {
                    document.getElementById('resultQR').remove();
                }
                const qrWrapper = document.createElement('div');
                qrWrapper.id = 'resultQR';
                qrWrapper.setAttribute('class', 'stage-code ' + config.qr.result);
                qrWrapper.style.display = 'none';

                const qrResultImage = document.createElement('img');
                qrResultImage.addEventListener('load', () => {
                    qrWrapper.style.display = '';
                    if (qrStatus) {
                        pollRemoteUpload(filename, qrStatus, (status) => {
                            qrStatus.hidden = !status;
                            if (!status) {
                                return;
                            }
                            const failed = status === 'remoteUploadFailed';
                            const done = status === 'remoteUploadDone';
                            qrStatus.classList.toggle('status--failed', failed);
                            qrStatus.classList.toggle('status--done', done);
                            qrStatus.innerHTML = failed
                                ? photoboothTools.renderIcon(config.icons.admin_save_error)
                                : done
                                  ? photoboothTools.renderIcon(config.icons.admin_save_success)
                                  : photoboothTools.renderIcon(config.icons.spinner, '', { spin: true });
                            photoboothTools.renderLucideIcons(qrStatus);
                            qrStatus.title = photoboothTools.getTranslation(status);
                            qrStatus.setAttribute('aria-label', qrStatus.title);
                        });
                    }
                });
                qrResultImage.addEventListener('error', () => qrWrapper.remove());

                qrResultImage.alt = 'QR-Code';
                qrResultImage.classList.add('stage-code__image');
                qrWrapper.append(qrResultImage);

                const qrShortText = config.qr.short_text;
                if (qrShortText && qrShortText.length > 0) {
                    const qrCaption = document.createElement('p');
                    qrCaption.classList.add('stage-code__caption');
                    qrCaption.textContent = qrShortText;
                    qrWrapper.append(qrCaption);
                }

                let qrStatus;
                if (
                    config.ftp.enabled &&
                    config.ftp.url.trim() &&
                    (options.fromAi || api.remoteUploadFiles.includes(filename))
                ) {
                    qrStatus = document.createElement('span');
                    qrStatus.id = 'qrUploadStatus';
                    qrStatus.classList.add('stage-code__status');
                    qrStatus.setAttribute('role', 'img');
                    qrStatus.innerHTML = photoboothTools.renderIcon(config.icons.spinner, '', { spin: true });
                    photoboothTools.renderLucideIcons(qrStatus);
                    qrStatus.title = photoboothTools.getTranslation('remoteUploadPending');
                    qrStatus.setAttribute('aria-label', qrStatus.title);
                    qrWrapper.append(qrStatus);
                }
                resultPage.append(qrWrapper);
                qrResultImage.src = environment.publicFolders.api + '/qrcode.php?filename=' + filename;
            }

            if (!$('.sidenav.sidenav--open').length && !$('#aiThemeModal:not(.is-hidden)').length) {
                rotaryController.focusSet(resultPage);
            }

            if (!isVideo) {
                api.addImage(filename, preloadImage, options.cacheKey);
            }
        };

        preloadImage.onload = () => {
            preloadImage.onload = null;
            preloadImage.onerror = null;
            if (typeof preloadImage.decode === 'function') {
                preloadImage.decode().then(finishRender, finishRender);
            } else {
                finishRender();
            }
        };

        preloadImage.onerror = () => {
            if (currentRenderToken !== renderToken) {
                return;
            }
            options.onError?.();
            api.errorPic({ error: 'Failed to load result image: ' + filename });
        };
        preloadImage.src = imageUrl;

        api.takingPic = false;
        remoteBuzzerClient.inProgress(false);
        photoboothTools.console.logDev('Taking picture in progress: ' + api.takingPic);

        api.resetTimeOut();

        if (config.commands.preview && !config.preview.bsm) {
            photoboothTools.console.logDev('Preview: core: start video from api.renderPic');
            photoboothPreview.startVideo(CameraDisplayMode.INIT);
        }

        if (config.commands.post_photo && !options.skipPostCommand) {
            api.shellCommand('post-command', filename);
        }

        api.screensaver.resetTimer();
    };

    api.addImage = function (imageName, loadedImage, cacheKey, onComplete) {
        if (!config.gallery.enabled) {
            onComplete?.(null);
            return;
        }
        const imageUrl = environment.publicFolders.images + '/' + imageName;
        const useThumb = config.gallery.use_thumb;
        const version = cacheKey ? '?v=' + encodeURIComponent(cacheKey) : '';
        const imageLoadUrl = imageUrl + version;
        const thumbUrl = useThumb ? environment.publicFolders.thumbs + '/' + imageName + version : imageLoadUrl;
        const load = Symbol();
        pendingGalleryImages.set(imageName, load);

        if (loadedImage) {
            loadThumbnail(loadedImage);
        } else {
            const image = new Image();
            image.addEventListener('load', () => loadThumbnail(image), { once: true });
            image.addEventListener('error', handleLoadError, { once: true });
            image.src = imageLoadUrl;
        }

        function finishLoad() {
            if (pendingGalleryImages.get(imageName) !== load) {
                return false;
            }
            pendingGalleryImages.delete(imageName);
            return true;
        }

        function handleLoadError() {
            finishLoad();
            onComplete?.(null);
        }

        function loadThumbnail(image) {
            if (!useThumb) {
                appendGalleryImage(image, image);
                return;
            }

            const thumbnail = new Image();
            thumbnail.addEventListener('load', () => appendGalleryImage(image, thumbnail), { once: true });
            thumbnail.addEventListener('error', handleLoadError, { once: true });
            thumbnail.src = thumbUrl;
        }

        function appendGalleryImage(image, thumbnail) {
            if (!finishLoad()) {
                onComplete?.(null);
                return;
            }
            // Use the image's natural dimensions (like v4) so PhotoSwipe
            // fits it to the viewport in fullscreen instead of capping it
            // to the gallery thumbnail size.
            const bigSizeW = image.width;
            const bigSizeH = image.height;
            const bigSize = bigSizeW + 'x' + bigSizeH;

            const linkElement = $('<a>').html(thumbnail);

            linkElement.attr('class', 'gallery-list-item rotaryfocus');
            linkElement.attr('data-size', bigSize);
            linkElement.attr('data-pswp-width', bigSizeW);
            linkElement.attr('data-pswp-height', bigSizeH);
            linkElement.attr('href', imageUrl);
            if (version) {
                linkElement.attr('data-pswp-src', imageUrl + version);
            }
            linkElement.attr('data-med', thumbUrl);
            linkElement.attr('data-med-size', thumbnail.width + 'x' + thumbnail.height);

            const galleryHref = linkElement.prop('href');
            const existingTiles = galimages.children('a').filter((_, tile) => tile.href === galleryHref);
            if (existingTiles.length) {
                existingTiles.first().replaceWith(linkElement);
                existingTiles.slice(1).remove();
            } else if (config.gallery.newest_first) {
                linkElement.prependTo(galimages);
            } else {
                linkElement.appendTo(galimages);
            }

            galimages.children().not('a').remove();
            onComplete?.(linkElement[0]);
        }
    };

    api.openGallery = function () {
        if (config.gallery.scrollbar) {
            gallery.addClass('scrollbar');
        }

        gallery.addClass('gallery--open');
        photoboothTools.refreshGalleryPrintCount();
        photoboothTools.refreshGalleryAiCount();

        startGalleryAutoClose();

        setTimeout(() => {
            gallery.find('.gallery__inner').show();
            rotaryController.focusSet(gallery);
        }, 300);
    };

    api.closeGallery = function () {
        const wasOpen = gallery.hasClass('gallery--open');
        stopGalleryAutoClose();

        if (wasOpen) {
            photoboothTools.modal.close();
            document.querySelectorAll('dialog.dialog[open]:not(.print-pin-dialog)').forEach((dialog) => {
                dialog.dispatchEvent(new Event('cancel'));
            });
        }

        if (typeof globalGalleryHandle !== 'undefined') {
            if (globalGalleryHandle.pswp) {
                globalGalleryHandle.pswp.close();
            }
        }

        gallery.find('.gallery__inner').hide();
        gallery.removeClass('gallery--open');

        if (resultPage.is(':visible')) {
            rotaryController.focusSet(resultPage);
        } else if (startPage.is(':visible')) {
            rotaryController.focusSet(startPage);
        }
    };

    api.deleteImage = function (imageName, cb, { stayOnPage = false } = {}) {
        const reloadMsg = stayOnPage ? '' : '</br>' + photoboothTools.getTranslation('auto_reload');
        const errorMsg = photoboothTools.getTranslation('error') + reloadMsg;
        $.ajax({
            url: environment.publicFolders.api + '/deletePhoto.php',
            method: 'POST',
            data: {
                file: imageName,
                [csrf.key]: csrf.token
            },
            success: (data) => {
                const deletedImages = data.deletedImages ?? (data.success ? [imageName] : []);
                deletedImages.forEach((filename) => pendingGalleryImages.delete(filename));
                if (deletedImages.length > 0) {
                    api.triggerRemoteUpload();
                }
                if (data.success) {
                    const msg = data.file + ' ' + photoboothTools.getTranslation('deleted_successfully') + reloadMsg;
                    photoboothTools.console.log('Deleted ' + data.file);
                    photoboothTools.overlay.showSuccess(msg);
                } else {
                    photoboothTools.console.log('Error while deleting ' + data.file);
                    photoboothTools.console.log('Failed: ' + data.failed);
                    photoboothTools.overlay.showError(errorMsg);
                }
                setTimeout(() => photoboothTools.overlay.close(), notificationTimeout);
                cb(data);
            },
            error: (jqXHR, textStatus) => {
                photoboothTools.console.log('Error while deleting image: ', textStatus);
                photoboothTools.overlay.showError(errorMsg);
                if (stayOnPage) {
                    setTimeout(() => photoboothTools.overlay.close(), notificationTimeout);
                    cb({ success: false });
                } else {
                    setTimeout(() => photoboothTools.reloadPage(), notificationTimeout);
                }
            }
        });
    };

    let remoteUploadZeroDrains = 0;

    api.triggerRemoteUpload = function (files = []) {
        if (!config.ftp.enabled) {
            return;
        }
        if (remoteUploadRequest) {
            pendingRemoteUpload = [...new Set([...(pendingRemoteUpload || []), ...files])];
            return;
        }
        const ajaxTimeoutMs = Math.max(60000, ((Number(config.ftp.timeout) || 30) + 30) * 1000);
        let shouldContinue = false;
        remoteUploadRequest = photoboothTools.ajaxWithCsrf({
            method: 'POST',
            url: environment.publicFolders.api + '/remoteStorageUpload.php',
            data: { files: files.join(',') },
            timeout: ajaxTimeoutMs
        });
        remoteUploadRequest
            .done((result) => {
                if (result?.more && !result?.paused && !result?.running && !result?.skipped) {
                    remoteUploadZeroDrains = result?.drained > 0 ? 0 : remoteUploadZeroDrains + 1;
                    shouldContinue = remoteUploadZeroDrains < 2;
                } else {
                    remoteUploadZeroDrains = 0;
                }
            })
            .fail(() => {
                remoteUploadZeroDrains = 0;
            })
            .always(() => {
                remoteUploadRequest = null;
                if (pendingRemoteUpload !== null || shouldContinue) {
                    const nextFiles = pendingRemoteUpload || [];
                    pendingRemoteUpload = null;
                    api.triggerRemoteUpload(nextFiles);
                }
            });
    };

    function pollRemoteUpload(file, element, setStatus) {
        const statusUrl =
            environment.publicFolders.api + '/remoteStorageUpload.php?status&files=' + encodeURIComponent(file);
        const poll = () => {
            if (!element.isConnected) {
                return;
            }

            let finished = false;
            $.getJSON(statusUrl)
                .done((result) => {
                    const state = result.files[file]?.status;
                    const pending = state === 'pending' || state === 'uploading';
                    finished = !pending && state !== 'failed';
                    setStatus(
                        pending
                            ? 'remoteUploadPending'
                            : state === 'done'
                              ? 'remoteUploadDone'
                              : state === 'failed'
                                ? 'remoteUploadFailed'
                                : ''
                    );
                })
                .always(() => {
                    if (!finished) {
                        setTimeout(poll, 2000);
                    }
                });
        };

        poll();
    }

    $('.imageFilter').on('click', function (e) {
        e.preventDefault();
        api.navbar.toggle();
    });

    $('.sidenav-list-item[data-filter]').on('click', function () {
        if (isProcessingEffects) {
            photoboothTools.console.logDev('Ignoring filter click: processing in progress.');
            return;
        }
        filternav.find('.sidenav-list-item--active').removeClass('sidenav-list-item--active');
        $(this).addClass('sidenav-list-item--active');

        imgFilter = $(this).data('filter');
        const result = { file: resultPage.attr('data-img') };

        photoboothTools.console.logDev('Applying filter: ' + imgFilter, result);

        api.processPic(result);

        rotaryController.focusSet(filternav);
    });

    $('.takePic, .newpic').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.PHOTO);
        $(this).trigger('blur');
    });

    $('.takeCollage, .newcollage').on('click', function (e) {
        e.preventDefault();
        if (config.collage.enabled && config.collage.allow_selection && $('#collageSelectorModal').length) {
            $('#collageSelectorModal').data('pending-start', true);
            $('#collageSelectorModal').removeClass('hidden').attr('aria-hidden', 'false');
            $(this).trigger('blur');
            return;
        }
        api.thrill(PhotoStyle.COLLAGE);
        $(this).trigger('blur');
    });

    $('.takeCustom, .newcustom').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.CUSTOM);
        $(this).trigger('blur');
    });

    $('.takeVideo, .newVideo').on('click', function (e) {
        e.preventDefault();
        api.thrill(PhotoStyle.VIDEO);
        $(this).trigger('blur');
    });

    $('[data-command="sidenav-close"]').on('click', function (e) {
        e.preventDefault();
        api.navbar.close();
        rotaryController.focusSet(resultPage);
    });

    $('.gallery-button, .gallerybtn').on('click', function (e) {
        e.preventDefault();
        api.navbar.close();
        api.openGallery($(this));
    });

    $('[data-command="gallery__refresh"]').on('click', function (e) {
        e.preventDefault();
        photoboothTools.reloadPage();
    });

    $('[data-command="gallery__close"]').on('click', function (e) {
        e.preventDefault();
        api.closeGallery();
    });

    $('.mailbtn').on('click touchstart', function (e) {
        e.preventDefault();
        e.stopPropagation();
        const img = resultPage.attr('data-img');
        api.showMailForm(img);
    });

    resultPage.on('click', function () {
        if (!filternav.hasClass('sidenav--open')) {
            rotaryController.focusSet(resultPage);
        }
    });

    $('.homebtn').on('click', function (e) {
        e.preventDefault();
        e.stopPropagation();

        photoboothTools.reloadPage();
        rotaryController.focusSet(startPage);
    });

    if (screensaverEnabled) {
        $(document).on('click touchstart keydown mousemove', function () {
            api.screensaver.resetTimer();
        });

        screensaverOverlay.on('click touchstart', function (e) {
            e.preventDefault();
            api.screensaver.resetTimer();
        });
    }

    $('.cups-button').on('click', function (ev) {
        ev.preventDefault();

        const url = `http://${location.hostname}:631/jobs/`;
        const features = 'width=1024,height=600,left=0,top=0,screenX=0,screenY=0,resizable=NO,scrollbars=NO';

        window.open(url, 'newwin', features);
    });

    $('.print-unlock-button').on('click', async function (e) {
        e.preventDefault();
        const requiresPin = config.print.unlock_requires_pin;
        const notice = config.print.unlock_notice;
        if (!requiresPin && notice && !(await photoboothTools.confirm(notice))) {
            return;
        }

        const pin = requiresPin ? await photoboothTools.askPrintUnlockPin(notice) : '';
        if (pin === null) {
            return;
        }

        photoboothTools.overlay.showWaiting(photoboothTools.getTranslation('wait_message'));
        try {
            const data = await photoboothTools.ajaxWithCsrf({
                method: 'POST',
                url: environment.publicFolders.api + '/printDB.php',
                data: { action: 'unlockPrint', pin }
            });
            if (data.success) {
                photoboothTools.overlay.showSuccess(photoboothTools.getTranslation('success'));
                $(this).addClass('hidden');
                if (gallery.hasClass('gallery--open')) {
                    photoboothTools.refreshGalleryPrintCount();
                    photoboothTools.refreshGalleryAiCount();
                }
            } else {
                photoboothTools.overlay.showError(photoboothTools.getTranslation('error'));
            }
        } catch (xhr) {
            const error = xhr.responseJSON?.error;
            const pinErrors = ['print_unlock_pin_invalid', 'print_unlock_pin_throttled'];
            photoboothTools.overlay.showError(
                photoboothTools.getTranslation(pinErrors.includes(error) ? error : 'error')
            );
        }
        setTimeout(() => photoboothTools.overlay.close(), 2000);
    });

    api.handleButtonPressWhileTakingPic = function () {
        if (api.nextCollageNumber > 0) {
            const btnCollageNext = $('#btnCollageNext');
            const btnCollageProcess = $('#btnCollageProcess');
            if (btnCollageNext.length) {
                photoboothTools.console.logDev('Next collage image triggered by keypress.');
                btnCollageNext.trigger('click');
            } else if (btnCollageProcess.length) {
                photoboothTools.console.logDev('Processing collage triggered by keypress.');
                btnCollageProcess.trigger('click');
            } else {
                photoboothTools.console.logDev('Taking picture already in progress!');
            }
        } else {
            photoboothTools.console.logDev('Taking picture already in progress!');
        }
    };

    $(document).on('keyup', function (ev) {
        if (api.isTimeOutPending()) {
            if (typeof onStandaloneGalleryView !== 'undefined' || startPage.is(':visible')) {
                clearTimeout(timeOut);
                photoboothTools.console.logDev('Timeout for auto reload cleared.');
            } else {
                api.resetTimeOut();
            }
        }

        if (config.selfie_mode) {
            return;
        }

        if (typeof onStandaloneGalleryView === 'undefined' && typeof onCaptureChromaView === 'undefined') {
            if (
                (config.picture.key && parseInt(config.picture.key, 10) === ev.keyCode) ||
                (config.collage.key && parseInt(config.collage.key, 10) === ev.keyCode) ||
                (config.custom.key && parseInt(config.custom.key, 10) === ev.keyCode)
            ) {
                if (api.takingPic) {
                    api.handleButtonPressWhileTakingPic();

                    return;
                }
                api.closeGallery();
            } else if (config.print.from_result && config.print.key && parseInt(config.print.key, 10) === ev.keyCode) {
                if (photoboothTools.isPrinting) {
                    photoboothTools.console.log('Printing already in progress!');
                } else {
                    buttonPrint.trigger('click');
                }

                return;
            } else {
                return;
            }

            // picture
            if (config.picture.key && parseInt(config.picture.key, 10) === ev.keyCode) {
                if (config.picture.enabled) {
                    api.thrill(PhotoStyle.PHOTO);
                } else {
                    photoboothTools.console.logDev(
                        'Picture key pressed, but taking pictures disabled. Please enable picture in your config.'
                    );
                }
            }

            // collage
            if (config.collage.key && parseInt(config.collage.key, 10) === ev.keyCode) {
                if (config.collage.enabled) {
                    api.thrill(PhotoStyle.COLLAGE);
                } else {
                    photoboothTools.console.logDev(
                        'Collage key pressed, but Collage disabled. Please enable collage in your config.'
                    );
                }
            }

            // custom
            if (config.custom.key && parseInt(config.custom.key, 10) === ev.keyCode) {
                if (config.custom.enabled) {
                    api.thrill(PhotoStyle.CUSTOM);
                } else {
                    photoboothTools.console.logDev(
                        'Custom key pressed, but custom action disabled. Please enable custom action in your config.'
                    );
                }
            }
        }
    });

    $(document).on('click', function () {
        if (api.isTimeOutPending()) {
            if (typeof onStandaloneGalleryView !== 'undefined' || startPage.is(':visible')) {
                clearTimeout(timeOut);
                photoboothTools.console.logDev('Timeout for auto reload cleared.');
            } else {
                api.resetTimeOut();
            }
        }
    });

    // Disable Right-Click
    if (config.dev.loglevel > 0) {
        $(this).on('contextmenu', function (e) {
            e.preventDefault();
        });
    }

    if (
        typeof onStandaloneGalleryView === 'undefined' &&
        typeof onCaptureChromaView === 'undefined' &&
        config.collage.enabled &&
        config.collage.allow_selection
    ) {
        const collageModal = $('#collageSelectorModal');
        const closeBtn = $('#collageSelectorClose');
        const optionButtons = $('.collageSelector__option');

        // Move modal to body so it isn't hidden by stage visibility
        if (collageModal.length) {
            $('body').append(collageModal.detach());
        }

        const setSelection = (layout, limit) => {
            api.collageLayout = layout;
            api.collageLimit = parseInt(limit, 10);
        };

        const closeModal = () => {
            collageModal.addClass('hidden');
            collageModal.attr('aria-hidden', 'true');
        };

        closeBtn.on('click', closeModal);

        optionButtons.on('click', function () {
            const button = $(this);
            setSelection(button.attr('data-layout'), button.data('limit'));
            closeModal();
            api.thrill(PhotoStyle.COLLAGE);
        });
    }

    previewVideo.on('loadedmetadata', function (ev) {
        const videoEl = ev.target;
        let newWidth = videoEl.offsetWidth;
        let newHeight = videoEl.offsetHeight;
        if (config.preview.style === PreviewStyle.SCALE_DOWN.valueOf()) {
            newWidth = videoEl.videoWidth;
            newHeight = videoEl.videoHeight;
        }
        if (newWidth !== 0 && newHeight !== 0) {
            previewFramePicture.css({ width: newWidth, height: newHeight });
            previewFrameCollage.css({ width: newWidth, height: newHeight });
        }
    });

    return api;
})();

$(function () {
    photoBooth.init();
});
