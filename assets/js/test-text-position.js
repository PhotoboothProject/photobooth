/* eslint n/no-unsupported-features/node-builtins: "off" */
const positionForm = document.querySelector('#test-text-position');
const positionImage = positionForm.querySelector('[data-preview-image]');
const positionText = positionForm.querySelector('[data-preview-text]');
const previewStatus = positionForm.querySelector('[data-preview-status]');
const previewLoading = positionForm.querySelector('[data-preview-loading]');
const sliders = positionForm.querySelectorAll('input[type="range"]');
const axisValues = positionForm.querySelectorAll('[data-axis-value]');
const demoImage = positionForm.elements.namedItem('demo_image');
const saveButton = positionForm.querySelector('[data-save-position]');
const discardLink = positionForm.querySelector('[data-discard-position]');
let previewRequest;
let previewTimer;
let drag;
let navigating = false;

function updateAxisValues() {
    for (const label of axisValues) {
        label.textContent = positionForm.elements.namedItem(label.dataset.axisValue).value;
    }
}

function setPosition(coordinates) {
    sliders.forEach((slider, axis) => {
        const field = positionForm.elements.namedItem(slider.dataset.coordinate);
        field.value = Math.max(Number(field.min), Math.min(Number(field.max), coordinates[axis]));
        slider.value = field.value;
    });
    updateAxisValues();
}

function movePreviewText() {
    if (!positionText) {
        return;
    }
    const { naturalWidth, naturalHeight } = positionText;
    const x = positionForm.elements.locationx.valueAsNumber;
    const y = positionForm.elements.locationy.valueAsNumber;
    if (!naturalWidth || !naturalHeight || !Number.isFinite(x) || !Number.isFinite(y)) {
        return;
    }
    const dx = ((x - Number(positionImage.dataset.x)) / naturalWidth) * 100;
    const dy = ((y - Number(positionImage.dataset.y)) / naturalHeight) * 100;
    positionText.style.transform = `translate(${dx}%, ${dy}%)`;
}

function cancelPreview() {
    window.clearTimeout(previewTimer);
    previewRequest?.abort();
}

function setPreviewBusy(busy) {
    if (busy) {
        positionImage.setAttribute('aria-busy', 'true');
    } else {
        positionImage.removeAttribute('aria-busy');
    }
    previewLoading.hidden = !busy;
    saveButton.disabled = busy;
}

function beginNavigation(message) {
    navigating = true;
    cancelPreview();
    discardLink.setAttribute('aria-disabled', 'true');
    previewLoading.querySelector('span').textContent = message;
    setPreviewBusy(true);
}

async function updatePreview(center = '') {
    if (navigating) {
        return;
    }
    cancelPreview();
    if (!positionForm.checkValidity()) {
        return;
    }
    const request = new AbortController();
    previewRequest = request;
    previewStatus.textContent = '';
    setPreviewBusy(true);

    try {
        const data = new window.FormData(positionForm);
        data.set('position_action', 'preview');
        if (center) {
            data.set('center_text', center);
        }
        if (positionText && positionForm.hasAttribute('data-text-only-preview')) {
            data.set('preview_layer', 'text');
            data.set('background_width', positionImage.naturalWidth);
            data.set('background_height', positionImage.naturalHeight);
        }
        const response = await window.fetch(positionForm.action, {
            method: 'POST',
            body: data,
            signal: request.signal
        });
        if (response.ok && positionText && response.headers.get('Content-Type')?.startsWith('application/json')) {
            const { src, x, y } = await response.json();
            const nextText = new window.Image();
            nextText.src = src;
            await nextText.decode();
            if (!request.signal.aborted) {
                positionText.src = nextText.src;
                positionText.style.transform = '';
                positionImage.dataset.x = x;
                positionImage.dataset.y = y;
                if (center) {
                    setPosition([x, y]);
                }
            }
            return;
        }
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const preview = page.querySelector('[data-preview-image]');
        const text = page.querySelector('[data-preview-text]');
        if (!response.ok || !preview || (positionText && !text)) {
            throw new Error('Preview unavailable');
        }
        const nextImage = new window.Image();
        nextImage.src = new URL(preview.getAttribute('src'), response.url);
        const imagesReady = [nextImage.decode()];
        if (positionText) {
            const nextText = new window.Image();
            nextText.src = new URL(text.getAttribute('src'), response.url);
            imagesReady.push(nextText.decode());
        }
        await Promise.all(imagesReady);
        if (!request.signal.aborted) {
            positionImage.src = nextImage.src;
            positionImage.dataset.x = preview.dataset.x;
            positionImage.dataset.y = preview.dataset.y;
            if (positionText) {
                positionText.src = new URL(text.getAttribute('src'), response.url);
                positionText.style.transform = '';
            }
            if (demoImage) {
                demoImage.value = page.querySelector('input[name="demo_image"]').value;
                positionForm.elements.namedItem('preview_width').value = nextImage.naturalWidth;
                positionForm.elements.namedItem('preview_height').value = nextImage.naturalHeight;
                for (const field of positionForm.querySelectorAll('input[name^="preview_text_"]')) {
                    field.value = page.querySelector(`input[name="${field.name}"]`).value;
                }
                for (const name of ['locationx', 'locationy', 'font_size', 'linespace']) {
                    const field = positionForm.elements.namedItem(name);
                    const rendered = page.querySelector(`input[name="${name}"]`);
                    field.min = rendered.min;
                    field.max = rendered.max;
                    field.value = rendered.value;
                }
            }
            sliders.forEach((slider, index) => {
                const axis = index === 0 ? 'x' : 'y';
                const field = positionForm.elements.namedItem(`location${axis}`);
                slider.max = (index === 0 ? nextImage.naturalWidth : nextImage.naturalHeight) - 1;
                if (center && !demoImage) {
                    field.value = preview.dataset[axis];
                }
                slider.value = field.value;
            });
            updateAxisValues();
        }
    } catch {
        if (!request.signal.aborted) {
            if (positionText) {
                positionText.style.transform = '';
            }
            previewStatus.textContent = previewStatus.dataset.error;
        }
    } finally {
        if (previewRequest === request && !navigating) {
            setPreviewBusy(false);
        }
    }
}

for (const button of positionForm.querySelectorAll('[data-center-text]')) {
    button.addEventListener('click', () => {
        const hasText = Array.from(positionForm.querySelectorAll('input[type="text"]')).some((input) =>
            input.value.trim()
        );
        if (!hasText) {
            previewStatus.textContent = previewStatus.dataset.noText;
            return;
        }
        updatePreview(button.dataset.centerText);
    });
}

discardLink.addEventListener('click', (event) => {
    if (navigating) {
        event.preventDefault();
    } else if (!event.defaultPrevented && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) {
        beginNavigation(previewLoading.dataset.loading);
    }
});

positionForm.addEventListener('submit', (event) => {
    if (saveButton.disabled) {
        event.preventDefault();
        return;
    }
    beginNavigation(previewLoading.dataset.saving);
});
window.addEventListener('pageshow', (event) => {
    if (event.persisted && navigating) {
        navigating = false;
        discardLink.removeAttribute('aria-disabled');
        previewLoading.querySelector('span').textContent = previewLoading.dataset.busy;
        setPreviewBusy(false);
    }
});
positionForm.querySelector('[data-extend-by-frame]')?.addEventListener('change', () => updatePreview());
positionForm.addEventListener('input', (event) => {
    if (event.target.matches('input[type="text"], input[type="number"]') && !event.isComposing) {
        cancelPreview();
        previewTimer = window.setTimeout(updatePreview, 300);
    }
});

for (const slider of sliders) {
    const coordinate = positionForm.elements.namedItem(slider.dataset.coordinate);
    slider.addEventListener('input', () => {
        cancelPreview();
        coordinate.value = slider.value;
        updateAxisValues();
        movePreviewText();
    });
    slider.addEventListener('change', () => updatePreview());
    coordinate.addEventListener('input', () => {
        slider.value = coordinate.value;
        updateAxisValues();
    });
}

positionImage.addEventListener('pointerdown', (event) => {
    if (
        !event.isPrimary ||
        event.button !== 0 ||
        !positionImage.naturalWidth ||
        positionImage.hasAttribute('aria-busy')
    ) {
        return;
    }
    const bounds = positionImage.getBoundingClientRect();
    if (!bounds.width || !bounds.height) {
        return;
    }

    event.preventDefault();
    window.clearTimeout(previewTimer);
    drag = {
        pointerId: event.pointerId,
        startX: event.clientX,
        startY: event.clientY,
        x: Number(positionImage.dataset.x),
        y: Number(positionImage.dataset.y),
        scaleX: positionImage.naturalWidth / bounds.width,
        scaleY: positionImage.naturalHeight / bounds.height,
        bounds,
        moved: false
    };
    positionImage.setPointerCapture(event.pointerId);
});

positionImage.addEventListener('pointermove', (event) => {
    if (drag?.pointerId !== event.pointerId) {
        return;
    }
    const dx = event.clientX - drag.startX;
    const dy = event.clientY - drag.startY;
    if (!drag.moved && Math.hypot(dx, dy) < 4) {
        return;
    }
    drag.moved = true;
    positionImage.style.cursor = 'grabbing';
    setPosition([drag.x + Math.round(dx * drag.scaleX), drag.y + Math.round(dy * drag.scaleY)]);
    movePreviewText();
});

positionImage.addEventListener('pointerup', (event) => {
    if (drag?.pointerId !== event.pointerId) {
        return;
    }
    if (!drag.moved) {
        setPosition([
            Math.floor((event.clientX - drag.bounds.left) * drag.scaleX),
            Math.floor((event.clientY - drag.bounds.top) * drag.scaleY)
        ]);
    }
    drag = undefined;
    positionImage.style.cursor = 'grab';
    updatePreview();
});

positionImage.addEventListener('lostpointercapture', () => {
    if (!drag) {
        return;
    }
    if (drag.moved) {
        setPosition([drag.x, drag.y]);
        if (positionText) {
            positionText.style.transform = '';
        }
        positionImage.style.cursor = 'grab';
    }
    drag = undefined;
});
