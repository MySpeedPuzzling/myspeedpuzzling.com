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

import { FETCHED_AT, GENERATION, RESTORED, VIEWER, hasTouchedField } from './native_page_cache.js';

export const REFRESH_META = 'msp-page-cache';
export const REFRESHED_EVENT = 'msp:page-refreshed';

const LIVE_ROOT = '[data-controller~="live"]';
// Live Components with nothing of the page's data to bring up to date (the site search: its results come from typing)
const NOT_RE_RENDERED = ['GlobalSearch'];
// Widgets a script built next to a field (never in the server's HTML): never morphed, never removed
const WIDGETS = '.ts-wrapper, .ts-dropdown, .flatpickr-calendar';
// Parts loaded or enhanced after the page: never morphed, but they go when the fresh page has them no more
const LOADED_PARTS = '.tomselected, [data-live-ignore], turbo-frame[src]';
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
 * While the refresh runs, one anchor is held from before the morph (the copy at rest) and laid back after every change
 * against where it was then - so a measurement in between never adds up. Later re-renders (the feed's own refresh) take
 * their anchor when they start. Whatever scrolled the page in between - the player (a fling goes on with no touch
 * event), or Chromium's own scroll anchoring - wins: the anchor is not laid back and the hold ends. So does the player's
 * touch, wheel or key, and the next visit.
 */
function anchorKeeper(doc, win) {
    let held = null;
    // Where the page was when the held anchor was taken, or after this keeper laid it back
    let heldAt = 0;
    let input = 0;
    const touched = () => {
        input += 1;
        held = null;
    };
    ['touchstart', 'wheel', 'keydown', 'pointerdown'].forEach((type) => win.addEventListener(type, touched, { capture: true, passive: true }));
    doc.addEventListener('turbo:visit', touched);

    return {
        hold() {
            held = anchorOf(doc, win);
            heldAt = win.scrollY;
        },
        release() {
            held = null;
        },
        /** The anchor to lay back after a change starting now: the held one, else where the page is now */
        take() {
            return held !== null ? { chain: held, input, at: null } : { chain: anchorOf(doc, win), input, at: win.scrollY };
        },
        /** Lays it back at the next frame - unless the player touched the page or something else scrolled it since */
        layBack(anchor) {
            if (anchor === null || anchor.chain === null) {
                return;
            }
            nextFrame(win, () => {
                const isHeld = anchor.at === null;
                if (anchor.input !== input || (isHeld && held !== anchor.chain)) {
                    return;
                }
                if (Math.abs(win.scrollY - (isHeld ? heldAt : anchor.at)) >= 1) {
                    if (isHeld) {
                        held = null;
                    }

                    return;
                }
                keepAnchor(anchor.chain, win);
                if (isHeld) {
                    heldAt = win.scrollY;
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

function showPicturesAgain(pictures) {
    pictures.forEach(([img, src]) => {
        if (img.isConnected && !img.classList.contains('loaded') && img.getAttribute('src') === src) {
            img.classList.add('loaded');
        }
    });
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
export function installNativePageRefresh(Turbo, win = window, liveComponentOf = null) {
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

    // Our re-render changes no prop, so it asks for no URL: without `X-Live-Url` the answer replaces no URL (above). A
    // request that fails (offline, a dropped connection) becomes a 503 answer: the library has no path for a rejected
    // fetch - the component would stay busy and ignore every later render
    const withoutLiveUrl = (run) => {
        const fetch = win.fetch;
        win.fetch = function (resource, options) {
            if (options && options.headers && typeof options.headers === 'object' && !Array.isArray(options.headers)) {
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
                && (!request.updated || Object.keys(request.updated).length === 0)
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
            showPicturesAgain(pictures);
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

    // `html`: the component's markup in the fresh page (same props), else null - then it asks the server
    const reRender = (element, html) => withComponent(element, (component) => {
        keepClientState(component);
        if (!element.isConnected || component.backendRequest) {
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
                fallBack();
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
        const clean = !store || typeof store.getDirtyProps !== 'function'
            || (Object.keys(store.getDirtyProps()).length === 0 && (component.pendingActions || []).length === 0);
        const request = html !== null && clean
            ? answeredWith(html, () => component.render())
            : withoutLiveUrl(() => component.render());

        return Promise.resolve(request).then(done, done);
    });

    // A placeholder of `loading="lazy"` (rendered when it appears) or `loading="defer"` (rendered at its connect)
    const isLazy = (root) => {
        const action = root.getAttribute('data-action') ?? '';

        return action.includes('live:appear') || action.includes('live:connect->live#$render') || root.hasAttribute('loading');
    };

    const refreshComponents = (roots, fresh) => Promise.all(roots.map((root) => {
        if (!root.isConnected) {
            return null;
        }
        const freshRoot = root.id ? fresh.getElementById(root.id) : null;
        const sameProps = freshRoot !== null && !isLazy(freshRoot)
            && freshRoot.getAttribute('data-live-name-value') === root.getAttribute('data-live-name-value')
            && freshRoot.getAttribute('data-live-props-value') === root.getAttribute('data-live-props-value');

        return reRender(root, sameProps ? freshRoot.outerHTML : null);
    }));

    const morph = (fresh) => {
        const main = doc.querySelector('main');
        const freshMain = fresh.querySelector('main');

        if (main === null || freshMain === null) {
            return false;
        }

        const busy = busyFields(main, doc);
        const states = new Map();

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

        // The copy is at rest here (it was shown a round trip ago): what the player sees is held until the components
        // re-rendered too
        anchors.hold();
        const anchor = anchors.take();
        doc.addEventListener('turbo:before-morph-element', before);
        doc.addEventListener('turbo:morph-element', after);
        try {
            Turbo.morphElements(main, freshMain, { ignoreActiveValue: true });
        } finally {
            doc.removeEventListener('turbo:before-morph-element', before);
            doc.removeEventListener('turbo:morph-element', after);
        }
        // A picker whose field went with the fresh page goes too (TomSelect puts it right after its field)
        main.querySelectorAll('.ts-wrapper').forEach((wrapper) => {
            const field = wrapper.previousElementSibling;
            if (field === null || !field.classList.contains('tomselected')) {
                wrapper.remove();
            }
        });
        anchors.layBack(anchor);

        return true;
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

    const refresh = async () => {
        const body = doc.body;

        // Every component of the copy keeps the player's states over its re-renders (also the ones it does itself);
        // a lazy one not loaded yet loads fresh by itself when it appears
        const roots = [...doc.querySelectorAll(`main ${LIVE_ROOT}`)]
            .filter((element) => !NOT_RE_RENDERED.includes(element.getAttribute('data-live-name-value')));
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
            fallBack();
            return;
        }
        // A 429, a 5xx, anything else: the copy stays (never an error screen over a good copy)
        const type = response.headers && typeof response.headers.get === 'function' ? (response.headers.get('Content-Type') ?? '') : '';
        if (html === null || !/text\/html/.test(type)) {
            return;
        }

        const fresh = new win.DOMParser().parseFromString(html, 'text/html');
        if (!refreshesInPlace(fresh) || viewerOf(fresh) !== viewerOf(doc) || trackedAssets(fresh) !== trackedAssets(doc)) {
            fallBack();
            return;
        }

        let morphed = false;
        try {
            morphed = morph(fresh);
        } catch {
            morphed = false;
        }
        if (!morphed) {
            anchors.release();
            fallBack();
            return;
        }

        syncHead(fresh);
        [RESTORED, FETCHED_AT, GENERATION, VIEWER].forEach((name) => body.removeAttribute(name));
        doc.dispatchEvent(new win.CustomEvent(REFRESHED_EVENT, { bubbles: true }));
        // Laid back after every re-render (at the next frame); a frame after the last one the hold ends - a later
        // re-render (the feed's own refresh) takes its own anchor
        refreshComponents(loaded, fresh).then(() => nextFrame(win, () => nextFrame(win, () => anchors.release())));
    };

    doc.addEventListener('turbo:load', () => {
        if (doc.body && doc.body.hasAttribute(RESTORED) && refreshesInPlace(doc)) {
            refresh();
        }
    });

    return true;
}
