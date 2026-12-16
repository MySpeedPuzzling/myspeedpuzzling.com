// What the picture editors build their controls with: attributes and text only, never markup

export const node = (tag, attributes = {}, ...children) => {
    const element = document.createElement(tag);

    for (const [name, value] of Object.entries(attributes)) {
        if (value !== null && value !== undefined && value !== false) {
            element.setAttribute(name, value === true ? '' : value);
        }
    }

    element.append(...children);

    return element;
};

export const icon = (name) => node('i', { class: `bi bi-${name}`, 'aria-hidden': 'true' });

/** New buttons in place of the old ones - whoever goes by the keyboard stays where they were */
export const rebuild = (target, ...nodes) => {
    const focused = target.contains(document.activeElement) ? document.activeElement : null;
    const same = (button) => button.value === focused.value && button.dataset.action === focused.dataset.action;
    target.replaceChildren(...nodes);

    if (focused) {
        [...target.querySelectorAll('button')].find(same)?.focus({ preventScroll: true });
    }
};

export const download = (file) => {
    const url = URL.createObjectURL(file);
    const link = node('a', { href: url, download: file.name, 'data-turbo': 'false' });
    document.body.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 60000);
};

export const blobOf = (canvas, type) => new Promise((resolve, reject) => {
    canvas.toBlob((blob) => (blob ? resolve(blob) : reject(new Error('The picture could not be made'))), type, 0.92);
});

/** A computer's share window leads nowhere near Instagram: there the picture is saved */
export const canShareFiles = () => {
    try {
        return window.matchMedia('(pointer: coarse)').matches
            && typeof navigator.canShare === 'function'
            && navigator.canShare({ files: [new File([''], 'picture.jpg', { type: 'image/jpeg' })] });
    } catch {
        return false;
    }
};

/** Safari keeps a download among the files, not the photos: there "Save Image" is in the share window */
export const isAppleTouch = () => /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);
