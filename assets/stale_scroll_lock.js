// A scroll lock on <body> that nothing open owns any more (docs/features/mobile-apps/crash-reporting.md "Page does not
// scroll", second round 2026-12-12). Bootstrap's modal and offcanvas lock the page with inline styles on <body>
// (ScrollBarHelper: `overflow: hidden` + the scrollbar's width as `padding-right`, the values before kept as
// `data-bs-*`; the modal adds `modal-open`), the site search the same way with `global-search-shown`. Only the
// overlay's own close takes the lock off - an overlay whose element went another way (a stream, a morph or a re-render
// that replaced it while open, a close that never finished) leaves `overflow: hidden` on <body> with nothing on screen:
// the page stays put under the finger, its buttons still work.
//
// In the apps that lock also outlived Back: a kept copy of the page (native_page_cache.js, stage A/B) was refused only
// for the lock's classes and open overlays, never for the inline style, so the copy carried `overflow: hidden` and every
// Back to the page brought it again; a tab switch keeps the same document - only pull-to-refresh (a new document) took
// it off (walked on the Android emulator: the lock put on Home survived a push + Back and two tab switches). Its exact
// trigger on the tester's phone is not known - this closes the hole and is a safety net, not the root cause.
//
// This module is the one rule: `releaseStaleBodyLock()` takes off a lock no shown overlay owns - from a copy before it
// is kept (prepareSnapshot), and as a safety net from the live page whenever a page is put in place, refreshed, shown
// again or a stream was rendered.

// What owns a lock on <body> while it is open, closing or opening (Bootstrap 5.2: `.show` stays until a close has ended,
// the backdrops are there from the first moment of an open to the end of a close); the web's search overlay holds its
// lock until its fade has ended (`.ss-overlay` un-hidden), its class on <body> goes at the fade's start
export const BODY_LOCK_OWNERS = '.modal.show, .modal-backdrop, .offcanvas.show, .offcanvas.showing, .offcanvas.hiding, .offcanvas-lg.show, .offcanvas-backdrop, .ss-overlay:not([hidden])';

// Bootstrap's ScrollBarHelper keeps the value a style had before as `data-bs-<property>` (none = it was empty)
const BOOTSTRAP_COPIES = [['data-bs-overflow', 'overflow'], ['data-bs-padding-right', 'padding-right'], ['data-bs-margin-right', 'margin-right']];

function lockedByStyle(body) {
    return body.style.getPropertyValue('overflow') === 'hidden' || body.style.getPropertyValue('overflow-y') === 'hidden';
}

/** Whether <body> (the live one or a copy) carries a scroll lock no shown overlay owns */
export function hasStaleBodyLock(body) {
    if (!body || !body.style || body.classList.contains('global-search-shown') || body.querySelector(BODY_LOCK_OWNERS) !== null) {
        return false;
    }

    return lockedByStyle(body) || body.classList.contains('modal-open');
}

/**
 * Takes a lock no shown overlay owns off <body> the way Bootstrap's own reset() does - every style back from its
 * `data-bs-*` copy, `overflow` / `padding-right` removed where no copy was kept, `modal-open` off. True when there was one.
 */
export function releaseStaleBodyLock(body) {
    if (!hasStaleBodyLock(body)) {
        return false;
    }

    body.classList.remove('modal-open');

    BOOTSTRAP_COPIES.forEach(([attribute, property]) => {
        [body, ...body.querySelectorAll(`[${attribute}]`)].forEach((element) => {
            if (!element.hasAttribute(attribute)) {
                return;
            }

            const value = element.getAttribute(attribute);
            if (value === null || value === '') {
                element.style.removeProperty(property);
            } else {
                element.style.setProperty(property, value);
            }

            element.removeAttribute(attribute);
        });
    });

    // Locked without Bootstrap's copy (its lock on a page saved before, the site search's own): the page's scroll back
    if (lockedByStyle(body)) {
        body.style.removeProperty('overflow');
        body.style.removeProperty('overflow-y');
        body.style.removeProperty('padding-right');
    }

    if (body.getAttribute('style') === '') {
        body.removeAttribute('style');
    }

    return true;
}

/**
 * The safety net on the live page: every page Turbo puts in place (a visit, a restored copy, Back), a frame, a stream
 * (the badge counts, a list updated while a sheet was open), a page refreshed in place or shown again in the apps
 * starts without a lock nobody owns
 */
export function installStaleScrollLockRelease(doc = document, win = window) {
    const release = () => {
        try {
            releaseStaleBodyLock(doc.body);
        } catch {
            // Never in the way of a page
        }
    };
    // A stream's actions run right after its event: looked at once they are in place
    const afterStream = () => win.setTimeout(release, 0);

    ['turbo:render', 'turbo:load', 'turbo:frame-load', 'msp:page-refreshed', 'msp:shown-again'].forEach((name) => doc.addEventListener(name, release));
    doc.addEventListener('turbo:before-stream-render', afterStream);
    doc.addEventListener('visibilitychange', () => {
        if (doc.visibilityState === 'visible') {
            release();
        }
    });
}
