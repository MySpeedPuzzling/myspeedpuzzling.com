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
