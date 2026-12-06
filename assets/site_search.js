// The site search's rules that need no page (docs/features/site-search.md): recent searches, moving through the
// results with the arrow keys, keeping Tab inside the overlay and its keyboard shortcuts. Used by
// site_search_controller.js and site_search_overlay_controller.js; run under node by tests/site-search-harness.mjs.

/** At most this many recent searches are kept, newest first */
export const RECENT_LIMIT = 8;

/** A single character is no search worth keeping */
export const RECENT_MIN_LENGTH = 2;

/** SiteSearch::MAX_LENGTH - longer text is cut */
export const QUERY_MAX_LENGTH = 100;

/** How long typing has to pause before the results are asked for (ms) */
export const DEBOUNCE_MS = 200;

/**
 * The recent searches stored under `key` - query texts only, never names or results. Whatever is unreadable (another
 * format, storage refused, a private window) is an empty list.
 *
 * @returns {string[]}
 */
export function readRecent(storage, key) {
    let raw = null;
    try {
        raw = storage ? storage.getItem(key) : null;
    } catch (e) {
        return [];
    }
    if (typeof raw !== 'string' || raw === '') {
        return [];
    }
    let list;
    try {
        list = JSON.parse(raw);
    } catch (e) {
        return [];
    }
    if (!Array.isArray(list)) {
        return [];
    }

    return list
        .filter((item) => typeof item === 'string')
        .map(normalizeQuery)
        .filter((item) => item.length >= RECENT_MIN_LENGTH)
        .filter((item, index, all) => all.findIndex((other) => sameQuery(other, item)) === index)
        .slice(0, RECENT_LIMIT);
}

/** @returns {boolean} whether the list was stored */
export function writeRecent(storage, key, list) {
    try {
        if (!storage) {
            return false;
        }
        if (list.length === 0) {
            storage.removeItem(key);
        } else {
            storage.setItem(key, JSON.stringify(list.slice(0, RECENT_LIMIT)));
        }
        return true;
    } catch (e) {
        return false;
    }
}

/**
 * The list with `query` on top: once (case and spacing ignored), at most RECENT_LIMIT, a too short text not kept
 *
 * @returns {string[]}
 */
export function rememberRecent(list, query) {
    const text = normalizeQuery(query);
    if (text.length < RECENT_MIN_LENGTH) {
        return list.slice(0, RECENT_LIMIT);
    }

    return [text, ...list.filter((item) => !sameQuery(item, text))].slice(0, RECENT_LIMIT);
}

/** @returns {string[]} */
export function forgetRecent(list, query) {
    return list.filter((item) => !sameQuery(item, query));
}

export function normalizeQuery(query) {
    return String(query ?? '').replace(/\s+/g, ' ').trim().slice(0, QUERY_MAX_LENGTH).trim();
}

function sameQuery(a, b) {
    return normalizeQuery(a).toLocaleLowerCase() === normalizeQuery(b).toLocaleLowerCase();
}

/**
 * The option an arrow key moves to: -1 = the field itself. Down from the field goes to the first option, Up from the
 * first back to the field; Down on the last stays (no wrap - the list may be long), Home / End jump. Null = not a key
 * that moves.
 *
 * @returns {number|null}
 */
export function moveActive(count, current, key) {
    if (count <= 0) {
        return key === 'ArrowDown' || key === 'ArrowUp' ? -1 : null;
    }
    switch (key) {
        case 'ArrowDown':
            return Math.min(current + 1, count - 1);
        case 'ArrowUp':
            return current <= 0 ? -1 : current - 1;
        case 'Home':
            return current < 0 ? null : 0;
        case 'End':
            return current < 0 ? null : count - 1;
        default:
            return null;
    }
}

/**
 * Tab inside a dialog: from the last focusable element to the first and back with Shift; focus outside the dialog goes
 * to the first (the last with Shift). Null = leave Tab to the browser.
 *
 * @returns {number|null} the index of the element to focus
 */
export function trapIndex(count, currentIndex, shiftKey) {
    if (count === 0) {
        return null;
    }
    if (currentIndex < 0) {
        return shiftKey ? count - 1 : 0;
    }
    if (shiftKey && currentIndex === 0) {
        return count - 1;
    }
    if (!shiftKey && currentIndex === count - 1) {
        return 0;
    }

    return null;
}

/** What Bootstrap's modals compensate too: whatever is fixed or sticky to the viewport's edges */
const FIXED_CONTENT = '.fixed-top, .fixed-bottom, .is-fixed, .sticky-top';
const STICKY_CONTENT = '.sticky-top';

/**
 * Stops the page scrolling under the overlay without moving it sideways (Jan's F20): hiding a classic scrollbar widens
 * the page by its width, so the body and everything fixed get that width as padding (a sticky header also a negative
 * margin, so its background still reaches the edge) - Bootstrap's own modal recipe (ScrollBarHelper), on inline
 * styles, so a modal opened over the overlay measures no scrollbar, adds nothing and gives back what it found.
 * Overlay scrollbars (macOS "when scrolling", phones) are 0 px wide: only the overflow changes.
 *
 * @returns {function(): void} gives every touched element its inline value back
 */
export function lockPageScroll(win) {
    const doc = win.document;
    const body = doc.body;
    const width = Math.max(0, win.innerWidth - doc.documentElement.clientWidth);
    const restores = [];
    const set = (element, property, value) => {
        const before = element.style.getPropertyValue(property);
        const priority = element.style.getPropertyPriority(property);
        element.style.setProperty(property, value, priority);
        restores.push(() => {
            if (before === '') {
                element.style.removeProperty(property);
            } else {
                element.style.setProperty(property, before, priority);
            }
        });
    };
    const adjust = (element, property, delta) => {
        const current = Number.parseFloat(win.getComputedStyle(element).getPropertyValue(property)) || 0;
        set(element, property, `${current + delta}px`);
    };

    // The scrollbar goes first (Bootstrap's order): the full-width bars are then as wide as the viewport and pass the
    // width check below
    set(body, 'overflow', 'hidden');
    if (width > 0) {
        adjust(body, 'padding-right', width);
        doc.querySelectorAll(FIXED_CONTENT).forEach((element) => {
            // Only an element as wide as the viewport moves with the scrollbar
            if (element !== body && win.innerWidth <= element.clientWidth + width) {
                adjust(element, 'padding-right', width);
            }
        });
        doc.querySelectorAll(STICKY_CONTENT).forEach((element) => {
            if (element !== body && win.innerWidth <= element.clientWidth + width) {
                adjust(element, 'margin-right', -width);
            }
        });
    }

    return () => {
        restores.reverse().forEach((restore) => restore());
    };
}

/** Whether the person is typing somewhere - `/` is a character there, not a shortcut */
export function isTypingIn(element) {
    if (!element) {
        return false;
    }
    if (element.isContentEditable) {
        return true;
    }
    const tag = String(element.tagName || '').toUpperCase();

    return tag === 'TEXTAREA' || tag === 'SELECT' || (tag === 'INPUT' && !['button', 'checkbox', 'radio', 'submit', 'reset'].includes(String(element.type || '').toLowerCase()));
}

/** `/` (not while typing) or Ctrl+K / ⌘+K opens the search */
export function opensSearch(event, typing) {
    if (event.altKey) {
        return false;
    }
    if ((event.ctrlKey || event.metaKey) && String(event.key).toLowerCase() === 'k') {
        return true;
    }

    return event.key === '/' && !typing && !event.ctrlKey && !event.metaKey;
}
