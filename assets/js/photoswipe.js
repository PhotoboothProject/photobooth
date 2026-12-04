/* exported initPhotoSwipeFromDOM */
/* globals photoBooth photoboothTools rotaryController remoteBuzzerClient csrf */

// eslint-disable-next-line no-unused-vars
let globalGalleryHandle;

// eslint-disable-next-line no-unused-vars
function initPhotoSwipeFromDOM(gallerySelector) {
    let ssTimeOut,
        ssRunning = false;

    const ssDelay = config.gallery.pictureTime,
        ssButtonClass = '.pswp__button--playpause',
        actionImageClick = config.pswp.imageClickAction === 'none' ? false : config.pswp.imageClickAction,
        actionBgClick = config.pswp.bgClickAction === 'none' ? false : config.pswp.bgClickAction,
        actionTap = config.pswp.tapAction === 'none' ? false : config.pswp.tapAction,
        actionDoubleTap = config.pswp.doubleTapAction === 'none' ? false : config.pswp.doubleTapAction;

    const openPhotoSwipe = function (selector, galIndex) {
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
            photoboothTools.modal.close();
            if (ssRunning) {
                setSlideshowState(ssButtonClass, false);
                $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
            }
            if (typeof rotaryController !== 'undefined') {
                setTimeout(() => {
                    rotaryController.focusSet('#gallery');
                }, 300);
            }
        });

        gallery.on('uiRegister', function () {
            // counter - 5, zoom button - 10, info - 15, close - 20.
            const orderNumber = [7, 8, 9, 11, 12, 13, 14];

            if (config.print.from_gallery && config.print.limit > 0) {
                gallery.pswp.ui.registerElement({
                    name: 'print-counter',
                    order: 4,
                    // eslint-disable-next-line no-unused-vars
                    onInit: (el, pswp) => {
                        $.ajax({
                            method: 'GET',
                            url: 'api/printDB.php',
                            data: {
                                action: 'getPrintCount',
                                [csrf.key]: csrf.token
                            },
                            success: (data) => {
                                el.innerText = photoboothTools.getTranslation('printed') + ' ' + data.count;
                                if (data.locked) {
                                    $('.pswp__print-counter').addClass('error');
                                    $('.pswp__button--print').addClass('error');
                                }
                            },
                            // eslint-disable-next-line no-unused-vars
                            error: (jqXHR, textStatus) => {
                                $('.pswp__print-counter').addClass('warning');
                                el.innerText = photoboothTools.getTranslation('printed') + ' unknown';
                                $('.pswp__button--print').addClass('warning');
                            }
                        });
                    }
                });
            }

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

            if (config.mail.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'mail',
                    ariaLabel: 'mail',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: '<i class="' + config.icons.mail + '"></i>',

                    onClick: (event, el, pswp) => {
                        photoBooth.showMailForm(pswp.currSlide.data.src.split('\\').pop().split('/').pop());
                    }
                });
            }

            if (config.print.from_gallery) {
                gallery.pswp.ui.registerElement({
                    name: 'print',
                    ariaLabel: 'print',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: '<i class="' + config.icons.print + '"></i>',

                    onClick: async (event, el, pswp) => {
                        event.preventDefault();
                        event.stopPropagation();

                        if (photoboothTools.isPrinting) {
                            photoboothTools.console.log('Printing already in progress!');
                        } else {
                            const img = pswp.currSlide.data.src.split('\\').pop().split('/').pop();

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
                    html: '<i class="' + config.icons.qr + '"></i>',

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
                                    environment.publicFolders.api +
                                    '/qrcode.php?filename=' +
                                    pswp.currSlide.data.src.split('\\').pop().split('/').pop();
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

                                if (config.collage.video_enabled) {
                                    if (document.getElementById('pswpQRVideo')) {
                                        document.getElementById('pswpQRVideo').remove();
                                    }
                                    const qrVideoWrapper = document.createElement('div');
                                    qrWrapper.id = 'pswpQRVideo';
                                    qrVideoWrapper.setAttribute('class', 'pswp-qrcode right right--center');

                                    const qrVideo = document.createElement('img');
                                    qrVideo.src =
                                        environment.publicFolders.api +
                                        '/qrcode.php?filename=' +
                                        pswp.currSlide.data.src.split('\\').pop().split('/').pop().split('.').shift() +
                                        '&link=video';
                                    qrVideo.alt = 'QR-Code';
                                    qrVideo.classList.add('pswp-qrcode__image');
                                    qrVideoWrapper.append(qrVideo);

                                    const qrVideoShortText = config.qr.video_short_text;
                                    const qrVideoCaption = document.createElement('p');
                                    qrVideoCaption.classList.add('pswp-qrcode__caption');
                                    qrVideoCaption.textContent = qrVideoShortText;
                                    qrVideoWrapper.append(qrVideoCaption);
                                }
                            });
                        }
                    },

                    onClick: (event, el, pswp) => {
                        const image = pswp.currSlide.data.src.split('\\').pop().split('/').pop();
                        photoBooth.showQrCode(image);
                    }
                });
            }

            if (config.download.enabled) {
                gallery.pswp.ui.registerElement({
                    name: 'custom-download',
                    tagName: 'a',
                    order: orderNumber.shift(),
                    isButton: true,
                    html: '<i class=" center ' + config.icons.download + '"></i>',

                    onInit: (el, pswp) => {
                        pswp.on('change', () => {
                            el.href =
                                environment.publicFolders.api +
                                '/download.php?image=' +
                                pswp.currSlide.data.src.split('\\').pop().split('/').pop();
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
                    html: '<i class=" center ' + config.icons.chroma + '"></i>',

                    onInit: (el, pswp) => {
                        pswp.on('change', () => {
                            el.href =
                                environment.publicFolders.chroma +
                                '/chromakeying.php?filename=' +
                                pswp.currSlide.data.src.split('\\').pop().split('/').pop();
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
                    html: '<i class="' + config.icons.slideshow_play + '"></i>',
                    // eslint-disable-next-line no-unused-vars
                    onClick: (event, el, pswp) => {
                        // toggle slideshow on/off
                        $('.pswp__button--playpause i:first').toggleClass(config.icons.slideshow_toggle);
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
                    html: '<i class="' + config.icons.delete + '"></i>',

                    onClick: async (event, el, pswp) => {
                        event.preventDefault();
                        event.stopPropagation();

                        const img = pswp.currSlide.data.src.split('\\').pop().split('/').pop();
                        const msg = photoboothTools.getTranslation('really_delete_image');
                        const really = config.delete.no_request ? true : await photoboothTools.confirm(img + ' ' + msg);
                        if (really) {
                            photoBooth.deleteImage(img, () => {
                                setTimeout(() => photoboothTools.reloadPage(), config.ui.notification_timeout * 1000);
                            });
                        }
                    }
                });
            }
        });

        gallery.on('afterInit', () => {
            $('.pswp__button').addClass('rotaryfocus');
            if (!config.no_request) {
                $('.pswp__button--delete').removeClass('rotaryfocus');
            }
            if ($('.pswp').hasClass('pswp--touch')) {
                $('.pswp__button--arrow--prev').removeClass('rotaryfocus');
                $('.pswp__button--arrow--next').removeClass('rotaryfocus');
            }
            $('.pswp__button--close').empty();
            $('.pswp__button--close').html('<i class="' + config.icons.close + '"></i>');
            if (config.pswp.zoomEl) {
                $('.pswp__button--zoom').empty();
                $('.pswp__button--zoom').html('<i class="' + config.icons.zoom + '"></i>');
            }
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
