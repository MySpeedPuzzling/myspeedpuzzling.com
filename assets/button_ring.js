/**
 * The ring that turns in a button while what it started takes longer than a blink (docs/design-system/buttons.md "While it
 * works", styles/_button-ring.scss). The words stay and nothing moves, so the button keeps its size in every language:
 * - an icon is there: the ring stands in its place,
 * - none: left of the words, in the room the button has there anyway,
 * - no room for that (a small button): in the place of the words.
 */

// A quick answer shows nothing
export const RING_AFTER_MS = 400;
// The apps load a picture and open their own window, and never tell the page: the ring goes by itself
export const SHARING_MS = 3000;

const EDGE = 4;
const WIDEST_GAP = 12;

const rings = new WeakMap();

/**
 * @param {Element} button
 * @param {{after?: number, atMost?: number|null, inMiddle?: boolean, onDrawn?: function(): void}} options
 *        `atMost`: ms after which it goes by itself - where nobody tells the page that it is done; `inMiddle`: always in the
 *        place of the words, 1.25rem high
 */
export function showRing(button, { after = RING_AFTER_MS, atMost = null, inMiddle = false, onDrawn = null } = {}) {
    hideRing(button);

    const ring = { drawn: null };
    rings.set(button, ring);
    // From now on it keeps its colours, although it is switched off (_button-ring.scss)
    button.setAttribute('data-working', '');

    const draw = () => {
        if (button.isConnected) {
            ring.drawn = drawRing(button, inMiddle);
            onDrawn?.();
        }
    };

    if (after > 0) {
        ring.timer = setTimeout(draw, after);
    } else {
        draw();
    }

    if (atMost !== null) {
        ring.limit = setTimeout(() => hideRing(button), atMost);
    }
}

export function hideRing(button) {
    const ring = rings.get(button);

    if (ring === undefined) {
        return;
    }

    rings.delete(button);
    clearTimeout(ring.timer);
    clearTimeout(ring.limit);
    button.removeAttribute('data-working');
    ring.drawn?.();
}

export const hasRing = (button) => rings.has(button);

/** @returns {function(): void} takes it away again */
function drawRing(button, inMiddle) {
    const place = placeOf(button, inMiddle);
    const ring = document.createElement('span');
    ring.className = 'btn-ring';
    ring.setAttribute('aria-hidden', 'true');

    if (place !== null) {
        ring.style.left = `${place.left}px`;
        ring.style.top = `${place.top}px`;
        ring.style.width = `${place.size}px`;
        ring.style.height = `${place.size}px`;
        // 2 px, thicker only with very large letters
        ring.style.borderWidth = `${Math.max(2, Math.round(place.size / 10))}px`;
        ring.style.color = place.color ?? '';
        ring.classList.toggle('btn-ring--alone', place.alone === true);
        place.icon?.classList.add('is-under-ring');
        button.classList.toggle('is-only-ring', place.insteadOfWords === true);
    }

    const position = button.style.position;

    if (place !== null && window.getComputedStyle(button).position === 'static') {
        button.style.position = 'relative';
    }

    const busy = button.getAttribute('aria-busy');
    button.setAttribute('aria-busy', 'true');

    if (place !== null) {
        button.append(ring);
    }

    return () => {
        ring.remove();
        place?.icon?.classList.remove('is-under-ring');
        button.classList.remove('is-only-ring');
        button.style.position = position;

        if (busy === null) {
            button.removeAttribute('aria-busy');
        } else {
            button.setAttribute('aria-busy', busy);
        }
    };
}

/** Where the ring goes, in px inside the button; null: nowhere (a whole row or card that is a button, without an icon) */
function placeOf(button, inMiddle) {
    const box = button.getBoundingClientRect();
    const style = window.getComputedStyle(button);
    const inside = { left: box.left + (parseFloat(style.borderLeftWidth) || 0), top: box.top + (parseFloat(style.borderTopWidth) || 0) };
    const letter = parseFloat(style.fontSize) || 16;
    const at = (centre, middle, size, more = {}) => ({ left: centre - size / 2 - inside.left, top: middle - size / 2 - inside.top, size, ...more });

    if (inMiddle) {
        return at(box.left + box.width / 2, box.top + box.height / 2, 1.25 * (parseFloat(window.getComputedStyle(document.documentElement).fontSize) || 16), { insteadOfWords: true });
    }

    const icon = [...button.querySelectorAll('i, svg')].find((part) => isSeen(part.getBoundingClientRect()));

    if (icon !== undefined) {
        const its = icon.getBoundingClientRect();

        return at(its.left + its.width / 2, its.top + its.height / 2, Math.max(12, Math.min(its.width, its.height, 1.5 * letter)), {
            icon,
            alone: wordsOf(button) === null,
            // The coral icon of a white button
            color: window.getComputedStyle(icon).color,
        });
    }

    const words = wordsOf(button);

    if (words === null) {
        return at(box.left + box.width / 2, box.top + box.height / 2, letter);
    }

    const room = words.left - inside.left;
    const small = letter * .875;

    if (room >= small + 2 * EDGE) {
        const size = room >= letter + 4 * EDGE ? letter : small;
        const gap = Math.min(WIDEST_GAP, (room - size) / 2);

        return at(words.left - gap - size / 2, box.top + box.height / 2, size);
    }

    return button.matches('.btn, .link-button') || button.childElementCount === 0
        ? at((words.left + words.right) / 2, (words.top + words.bottom) / 2, small, { insteadOfWords: true })
        : null;
}

/** The place the seen words take; words for a screen reader only are 1 px wide */
function wordsOf(button) {
    const texts = document.createTreeWalker(button, window.NodeFilter.SHOW_TEXT);
    const lines = [];

    while (texts.nextNode()) {
        const range = document.createRange();
        range.selectNodeContents(texts.currentNode);
        lines.push(...[...range.getClientRects()].filter((line) => isSeen(line) && isDrawn(texts.currentNode.parentElement, button)));
    }

    return lines.length === 0 ? null : {
        left: Math.min(...lines.map((line) => line.left)),
        right: Math.max(...lines.map((line) => line.right)),
        top: Math.min(...lines.map((line) => line.top)),
        bottom: Math.max(...lines.map((line) => line.bottom)),
    };
}

const isSeen = ({ width, height }) => width > 1 && height > 1;

const isDrawn = (element, button) => element === button || element.closest('.visually-hidden') === null;
