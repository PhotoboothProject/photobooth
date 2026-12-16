// eslint-disable-next-line no-unused-vars
const virtualKeyboard = (function () {
    const api = {};

    const layouts = {
        azerty: ['0123456789,←', 'azertyuiop', 'qsdfghjklm', 'wxcvbn@._-'],
        numeric: ['123', '456', '789', '←0'],
        qwertz: ['0123456789,←', 'qwertzuiop', 'asdfghjkl', 'yxcvbnm@.,_-'],
        qwerty: ['0123456789,←', 'qwertyuiop', 'asdfghjkl', 'zxcvbnm@._-']
    };

    let inputElement = null;
    let containerElement = null;
    let selectedLayout = layouts.qwerty;

    api.initialize = function (layoutType, inputSelector, containerSelector) {
        if (layouts[layoutType]) {
            selectedLayout = layouts[layoutType];
        } else {
            console.warn('Invalid layout type provided. Falling back to QWERTY.');
            selectedLayout = layouts.qwerty;
        }

        inputElement = document.querySelector(inputSelector);
        containerElement = document.querySelector(containerSelector);

        if (!inputElement || !containerElement) {
            console.error('Invalid input or container selector');
            return;
        }

        this.renderKeyboard();
    };

    api.renderKeyboard = function () {
        const input = inputElement;
        const keyboardContainer = document.createElement('div');
        keyboardContainer.id = 'virtual-keyboard';

        const createButton = (key) => {
            const button = document.createElement('button');
            button.textContent = key;
            button.type = 'button';
            button.className = 'keyboard-button';

            if (key === '←') {
                button.classList.add('backspace');
                button.addEventListener('click', () => {
                    input.value = input.value.slice(0, -1);
                    animateButton(button);
                });
            } else {
                button.addEventListener('click', () => {
                    if (input.maxLength < 0 || input.value.length < input.maxLength) {
                        input.value += key;
                    }
                    animateButton(button);
                });
            }

            return button;
        };

        const animateButton = (button) => {
            button.classList.add('active');
            setTimeout(() => button.classList.remove('active'), 100);
        };

        selectedLayout.forEach((row) => {
            const rowContainer = document.createElement('div');
            rowContainer.className = 'keyboard-row';

            row.split('').forEach((key) => {
                const button = createButton(key);
                rowContainer.appendChild(button);
            });

            keyboardContainer.appendChild(rowContainer);
        });

        containerElement.appendChild(keyboardContainer);
    };

    return api;
})();
