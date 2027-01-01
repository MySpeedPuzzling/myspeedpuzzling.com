// The apps' page cache, stage B (docs/features/mobile-apps/native-chrome.md "Page cache, stage B"). A class B page
// (NativeSnapshotPolicy::REFRESH_ROUTES: `<meta name="msp-page-cache" content="refresh">`, apps only) is kept like a
// class A page (native_page_cache.js), so Back shows the copy at once; this module then brings it up to date in place,
// one round trip later, without a blink:
//
// - Trigger: `turbo:load` of a page rendered from a copy (`data-msp-snapshot` on <body>) that carries the meta. Turbo
//   sends no request for such a restore, so the page is fetched here - a plain GET of the same URL, outside Turbo's
//   visit machinery: the shells see no visit (no screenshot, no loading state, no fade - the iOS shell fades in every
//   render of a screen first shown from a copy), the timing beacon records no navigation, and the visit history is
//   untouched. The GET is what Back fetched before the page cache; it marks nothing read (no B page does).
// - Only <main> is morphed (Turbo's own `morphElements`, Idiomorph): what changed changes, the rest stays the same node.
//   Outside <main> - the native top bar's element and its badge counts, the modal frame, toasts, layers that controllers
//   hang on <body> - nothing is touched. <title> and the <head> metas (`msp-rendered-at`...) follow the fresh page.
// - Kept as the player left them, on every element the morph keeps: the scroll position (a visible element near the
//   top of the screen keeps its place, also when rows arrive above it - measured at the next frame, anchorKeeper()),
//   open `<details>`, Bootstrap's open / active /
//   collapsed states and `aria-expanded` / `aria-selected`, what a Stimulus controller set on its own element (classes,
//   `hidden`, `inert`, style, tabindex), `hidden` / `inert` / tabindex of tabs, tab panels and controller targets, a
//   form with a field the player touched or the field in focus, TomSelect / flatpickr widgets, loaded
//   `<turbo-frame src>`s and `data-live-ignore` parts the fresh page still has.
// - Live Components are never morphed from outside (their own morph would then keep the foreign nodes - doubled rows).
//   Once the fresh page is in, each loaded one re-renders itself (no action: nothing changes on the server) - from its
//   own markup in the fresh page when that has the same props and is no lazy placeholder (no second request), else
//   from the server (its props kept: the filters or "show more" the player chose). The library keeps only the client
//   changes it saw after its own connect, so on a restored copy the states above (open, shown, expanded...) inside a
//   component are saved before every re-render that changes no prop and laid back after it (also the feed's own 60 s
//   refresh). A component's error is not shown (a background refresh); a stale checksum (400) reloads the page.
// - A 401 / 403 / 404 / 410, a redirect, another viewer, new assets or a page no longer class B fall back to Turbo's
//   own same-URL `replace` visit (the shells treat it as a page refresh: no new screen). Offline, a 429 or a 5xx keep
//   the copy (at most 10 minutes old, the age cap) - never an error screen over a good copy.
//
// After the morph the page is a fresh page: `data-msp-snapshot` goes, native_page_cache.js stamps it again
// (REFRESHED_EVENT), and a copy taken later starts its 10 minutes from now.
//
// Shown again (native-chrome.md "Fresh when shown again", Jan's F17: "never display stale data"): a page that becomes
// visible again - a tab switch to a tab already loaded, the app back in front (`visibilitychange` on iOS; the Android
// shell with `shown-again` dispatches SHOWN_AGAIN_EVENT instead, older Android shells only turn every tab visible on
// foreground), Back to a kept copy - and was fetched more than SHOWN_AGAIN_AFTER_MS
// ago is brought up to date the same way, in the background: a page with the meta (class B, and the C pages of
// NativeSnapshotPolicy::REVISIT_ROUTES) by the refresh above; any other page only by its account notices (the e-mail
// banners, `#msp-account-notices`) from `native_account_notices` - the page itself is never fetched again (it may mark
// something read or be a form). Never while something is open over the page or a component is busy, never twice at
// once, never with a menu open, at most once per SHOWN_AGAIN_AFTER_MS, never when Turbo's own visit is on its way (a tapped link, Back,
// pwa-lifecycle's reload after 15 minutes) and never for a page hidden less than MIN_HIDDEN_MS (a screen pushed or popped
// in its tab moves the WebView). Flash messages still on the live page stay (the player may not have read them yet). A
// live page is never reloaded by Turbo from here: what would send a copy to Turbo's replace visit (a deploy's new assets,
// a redirect, a 404...) gets only the account notices on a page shown again.
//
// Outside <main> the fresh page also brings the comparison launcher (`.comparison-launcher` + its spacer, the body's
// `has-comparison-launcher`) - the only server-rendered part out there that changes with the player's own actions in
// another tab - and "Your event is live" (`.live-event-pill`, docs/features/live-event-shortcut.md), which changes with
// the clock (an event day begins or ends); everything else outside <main> is untouched as before.

import { BUSY, FETCHED_AT, GENERATION, OPEN_OVER_THE_PAGE, RESTORED, VIEWER, hasTouchedField } from './native_page_cache.js';
import { hasNativeBridgeComponent } from './native_bridge.js';

export const REFRESH_META = 'msp-page-cache';
export const REFRESHED_EVENT = 'msp:page-refreshed';

/**
 * A page shown again is refreshed only when it was fetched longer ago than this (ms): a tab switched away and back within
 * a few seconds cannot have missed anything worth a request (rapid switching sends none), anything a person does in
 * another tab or app - verify an e-mail, save a result - takes longer
 */
export const SHOWN_AGAIN_AFTER_MS = 5000;
/**
 * The Android shell's word that its tab is shown again (bridge component `shown-again`, a name only; the shell dispatches
 * this event on the page - ShownAgain.kt). iOS has none: its `visibilitychange` already says it
 */
export const SHOWN_AGAIN_COMPONENT = 'shown-again';
export const SHOWN_AGAIN_EVENT = 'msp:shown-again';
/** The account notices' region in the apps (base.html.twig, native/account_notices.html.twig) */
export const NOTICES_REGION = 'msp-account-notices';
/**
 * Hidden at least this long (ms) to count as shown again: a tab switch or the app in the background hides a page for
 * seconds; a screen pushed or popped in the same tab only for the moment its WebView moves between the screens
 */
export const MIN_HIDDEN_MS = 1000;
/** A refresh still waiting for its answer after this long no longer holds the next one back (a stalled connection) */
const STALLED_AFTER_MS = 20000;
/** A Turbo visit started (or proposed) this recently and not loaded yet brings the page itself */
const VISIT_PENDING_MS = 3000;
// Server-rendered parts outside <main> that follow the fresh page (direct children of <body>)
const OUTSIDE_PARTS = '.comparison-launcher, .comparison-launcher-spacer, .live-event-pill';
const OUTSIDE_BODY_CLASSES = ['has-comparison-launcher'];
// An open menu, popover or tooltip: Popper places it with an inline style the morph would take away
const OPEN_MENUS = '.dropdown-menu.show, .popover.show, .tooltip.show';
// A flash message (_flash_notice.html.twig): kept while it is on the live page
const FLASH = '[data-flash]';

const LIVE_ROOT = '[data-controller~="live"]';
// Live Components with nothing of the page's data to bring up to date (the site search: its results come from typing)
const NOT_RE_RENDERED = ['GlobalSearch'];
/**
 * A component holding an element with this attribute is not re-rendered by the refresh: its re-render would drop what a
 * script added (the puzzle list's appended pages - puzzle_load_more_controller.js sets it while pages are appended; a
 * full Times board's revealed rows - times_board_controller.js sets it when a reveal is sent)
 */
export const REFRESH_HOLD = 'data-msp-refresh-hold';
/**
 * On a component's root while the refresh re-renders it in the background: its loading state stays hidden
 * (`_native-app.scss`) - only there, a component the player works with meanwhile shows its own
 */
export const QUIET_RENDER = 'data-msp-quiet-render';
// A background re-render whose answer is this late (a hung request) gives its loading state back
const QUIET_RENDER_CAP_MS = 10000;

// A model's value: null, "" and an empty list are the same "nothing chosen" (a picker rebuilt on a copy turns one into another)
const blank = (value) => value === null || value === undefined || value === '' || (Array.isArray(value) && value.length === 0);
const sameValue = (a, b) => (blank(a) && blank(b)) || JSON.stringify(a) === JSON.stringify(b)
    || (typeof a !== 'object' && typeof b !== 'object' && String(a) === String(b));
const valueAt = (props, name) => String(name).split('.').reduce((value, key) => (value !== null && typeof value === 'object' ? value[key] : undefined), props);
// Widgets a script built next to a field (never in the server's HTML): never morphed, never removed here (after the
// morph: dropPickersWithoutField) - flatpickr's calendar, its shown input (`.flatpickr-alt`, datepicker_controller.js),
// the device's own input on a phone and the date picker's clear button with its box (datepicker_locale.js)
const WIDGETS = '.ts-wrapper, .ts-dropdown, .flatpickr-calendar, .flatpickr-alt, .flatpickr-mobile, .date-picker-box, .date-picker-clear';
// Parts loaded or enhanced after the page: never morphed, but they go when the fresh page has them no more (a date
// field flatpickr took over keeps its hidden type and value; the device's input copies its classes - a widget)
const LOADED_PARTS = '.tomselected, input.flatpickr-input:not(.flatpickr-mobile), [data-live-ignore], turbo-frame[src]';
// Visual states the player opened; the copy's state wins over the fresh HTML on every element the morph keeps
const STATE_CLASSES = ['show', 'active', 'collapsed', 'is-expanded', 'is-visible', 'open'];
const STATE_ATTRIBUTES = ['open', 'aria-expanded', 'aria-selected'];
// What a Stimulus controller sets on its own element (compact-bar: `is-visible` + `inert`, a scope chip un-hidden...)
const CONTROLLER_ATTRIBUTES = ['class', 'hidden', 'inert', 'style', 'tabindex'];
// What a controller sets on its targets and on tabs / tab panels (players-tabs: `hidden` + tabindex)
const HELD_ATTRIBUTES = ['hidden', 'inert', 'tabindex'];
const TAB_ROLES = ['tab', 'tabpanel'];
// Statuses that mean the copy shows what is no more (gone, not allowed any more): Turbo's own visit shows the answer
const FALL_BACK_STATUSES = [401, 403, 404, 410];
const EDITABLE = 'input, textarea, select, [contenteditable="true"]';

/** Whether this page is class B: a restored copy of it is refreshed in place */
export function refreshesInPlace(doc = document) {
    const meta = doc.querySelector(`meta[name="${REFRESH_META}"]`);

    return meta !== null && meta.getAttribute('content') === 'refresh';
}

function viewerOf(doc) {
    const meta = doc.querySelector('meta[name="msp-native-auth"]');

    return meta ? meta.getAttribute('data-msp-viewer') : null;
}

function trackedAssets(doc) {
    return [...doc.querySelectorAll('[data-turbo-track="reload"]')]
        .map((element) => element.getAttribute('src') ?? element.getAttribute('href') ?? element.outerHTML)
        .sort()
        .join('\n');
}

function isTargetOrTab(element) {
    return TAB_ROLES.includes(element.getAttribute('role') ?? '')
        || [...element.attributes].some((attribute) => /^data-.+-target$/.test(attribute.name));
}

function stateOf(element) {
    const state = {
        classes: STATE_CLASSES.filter((name) => element.classList.contains(name)),
        attributes: Object.fromEntries(STATE_ATTRIBUTES.map((name) => [name, element.getAttribute(name)])),
        owned: null,
    };

    if (element.hasAttribute('data-controller')) {
        state.owned = Object.fromEntries(CONTROLLER_ATTRIBUTES.map((name) => [name, element.getAttribute(name)]));
    } else if (isTargetOrTab(element)) {
        HELD_ATTRIBUTES.forEach((name) => {
            state.attributes[name] = element.getAttribute(name);
        });
    }

    return state;
}

/** The open / shown states of every element of a component (not its loading indicators) - laid back after a re-render */
function componentStates(root) {
    const states = new Map();
    [root, ...root.querySelectorAll('*')].forEach((element) => {
        if (!element.hasAttribute('data-loading')) {
            states.set(element, {
                classes: STATE_CLASSES.filter((name) => element.classList.contains(name)),
                attributes: Object.fromEntries(STATE_ATTRIBUTES.map((name) => [name, element.getAttribute(name)])),
                owned: null,
            });
        }
    });

    return states;
}

function setAttribute(element, name, value) {
    if (value === null) {
        element.removeAttribute(name);
    } else if (element.getAttribute(name) !== value) {
        element.setAttribute(name, value);
    }
}

function restoreState(element, state) {
    if (state.owned !== null) {
        Object.entries(state.owned).forEach(([name, value]) => setAttribute(element, name, value));
    } else {
        // Only what differs is written: a Live Component sees every write as a change of the player
        STATE_CLASSES.forEach((name) => {
            const wanted = state.classes.includes(name);
            if (element.classList.contains(name) !== wanted) {
                element.classList.toggle(name, wanted);
            }
        });
        if (element.getAttribute('class') === '') {
            element.removeAttribute('class');
        }
    }

    Object.entries(state.attributes).forEach(([name, value]) => setAttribute(element, name, value));
}

// A hidden element (display: none) has no box: its top says nothing about the scroll position
function isRendered(element) {
    return element.isConnected && element.getClientRects().length > 0;
}

/**
 * The element at the top part of the screen and its ancestors, with where they are now: after a change the first one
 * still on the page is put back to its place (WebKit has no scroll anchoring of its own)
 */
function anchorOf(doc, win) {
    if (!(win.scrollY > 0) || typeof doc.elementFromPoint !== 'function') {
        return null;
    }

    const chain = [];
    let element = doc.elementFromPoint(Math.round(win.innerWidth / 2), Math.round(win.innerHeight * 0.3));
    while (element && element !== doc.body && element !== doc.documentElement) {
        if (isRendered(element)) {
            chain.push([element, element.getBoundingClientRect().top]);
        }
        element = element.parentElement;
    }

    return chain;
}

function keepAnchor(chain, win) {
    if (chain === null) {
        return;
    }

    for (const [element, top] of chain) {
        if (isRendered(element)) {
            const moved = element.getBoundingClientRect().top - top;
            if (Math.abs(moved) >= 1) {
                win.scrollBy(0, moved);
            }

            return;
        }
    }
}

const nextFrame = (win, run) => (typeof win.requestAnimationFrame === 'function' ? win.requestAnimationFrame(run) : win.setTimeout(run, 16));

/**
 * Keeps what the player sees in place while the page changes under it - measured only once the layout has settled, at
 * the next frame (still before it is painted). Right after a morph or a component's re-render the page can be briefly
 * taller or shorter than it ends up: a picker a controller builds (TomSelect) is the server's plain <select> until its
 * controller builds it again a microtask later. Measured at once, that moment was taken for content that grew above and
 * the page stayed scrolled by it (F16: 32 px on Back to a profile - its chart's brand picker).
 *
 * Each change (the morph, every component's re-render) takes its anchor when it starts and lays it back at the next
 * frame. Whatever scrolled the page in between wins and nothing is laid back: the player (a fling goes on with no touch
 * event), Chromium's own scroll anchoring, or an earlier change's anchor laid back in the same frame (it already moved
 * the page for everything above, this change included). So does the player's touch, wheel or key, and the next visit.
 * Not laid back net of a fling either: on iOS a `scrollBy` during momentum stops the fling dead (walked 2026-12-06 -
 * native-chrome.md "Rows that arrive above during a fling"); the row moves the content instead, the fling goes on.
 */
function anchorKeeper(doc, win) {
    let input = 0;
    const touched = () => {
        input += 1;
    };
    ['touchstart', 'wheel', 'keydown', 'pointerdown'].forEach((type) => win.addEventListener(type, touched, { capture: true, passive: true }));
    doc.addEventListener('turbo:visit', touched);

    return {
        /** What the player sees now, to lay back after a change starting now */
        take() {
            return { chain: anchorOf(doc, win), input, at: win.scrollY };
        },
        /** Lays it back at the next frame - unless the player touched the page or something else scrolled it since */
        layBack(anchor) {
            if (anchor === null || anchor.chain === null) {
                return;
            }
            nextFrame(win, () => {
                if (anchor.input === input && Math.abs(win.scrollY - anchor.at) < 1) {
                    keepAnchor(anchor.chain, win);
                }
            });
        },
    };
}

/**
 * The pictures of a component that were shown when its re-render started: a lazy picture is faded in by its `onload`
 * (`loaded`, LazyImageTwigExtension), which a re-render takes away (the library keeps no class the copy already had) -
 * and a picture already loaded never fires `onload` again: it stayed an empty placeholder
 */
function shownPictures(root) {
    return root ? [...root.querySelectorAll('img.lazy-img.loaded')].map((img) => [img, img.getAttribute('src')]) : [];
}

/**
 * Gives `loaded` back in the same task as the re-render, before anything is painted (so no fade runs): to the pictures
 * that had it and kept their `src`, and to a new picture of a `src` that was shown - a part the library replaces as a
 * whole (`data-skip-morph`: the puzzle list's grid) brings new nodes of the same pictures, which would fade in again
 */
function showPicturesAgain(pictures, root = null) {
    const shown = new Set();
    pictures.forEach(([img, src]) => {
        shown.add(src);
        if (img.isConnected && !img.classList.contains('loaded') && img.getAttribute('src') === src) {
            img.classList.add('loaded');
        }
    });
    if (root !== null && shown.size > 0) {
        root.querySelectorAll('img.lazy-img:not(.loaded)').forEach((img) => {
            if (shown.has(img.getAttribute('src'))) {
                img.classList.add('loaded');
            }
        });
    }
}

/** Forms and fields the player is busy with: never morphed */
function busyFields(main, doc) {
    const busy = new Set();
    const active = doc.activeElement;

    if (active && active !== doc.body && main.contains(active) && active.matches(EDITABLE)) {
        busy.add(active.closest('form') ?? active);
    }

    main.querySelectorAll('form').forEach((form) => {
        if (hasTouchedField(form)) {
            busy.add(form);
        }
    });

    main.querySelectorAll(EDITABLE).forEach((field) => {
        if (field.closest('form') === null && hasTouchedField(field.parentElement ?? field)) {
            busy.add(field);
        }
    });

    return busy;
}

/**
 * Installs the refresh of class B copies (app.js, apps only). `liveComponentOf` is Live Components' getComponent
 * (app.js passes it; a test passes its own) - without it no component is re-rendered.
 */
export function installNativePageRefresh(Turbo, win = window, liveComponentOf = null, { quietCapMs = QUIET_RENDER_CAP_MS } = {}) {
    const doc = win.document;

    if (!Turbo || typeof Turbo.morphElements !== 'function' || win.mspPageRefresh) {
        return false;
    }
    win.mspPageRefresh = true;

    let running = null;
    const anchors = anchorKeeper(doc, win);

    const fallBack = () => {
        try {
            Turbo.visit(pageUrl(), { action: 'replace' });
        } catch {
            // The copy stays: at most 10 minutes old
        }
    };

    // The page's URL as Turbo knows it. window.location can be wrong: a Live Component's answer replaces the URL with the
    // page it was asked from (`X-Live-Url`) when it arrives after a tap started the next visit (iOS WebKit has no
    // Navigation API, so the library cannot tell) - the next page then shows under the previous URL
    const pageUrl = () => {
        const location = Turbo.navigator && Turbo.navigator.location;

        return String(location && location.href ? location.href : win.location.href).replace(/#.*$/, '');
    };

    // Our re-render changes no prop, so it asks for no URL: without `X-Live-Url` the answer replaces no URL (above) -
    // unless it carries what the player changed (`ownChanges`: a typed search waiting for its debounce), whose URL is
    // theirs. A request that fails (offline, a dropped connection) becomes a 503 answer: the library has no path for a
    // rejected fetch - the component would stay busy and ignore every later render
    const serverRender = (run, ownChanges) => {
        const fetch = win.fetch;
        win.fetch = function (resource, options) {
            if (!ownChanges && options && options.headers && typeof options.headers === 'object' && !Array.isArray(options.headers)) {
                if (typeof options.headers.delete === 'function') {
                    options.headers.delete('X-Live-Url');
                } else {
                    delete options.headers['X-Live-Url'];
                }
            }

            return Promise.resolve(fetch.call(this, resource, options)).catch(() => new win.Response('', { status: 503 }));
        };
        try {
            return run();
        } finally {
            win.fetch = fetch;
        }
    };

    // The component's own markup from the page just fetched answers its re-render: fresh data, no second request
    const answeredWith = (html, run) => {
        const fetch = win.fetch;
        win.fetch = () => Promise.resolve(new win.Response(html, {
            status: 200,
            headers: { 'Content-Type': 'application/vnd.live-component+html' },
        }));
        try {
            return run();
        } finally {
            win.fetch = fetch;
        }
    };

    // How many rows a list shows, said by "Show more" (puzzle_load_more_controller.js): a re-render says it too, and it is no change of
    // the player's
    const withoutGrown = (element, values) => {
        const grown = JSON.parse(element?.querySelector('[data-grown]')?.getAttribute('data-grown') ?? '{}');

        return Object.entries(values ?? {}).filter(([name]) => !(name in grown));
    };

    // A component on a restored copy: the library saw none of the states the player set before the copy was taken, so
    // a re-render that changes no prop (ours, the feed's 60 s refresh) would close them - they are laid back after it.
    // A render with an action or a model change keeps the server's word (the library keeps what it saw itself)
    const kept = new WeakSet();
    const keepClientState = (component) => {
        if (kept.has(component)) {
            return;
        }
        kept.add(component);

        let pure = false;
        let states = null;
        let anchor = null;
        let pictures = [];
        component.on('request:started', (request) => {
            pure = !request || ((!request.actions || request.actions.length === 0)
                && withoutGrown(component.element, request.updated).length === 0
                && (!request.files || Object.keys(request.files).length === 0));
        });
        component.on('render:started', () => {
            states = pure && component.element ? componentStates(component.element) : null;
            pictures = shownPictures(component.element);
            anchor = anchors.take();
        });
        component.on('render:finished', () => {
            if (states !== null) {
                states.forEach((state, element) => {
                    if (element.isConnected) {
                        restoreState(element, state);
                    }
                });
            }
            states = null;
            showPicturesAgain(pictures, component.element);
            pictures = [];
            anchors.layBack(anchor);
            anchor = null;
        });
    };

    const withComponent = (element, then) => {
        if (typeof liveComponentOf !== 'function') {
            return Promise.resolve();
        }

        return Promise.resolve(liveComponentOf(element)).then(then).catch(() => {
            // Not a component any more: nothing to refresh
        });
    };

    // A re-render still running when the player goes on (its answer may never come): nothing stays quiet
    doc.addEventListener('turbo:visit', () => {
        doc.querySelectorAll(`[${QUIET_RENDER}]`).forEach((element) => element.removeAttribute(QUIET_RENDER));
    });

    // `html`: the component's markup in the fresh page (same props), else null - then it asks the server
    // `stale`: what a stale checksum (400, a deploy changed the component) does - Turbo's own reload after Back, nothing on
    // a page shown again (pwa-lifecycle's guarded reload takes care of a deploy there)
    const reRender = (element, html, stale) => withComponent(element, (component) => {
        keepClientState(component);
        // Checked again right before it: "Show more" tapped while the page's GET ran holds the component now
        if (!element.isConnected || component.backendRequest || element.querySelector(`[${REFRESH_HOLD}]`) !== null) {
            return;
        }

        let ours = true;
        const failed = (backendResponse, controls) => {
            if (!ours) {
                return;
            }
            ours = false;
            if (controls) {
                controls.displayError = false;
            }
            // A stale checksum (a deploy changed the component): the page reloads, as the library's own
            // StaleLiveComponentPageSubscriber would ask for with the page's URL
            const status = backendResponse && backendResponse.response ? backendResponse.response.status : 0;
            if (status === 400) {
                stale();
            }
        };
        const done = () => {
            ours = false;
            component.off('response:error', failed);
        };
        component.on('response:error', failed);

        // The local answer only for a component with nothing unsent: the request also carries model changes waiting
        // for their debounce and queued actions (a filter typed during the GET), which the library then counts as sent
        const store = component.valueStore;
        const dirty = store && typeof store.getDirtyProps === 'function' ? store.getDirtyProps() : {};
        const actions = (component.pendingActions || []).length;
        const clean = Object.keys(dirty).length === 0 && actions === 0;
        // The player's own change: an action, or a model whose value differs from the one rendered - not the "" a
        // restored copy's rebuilt picker (TomSelect) leaves over a null (that is no change: our render stays quiet)
        const original = store && typeof store.getOriginalProps === 'function' ? store.getOriginalProps() : {};
        const playersChange = actions > 0 || withoutGrown(element, dirty).some(([name, value]) => !sameValue(value, valueAt(original, name)));
        // The library shows its loading state for this render too ("Searching…", spinners, a dimmed list): the player did
        // not ask for it - `_native-app.scss` keeps it hidden inside this component while its background re-render runs
        // (at most `quietCapMs`). A render carrying the player's own change shows it: that one they asked for
        let quiet = !playersChange;
        if (quiet) {
            element.setAttribute(QUIET_RENDER, '');
        }
        const quietAgain = () => {
            if (quiet) {
                quiet = false;
                element.removeAttribute(QUIET_RENDER);
            }
        };
        const cap = setTimeout(quietAgain, quietCapMs);
        let request;
        try {
            request = html !== null && clean
                ? answeredWith(html, () => component.render())
                : serverRender(() => component.render(), playersChange);
        } catch (error) {
            clearTimeout(cap);
            quietAgain();
            throw error;
        }

        return Promise.resolve(request).then(done, done).then(() => {
            clearTimeout(cap);
            quietAgain();
        });
    });

    // A placeholder of `loading="lazy"` (rendered when it appears) or `loading="defer"` (rendered at its connect)
    const isLazy = (root) => {
        const action = root.getAttribute('data-action') ?? '';

        return action.includes('live:appear') || action.includes('live:connect->live#$render') || root.hasAttribute('loading');
    };

    const refreshComponents = (roots, fresh, stale) => Promise.all(roots.map((root) => {
        if (!root.isConnected) {
            return null;
        }
        const freshRoot = root.id ? fresh.getElementById(root.id) : null;
        const sameProps = freshRoot !== null && !isLazy(freshRoot)
            && freshRoot.getAttribute('data-live-name-value') === root.getAttribute('data-live-name-value')
            && freshRoot.getAttribute('data-live-props-value') === root.getAttribute('data-live-props-value');

        return reRender(root, sameProps ? freshRoot.outerHTML : null, stale);
    }));

    const morph = (fresh) => {
        const main = doc.querySelector('main');
        const freshMain = fresh.querySelector('main');

        if (main === null || freshMain === null) {
            return false;
        }

        const busy = busyFields(main, doc);
        const states = new Map();
        // An id of their own for the morph: Idiomorph never matches an element with an id the fresh page does not have,
        // so a flash is not morphed into the next anonymous container (the notices) - it stays where it is
        const flashes = [...main.children].filter((element) => !element.hasAttribute('id') && element.matches(FLASH));
        flashes.forEach((element, index) => element.setAttribute('id', `msp-kept-flash-${index}`));

        const before = (event) => {
            const element = event.target;
            if (!(element instanceof win.Element) || !main.contains(element)) {
                return;
            }
            const removed = !event.detail || !event.detail.newElement;

            if (element.matches(LIVE_ROOT) || element.matches(LOADED_PARTS)) {
                // Gone from the fresh page: it goes; else it keeps its own nodes (a component re-renders itself)
                if (!removed) {
                    event.preventDefault();
                }

                return;
            }

            if (element.matches(WIDGETS) || busy.has(element)) {
                event.preventDefault();

                return;
            }

            // A flash message the player may not have read yet (a copy has none: prepareSnapshot takes them out)
            if (removed && flashes.includes(element)) {
                event.preventDefault();

                return;
            }

            if (!removed) {
                states.set(element, stateOf(element));
            }
        };
        const after = (event) => {
            const state = states.get(event.target);
            if (state) {
                restoreState(event.target, state);
            }
        };

        // The copy is at rest here (it was shown a round trip ago)
        const anchor = anchors.take();
        doc.addEventListener('turbo:before-morph-element', before);
        doc.addEventListener('turbo:morph-element', after);
        try {
            Turbo.morphElements(main, freshMain, { ignoreActiveValue: true });
        } finally {
            doc.removeEventListener('turbo:before-morph-element', before);
            doc.removeEventListener('turbo:morph-element', after);
            flashes.forEach((element) => element.removeAttribute('id'));
        }
        // A picker whose field went with the fresh page goes too (TomSelect puts it right after its field)
        main.querySelectorAll('.ts-wrapper').forEach((wrapper) => {
            const field = wrapper.previousElementSibling;
            if (field === null || !field.classList.contains('tomselected')) {
                wrapper.remove();
            }
        });
        dropPickersWithoutField(main);
        anchors.layBack(anchor);

        return true;
    };

    // A date picker's own inputs and clear button whose field went with the fresh page go too
    const dropPickersWithoutField = (root) => {
        const owned = new Set();
        root.querySelectorAll('input.flatpickr-input:not(.flatpickr-mobile)').forEach((field) => {
            const picker = field._flatpickr;
            [picker?.altInput, picker?.mobileInput, picker?.datePickerClear?.box, picker?.datePickerClear?.button]
                .forEach((part) => part && owned.add(part));
        });
        root.querySelectorAll('.flatpickr-alt, .flatpickr-mobile, .date-picker-box, .date-picker-clear').forEach((part) => {
            if (part.isConnected && !owned.has(part) && part.querySelector('input.flatpickr-input:not(.flatpickr-mobile)') === null) {
                part.remove();
            }
        });
    };

    const syncHead = (fresh) => {
        if (fresh.title && fresh.title !== doc.title) {
            doc.title = fresh.title;
        }

        const current = new Map([...doc.head.querySelectorAll('meta[name]')].map((meta) => [meta.getAttribute('name'), meta]));
        fresh.head.querySelectorAll('meta[name]').forEach((meta) => {
            const old = current.get(meta.getAttribute('name'));
            if (old && !old.isEqualNode(meta)) {
                old.replaceWith(doc.importNode(meta, true));
            }
        });
    };

    // `shownAgain`: the live page shown again (a tab switch, the app back in front), not a copy after Back. Where the copy
    // falls back to Turbo's own replace visit, a live page is never reloaded under the player's eyes (typed text in a
    // component, a blip): it only gets its account notices; a deploy's reload is pwa-lifecycle's (guarded) job
    const refresh = async (shownAgain = false) => {
        const body = doc.body;
        const cannotMorph = shownAgain ? () => refreshNotices() : fallBack;

        // Every component of the copy keeps the player's states over its re-renders (also the ones it does itself);
        // a lazy one not loaded yet loads fresh by itself when it appears
        const holding = doc.querySelector(`main ${LIVE_ROOT} [${REFRESH_HOLD}]`) !== null;
        const roots = [...doc.querySelectorAll(`main ${LIVE_ROOT}`)]
            .filter((element) => !NOT_RE_RENDERED.includes(element.getAttribute('data-live-name-value'))
                && element.querySelector(`[${REFRESH_HOLD}]`) === null);
        roots.forEach((element) => withComponent(element, keepClientState));
        const loaded = roots.filter((element) => !isLazy(element));

        // Offline: the copy stays as it is, nothing is asked for (a component's request would only fail)
        if (win.navigator && win.navigator.onLine === false) {
            return;
        }

        const url = pageUrl();
        const controller = typeof win.AbortController === 'function' ? new win.AbortController() : null;
        const stop = () => {
            if (controller) {
                controller.abort();
            }
        };
        running = stop;
        doc.addEventListener('turbo:visit', stop, { once: true });

        const stillHere = () => running === stop && doc.body === body && pageUrl() === url;

        let response;
        let html;
        try {
            response = await win.fetch(url, {
                headers: { Accept: 'text/html, application/xhtml+xml' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller ? controller.signal : undefined,
            });
            html = response.status === 200 ? await response.text() : null;
        } catch {
            // Offline or left: the copy stays as it is
            return;
        } finally {
            doc.removeEventListener('turbo:visit', stop);
        }

        if (!stillHere()) {
            return;
        }
        running = null;

        const sameUrl = !response.redirected && (!response.url || response.url.replace(/#.*$/, '') === url);
        if (!sameUrl || FALL_BACK_STATUSES.includes(response.status)) {
            return cannotMorph();
        }
        // A 429, a 5xx, anything else: the copy stays (never an error screen over a good copy)
        const type = response.headers && typeof response.headers.get === 'function' ? (response.headers.get('Content-Type') ?? '') : '';
        if (html === null || !/text\/html/.test(type)) {
            return;
        }

        const fresh = new win.DOMParser().parseFromString(html, 'text/html');
        if (!refreshesInPlace(fresh) || viewerOf(fresh) !== viewerOf(doc) || trackedAssets(fresh) !== trackedAssets(doc)) {
            return cannotMorph();
        }

        let morphed = false;
        try {
            morphed = morph(fresh);
        } catch {
            morphed = false;
        }
        if (!morphed) {
            return cannotMorph();
        }

        syncHead(fresh);
        // "Saved" of a sheet that closed over this page: the fresh copy took the flash message out of the session. One that
        // floats stands outside <main>, so it is handed over
        doc.getElementById('toast-container')?.append(...[...fresh.querySelectorAll('#toast-container > *')].map((message) => doc.importNode(message, true)));
        try {
            syncOutside(fresh);
        } catch {
            // The launcher stays as it was: the next refresh or visit brings it
        }
        // A component held over (the puzzle list with appended pages, a board with revealed rows) stayed as old as it was: the page keeps its stamps,
        // so the 10-minute cap of the copies still counts from its own fetch - Back after that loads it fresh. Asked
        // again now: "Show more" may have been tapped while the GET ran
        const held = holding || doc.querySelector(`main ${LIVE_ROOT} [${REFRESH_HOLD}]`) !== null;
        const stamps = held ? [RESTORED] : [RESTORED, FETCHED_AT, GENERATION, VIEWER];
        stamps.forEach((name) => body.removeAttribute(name));
        doc.dispatchEvent(new win.CustomEvent(REFRESHED_EVENT, { bubbles: true }));
        return refreshComponents(loaded, fresh, shownAgain ? () => {} : fallBack);
    };

    // The account notices alone (a page not refreshed as a whole): the region of `native_account_notices` morphed in
    const refreshNotices = async () => {
        const region = doc.getElementById(NOTICES_REGION);
        if (region === null || (win.navigator && win.navigator.onLine === false)) {
            return;
        }

        const body = doc.body;
        const url = pageUrl();
        const page = new URL(url, win.location.href);
        const locale = doc.documentElement.getAttribute('lang') || 'en';
        const controller = typeof win.AbortController === 'function' ? new win.AbortController() : null;
        const stop = () => {
            if (controller) {
                controller.abort();
            }
        };
        doc.addEventListener('turbo:visit', stop, { once: true });

        let html = null;
        try {
            const response = await win.fetch(`/native/${encodeURIComponent(locale)}/account-notices?return=${encodeURIComponent(page.pathname + page.search)}`, {
                headers: { Accept: 'text/html' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller ? controller.signal : undefined,
            });
            const type = response.headers && typeof response.headers.get === 'function' ? (response.headers.get('Content-Type') ?? '') : '';
            html = response.status === 200 && !response.redirected && /text\/html/.test(type) ? await response.text() : null;
        } catch {
            // Offline or left: the notices stay as they are
            return;
        } finally {
            doc.removeEventListener('turbo:visit', stop);
        }

        if (html === null || doc.body !== body || pageUrl() !== url || !region.isConnected) {
            return;
        }
        const fresh = new win.DOMParser().parseFromString(html, 'text/html').getElementById(NOTICES_REGION);
        if (fresh === null) {
            return;
        }

        const anchor = anchors.take();
        Turbo.morphElements(region, fresh);
        anchors.layBack(anchor);
    };

    // The comparison launcher (outside <main>) as the fresh page has it - replaced only when it differs (its lazy faces
    // carry `loaded` on the live page, never in the server's HTML)
    const syncOutside = (fresh) => {
        const main = doc.querySelector('main');
        if (main === null || fresh.body === null) {
            return;
        }
        const partsOf = (root) => [...root.children].filter((element) => element.matches(OUTSIDE_PARTS));
        const plain = (element) => {
            // A part whose words follow the clock (the live event pill: "in 6 h" → "Live", counted on by its controller)
            // names what it is in `data-refresh-key` - compared instead of its HTML
            const key = element.getAttribute('data-refresh-key');
            if (key !== null) {
                return `${element.tagName}:${key}`;
            }
            const copy = element.cloneNode(true);
            copy.querySelectorAll('img.loaded').forEach((img) => img.classList.remove('loaded'));
            // `is-away`: the launcher or the live pill slipped away while scrolling (comparison_launcher_controller.js,
            // live_event_pill_controller.js) - not page data
            copy.classList.remove('is-new', 'is-away');

            return copy.outerHTML;
        };
        const current = partsOf(doc.body);
        const wanted = partsOf(fresh.body);
        const same = current.length === wanted.length && current.every((element, index) => plain(element) === plain(wanted[index]));
        if (!same) {
            current.forEach((element) => element.remove());
            let after = main;
            wanted.forEach((element) => {
                const node = doc.importNode(element, true);
                after.after(node);
                after = node;
            });
        }
        OUTSIDE_BODY_CLASSES.forEach((name) => doc.body.classList.toggle(name, fresh.body.classList.contains(name)));
    };

    // One refresh at a time per page; a refresh that stalled (no answer for STALLED_AFTER_MS) holds nothing back
    const inFlight = new WeakMap();
    const exclusive = (body, task) => {
        const current = inFlight.get(body);
        if (current !== undefined && Date.now() - current.since < STALLED_AFTER_MS) {
            return Promise.resolve();
        }
        // Only its owner clears the mark: a stalled refresh ending late leaves a newer one's mark alone
        const mine = { since: Date.now() };
        inFlight.set(body, mine);
        const done = () => {
            if (inFlight.get(body) === mine) {
                inFlight.delete(body);
            }
        };

        return Promise.resolve().then(task).catch(() => {
            // A background refresh never shows an error
        }).then(done);
    };

    // When a page shown again was last brought up to date (its own fetch, or the last refresh asked for)
    const lastAsked = new WeakMap();
    const showAgain = (body) => {
        if (doc.body !== body || doc.visibilityState === 'hidden') {
            return;
        }
        const now = Date.now();
        const since = Math.max(Number(body.getAttribute(FETCHED_AT)) || 0, lastAsked.get(body) ?? 0);
        // A clock that went back (a negative age) is not trusted: refreshed
        if (now - since >= 0 && now - since < SHOWN_AGAIN_AFTER_MS) {
            return;
        }
        // Something open over the page or a component working: not under the player's eyes now (the next showing)
        if (body.classList.contains('modal-open') || body.classList.contains('global-search-shown')
            || body.querySelector(`${OPEN_OVER_THE_PAGE}, ${BUSY}, ${OPEN_MENUS}`) !== null) {
            return;
        }
        lastAsked.set(body, now);
        exclusive(body, () => (refreshesInPlace(doc) ? refresh(true) : refreshNotices()));
    };

    // Turbo's own visits: one on its way brings the next page itself (a tapped link, Back, pwa-lifecycle's reload of a page
    // hidden for 15 minutes - proposed by a listener of the same event). A visit the shell never starts here (a modal
    // route, an external link) holds nothing back for longer than VISIT_PENDING_MS
    let visitAt = 0;
    let loadedAt = Date.now();
    const visitPending = () => visitAt >= loadedAt && Date.now() - visitAt < VISIT_PENDING_MS;
    doc.addEventListener('turbo:before-visit', () => {
        visitAt = Date.now();
    });
    doc.addEventListener('turbo:visit', () => {
        visitAt = Date.now();
    });

    // Since when this WebView's page is hidden: a screen pushed or popped in the same tab hides it only for the moment
    // its WebView moves to the next screen - that is no "shown again" (the visit brings the page)
    let hiddenSince = doc.visibilityState === 'hidden' ? Date.now() : null;
    const shownNow = () => {
        const body = doc.body;
        if (!body) {
            return;
        }
        // After every listener of this event: a visit proposed by one of them brings the page itself
        win.setTimeout(() => {
            if (!visitPending()) {
                showAgain(body);
            }
        }, 0);
    };
    doc.addEventListener('visibilitychange', () => {
        if (doc.visibilityState === 'hidden') {
            hiddenSince = hiddenSince ?? Date.now();
            return;
        }
        const since = hiddenSince;
        hiddenSince = null;
        // A shell that says itself when its tab is shown (Android: every tab's WebView stays `visible` to its page while
        // the tab is hidden, and all of them turn visible together when the app comes back) - its word only
        if (hasNativeBridgeComponent('shown-again')) { // = SHOWN_AGAIN_COMPONENT
            // The shell's word came while the app was still coming to the front (its WebView not visible yet)
            if (shownWhileHidden) {
                shownWhileHidden = false;
                shownNow();
            }
            return;
        }
        if (doc.visibilityState !== 'visible' || since === null || Date.now() - since < MIN_HIDDEN_MS) {
            return;
        }
        shownNow();
    });
    // Back online: a page shown or kept while offline (a copy marked as the player left it, the Messages list's read on
    // tap) is brought up to date like a page shown again
    win.addEventListener('online', () => {
        if (doc.visibilityState !== 'hidden') {
            shownNow();
        }
    });

    // The Android shell: its tab selected, or the app back in front with this tab (MainActivity, ShownAgain.kt) - sent on
    // the activity's start, maybe before its WebView is visible again: then it counts once the page is visible
    let shownWhileHidden = false;
    doc.addEventListener(SHOWN_AGAIN_EVENT, () => {
        shownWhileHidden = doc.visibilityState === 'hidden';
        if (!shownWhileHidden) {
            shownNow();
        }
    });

    doc.addEventListener('turbo:load', () => {
        loadedAt = Date.now();
        if (doc.visibilityState === 'hidden') {
            // Loaded in a hidden tab (a preload, a start-over): hidden from now on at least
            hiddenSince = hiddenSince ?? Date.now();
        }
        const body = doc.body;
        if (!body || !body.hasAttribute(RESTORED)) {
            return;
        }
        if (refreshesInPlace(doc)) {
            exclusive(body, refresh);
        } else {
            // A kept class A copy: its account notices, when it is older than the threshold
            showAgain(body);
        }
    });

    return true;
}
