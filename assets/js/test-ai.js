/* eslint n/no-unsupported-features/node-builtins: "off" */
(() => {
    const box = document.querySelector('[data-ai-test]');
    const image = document.querySelector('[data-preview-image]');
    if (!box || !image) {
        return;
    }
    const status = document.querySelector('[data-preview-status]');
    const buttons = box.querySelectorAll('button');
    let original = null;
    let lastGenerated = null;

    const toDataUrl = async (src) => {
        if (src.startsWith('data:')) {
            return src;
        }
        const blob = await (await window.fetch(src)).blob();
        return new Promise((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(reader.result);
            reader.onerror = reject;
            reader.readAsDataURL(blob);
        });
    };

    const setBusy = (busy) => {
        buttons.forEach((button) => {
            button.disabled = busy;
        });
        if (status) {
            status.textContent = busy ? box.dataset.busy : '';
        }
    };

    box.querySelector('[data-ai-generate]').addEventListener('click', async () => {
        setBusy(true);
        try {
            // Always transform the original, so repeated clicks do not compound.
            if (image.src !== lastGenerated) {
                original = image.src;
            }
            const response = await window.fetch(box.dataset.endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    csrf: box.dataset.csrf,
                    themeId: box.querySelector('[data-ai-theme]').value,
                    source: await toDataUrl(original),
                }),
            });
            let data = null;
            try {
                data = await response.json();
            } catch {
                // Non-JSON error response (e.g. 502/504 HTML)
            }
            if (!response.ok || !data || !data.ok) {
                throw new Error((data && (data.message || data.errorCode)) || `HTTP ${response.status}`);
            }
            lastGenerated = data.image;
            image.src = data.image;
        } catch (error) {
            if (status) {
                status.textContent = `${box.dataset.error}: ${error.message}`;
            }
            return;
        } finally {
            buttons.forEach((button) => {
                button.disabled = false;
            });
        }
        if (status) {
            status.textContent = '';
        }
    });

    box.querySelector('[data-ai-original]').addEventListener('click', () => {
        if (original !== null && image.src === lastGenerated) {
            image.src = original;
        }
        original = null;
        lastGenerated = null;
    });
})();
