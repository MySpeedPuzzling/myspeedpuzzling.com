/**
 * The list behind ⋯ as the phone's own (docs/design-system/action-lists.md "In the apps"): Apple's menu at the button on the
 * iPhone, Google's sheet from the bottom on Android. Bridge component `action-list`, event `open`: the page sends the lines, the
 * app answers with the number of the tapped one, and the page clicks its real line - a link, a form, a question or a script
 * behaves as in the page's own list.
 *
 * A list the phone cannot show whole (a field in it, faces, a clock) stays the page's own and says so with
 * `data-native-list="page"` (ActionListsInTheAppsTest knows every list), and so does every list in an app without the component.
 */
import { hasNativeBridgeComponent, sendToNative } from './native_bridge.js';

// Sharp on every phone: a line's icon is 24 points wide
const ICON_SIZE = 24 * 3;

const pictures = new Map();
// A second tap while the first one is on its way. Only for a moment: an app that never answers must not hold every other list
const ON_ITS_WAY_MS = 1000;
let asked = -Infinity;

/**
 * @param {HTMLElement} toggle The button that was tapped
 * @param {HTMLElement} menu Its `<ul class="action-list">`, filled and still closed
 * @returns {boolean} true: the app shows it, the page's own list must not open
 */
export function openNativeList(toggle, menu) {
    if (!hasNativeBridgeComponent('action-list')) {
        return false;
    }

    const lines = linesOf(menu);

    if (lines === null) {
        return false;
    }

    if (performance.now() - asked < ON_ITS_WAY_MS) {
        return true;
    }

    asked = performance.now();
    void show(toggle, menu, lines);

    return true;
}

async function show(toggle, menu, lines) {
    toggle.setAttribute('aria-expanded', 'true');
    const over = () => {
        asked = -Infinity;
        toggle.setAttribute('aria-expanded', 'false');
    };

    try {
        const icons = await Promise.all(lines.map(({ icon }) => pictureOf(icon)));
        const { left, top, width, height } = toggle.getBoundingClientRect();

        const sent = await sendToNative('action-list', 'open', {
            title: menu.dataset.listTitle ?? '',
            note: menu.dataset.listNote ?? null,
            row: menu.dataset.listRow ?? null,
            picture: menu.dataset.listPicture ?? pictureFrom(menu.dataset.listPictureFrom),
            // In the page, not in the window: the app puts its button there and it scrolls along
            button: { x: left + window.scrollX, y: top + window.scrollY, width, height },
            lines: lines.map(({ element, icon, ...line }, index) => ({ ...line, icon: icons[index] })),
        }, ({ line }) => {
            over();
            const element = lines[line]?.element;

            // An answer from the server may have replaced the row in the meantime
            if (element?.isConnected) {
                element.click();
            }
        });

        if (!sent) {
            over();
        }
    } catch (error) {
        over();
        throw error;
    }
}

/** The lines as words, or null when there is something in the list a phone's menu cannot show */
export function linesOf(menu) {
    if (menu.dataset.nativeList === 'page' || document.body.classList.contains('links-as-before')) {
        return null;
    }

    const lines = [];
    let group = 0;
    let heading = null;

    for (const part of menu.querySelectorAll('.dropdown-item, .dropdown-divider, .dropdown-header, input:not([type="hidden"]), select, textarea')) {
        if (!isShown(part, menu)) {
            continue;
        }

        if (part.matches('.dropdown-divider')) {
            group++;
            continue;
        }

        if (part.matches('.dropdown-header')) {
            // Its own group also without a line above it
            group++;
            heading = part.textContent.replace(/\s+/g, ' ').trim();
            continue;
        }

        const words = part.querySelector('.action-list-words');

        if (!part.matches('a.dropdown-item, button.dropdown-item') || words === null) {
            return null;
        }

        const small = words.querySelector('small');
        const end = part.querySelector('.action-list-end');
        const lock = end?.querySelector('.visually-hidden') ?? null;
        const glyph = part.querySelector('.action-list-icon > i');

        lines.push({
            element: part,
            icon: part.closest('[aria-current]') === part ? null : glyph,
            group,
            // The small words over a group, with its first line
            heading,
            label: textOf(words, small),
            note: small === null ? null : small.textContent.trim(),
            // Words Apple's menu, which is lower than a sheet, does without
            spare: part.hasAttribute('data-list-note-spare'),
            end: end === null || lock !== null ? null : end.textContent.trim() || null,
            members: lock === null ? null : lock.textContent.trim(),
            chosen: glyph?.matches('.bi-check-lg') === true && part.hasAttribute('aria-current'),
            danger: part.matches('.action-list-danger'),
            off: part.matches('.disabled, :disabled'),
        });
        heading = null;
    }

    return lines.length > 0 ? lines : null;
}

function isShown(part, menu) {
    for (let element = part; element !== null && element !== menu; element = element.parentElement) {
        if (element.hidden || window.getComputedStyle(element).display === 'none') {
            return false;
        }
    }

    return true;
}

const textOf = (words, small) => [...words.childNodes].filter((node) => node !== small).map((node) => node.textContent).join('').replace(/\s+/g, ' ').trim();

function pictureFrom(selector) {
    const picture = selector ? document.querySelector(selector) : null;
    const image = picture?.matches('img') ? picture : picture?.querySelector('img');

    return image?.getAttribute('src') ?? null;
}

/** The icon as a picture whose shape counts, not its colour: the app paints it like its own */
function pictureOf(icon) {
    if (icon === null) {
        return null;
    }

    const key = icon.outerHTML;

    if (!pictures.has(key)) {
        pictures.set(key, draw(icon).catch(() => null));
    }

    return pictures.get(key);
}

async function draw(icon) {
    const canvas = document.createElement('canvas');
    canvas.width = ICON_SIZE;
    canvas.height = ICON_SIZE;
    const context = canvas.getContext('2d');
    const drawing = icon.querySelector('svg');

    if (drawing !== null) {
        const copy = drawing.cloneNode(true);
        copy.setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        copy.setAttribute('width', ICON_SIZE);
        copy.setAttribute('height', ICON_SIZE);
        copy.style.color = '#000';
        const image = new Image();
        image.src = `data:image/svg+xml;charset=utf-8,${encodeURIComponent(new XMLSerializer().serializeToString(copy))}`;
        await image.decode();
        context.drawImage(image, 0, 0, ICON_SIZE, ICON_SIZE);
    } else {
        const { content, fontFamily } = window.getComputedStyle(icon, '::before');
        const font = `${ICON_SIZE * 0.8}px ${fontFamily}`;
        const glyph = content.replace(/^["']|["']$/g, '');

        await document.fonts.load(font, glyph);
        context.font = font;
        context.textAlign = 'center';
        context.textBaseline = 'middle';
        context.fillText(glyph, ICON_SIZE / 2, ICON_SIZE / 2);
    }

    return canvas.toDataURL('image/png');
}
