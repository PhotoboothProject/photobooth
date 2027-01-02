/* exported initPhotoSwipeFromDOM */
/* globals photoBooth photoboothTools photoboothWirelessShare rotaryController remoteBuzzerClient */

let globalGalleryHandle;

// eslint-disable-next-line no-unused-vars
function initPhotoSwipeFromDOM(gallerySelector) {
    let ssTimeOut,
        ssRunning = false;
    let deletePending = false;

    const ssDelay = config.gallery.pictureTime,
        ssButtonClass = '.pswp__button--playpause',
        actionImageClick = config.pswp.imageClickAction === 'none' ? false : config.pswp.imageClickAction,
        actionBgClick = config.pswp.bgClickAction === 'none' ? false : config.pswp.bgClickAction,
        actionTap = config.pswp.tapAction === 'none' ? false : config.pswp.tapAction,
        actionDoubleTap = config.pswp.doubleTapAction === 'none' ? false : config.pswp.doubleTapAction;

    function slideFilename(pswp) {
        const slide = pswp && pswp.currSlide;
        const { element, src } = slide?.data ?? {};
        const url = element?.href ?? src;
        return url ? galleryFilename(url) : '';
    }

    function galleryFilename(url) {
        return new URL(url, document.baseURI).pathname.split('/').pop();
    }

    function updateOpenGallery(isDeleted) {
        const pswp = globalGalleryHandle?.pswp;
        if (!pswp || pswp.isDestroying) {
            return;
        }
        if (!pswp.opener.isOpen) {
            pswp.on('openingAnimationEnd', () => updateOpenGallery(isDeleted));
            return;
        }
        const dataSource = pswp.options.dataSource;
        const items = dataSource.items;
        const remaining = items.filter((item) => !isDeleted(item));
        if (remaining.length === items.length) {
            return;
        }
        if (remaining.length === 0) {
            pswp.close();
            return;
        }

        // Stop any pending swipe before rebuilding the holders, while preserving its destination.
        const selectedIndex = pswp.potentialIndex;
        pswp.goTo(pswp.currIndex);
        const current = items[selectedIndex];
        const fallback = pswp.options.loop ? remaining[0] : remaining.at(-1);
        const next = isDeleted(current)
            ? (items.slice(selectedIndex + 1).find((item) => !isDeleted(item)) ?? fallback)
            : current;
        const target = remaining.indexOf(next);
        dataSource.items = remaining;
        pswp.currIndex = pswp.potentialIndex = target;
        pswp.animations.stopAllPan();
        pswp.contentLoader.destroy();
        pswp.mainScroll.itemHolders.forEach((holder, i) => pswp.setContent(holder, target + i - 1, true));
        pswp.contentLoader.updateLazy();
        pswp.dispatch('change');
    }

    function syncOpenGalleryWithTile(outputFile, originPswp) {
        if (!originPswp || globalGalleryHandle?.pswp !== originPswp || originPswp.isDestroying) {
            return;
        }
        if (!originPswp.opener.isOpen) {
            originPswp.on('openingAnimationEnd', () => syncOpenGalleryWithTile(outputFile, originPswp));
            return;
        }
        const updatedItems = $(gallerySelector).children('a').get();
        const targetIndex = updatedItems.findIndex((tile) => galleryFilename(tile.href) === outputFile);
        if (targetIndex === -1) {
            return;
        }
        originPswp.goTo(originPswp.currIndex);
        originPswp.options.dataSource.items = updatedItems;
        originPswp.currIndex = originPswp.potentialIndex = targetIndex;
        originPswp.animations.stopAllPan();
        originPswp.contentLoader.destroy();
        originPswp.mainScroll.itemHolders.forEach((holder, i) =>
            originPswp.setContent(holder, targetIndex + i - 1, true)
        );
        originPswp.contentLoader.updateLazy();
        originPswp.dispatch('change');
    }

    function removeDeletedImages(filenames) {
        const deleted = new Set(filenames);
        const isDeleted = (item) => deleted.has(galleryFilename(item?.href ?? item?.element?.href ?? item?.src));
        const list = $(gallerySelector);
        list.children('a')
            .filter((_, item) => isDeleted(item))
            .remove();
        if (!list.children('a').length) {
            $('<h1>').text(photoboothTools.getTranslation('gallery_no_image')).appendTo(list);
        }
        updateOpenGallery(isDeleted);
    }

    const openPhotoSwipe = function (selector, galIndex) {
        let aiJobActive = false;
        const gallery = new PhotoSwipeLightbox({
            mainClass: 'rotarygroup',
            gallery: selector,
            children: 'a',
            bgOpacity: config.pswp.bgOpacity,
            loop: config.pswp.loop,
            pinchToClose: config.pswp.pinchToClose,
            closeOnVerticalDrag: config.pswp.closeOnVerticalDrag,
            clickToCloseNonZoomable: config.pswp.clickToCloseNonZoomable,
            counter: config.pswp.counterEl,
            zoom: config.pswp.zoomEl,
            imageClickAction: actionImageClick,
            bgClickAction: actionBgClick,
            tapAction: actionTap,
            doubleTapAction: actionDoubleTap,

            wheelToZoom: true,

            //padding: {top: 20, bottom: 40, left: 100, right: 100},
            escKey: true,
            arrowKeys: true,

            returnFocus: true,
            initialZoomLevel: 'fit',
            maxZoomLevel: 1,

            // dynamic import is not supported in UMD version
            pswpModule: PhotoSwipe
        });

        // Slideshow not running from the start
        setSlideshowState(ssButtonClass, false);

        gallery.on('change', function () {
            photoboothTools.modal.close();
            if (ssRunning) {
                gotoNextSlide();
            }
        });

        gallery.on('close', function () {
            aiJobActive = false;
            window.photoboothAi?.cancelGallery?.();
            if (typeof photoboothWirelessShare !== 'undefined') {
                photoboothWirelessShare.close();
            }
            photoboothTools.modal.close();
            if (ssRunning) {
                setSlideshowState(ssButtonClass, false);
                if (photoboothTools.isFontAwesomeIcon(config.icons.slideshow_play)) {
                    $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
                }
            }
            if (typeof rotaryController !== 'undefined') {
                setTimeout(() => {
                    if ($('#gallery').hasClass('gallery--open')) {
                        rotaryController.focusSet('#gallery');
                    }
                }, 300);
            }
        });

        gallery.on('uiRegister', function () {
            // counter - 5, preloader - 7 (margin-right: auto), ai - 7.1, zoom button - 10, info - 15, close - 20.
            const orderNumber = [7.5, 8, 9, 11, 12, 13, 14, 16];

            if (config.pswp.caption) {
                gallery.pswp.ui.registerElement({
                    name: 'custom-caption',
                    order: 6,
                    isButton: false,
                    appendTo: 'root',
                    html: 'Caption text',
                    // eslint-disable-next-line no-unused-vars
                    onInit: (el, pswp) => {
                        gallery.pswp.on('change', () => {
                            const currSlideElement = gallery.pswp.currSlide.data.element;
                            let captionHTML = '';
                            if (currSlideElement) {
                                captionHTML = currSlideElement.querySelector('img').getAttribute('alt');
                            }
                            el.innerHTML = captionHTML || '';
                        });
                    }
                });
            }

            if (config.gallery?.enabled && config.ai && config.ai.enabled && config.ai.gallery_button) {
                let checkSeq = 0;
                let currentSlideAiTarget = null;

                const setAiButtonState = (el, visible, target) => {
                    currentSlideAiTarget = visible ? target : null;
                    el.hidden = !visible;
                    el.disabled = !visible;
                    el.classList.toggle('is-hidden', !visible);
                    el.classList.toggle('rotaryfocus', visible);
                    if (!visible && el.classList.contains('focused')) {
                        el.classList.remove('focused');
                        if (
                            typeof rotaryController !== 'undefined' &&
                            typeof rotaryController.focusSet === 'function'
                        ) {
                            rotaryController.focusSet('.pswp');
                        }
                    }
                };

                const checkCurrentSlideAi = async (el, pswp) => {
                    const seq = ++checkSeq;
                    currentSlideAiTarget = null;
                    if (!pswp || pswp.isDestroying || !pswp.currSlide) {
                        setAiButtonState(el, false, null);
                        return;
                    }
                    const filename = slideFilename(pswp);
                    if (!filename || photoboothTools.isVideoFile(filename)) {
                        setAiButtonState(el, false, null);
                        return;
                    }
                    try {
                        const res = await fetch(
                            environment.publicFolders.api + '/galleryAi.php?file=' + encodeURIComponent(filename),
                            {
                                cache: 'no-store',
                                credentials: 'same-origin'
                            }
                        );
                        if (seq !== checkSeq || !pswp || pswp.isDestroying) {
                            return;
                        }
                        if (!res.ok) {
                            setAiButtonState(el, false, null);
                            return;
                        }
                        const data = await res.json();
                        if (seq !== checkSeq || !pswp || pswp.isDestroying) {
                            return;
                        }
                        if (data && data.ok && data.enabled && data.available && data.originalFile) {
                            setAiButtonState(el, true, {
                                originalFile: String(data.originalFile),
                                sourceStyle: data.sourceStyle === 'collage' ? 'collage' : 'photo'
                            });
                        } else {
                            setAiButtonState(el, false, null);
                        }
                    } catch {
                        if (seq === checkSeq) {
                            setAiButtonState(el, false, null);
                        }
                    }
                };

                gallery.pswp.ui.registerElement({
                    name: 'ai',
                    ariaLabel: 'AI',
                    order: 7.1,
                    isButton: true,
                    html: photoboothTools.renderIcon(
                        (config.icons && (config.icons.ai || config.icons.filter)) || 'iconify:reicon:sparkle-filled'
                    ),
                    onInit: (el, pswp) => {
                        setAiButtonState(el, false, null);
                        pswp.on('change', () => {
                            checkCurrentSlideAi(el, pswp);
                        });
                        if (pswp.currSlide) {
                            checkCurrentSlideAi(el, pswp);
                        }
                    },
                    onClick: (event, el) => {
                        event.preventDefault();
                        event.stopPropagation();
                        if (el.disabled || !currentSlideAiTarget || aiJobActive) {
                            return;
                        }
                        if (
                            typeof window.photoboothAi === 'undefined' ||
                            typeof window.photoboothAi.openForGallery !== 'function'
                        ) {
                            return;
                        }
                        if (ssRunning) {
                            setSlideshowState(ssButtonClass, false);
                            if (photoboothTools.isFontAwesomeIcon(config.icons.slideshow_play)) {
                                $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
                            }
                        }
                        aiJobActive = true;
                        const target = currentSlideAiTarget;
                        const originPswp = gallery.pswp;
                        window.photoboothAi.openForGallery({
                            sourceFile: target.originalFile,
                            sourceStyle: target.sourceStyle,
                            onCancel: () => {
                                aiJobActive = false;
                            },
                            onError: () => {
                                aiJobActive = false;
                            },
                            onComplete: (outputFile, job) => {
                                photoboothTools.refreshGalleryAiCount();
                                if (
                                    !outputFile ||
                                    typeof photoBooth === 'undefined' ||
                                    typeof photoBooth.addImage !== 'function'
                                ) {
                                    aiJobActive = false;
                                    return;
                                }
                                photoBooth.addImage(outputFile, null, job && job.jobId, (tileEl) => {
                                    aiJobActive = false;
                                    if (!tileEl) {
                                        return;
                                    }
                                    syncOpenGalleryWithTile(outputFile, originPswp);
                                });
                            }
                        });
                    }
                });
            }

            if (config.mail.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'mail',
                    ariaLabel: 'mail',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.mail),

                    onClick: (event, el, pswp) => {
                        photoBooth.showMailForm(slideFilename(pswp));
                    }
                });
            }

            if (config.print.from_gallery) {
                gallery.pswp.ui.registerElement({
                    name: 'print',
                    ariaLabel: 'print',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.print),
                    onInit: (el) => {
                        const counter = $('#gallery-print-count');
                        $(el)
                            .toggleClass('error', counter.hasClass('error'))
                            .toggleClass('warning', counter.hasClass('warning'));
                        photoboothTools.refreshGalleryPrintCount();
                    },

                    onClick: async (event, el, pswp) => {
                        event.preventDefault();
                        event.stopPropagation();

                        if (photoboothTools.isPrinting) {
                            photoboothTools.console.log('Printing already in progress!');
                        } else {
                            const img = slideFilename(pswp);

                            const copies = config.print.max_multi === 1 ? 1 : await photoboothTools.askCopies();

                            if (copies && !isNaN(copies)) {
                                photoboothTools.printImage(img, copies, () => {
                                    if (typeof remoteBuzzerClient !== 'undefined') {
                                        remoteBuzzerClient.inProgress(false);
                                    }
                                });
                            }
                        }
                    }
                });
            }

            if (config.qr.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'qrcode',
                    ariaLabel: 'qrcode',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.qr),

                    onInit: (el, pswp) => {
                        if (config.qr.pswp != 'hidden') {
                            pswp.on('change', () => {
                                if (document.getElementById('pswpQR')) {
                                    document.getElementById('pswpQR').remove();
                                }
                                const qrWrapper = document.createElement('div');
                                qrWrapper.id = 'pswpQR';
                                qrWrapper.setAttribute('class', 'pswp-qrcode ' + config.qr.pswp);

                                const qrImage = document.createElement('img');
                                qrImage.addEventListener('load', () => {
                                    $('.pswp').append(qrWrapper);
                                });
                                qrImage.src =
                                    environment.publicFolders.api + '/qrcode.php?filename=' + slideFilename(pswp);
                                qrImage.alt = 'QR-Code';
                                qrImage.classList.add('pswp-qrcode__image');
                                qrWrapper.append(qrImage);

                                const qrShortText = config.qr.short_text;
                                if (qrShortText && qrShortText.length > 0) {
                                    const qrCaption = document.createElement('p');
                                    qrCaption.classList.add('pswp-qrcode__caption');
                                    qrCaption.textContent = qrShortText;
                                    qrWrapper.append(qrCaption);
                                }
                            });
                        }
                    },

                    onClick: (event, el, pswp) => {
                        const image = slideFilename(pswp);
                        photoBooth.showQrCode(image);
                    }
                });
            }

            if (
                config.wireless_share &&
                config.wireless_share.enabled &&
                config.wireless_share.from_gallery &&
                (config.wireless_share.quickshare_enabled || config.wireless_share.airdrop_enabled)
            ) {
                const wsLabel =
                    typeof config.wireless_share.button_label === 'string' &&
                    config.wireless_share.button_label.trim() !== ''
                        ? config.wireless_share.button_label.trim()
                        : photoboothTools.getTranslation('wireless_share_btn') || 'Share';
                gallery.pswp.ui.registerElement({
                    name: 'wirelessshare',
                    ariaLabel: wsLabel,
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.wireless_share, 'center'),

                    onInit: (el, pswp) => {
                        const toggleForSlide = () => {
                            const filename = slideFilename(pswp);
                            el.style.display = !filename || photoboothTools.isVideoFile(filename) ? 'none' : '';
                        };
                        pswp.on('change', toggleForSlide);
                        toggleForSlide();
                    },

                    onClick: (event, el, pswp) => {
                        const image = slideFilename(pswp);
                        if (!image || photoboothTools.isVideoFile(image)) {
                            return;
                        }
                        if (ssRunning) {
                            setSlideshowState(ssButtonClass, false);
                            if (photoboothTools.isFontAwesomeIcon(config.icons.slideshow_play)) {
                                $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
                            }
                        }
                        if (typeof photoboothWirelessShare !== 'undefined') {
                            photoboothWirelessShare.open(image);
                        }
                    }
                });
            }

            if (config.download.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'custom-download',
                    tagName: 'a',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.download, 'center'),

                    onInit: (el, pswp) => {
                        pswp.on('change', () => {
                            el.href = environment.publicFolders.api + '/download.php?image=' + slideFilename(pswp);
                        });
                    }
                });
            }

            if (config.keying.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'print-chroma-keying',
                    tagName: 'a',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.chroma, 'center'),

                    onInit: (el, pswp) => {
                        pswp.on('change', () => {
                            el.href =
                                environment.publicFolders.chroma + '/chromakeying.php?filename=' + slideFilename(pswp);
                        });
                    }
                });
            }

            if (config.gallery.use_slideshow) {
                gallery.pswp.ui.registerElement({
                    name: 'playpause',
                    ariaLabel: 'Slideshow',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.slideshow_play),
                    // eslint-disable-next-line no-unused-vars
                    onClick: (event, el, pswp) => {
                        // toggle slideshow on/off
                        if (photoboothTools.isFontAwesomeIcon(config.icons.slideshow_play)) {
                            $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
                        }
                        setSlideshowState(ssButtonClass, !ssRunning);
                    }
                });
            }

            if (config.gallery.allow_delete) {
                gallery.pswp.ui.registerElement({
                    name: 'delete',
                    ariaLabel: 'delete',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: photoboothTools.renderIcon(config.icons.delete),

                    onClick: async (event, el, pswp) => {
                        event.preventDefault();
                        event.stopPropagation();
                        if (deletePending) {
                            return;
                        }
                        deletePending = true;

                        const img = slideFilename(pswp);
                        const msg = photoboothTools.getTranslation('really_delete_image');
                        const really = config.delete.no_request ? true : await photoboothTools.confirm(img + ' ' + msg);
                        if (!really) {
                            deletePending = false;
                            return;
                        }
                        photoBooth.deleteImage(
                            img,
                            (data) => {
                                deletePending = false;
                                if (data.deletedImages?.length) {
                                    removeDeletedImages(data.deletedImages);
                                }
                            },
                            { stayOnPage: true }
                        );
                    }
                });
            }
        });

        gallery.on('afterInit', () => {
            $('.pswp__button').addClass('rotaryfocus');
            $('.pswp__button--ai.is-hidden').removeClass('rotaryfocus');
            if (!config.no_request) {
                $('.pswp__button--delete').removeClass('rotaryfocus');
            }
            if ($('.pswp').hasClass('pswp--touch')) {
                $('.pswp__button--arrow--prev').removeClass('rotaryfocus');
                $('.pswp__button--arrow--next').removeClass('rotaryfocus');
            }
            $('.pswp__button--close').empty();
            $('.pswp__button--close').html(photoboothTools.renderIcon(config.icons.close));
            if (config.pswp.zoomEl) {
                $('.pswp__button--zoom').empty();
                $('.pswp__button--zoom').html(photoboothTools.renderIcon(config.icons.zoom));
            }
            photoboothTools.renderLucideIcons(document.querySelector('.pswp') || document);
            if (config.qr.enabled && config.qr.pswp != 'hidden') {
                $('.pswp__button--qrcode').hide();
            }
            if (typeof rotaryController !== 'undefined') {
                rotaryController.focusSet('.pswp');
            }
        });
        gallery.init();
        if ($(gallerySelector).children('a').length > 0) {
            gallery.loadAndOpen(galIndex, {
                gallery: document.querySelector(gallerySelector)
            });
        }

        /* slideshow management */
        function gotoNextSlide() {
            clearTimeout(ssTimeOut);
            if (ssRunning && Boolean(gallery)) {
                ssTimeOut = setTimeout(function () {
                    gallery.pswp.next();
                }, ssDelay);
            }
        }

        function setSlideshowState(el, running) {
            const title = running ? 'Pause Slideshow' : 'Play Slideshow';
            $(el).prop('title', title);
            ssRunning = running;
            gotoNextSlide();
        }

        gallery.isSlideshowRunning = () => ssRunning;

        return gallery;
    };

    $(gallerySelector).on('click', function (e) {
        e.preventDefault();
        if ($(gallerySelector).children('a').length > 0) {
            const element = $(e.target).closest('a');
            const index = $(gallerySelector).find('>a').index(element);
            globalGalleryHandle = openPhotoSwipe(gallerySelector, index);
        }
    });

    $(document).on('keyup', function (ev) {
        if (config.print.from_gallery && config.print.key && parseInt(config.print.key, 10) === ev.keyCode) {
            if (photoboothTools.isPrinting) {
                photoboothTools.console.log('Printing already in progress!');
            } else if ($('#gallery').hasClass('gallery--open') && typeof gallery !== 'undefined') {
                $('.pswp__button--print').trigger('click');
            }
        }
    });
}
