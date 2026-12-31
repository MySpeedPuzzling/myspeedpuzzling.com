/**
 * The website on a touch screen: the list that opens while somebody types goes down to the keyboard (docs/design-system/forms.md
 * "The list under a field"). On a phone a tap into the field also brings it to the top of the page first, with its words and an ×,
 * and the page is back where it was once the field is left. It only moves the page and sizes the list: what is typed, chosen or
 * added stays with Tom Select and the pickers' controllers. The apps have native_keyboard_fields_controller.js for it.
 */
import { isAppleTouch } from './apple_touch.js';
import { fitList, LIST_AT_MOST, listsFillTheScreen, roomBesideHelp, WINDOW_FIELDS } from './list_end.js';
import { closeList, giveCloseButton, nameInField, takeCloseButton, wordsAbove } from './list_words.js';
import { isTextField, KEYBOARD_UP, MARGIN, visibleClientTop } from './native_keyboard_keep.js';
import { bringUp, bringUpAgain, bringUpInSheet, goBackTo, headHeight } from './search_to_top.js';

/** One row and a bit. Below that a list keeps the 200 px it always had */
const LEAST = 64;

/** A keyboard is there this long after the tap at the latest */
const KEYBOARD_COMES = 700;

/** A turned phone has its new size, head and keyboard after this long at the latest, and stands still for a moment then */
const TURNS = 1500;
const STILL = 150;

/** What a keyboard leaves of a page, until the first one was seen */
const LEFT_BY_KEYBOARD = 0.5;

const pickerOf = (element) => (element instanceof Element ? element.closest('.ts-wrapper') : null);

// The page stands up for a field now
let isUp = () => false;

/**
 * The cursor goes on to the next field by itself, from a chosen brand to its puzzles. While the page is up for the first one it comes up for
 * the next as well, so the focus must not move it too: Safari does that a moment later and leaves the field too low, and Tom Select gives
 * the focus once more before anything here hears of it. Everywhere else the browser brings the field into view as always.
 *
 * @param {function(): void} give  gives the input the focus
 */
export function focusNextField(input, give) {
    if (!isUp()) {
        give();

        return;
    }

    const still = (options) => HTMLElement.prototype.focus.call(input, { ...options, preventScroll: true });
    input.focus = still;
    give();

    // Nobody brought it up: the browser's own way
    if (input.focus === still) {
        delete input.focus;
        give();
    }
}

export function installListOverKeyboard() {
    const viewport = window.visualViewport;

    if (!viewport || window.isNativeApp === true) {
        return;
    }

    // The picker with the cursor
    let picker = null;
    // The page was moved up for a field: {wrapper, input, from: where it stood (null once the phone was turned), at: where it went,
    // sheet: the scanner's sheet moved instead}
    let up = null;
    isUp = () => up !== null;
    // Safari on an iPhone: where the page went back to while the keyboard was still leaving
    let settles = null;
    let tallest = window.innerHeight;
    // The share of the page the last keyboard left, and until when one is expected
    let left = LEFT_BY_KEYBOARD;
    let expected = 0;
    let leaving = 0;
    let later = 0;
    let turned = -Infinity;
    let turning = 0;

    const touch = () => window.matchMedia('(pointer: coarse)').matches;
    const observer = new MutationObserver(() => fit());

    const seenHeight = () => {
        const covered = Math.max(window.innerHeight, tallest) - viewport.height;

        if (covered >= KEYBOARD_UP) {
            left = viewport.height / Math.max(window.innerHeight, tallest);
            expected = 0;

            return viewport.height;
        }

        // The list would open under the keyboard that is on its way and get lower a moment later
        return performance.now() < expected ? Math.min(viewport.height, window.innerHeight * left) : viewport.height;
    };

    const fit = () => {
        try {
            const content = picker?.querySelector('.ts-dropdown-content');

            if (!content || !picker.classList.contains('dropdown-active') || Math.abs(viewport.scale - 1) > 0.01) {
                return;
            }

            const dropdown = content.closest('.ts-dropdown');
            const top = visibleClientTop(viewport, window.scrollY);
            const height = seenHeight();
            const root = document.documentElement;
            const bar = height < viewport.height || root.classList.contains('is-typing') || picker.closest('.modal') ? 0 : Number.parseFloat(getComputedStyle(root).getPropertyValue('--page-end')) || 0;
            const fields = picker.closest(WINDOW_FIELDS)?.getBoundingClientRect();
            const box = content.getBoundingClientRect();
            const list = dropdown.getBoundingClientRect();
            const upwards = list.top < picker.getBoundingClientRect().top;
            const room = roomBesideHelp(content, Math.floor(upwards
                ? box.bottom - Math.max(top, fields?.top ?? top) - MARGIN
                // The lines under the rows (tom_select_list_help.js) stay above the keyboard with them
                : Math.min(top + height - bar, fields?.bottom ?? Infinity) - box.top - (list.bottom - box.bottom) - MARGIN));

            if (room < LEAST) {
                content.style.maxHeight = '';
                content.classList.remove('is-low', 'is-lowest');

                return;
            }

            fitList(content, Math.min(room, LIST_AT_MOST));
        } catch {
            // Only comfort: a list that cannot be measured stays as high as it was
        }
    };

    const wait = () => {
        clearTimeout(later);
        later = setTimeout(fit, KEYBOARD_COMES + 20);
    };

    const watch = (wrapper) => {
        observer.disconnect();
        picker = wrapper;
        const content = wrapper?.querySelector('.ts-dropdown-content');

        if (content) {
            observer.observe(wrapper, { attributes: true, attributeFilter: ['class'] });
            observer.observe(content, { childList: true });
            fit();
        }
    };

    const keyboardIsUp = () => Math.max(window.innerHeight, tallest) - viewport.height >= KEYBOARD_UP;

    /**
     * A page moved while the keyboard is still leaving: Safari on an iPhone draws the page's head at the top, but gives it the taps of a
     * strip further down until the page is moved again. One pixel and back, once the keyboard has gone; nobody sees it
     */
    const settle = () => {
        const there = settles;
        settles = null;

        if (Math.abs(window.scrollY - there) >= 2) {
            return;
        }

        goBackTo(there + 1);

        // The page ends here
        if (window.scrollY <= there) {
            goBackTo(there - 1);
        }

        requestAnimationFrame(() => {
            if (Math.abs(window.scrollY - there) < 2) {
                goBackTo(there);
            }
        });
    };

    /** The page is back where it was, unless somebody has scrolled it since or writes in another field already */
    const down = () => {
        const was = up;
        up = null;

        if (was === null) {
            return;
        }

        takeCloseButton(was.wrapper);
        delete was.input.focus;

        const isLeft = !isTextField(document.activeElement);

        if (was.sheet !== null) {
            was.sheet.back(isLeft && Math.abs(was.sheet.at() - was.at) < 2);
        } else if (was.from !== null && isLeft && Math.abs(window.scrollY - was.at) < 2) {
            goBackTo(was.from);
            settles = isAppleTouch() && keyboardIsUp() ? window.scrollY : null;
        }
    };

    const raise = (wrapper, input) => {
        // Tapped again without having been left: from where it was at first
        up?.sheet?.back(true);
        const from = up?.from ?? window.scrollY;
        let words = 0;
        const above = (head) => (words = wordsAbove(input, wrapper, window.innerHeight * left - head - 3 * MARGIN));
        const sheet = bringUpInSheet(wrapper, above);
        const head = sheet?.top ?? headHeight();

        if (sheet === null && !bringUp(input, wrapper, above(head))) {
            return;
        }

        settles = null;

        if (up && up.wrapper !== wrapper) {
            takeCloseButton(up.wrapper);
            delete up.input.focus;
        }

        up = { wrapper, input, from, at: sheet?.at() ?? window.scrollY, sheet };
        // Tom Select gives the field the focus itself, more than once: the browser would move the page for it as well
        input.focus = () => HTMLElement.prototype.focus.call(input, { preventScroll: true });

        dress(words, head);
    };

    /** The × beside the words, or without them the name in the field */
    const dress = (words, head) => {
        const { wrapper, input, sheet } = up;

        // The scanner's sheet has an × of its own right above, which closes all of it: as in the apps no second one there
        if (words > 0 && sheet === null) {
            giveCloseButton(wrapper, () => closeList(wrapper));
        } else {
            takeCloseButton(wrapper);
            nameInField(wrapper, input, head);
        }
    };

    /** The phone was turned: another page's head and other lines above the field. Where the page stood before is no place any more */
    const again = () => {
        if (up === null) {
            return;
        }

        const { wrapper, input } = up;
        let words = 0;
        const above = (head) => (words = wordsAbove(input, wrapper, seenHeight() - head - 3 * MARGIN));
        up.sheet?.back(false);
        up.sheet = bringUpInSheet(wrapper, above);
        const head = up.sheet?.top ?? headHeight();

        if (up.sheet === null) {
            bringUpAgain(input, wrapper, above(head));
        }

        up.from = null;
        up.at = up.sheet?.at() ?? window.scrollY;
        dress(words, head);
        fit();
    };

    const onceStill = () => {
        clearTimeout(turning);
        turning = setTimeout(again, STILL);
    };

    // Before Tom Select hears of the tap: it gives the field the focus on the click, and the keyboard comes with that
    document.addEventListener('click', (event) => {
        const wrapper = listsFillTheScreen() && touch() ? pickerOf(event.target) : null;
        const input = wrapper?.querySelector('.ts-control > input');

        if (!input || !event.target.closest('.ts-control') || wrapper.matches('.disabled, .dropdown-active')
            || event.target.closest('.remove, .clear-button') || (wrapper.classList.contains('multi') && event.target.closest('[data-ts-item]'))) {
            return;
        }

        if (viewport.height > tallest - KEYBOARD_UP) {
            expected = performance.now() + KEYBOARD_COMES;
            wait();
        }

        raise(wrapper, input);
    }, true);

    document.addEventListener('focusin', (event) => {
        clearTimeout(leaving);

        if (!listsFillTheScreen() || !touch()) {
            return;
        }

        const wrapper = pickerOf(event.target);

        // From one field to the next with the keyboard up: a brand is chosen, the cursor goes on to its puzzles
        if (up !== null && wrapper !== null && wrapper !== up.wrapper && event.target.matches('.ts-control > input')) {
            raise(wrapper, event.target);
        } else if (up !== null && wrapper !== up.wrapper) {
            down();
        }

        watch(wrapper);
    });

    document.addEventListener('focusout', () => {
        if (!isTextField(document.activeElement)) {
            tallest = Math.max(tallest, window.innerHeight);
        }

        // The next field has the focus only after this one lost it, and a tap is a tap on what it met
        clearTimeout(leaving);
        leaving = setTimeout(() => {
            if (pickerOf(document.activeElement) === null) {
                watch(null);
                down();
            }
        }, 120);
    });

    viewport.addEventListener('resize', () => {
        fit();

        if (settles !== null && !keyboardIsUp()) {
            settle();
        }

        if (performance.now() - turned < TURNS) {
            onceStill();
        }
    });
    viewport.addEventListener('scroll', fit);
    // Another width: the phone was turned
    window.matchMedia('(orientation: portrait)').addEventListener?.('change', () => {
        tallest = window.innerHeight;
        turned = performance.now();
        settles = null;
        onceStill();
    });
    document.addEventListener('turbo:before-cache', () => {
        clearTimeout(leaving);
        clearTimeout(later);
        clearTimeout(turning);
        settles = null;
        watch(null);

        if (up !== null) {
            takeCloseButton(up.wrapper);
            up.sheet?.back(false);
            up = null;
        }
    });
}
