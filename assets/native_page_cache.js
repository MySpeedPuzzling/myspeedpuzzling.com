// The apps' page cache, stage A (docs/features/mobile-apps/native-chrome.md "Page cache"). The server marks the pages a
// WebView may keep (NativeSnapshotPolicy: `turbo-cache-control: no-preview`, class A, only in shells advertising
// `nav-badges`); Turbo then keeps a copy of such a page when the player leaves it, and Back shows that copy at once and
// without a request. Every other page stays `no-cache`. This module keeps the copies honest - apps only (app.js):
//
// - Hotwire iOS 1.3.1 #276 (open upstream): a visit that already carries a response (a GET form's answer, the target of
//   a redirect Turbo follows) renders a cached copy of its URL instead of the response and never completes. Every visit
//   passes through `Turbo.navigator.startVisit` (both shells' adapters call it for every visit, Back included); a visit
//   with a response never meets a copy there. On top: any redirected fetch answer drops the copies at once, and the
//   page being left during that visit is not kept either (the redirect may lead back to it - Android's navigator then
//   pops to the previous screen and restores it, which must load it fresh).
// - Every WebView's copies are dropped (a generation number in localStorage, read at every visit's start and on the
//   `storage` event) on any Turbo form submission (any method - but a GET form answered with a Turbo Stream into the same
//   page, the full Times boards' "Show more" and gap row: a GET changes nothing on the server, and dropping would keep the
//   board itself from being kept for Back), any Live Component action, a change of the viewer
//   (sign-in, sign-out, another account, membership - the `data-msp-viewer` of the `msp-native-auth` meta): each tab and
//   the modal sheet have a WebView of their own, and a result saved in the Add tab must not leave the Puzzles tab's copy.
// - A page that arrives fresh is stamped on <body> with the device clock (`data-msp-fetched-at`), the generation and
//   the viewer of that moment. A copy older than MAX_AGE_MS, or from an earlier generation or another viewer, is dropped
//   before any visit starts and never stored - whatever order Turbo stores the page left and fires the new page's
//   events in.
// - The copy, never the live page, is cleaned before it is stored (the shells also ask Turbo for a copy when a screen
//   merely disappears - a tab switch - and the player comes back to the same live page): dropdowns closed, flash
//   messages, toasts and announcers of revealed rows gone, TomSelect pickers and flatpickr calendars taken back to the plain field (their controllers
//   build them again on the restored copy), the player card gone. A page with something open over it (the search, a modal, an offcanvas, a
//   dialog), a busy Live Component, a flatpickr with a second input or a field the player changed is not kept at all -
//   Back loads it fresh.
// - Class B pages (stage B) are refreshed in place after the copy is shown (native_page_refresh.js); the refreshed page
//   is stamped like a fresh one (REFRESHED_EVENT).
// - The restored copy carries `data-msp-snapshot` on <body>: such a page never reports its own unread counts to the
//   shell (native_nav_buttons_controller.js).
// - A copy that goes (dropped, pushed out of Turbo's ten, replaced by a newer copy of its URL, or never kept) lets go of
//   the viewport first (left_page_release.js releaseResponsivePictures()): Chromium keeps every picture whose srcset /
//   sizes depends on the viewport, and with it the whole copy, until the picture stops depending on it - each copy ever
//   made stayed in memory for the document's life on Android (docs/features/mobile-apps/performance.md).

import { releaseResponsivePictures, TRANSITION_SETTLED_MS } from './left_page_release.js';

import { releaseStaleBodyLock } from './stale_scroll_lock.js';

export const MAX_AGE_MS = 10 * 60 * 1000;
export const GENERATION_KEY = 'msp-page-cache-generation';
export const VIEWER_KEY = 'msp-page-cache-viewer';
export const FETCHED_AT = 'data-msp-fetched-at';
export const GENERATION = 'data-msp-generation';
export const VIEWER = 'data-msp-viewer';
export const RESTORED = 'data-msp-snapshot';

export const OPEN_OVER_THE_PAGE = '.modal.show, .modal-backdrop, .offcanvas.show, .offcanvas-backdrop, dialog[open], .lg-container.lg-show, .players-card-layer:not([hidden])';
// The last one: rows on their way (_show_more.html.twig). Its ring would turn in the copy for ever, with "This takes longer than usual"
export const BUSY = '[aria-busy="true"], [data-live-is-loading], .show-more-ring:not(.d-none), .show-more-behind';
// A flatpickr showing the day in a second input or the device's own picker (its field hidden either way): the copy
// would get a third one - such a page is not kept (the Times boards' members' own dates: their page is not kept then)
const NOT_RESTORABLE = 'input.flatpickr-input[type="hidden"]';
// The page refreshed in place (native_page_refresh.js REFRESHED_EVENT - not imported: that module imports this one)
const REFRESHED_EVENT = 'msp:page-refreshed';
const UNTOUCHABLE_TYPES = ['hidden', 'submit', 'button', 'reset', 'image', 'file'];
// Said once, right after a reveal (_window_announcer.html.twig: focus the first new row, a polite live region): a copy
// would run it again on Back - the page would jump to that row
const SAID_ONCE = '[data-controller~="leaderboard-window"], #leaderboard-window-live';
// Pickers built by a script: taken out of the copy (takeWidgetsBack), so their own fields never count
export const WIDGETS = '.ts-wrapper, .ts-dropdown, .flatpickr-calendar';
// A class B copy re-renders every Live Component from its props at once (native_page_refresh.js): their fields - the
// filters a component keeps in its model - come back as the props say, so they never keep such a copy from being kept
export const LIVE_ROOT = '[data-controller~="live"]';

/**
 * A GET form answered with a Turbo Stream into the page (`data-turbo-stream` on the form or its button): it changes
 * nothing on the server (no state change on GET - StateChangingGetRoutesTest), so it drops no copy. Any other method,
 * and a plain GET form (a visit), still does
 */
export function answeredInPlace(submission) {
    if (!submission || submission.isSafe !== true) {
        return false;
    }

    return [submission.submitter, submission.formElement]
        .some((element) => element && typeof element.hasAttribute === 'function' && element.hasAttribute('data-turbo-stream'));
}

/** Whether this page is a copy restored from the page cache (the shell gets no counts from it) */
export function restoredFromSnapshot(doc = document) {
    return doc.body !== null && doc.body.hasAttribute(RESTORED);
}

/** Turbo's cache key of a location: the URL without its #anchor (Turbo 8's toCacheKey / getRequestURL) */
export function cacheKeyOf(location) {
    return String(location && location.href !== undefined ? location.href : location).replace(/#.*$/, '');
}

/**
 * Cleans a copy of <body> before it is stored; false = do not keep this page (Back loads it fresh). `refreshes`: the
 * page is class B (refreshed in place after Back)
 */
export function prepareSnapshot(body, refreshes = false) {
    if (!body || !body.hasAttribute(FETCHED_AT)) {
        return false;
    }

    if (body.classList.contains('modal-open') || body.classList.contains('global-search-shown')) {
        return false;
    }

    // The player card (players_card_controller.js) is the way to the page the player left for: Back shows the list
    // without it
    body.querySelectorAll('.players-card-layer').forEach((layer) => layer.remove());
    // The boxes behind the iPhone's bars stay a moment after the last window (native_window_strips.js)
    body.querySelectorAll('.window-strips').forEach((strips) => strips.remove());

    const ignored = refreshes ? `${WIDGETS}, ${LIVE_ROOT}` : WIDGETS;
    if (body.querySelector(`${OPEN_OVER_THE_PAGE}, ${BUSY}, ${NOT_RESTORABLE}`) !== null || hasTouchedField(body, ignored)) {
        return false;
    }

    // A scroll lock nothing open owns (an overlay whose element went another way) is never kept: the copy would bring
    // it back with every Back (stale_scroll_lock.js)
    releaseStaleBodyLock(body);

    body.querySelectorAll('.dropdown-menu.show').forEach((menu) => {
        menu.classList.remove('show');
        menu.removeAttribute('data-bs-popper');
        menu.removeAttribute('data-popper-placement');
        ['position', 'inset', 'margin', 'transform'].forEach((property) => menu.style.removeProperty(property));
        if (menu.getAttribute('style') === '') {
            menu.removeAttribute('style');
        }
    });
    // A list behind ⋯ that stands at the bottom of the screen or is just going down (action_list.js)
    body.querySelectorAll('.action-list-shade, .action-list-head').forEach((element) => element.remove());
    body.querySelectorAll('.action-list[popover]').forEach((list) => {
        ['popover', 'data-closing', 'data-scrolls', 'tabindex'].forEach((name) => list.removeAttribute(name));
    });
    body.querySelectorAll('[data-bs-toggle="dropdown"].show, [data-bs-toggle="dropdown"][aria-expanded="true"]').forEach((toggle) => {
        toggle.classList.remove('show');
        toggle.setAttribute('aria-expanded', 'false');
    });
    body.querySelectorAll('.tooltip, .popover').forEach((element) => element.remove());
    // Flash messages (_flash_notice.html.twig, the floating ones) say something once
    body.querySelectorAll('main > [data-flash]').forEach((flash) => flash.remove());
    body.querySelectorAll('#toast-container > *').forEach((toast) => toast.remove());
    // "This did not load. Try again" under a list (frame_more.js): its button would do nothing in the copy
    body.querySelectorAll('.show-more-late').forEach((words) => words.remove());
    body.querySelectorAll(SAID_ONCE).forEach((element) => element.remove());
    // Rows a "Show more" put in (puzzle_load_more_controller.js) are ordinary rows of the copy: the library never saw a script
    // add them, so the refresh compares them with the server's. With the mark it took them all out and built them again
    body.querySelectorAll('[data-msp-appended]').forEach((row) => row.removeAttribute('data-msp-appended'));
    takeWidgetsBack(body);

    body.setAttribute(RESTORED, '');

    return true;
}

// The option a browser selects in an untouched single select: the last one marked `selected`, else the first enabled one
// (none in a list box - `size` over 1)
function defaultIndexOf(select) {
    const options = [...select.options];
    let index = -1;
    options.forEach((option, position) => {
        if (option.defaultSelected) {
            index = position;
        }
    });

    return index === -1 && select.size <= 1 ? options.findIndex((option) => !option.disabled) : index;
}

/**
 * TomSelect and flatpickr build their widget next to the field (TomSelect: `.ts-wrapper` after it, the field hidden with
 * `tomselected`; flatpickr: its calendar on <body>). A copy is restored as plain HTML, so its controllers build the
 * widget again: the copy keeps only the field, as the server sent it (TomSelect's own destroy(), on the copy)
 */
function takeWidgetsBack(body) {
    body.querySelectorAll(WIDGETS).forEach((widget) => widget.remove());
    // The date picker's clear button and its box (datepicker_locale.js addClearButton): the field stays where it was
    body.querySelectorAll('.date-picker-clear').forEach((button) => button.remove());
    body.querySelectorAll('.date-picker-box').forEach((box) => box.replaceWith(...box.childNodes));
    body.querySelectorAll('.tomselected').forEach((field) => {
        field.classList.remove('tomselected', 'ts-hidden-accessible');
        if (field.getAttribute('tabindex') === '-1') {
            field.removeAttribute('tabindex');
        }
        if (field.getAttribute('class') === '') {
            field.removeAttribute('class');
        }
    });
}

/**
 * Whether a field inside `body` differs from what the server sent (a select: from the browser's own default); fields
 * inside an element matching `ignored` do not count
 */
export function hasTouchedField(body, ignored = null) {
    return [...body.querySelectorAll('input, textarea, select')]
        .some((field) => (ignored === null || field.closest(ignored) === null) && isTouched(field));
}

/** Whether one field differs from what the server sent (a file is never counted: no page can be sent with one) */
export function isTouched(field) {
    if (field.tagName === 'SELECT') {
        return field.multiple
            ? [...field.options].some((option) => option.selected !== option.defaultSelected)
            : field.selectedIndex !== defaultIndexOf(field);
    }
    if (field.type === 'checkbox' || field.type === 'radio') {
        return field.checked !== field.defaultChecked;
    }

    return !UNTOUCHABLE_TYPES.includes(field.type) && field.value !== field.defaultValue;
}

/** Whether a snapshot is of a class B page (its head carries the refresh meta - Turbo 8's HeadSnapshot) */
function refreshesInPlace(snapshot) {
    const head = snapshot && snapshot.headSnapshot;

    return head !== undefined && head !== null && typeof head.getMetaValue === 'function' && head.getMetaValue('msp-page-cache') === 'refresh';
}

/**
 * Without the rules no page may be kept: every page loaded says `no-cache` to Turbo itself (fail closed)
 */
function exemptEveryPage(Turbo, doc) {
    const exempt = () => {
        try {
            Turbo.cache.exemptPageFromCache();
        } catch {
            const meta = doc.querySelector('meta[name="turbo-cache-control"]');
            if (meta) {
                meta.setAttribute('content', 'no-cache');
            }
        }
    };
    exempt();
    doc.addEventListener('turbo:load', exempt);
}

/**
 * Installs the rules on Turbo (the module's own import in app.js). Returns false when Turbo is not the one these
 * rules were written for: without `navigator.startVisit` no page is kept at all; without the snapshot cache object
 * every copy is dropped at each visit's start and no page is kept either.
 */
export function installNativePageCache(Turbo, win = window) {
    const doc = win.document;
    const navigator = Turbo && Turbo.navigator;
    const view = Turbo && Turbo.session && Turbo.session.view;
    const cache = view && view.snapshotCache;

    if (navigator && navigator.mspPageCache) {
        return false;
    }

    if (!navigator || typeof navigator.startVisit !== 'function') {
        exemptEveryPage(Turbo, doc);
        return false;
    }

    // localStorage that refused a write (full, or switched off): the other WebViews cannot be told any more - nothing is
    // kept from then on and every copy is dropped (fail closed)
    let storageBroken = false;

    const read = (key) => {
        try {
            return win.localStorage.getItem(key);
        } catch {
            return null;
        }
    };
    const write = (key, value) => {
        try {
            win.localStorage.setItem(key, value);
        } catch {
            storageBroken = true;
            clearHere();
        }
    };

    const understood = cache !== undefined && cache !== null && typeof cache.put === 'function'
        && cache.entries !== null && typeof cache.entries === 'object' && Array.isArray(cache.keys);
    if (!understood) {
        exemptEveryPage(Turbo, doc);
    }

    function clearHere() {
        try {
            Turbo.cache.clear();
        } catch {
            try {
                if (cache && typeof cache.clear === 'function') {
                    cache.clear();
                }
            } catch {
                // Nothing left to try: the visit goes on regardless
            }
        }
    }

    let seen = read(GENERATION_KEY);
    // From a redirected answer until the next visit that is no redirect's or form's answer: no copy is kept
    let afterRedirect = false;

    // Drops the copies in every WebView: here at once, the others at their next visit (or the storage event)
    const dropEverywhere = () => {
        seen = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 10)}`;
        write(GENERATION_KEY, seen);
        clearHere();
    };

    const followOtherWebViews = () => {
        const current = read(GENERATION_KEY);
        if (current !== seen) {
            seen = current;
            clearHere();
        }
    };

    // A copy that goes: its pictures let go of the viewport once it is surely not the page on screen (a Back that took
    // it just before it was dropped has put it into the document by then)
    const letGo = (snapshot) => {
        const body = snapshot && snapshot.element;
        if (!body || typeof body.querySelectorAll !== 'function') {
            return;
        }
        win.setTimeout(() => {
            try {
                if (!body.isConnected) {
                    releaseResponsivePictures(body);
                }
            } catch {
                // Never in the way of a visit
            }
        }, TRANSITION_SETTLED_MS);
    };

    const evict = (key) => {
        if (!understood) {
            clearHere();
            return;
        }
        letGo(cache.entries[key]);
        delete cache.entries[key];
        const index = cache.keys.indexOf(key);
        if (index > -1) {
            cache.keys.splice(index, 1);
        }
    };

    // A copy is good while it is young enough and was rendered under this generation and for this viewer
    const isCurrent = (body) => {
        if (!body || typeof body.getAttribute !== 'function') {
            return false;
        }
        const fetchedAt = Number(body.getAttribute(FETCHED_AT));
        const age = Date.now() - fetchedAt;

        // A clock that went back makes a negative age: not trusted either
        return fetchedAt > 0 && age >= 0 && age <= MAX_AGE_MS
            && body.getAttribute(GENERATION) === (read(GENERATION_KEY) ?? '')
            && body.getAttribute(VIEWER) === (read(VIEWER_KEY) ?? '');
    };

    const dropOldCopies = () => {
        if (!understood) {
            clearHere();
            return;
        }
        for (const key of Object.keys(cache.entries)) {
            if (!isCurrent(cache.entries[key] && cache.entries[key].element)) {
                evict(key);
            }
        }
    };

    // Every visit, native Back included, starts here - before Turbo asks whether it has a copy
    const startVisit = navigator.startVisit;
    navigator.startVisit = function (...args) {
        const options = args[2];
        try {
            if (storageBroken) {
                clearHere();
            }
            followOtherWebViews();
            dropOldCopies();
            if (options && options.response) {
                clearHere();
            } else {
                // A visit of its own (not the answer of a redirect or a form): the redirect is over
                afterRedirect = false;
            }
        } catch {
            // Never stop a visit: drop what can be dropped and go on
            clearHere();
        }

        return startVisit.apply(this, args);
    };
    navigator.mspPageCache = true;

    if (understood) {
        const put = cache.put;
        cache.put = function (key, snapshot) {
            let keep = false;
            try {
                keep = !storageBroken && !afterRedirect && isCurrent(snapshot && snapshot.element)
                    && prepareSnapshot(snapshot.element, refreshesInPlace(snapshot));
            } catch {
                keep = false;
            }
            if (!keep) {
                evict(cacheKeyOf(key));
                letGo(snapshot);
                return snapshot;
            }

            // A newer copy of the same URL replaces the stored one without Turbo evicting it
            const previous = cache.entries[cacheKeyOf(key)];
            if (previous && previous !== snapshot) {
                letGo(previous);
            }

            return put.call(this, key, snapshot);
        };

        // Turbo's own eviction: clear() and the trim to its ten copies
        if (typeof cache.evict === 'function') {
            const turboEvict = cache.evict;
            cache.evict = function (key) {
                letGo(this.entries[key]);
                return turboEvict.call(this, key);
            };
        }
    }

    // A page that arrived fresh: when (device clock), and whether the viewer changed since the last fresh page
    const pageArrived = () => {
        const body = doc.body;
        if (!body || body.hasAttribute(RESTORED)) {
            return;
        }
        const meta = doc.querySelector('meta[name="msp-native-auth"]');
        const viewer = meta ? meta.getAttribute('data-msp-viewer') : null;
        if (viewer !== null && read(VIEWER_KEY) !== viewer) {
            write(VIEWER_KEY, viewer);
            dropEverywhere();
        }
        if (!body.hasAttribute(FETCHED_AT)) {
            body.setAttribute(FETCHED_AT, String(Date.now()));
            body.setAttribute(GENERATION, read(GENERATION_KEY) ?? '');
            body.setAttribute(VIEWER, read(VIEWER_KEY) ?? '');
        }
    };
    pageArrived();
    doc.addEventListener('turbo:load', pageArrived);
    doc.addEventListener(REFRESHED_EVENT, pageArrived);

    doc.addEventListener('turbo:submit-start', (event) => {
        if (!answeredInPlace(event.detail && event.detail.formSubmission)) {
            dropEverywhere();
        }
    });
    doc.addEventListener('turbo:before-fetch-response', (event) => {
        const response = event.detail && event.detail.fetchResponse;
        if (response && response.redirected) {
            afterRedirect = true;
            clearHere();
        }
    });

    // A Live Component action changes something on the server (a read only re-renders, with no action)
    const hooked = new WeakSet();
    doc.addEventListener('live:connect', (event) => {
        const component = event.detail && event.detail.component;
        if (!component || hooked.has(component) || typeof component.on !== 'function') {
            return;
        }
        hooked.add(component);
        component.on('request:started', (request) => {
            if (request && Array.isArray(request.actions) && request.actions.length > 0) {
                dropEverywhere();
            }
        });
    });

    win.addEventListener('storage', (event) => {
        if (event.key === GENERATION_KEY || event.key === null) {
            followOtherWebViews();
        }
    });
    doc.addEventListener('visibilitychange', () => {
        if (doc.visibilityState === 'visible') {
            followOtherWebViews();
            dropOldCopies();
        }
    });

    return understood;
}
