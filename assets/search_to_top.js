/**
 * A tap into the search above a list on a phone (docs/design-system/filters.md "The search goes to the top on a phone"): the page moves
 * once, so that the field stands under the fixed head and the first results are in sight above the keyboard. Nothing moves
 * after that: a list that gets shorter while somebody types would pull the page down, so the page's end gets room for as
 * long as it needs it (`keepRoom`).
 */
import { OWN_SCROLLER } from './native_keyboard_keep.js';
import { scrollBehavior } from './reduced_motion.js';

const PHONE = '(hover: none) and (pointer: coarse) and (max-width: 767.98px)';

/** Between the head and the field */
export const GAP = 8;

/** Not worth moving the whole page for */
export const NEAR = 64;

/** What is seen of the page over the scanner's sheet while somebody types in it, as in the apps (_native-app.scss) */
const OVER_SHEET = 12;

/** What a keyboard with its bar leaves of the page, a little less than the smallest measured (docs/features/mobile-apps/keyboard.md) */
const LEFT_BY_KEYBOARD = 0.5;

/**
 * How far the page moves up, 0 = it stays.
 *
 * @param {number} top  the field's top, @param {number} contentEnd  the end of the page's content (both client coordinates)
 * @param {number} head  the height of what is fixed at the top, @param {number} height  of the window
 */
export function moveUp({ top, contentEnd, head, height }) {
    const way = Math.round(top - head - GAP);

    if (way < NEAR || contentEnd <= height * LEFT_BY_KEYBOARD) {
        return 0;
    }

    return way;
}

/** What is fixed at the top of the page */
export const headHeight = () => pixels('--header-height') + pixels('--compact-bar-height');

const pixelsOf = (element, name) => Number.parseFloat(getComputedStyle(element).getPropertyValue(name)) || 0;
const pixels = (name) => pixelsOf(document.documentElement, name);

/** The page itself scrolls: not a window, a sheet or a box with a scroll of its own */
function inPage(element) {
    if (element.closest(`${OWN_SCROLLER}, dialog, [popover]`) !== null) {
        return false;
    }

    for (let box = element.parentElement; box !== null && box !== document.body; box = box.parentElement) {
        const { overflowY, position } = getComputedStyle(box);

        if (position === 'fixed' || (['auto', 'scroll'].includes(overflowY) && box.scrollHeight > box.clientHeight)) {
            return false;
        }
    }

    return true;
}

/** Where the page's content ends: <main> itself reaches down to the footer on a short page */
function endOfContent(field) {
    const parts = field.closest('main')?.children ?? [];

    return Math.max(0, ...Array.from(parts, (part) => part.getBoundingClientRect().bottom));
}

/** The pages that stay as they are until the online events of February 2027 are over keep the browser's own way (docs/TODO.md) */
const wanted = () => window.matchMedia(PHONE).matches && !document.body.classList.contains('links-as-before');

/**
 * Called on the tap's `mousedown`, which would focus the field next. Returns whether the field has the focus from here: then
 * the event must do nothing more. The browser's own focus moves the page as well - half a second later, with the keyboard, an
 * iPhone puts it where it was at the tap and moves it so that the field is in the middle, also a field that is at the top.
 */
export function bringSearchUp(field) {
    if (document.activeElement === field || !bringUp(field)) {
        return false;
    }

    field.focus({ preventScroll: true });
    // The tap would have put the cursor after a word, a focus by a script puts it before all of them
    field.setSelectionRange(field.value.length, field.value.length);

    return true;
}

/**
 * The move alone, before the field has the focus. Returns whether this page does it at all, also when the field is near enough to
 * the top and nothing moved.
 *
 * @param {HTMLElement} field  what gets the focus
 * @param {HTMLElement} box  what is seen of it: a picker is more than its input
 * @param {number} above  the height of what comes along over it (list_over_keyboard.js: its words)
 */
export function bringUp(field, box = field, above = 0) {
    const page = document.scrollingElement;

    if (!page || !wanted() || !inPage(field)) {
        return false;
    }

    const way = moveUp({
        top: box.getBoundingClientRect().top - above,
        contentEnd: endOfContent(field),
        head: headHeight(),
        height: window.innerHeight,
    });

    if (way > 0) {
        moveTo(page, page.scrollTop + way, field, box);
    }

    return true;
}

/** The phone was turned: a field that is up stands at its place again, whichever way and however far that is, on any width */
export function bringUpAgain(field, box, above) {
    const page = document.scrollingElement;

    if (page && inPage(field)) {
        moveTo(page, Math.max(0, page.scrollTop + Math.round(box.getBoundingClientRect().top - above - headHeight() - GAP)), field, box);
    }
}

function moveTo(page, to, field, box) {
    keepRoom(field, page);
    jumpTo(page, to);
    const covered = coveredBy(box);

    // Before anything is painted, so it is still one move
    if (covered > 0) {
        jumpTo(page, Math.max(0, to - covered));
    }
}

/**
 * The same in the scanner's sheet, whose own part scrolls: the sheet grows to the top of the screen, as it does in the apps, and the
 * field stands at the top of that part. The page behind is left alone. Null where there is nothing of the kind.
 *
 * @param {function(number): number} above  as in bringUp(), asked with where the part starts then
 * @returns {null|{at: function(): number, top: number, back: function(boolean): void}}  `at` = where the part stands now, `top` = where it
 *     starts, `back` gives the sheet its own height again and, asked for it, scrolls to where it was
 */
export function bringUpInSheet(box, above = () => 0) {
    const part = window.matchMedia(PHONE).matches ? box.closest('.multiscan-sheet-body') : null;
    const sheet = part?.closest('.multiscan-sheet') ?? null;

    if (sheet === null) {
        return null;
    }

    const from = part.scrollTop;
    const { scrollHeight: content, offsetHeight: before } = part;
    const { top, height } = sheet.getBoundingClientRect();
    const more = Math.max(0, Math.floor(top - OVER_SHEET));
    // A browser that takes the keyboard's room from the window would push the sheet's head out of it
    sheet.style.maxHeight = `min(${Math.ceil(height + more)}px, 100vh - ${OVER_SHEET}px)`;
    part.style.height = `${before + more}px`;

    const start = part.getBoundingClientRect().top;
    const to = Math.max(0, from + Math.round(box.getBoundingClientRect().top - above(start) - start - GAP));
    const missing = to + part.clientHeight - content;

    if (missing > 0) {
        // Room under the last field. The part's own padding is a `py-…`, and those are `!important`
        part.style.setProperty('padding-bottom', `${Math.ceil(missing + pixelsOf(part, 'padding-bottom'))}px`, 'important');
    }

    part.scrollTop = to;

    return {
        at: () => part.scrollTop,
        top: start,
        back: (there) => {
            sheet.style.removeProperty('max-height');
            part.style.removeProperty('height');
            part.style.removeProperty('padding-bottom');

            if (there) {
                part.scrollTop = from;
            }
        },
    };
}

/**
 * The page goes on by `by` while somebody types: what comes under the field is behind the keyboard. A page that ends too early for
 * that gets the room at its end first.
 */
export function goOn(field, by) {
    const page = document.scrollingElement;

    if (!page) {
        return;
    }

    if (page.scrollTop + by > page.scrollHeight - page.clientHeight && wanted() && inPage(field)) {
        keepRoom(field, page);
    }

    const { pageTop = 0 } = window.visualViewport ?? {};

    // iOS moves its own view over a page that ends too early for the field, and drops that way with the next scroll: the page takes it
    // over first, nothing is seen of it. Chrome's view stays where it is
    if (window.isNativeApp === true && pageTop > page.scrollTop) {
        jumpTo(page, pageTop);
    }

    window.scrollTo({ top: page.scrollTop + by, behavior: scrollBehavior() });
}

/** Back to where the page was before bringUp() */
export function goBackTo(top) {
    const page = document.scrollingElement;

    if (page && page.scrollTop !== top) {
        jumpTo(page, top);
    }
}

/** The field has the focus, by whatever way: what is typed next can make the list shorter than where the page stands */
export function holdPage(field) {
    const page = document.scrollingElement;

    if ((page?.scrollTop ?? 0) > 0 && wanted() && inPage(field)) {
        keepRoom(field, page);
    }
}

/**
 * Without the page's own glide (`scroll-behavior`): the keyboard comes in the middle of that. `behavior: 'instant'` is not known
 * to every browser this site supports - it throws there. Never scrollBy(): iOS 26 moves an element by it twice (keyboard.md
 * "Fields above the keyboard").
 */
function jumpTo(page, top) {
    const root = document.documentElement;
    const before = root.style.scrollBehavior;
    root.style.scrollBehavior = 'auto';
    page.scrollTop = top;
    root.style.scrollBehavior = before;
}

/** What a part of the page that sticks under the head (the leaderboards' tabs) covers of the field, with the gap */
function coveredBy(field) {
    const { top, left, width, height } = field.getBoundingClientRect();

    for (const over of document.elementsFromPoint(left + width / 2, top + height / 2)) {
        if (over === field) {
            break;
        }

        for (let box = over; box !== null && !box.contains(field); box = box.parentElement) {
            if (getComputedStyle(box).position === 'sticky') {
                return Math.max(0, Math.ceil(box.getBoundingClientRect().bottom + GAP - top));
            }
        }
    }

    return 0;
}

/**
 * Room at the page's end, under everything: the page never gets too short for where it stands. It shrinks to what is still
 * needed when somebody scrolls after the field was left - not when it is left, the answer to the last letter can still be on
 * its way. So its going moves nothing either.
 *
 * As long as it is there, the browser does not hold on to a part of the old list (scroll anchoring): with the next letter that
 * part is elsewhere or gone, and Chrome moved the page after it.
 */
function keepRoom(field, page) {
    const old = document.querySelector('[data-search-room]');
    // Without the keyboard: after the × it is still up, and in the Android app it takes its room from the window
    const height = Math.max(window.innerHeight, Number(old?.dataset.searchRoom ?? 0));
    old?.remove();
    const room = document.createElement('div');
    room.setAttribute('aria-hidden', 'true');
    room.dataset.searchRoom = String(height);
    room.style.cssText = `flex: none; height: ${height}px; pointer-events: none;`;
    const { body } = document;
    body.append(room);
    body.style.overflowAnchor = 'none';

    const drop = () => {
        // Another one may stand here since
        if (room.isConnected) {
            room.remove();
            body.style.removeProperty('overflow-anchor');
        }

        window.removeEventListener('scroll', shrink);
    };

    const shrink = () => {
        if (!room.isConnected) {
            window.removeEventListener('scroll', shrink);

            return;
        }

        if (document.activeElement === field) {
            return;
        }

        // Android gives the keyboard's room back a moment after the field is left, Safari's bars go while scrolling
        const needed = Math.ceil(page.scrollTop + Math.max(height, window.innerHeight) - (page.scrollHeight - room.offsetHeight));

        if (needed > 0) {
            room.style.height = `${Math.min(needed, room.offsetHeight)}px`;

            return;
        }

        drop();
    };

    window.addEventListener('scroll', shrink, { passive: true });
    // Never in a copy kept for Back
    document.addEventListener('turbo:before-cache', drop, { once: true });
}
