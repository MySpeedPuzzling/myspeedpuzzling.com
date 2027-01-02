// A frame that is drawn again after every choice keeps what the person looks at where it was: the control just changed, the
// boxes that scroll inside it (`data-keep-scroll`) and the focus. Everything is found again by its id.
// The frame needs `overflow-anchor: none`: else Chrome holds on to a line that is gone and moves the page by hundreds of pixels.

import { KEYBOARD_UP } from './native_keyboard_keep.js';

/**
 * @param {Element} frame
 * @param {string|null} changed the id of the control changed last
 */
export function placeOf(frame, changed) {
    const { ownerDocument: page } = frame;
    const focused = frame.contains(page.activeElement) && page.activeElement.id ? page.activeElement.id : null;
    const id = [changed, focused].find((one) => one && frame.contains(page.getElementById(one))) ?? null;

    return {
        id,
        top: id === null ? 0 : page.getElementById(id).getBoundingClientRect().top,
        focused,
        boxes: [...frame.querySelectorAll('[data-keep-scroll][id]')].map((box) => [box.id, box.scrollTop]),
    };
}

/**
 * @param {Element} frame the same frame with its new content
 * @param {ReturnType<typeof placeOf>} place
 */
export function putBack(frame, place) {
    const { ownerDocument: page } = frame;
    const find = (id) => {
        const element = id === null ? null : page.getElementById(id);

        return element && frame.contains(element) ? element : null;
    };

    // The boxes first: they move what stands in them
    place.boxes.forEach(([id, top]) => {
        const box = find(id);

        if (box) {
            box.scrollTop = top;
        }
    });

    // Before the page moves: focus that went with the old content comes back, nobody gets one they did not have
    find(place.focused)?.focus({ preventScroll: true });

    const moved = (find(place.id)?.getBoundingClientRect().top ?? place.top) - place.top;

    if (Math.abs(moved) >= 1) {
        // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
        page.defaultView.scrollTo({ top: page.defaultView.scrollY + moved, behavior: 'instant' });
    }
}

/** Where the page's own bars end, 0 where it has none */
export function endOfBars(win) {
    const root = win.getComputedStyle(win.document.documentElement);
    const height = (name) => Number.parseFloat(root.getPropertyValue(name)) || 0;

    return height('--header-height') + height('--compact-bar-height');
}

const LATE_PICTURE_MS = 3000;

// Only one of the two below holds the page: what is held by holdInPlace(), and the end of what holdStill() still watches
let held = null;
let stopWatching = () => {};

/** What moves when the element is scrolled to: a box around it, else the page */
export const scrollerOf = (element) => {
    const { ownerDocument: page } = element;

    for (let box = element.parentElement; box && box !== page.body; box = box.parentElement) {
        if (box.scrollHeight > box.clientHeight && ['auto', 'scroll'].includes(page.defaultView.getComputedStyle(box).overflowY)) {
            return box;
        }
    }

    return page.scrollingElement;
};

/**
 * `change()` makes the page at `place` longer or shorter. The field somebody is in further down must not move under their
 * finger; with the whole place scrolled off the top, what is in the middle of the screen stays. Else the page changes as
 * usual. Safari before 27 does not do this at all, Chrome not at the top of the page - so the browser is kept out of it.
 *
 * @param {Element} place
 * @param {() => void} change
 */
export function holdStill(place, change) {
    const { ownerDocument: page } = place;
    const view = page.defaultView;
    const isBelow = (element) => Boolean(element) && (place.compareDocumentPosition(element) & 4) !== 0 && !place.contains(element);
    const { activeElement: focused } = page;
    let seen = null;

    if (focused?.matches?.('input, textarea, select') && isBelow(focused)) {
        const { top, bottom } = focused.getBoundingClientRect();
        seen = bottom > 0 && top < view.innerHeight ? focused : null;
    }

    const scroller = scrollerOf(place);

    // Behind the page's header nobody sees it either
    if (seen === null && place.getBoundingClientRect().bottom < (scroller === page.scrollingElement ? endOfBars(view) : 0)) {
        const middle = page.elementFromPoint(view.innerWidth / 2, view.innerHeight / 2);
        seen = isBelow(middle) ? middle : null;
    }

    if (seen === null) {
        change();

        return;
    }

    // A refused form is being finished: its mistake keeps its place, and with it what is here
    if (held !== null && scroller === page.scrollingElement) {
        change();

        return;
    }

    stopWatching();
    const before = seen.getBoundingClientRect().top;
    scroller.style.setProperty('overflow-anchor', 'none');
    change();

    const putItBack = () => {
        const moved = seen.getBoundingClientRect().top - before;

        // Gone with the change = nothing to hold on to
        if (Math.abs(moved) >= 1 && seen.isConnected && seen.getClientRects().length > 0) {
            scroller.scrollTo({ top: scroller.scrollTop + moved, behavior: 'instant' });
        }
    };
    putItBack();

    // A chosen puzzle's picture has no height until it is here. Told before the page is drawn; who scrolls is left alone
    let left = scroller.scrollTop;
    const watcher = new view.ResizeObserver(() => {
        if (Math.abs(scroller.scrollTop - left) > 1) {
            watcher.disconnect();

            return;
        }

        putItBack();
        left = scroller.scrollTop;
    });
    watcher.observe(place);
    view.setTimeout(() => watcher.disconnect(), LATE_PICTURE_MS);
    stopWatching = () => watcher.disconnect();

    view.requestAnimationFrame(() => view.requestAnimationFrame(() => {
        if (held === null || scroller !== page.scrollingElement) {
            scroller.style.removeProperty('overflow-anchor');
        }
    }));
}

export const BY_A_PERSON = ['touchstart', 'pointerdown', 'wheel', 'keydown'];
const PICKER = '[data-controller~="symfony--ux-autocomplete--autocomplete"]';

/** The limit. Most pages are finished long before */
const HELD_MS = 3000;

/** Finished, and nothing has moved for this long: a built picker gets its first values and their picture a moment later */
const STANDS_MS = 200;

/** What stands above `place` is still being built: a picker without its list or waiting for it, a picture on its way */
const isBeingFinished = (place) => {
    const isAbove = (element) => (place.compareDocumentPosition(element) & 2) !== 0 && !element.contains(place);
    const isOpen = (element) => (element.matches(PICKER) ? !element.tomselect : element.matches('.ts-wrapper') || (!element.complete && element.getClientRects().length > 0));

    return [...(place.closest('form') ?? place.ownerDocument).querySelectorAll(`${PICKER}, .ts-wrapper.loading, img`)]
        .some((element) => isAbove(element) && isOpen(element));
};

/**
 * The page was just moved to `place` (the mistake of a refused form) and is not finished yet: `place` keeps its height on
 * the screen until it is. Not left to the browser: Safari 27 holds on to a line only while what is above it grows, not while
 * it shrinks. It ends at once, and moves nothing any more, when
 * - somebody touches the page, turns the wheel or presses a key,
 * - the page scrolls by itself: on the iPhone it rolls on long after the finger is gone,
 * - the focus goes to something else, or the keyboard opens.
 *
 * @param {Element} place
 */
export function holdInPlace(place) {
    letGo();
    stopWatching();

    const { ownerDocument: page } = place;
    const view = page.defaultView;
    const { style } = page.documentElement;
    const heightSeen = () => view.visualViewport?.height ?? view.innerHeight;
    const { top } = place.getBoundingClientRect();
    const height = heightSeen();
    const until = Date.now() + HELD_MS;
    let left = view.scrollY;
    let stands = Date.now();
    let frame = null;

    const look = () => {
        const isTaken = Math.abs(view.scrollY - left) > 1 || height - heightSeen() > KEYBOARD_UP;

        if (isTaken || !place.isConnected || Date.now() > until) {
            letGo();

            return;
        }

        const moved = place.getBoundingClientRect().top - top;

        if (Math.abs(moved) >= 1) {
            // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
            view.scrollTo({ top: view.scrollY + moved, left: 0, behavior: 'instant' });
            left = view.scrollY;
            stands = Date.now();
        } else if (isBeingFinished(place)) {
            stands = Date.now();
        } else if (Date.now() - stands > STANDS_MS) {
            letGo();

            return;
        }

        frame = view.requestAnimationFrame(look);
    };
    const onFocus = ({ target }) => place.contains(target) || letGo();

    held = () => {
        view.cancelAnimationFrame(frame);
        style.overflowAnchor = '';
        BY_A_PERSON.forEach((name) => view.removeEventListener(name, letGo, true));
        page.removeEventListener('focusin', onFocus);
    };
    style.overflowAnchor = 'none';
    BY_A_PERSON.forEach((name) => view.addEventListener(name, letGo, { capture: true, passive: true }));
    page.addEventListener('focusin', onFocus);
    frame = view.requestAnimationFrame(look);
}

/** Nothing is held any more */
export function letGo() {
    const end = held;
    held = null;
    end?.();
}
