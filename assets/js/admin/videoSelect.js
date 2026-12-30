// eslint-disable-next-line no-unused-vars
function adminVideoSelect(element, path) {
    const parent = element.closest('.adminVideoSelection');
    const origin = element.dataset.origin;
    const src = element.src;
    const previewElement = parent.querySelector('.adminVideoSelection-preview');
    const textElement = parent.querySelector('.adminVideoSelection-text');
    const inputElement = parent.querySelector('input[name="' + path + '"]');

    previewElement.src = src;
    previewElement.dataset.src = src;
    textElement.textContent = origin;
    inputElement.value = origin;

    const event = new Event('change');
    inputElement.dispatchEvent(event);
    closeAdminVideoSelect(parent);
}

// eslint-disable-next-line no-unused-vars
function openAdminVideoSelect(element) {
    const selection = element.closest('.adminVideoSelection');
    selection.classList.add('isOpen');
    selection.querySelectorAll('video[data-src]:not([src])').forEach((video) => {
        video.src = video.dataset.src;
    });
}

function closeAdminVideoSelect(activeSelection = null) {
    const selections = activeSelection ? [activeSelection] : document.querySelectorAll('.adminVideoSelection.isOpen');
    for (const selection of selections) {
        selection.classList.remove('isOpen');
        selection.querySelectorAll('video[data-origin][src]').forEach((video) => {
            video.removeAttribute('src');
            video.load();
        });
    }
}
