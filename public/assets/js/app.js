// Small progressive enhancements. Every page works without this script.
'use strict';

const MAX_PHOTOS = 4;

// Ask before submitting forms marked with data-confirm (deletes, switching accounts off).
document.addEventListener('submit', (event) => {
    const message = event.target.dataset?.confirm;
    if (message && !window.confirm(message)) {
        event.preventDefault();
    }
});

// Show thumbnails of the photos picked in [data-preview] inputs.
function setUpPhotoPreview() {
    const inputs = [...document.querySelectorAll('input[type="file"][data-preview]')];
    const target = document.querySelector('[data-preview-target]');
    if (!target || inputs.length === 0) {
        return;
    }

    let urls = [];
    const render = () => {
        urls.forEach((url) => URL.revokeObjectURL(url));
        urls = [];
        target.replaceChildren();

        const files = inputs.flatMap((input) => [...input.files]);
        for (const file of files) {
            const url = URL.createObjectURL(file);
            urls.push(url);
            const img = document.createElement('img');
            img.src = url;
            img.alt = file.name;
            target.append(img);
        }
        if (files.length > MAX_PHOTOS) {
            const warning = document.createElement('p');
            warning.className = 'warning';
            warning.textContent = `That's ${files.length} photos; a post can have ${MAX_PHOTOS}.`;
            target.append(warning);
        }
    };
    inputs.forEach((input) => input.addEventListener('change', render));
}

// Live character count for textareas marked with data-counter.
function setUpCounter() {
    const textarea = document.querySelector('textarea[data-counter]');
    const output = document.querySelector('[data-counter-output]');
    if (!textarea || !output) {
        return;
    }
    const max = Number(textarea.getAttribute('maxlength'));
    const update = () => {
        const length = [...textarea.value].length;
        output.textContent = `${length} / ${max}`;
        output.classList.toggle('over', length > max * 0.9);
    };
    textarea.addEventListener('input', update);
    update();
}

// "Copy" buttons for invite and password links.
function setUpCopyButtons() {
    for (const button of document.querySelectorAll('[data-copy]')) {
        const field = document.querySelector(button.dataset.copy);
        button.addEventListener('click', async () => {
            try {
                await navigator.clipboard.writeText(field.value);
                button.textContent = 'Copied!';
            } catch {
                field.select();
            }
        });
    }
    for (const field of document.querySelectorAll('[data-select-on-focus]')) {
        field.addEventListener('focus', () => field.select());
    }
}

setUpPhotoPreview();
setUpCounter();
setUpCopyButtons();
