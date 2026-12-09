// The page's scroller on phone web (docs/features/home-feed/phase-1b-navigation.md "Inner scroller"): below 992 px a web
// page with the tab bar scrolls inside `#page-scroller` (base.html.twig), not the document - so iOS Safari never folds its
// toolbar and the bars sit still (LinkedIn's mobile web). Everywhere else (desktop, tablets ≥ 992, the apps, the
// full-screen pages without the bar, the chat page) the wrapper is `display: contents` and the document scrolls as
// always. CSS decides which (`_web-tab-bar.scss`); this module only reads it, so code asks here instead of `window`:
//
//   scrollRoot()          the element that scrolls the page (the wrapper, else document.scrollingElement)
//   pageScrollY()         its scrollTop (window.scrollY elsewhere)
//   scrollPageTo(top)     / scrollPageBy(top) - an options object or a number; `behavior` as in Element.scrollTo
//   onPageScroll(fn)      a scroll listener for the page wherever it scrolls; returns the function that removes it
//
// Look the root up at each call: a Turbo visit replaces <body> and with it the wrapper.

export const PAGE_SCROLLER_ID = 'page-scroller';

export function pageScroller() {
    const element = document.getElementById(PAGE_SCROLLER_ID);

    if (element === null) {
        return null;
    }

    const style = window.getComputedStyle(element);
    const overflow = style.overflowY;

    // `hidden` = held still by an open overlay (it still is the page's scroller); `display: contents` = no box at all
    return style.display !== 'contents' && (overflow === 'auto' || overflow === 'scroll' || overflow === 'hidden') ? element : null;
}

export function scrollRoot() {
    return pageScroller() ?? document.scrollingElement ?? document.documentElement;
}

export function pageScrollY() {
    const scroller = pageScroller();

    return scroller === null ? window.scrollY : scroller.scrollTop;
}

function options(top, behavior) {
    return typeof top === 'object' && top !== null ? top : { top, behavior: behavior ?? 'auto' };
}

export function scrollPageTo(top, behavior) {
    const scroller = pageScroller();

    (scroller ?? window).scrollTo(options(top, behavior));
}

export function scrollPageBy(top, behavior) {
    const scroller = pageScroller();

    (scroller ?? window).scrollBy(options(top, behavior));
}

// A capture listener on window hears the wrapper's scroll events too (they do not bubble) - and keeps working when a
// Turbo visit swaps the wrapper. Only the page's own scrolling is passed on, never a chip strip's or a dropdown's
export function onPageScroll(listener) {
    const handler = (event) => {
        const target = event.target;

        if (target === document || target === document.documentElement || target === document.body || (target instanceof Element && target.id === PAGE_SCROLLER_ID)) {
            listener(event);
        }
    };

    window.addEventListener('scroll', handler, { passive: true, capture: true });

    return () => window.removeEventListener('scroll', handler, { capture: true });
}

// ---- the scroll position of each history entry (Back lands where you were) -----------------------------------------
// A browser restores only the document's scroll. So each entry gets a key in history.state (`mspScrollKey`), the
// scroller's position is kept under it in sessionStorage, and on Back the inline script
// _page_scroller_restore.html.twig puts it back before the first paint (page_scroller_controller.js follows what grows
// in later). app.js turns a Turbo Back into a full load, which wipes history.state - `rememberBackTarget()` leaves the
// entry's key for that load.

const STORE = 'msp-page-scroll';
const NEXT = 'msp-page-scroll-next';
const KEEP = 50;

const current = { element: null, key: null };

export function newScrollKey() {
    return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
        ? crypto.randomUUID()
        : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2)}`;
}

// This page's entry carries its key (merged into Turbo's own state, which Turbo writes anew at its start and on a
// redirect - so this runs on connect and again on turbo:load)
export function markHistoryEntry() {
    if (current.key === null) {
        return;
    }

    const state = window.history.state;

    if (state !== null && typeof state === 'object' && state.mspScrollKey === current.key) {
        return;
    }

    try {
        window.history.replaceState({ ...(state !== null && typeof state === 'object' ? state : {}), mspScrollKey: current.key }, '', window.location.href);
    } catch {
        // A state the browser refuses: this entry starts at the top on Back
    }
}

export function trackPageScroll(element, key) {
    current.element = element;
    current.key = key;
    markHistoryEntry();
}

export function untrackPageScroll(element) {
    if (current.element === element) {
        rememberPageScroll();
        current.element = null;
    }
}

// Writes the scroller's position under the entry's key (only while the page scrolls in it; elsewhere the browser does)
export function rememberPageScroll() {
    const element = current.element;

    if (element === null || current.key === null || !element.isConnected || pageScroller() !== element) {
        return;
    }

    try {
        const saved = JSON.parse(window.sessionStorage.getItem(STORE) ?? '[]');
        const list = Array.isArray(saved) ? saved.filter((entry) => Array.isArray(entry) && entry[0] !== current.key) : [];

        list.push([current.key, Math.round(element.scrollTop)]);
        window.sessionStorage.setItem(STORE, JSON.stringify(list.slice(-KEEP)));
    } catch {
        // No storage: Back starts at the top
    }
}

// app.js, right before it turns a Turbo Back/Forward into a full load: the page that is left keeps its position, and
// the load that follows learns which entry it is (history.state - already the target's - is gone after the load)
export function rememberBackTarget(url) {
    rememberPageScroll();

    const key = window.history.state?.mspScrollKey;

    if (typeof key !== 'string') {
        return;
    }

    try {
        window.sessionStorage.setItem(NEXT, JSON.stringify({ url: new URL(url, window.location.href).href, key }));
    } catch {
        // No storage: Back starts at the top
    }
}
