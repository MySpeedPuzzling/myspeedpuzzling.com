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
// - Kept as the player left them: the scroll position (the element at the top of the screen keeps its place, also when
//   rows arrive above it), open `<details>`, Bootstrap's open / active / collapsed states, the attributes a Stimulus
//   controller set on its own element (classes, `hidden`, `inert`, style), a form with a field the player touched or the
//   field in focus, TomSelect / flatpickr widgets, loaded `<turbo-frame src>`s.
// - Live Components are never morphed from outside (their own morph would then keep the foreign nodes - doubled rows);
//   each one that was loaded re-renders itself instead, right when the copy is shown, side by side with the page's GET
//   (a re-render, no action: it changes nothing on the server), with the props it has - "show more", the filters the
//   player chose stay. Its error is not shown (a background refresh).
// - Anything unexpected - another status than 200, a redirect, another viewer, new assets, the page no longer class B -
//   falls back to Turbo's own same-URL `replace` visit (the shells treat it as a page refresh: no new screen); a network
//   error keeps the copy (at most 10 minutes old, the age cap).
//
// After the morph the page is a fresh page: `data-msp-snapshot` goes, native_page_cache.js stamps it again
// (REFRESHED_EVENT), and a copy taken later starts its 10 minutes from now.

import { FETCHED_AT, GENERATION, RESTORED, VIEWER, hasTouchedField } from './native_page_cache.js';

export const REFRESH_META = 'msp-page-cache';
export const REFRESHED_EVENT = 'msp:page-refreshed';

const LIVE_ROOT = '[data-controller~="live"]';
// Live Components with nothing of the page's data to bring up to date (the site search: its results come from typing)
const NOT_RE_RENDERED = ['GlobalSearch'];
// Widgets a script built (not in the server's HTML) and frames loaded after the page: never morphed, never removed
const BUILT_ON_THE_CLIENT = '.ts-wrapper, .ts-dropdown, .tomselected, .flatpickr-calendar, [data-live-ignore], turbo-frame[src]';
// Visual states the player opened; the copy's state wins over the fresh HTML on every element the morph keeps
const STATE_CLASSES = ['show', 'active', 'collapsed', 'is-expanded', 'is-visible', 'open'];
const STATE_ATTRIBUTES = ['open', 'aria-expanded', 'aria-selected'];
// What a Stimulus controller sets on its own element (compact-bar: `is-visible` + `inert`, a scope chip un-hidden...)
const CONTROLLER_ATTRIBUTES = ['class', 'hidden', 'inert', 'style'];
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

function stateOf(element) {
    const state = {
        classes: STATE_CLASSES.filter((name) => element.classList.contains(name)),
        attributes: Object.fromEntries(STATE_ATTRIBUTES.map((name) => [name, element.getAttribute(name)])),
        owned: null,
    };

    if (element.hasAttribute('data-controller')) {
        state.owned = Object.fromEntries(CONTROLLER_ATTRIBUTES.map((name) => [name, element.getAttribute(name)]));
    }

    return state;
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
        STATE_CLASSES.forEach((name) => element.classList.toggle(name, state.classes.includes(name)));
        if (element.getAttribute('class') === '') {
            element.removeAttribute('class');
        }
    }

    Object.entries(state.attributes).forEach(([name, value]) => setAttribute(element, name, value));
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
        chain.push([element, element.getBoundingClientRect().top]);
        element = element.parentElement;
    }

    return chain;
}

function keepAnchor(chain, win) {
    if (chain === null) {
        return;
    }

    for (const [element, top] of chain) {
        if (element.isConnected) {
            const moved = element.getBoundingClientRect().top - top;
            if (Math.abs(moved) >= 1) {
                win.scrollBy(0, moved);
            }

            return;
        }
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
export function installNativePageRefresh(Turbo, win = window, liveComponentOf = null) {
    const doc = win.document;

    if (!Turbo || typeof Turbo.morphElements !== 'function' || win.mspPageRefresh) {
        return false;
    }
    win.mspPageRefresh = true;

    let running = null;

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

    // Our re-render changes no prop, so it asks for no URL: without `X-Live-Url` the answer replaces no URL (above)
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

            return fetch.call(this, resource, options);
        };
        try {
            return run();
        } finally {
            win.fetch = fetch;
        }
    };

    const reRender = (element) => {
        if (typeof liveComponentOf !== 'function') {
            return;
        }
        liveComponentOf(element).then((component) => {
            if (!element.isConnected || component.backendRequest) {
                return;
            }

            let anchor = null;
            let ours = true;
            const started = () => {
                anchor = anchorOf(doc, win);
            };
            const finished = () => {
                keepAnchor(anchor, win);
                done();
            };
            const failed = (response, controls) => {
                if (ours && controls) {
                    controls.displayError = false;
                }
                done();
            };
            const done = () => {
                ours = false;
                component.off('render:started', started);
                component.off('render:finished', finished);
                component.off('response:error', failed);
            };

            component.on('render:started', started);
            component.on('render:finished', finished);
            component.on('response:error', failed);

            const request = withoutLiveUrl(() => component.render());
            if (request && typeof request.catch === 'function') {
                request.catch(done);
            }
        }).catch(() => {
            // Not a component any more: nothing to refresh
        });
    };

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

            if (element.matches(LIVE_ROOT)) {
                // A component the fresh page has no more goes; any other keeps its own nodes and re-renders itself
                if (!removed) {
                    event.preventDefault();
                }

                return;
            }

            if (element.matches(BUILT_ON_THE_CLIENT) || busy.has(element)) {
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

        const anchor = anchorOf(doc, win);
        doc.addEventListener('turbo:before-morph-element', before);
        doc.addEventListener('turbo:morph-element', after);
        try {
            Turbo.morphElements(main, freshMain, { ignoreActiveValue: true });
        } finally {
            doc.removeEventListener('turbo:before-morph-element', before);
            doc.removeEventListener('turbo:morph-element', after);
        }
        keepAnchor(anchor, win);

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

        // The Live Components re-render at once, side by side with the page's GET (they need nothing from it): a
        // lazy one not loaded yet loads fresh by itself when it appears
        doc.querySelectorAll(`main ${LIVE_ROOT}`).forEach((element) => {
            const name = element.getAttribute('data-live-name-value');
            const action = element.getAttribute('data-action') ?? '';
            if (!NOT_RE_RENDERED.includes(name) && !action.includes('live:appear')) {
                reRender(element);
            }
        });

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
        const type = response.headers && typeof response.headers.get === 'function' ? (response.headers.get('Content-Type') ?? '') : '';
        if (html === null || !sameUrl || !/text\/html/.test(type)) {
            fallBack();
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
            fallBack();
            return;
        }

        syncHead(fresh);
        [RESTORED, FETCHED_AT, GENERATION, VIEWER].forEach((name) => body.removeAttribute(name));
        doc.dispatchEvent(new win.CustomEvent(REFRESHED_EVENT, { bubbles: true }));
    };

    doc.addEventListener('turbo:load', () => {
        if (doc.body && doc.body.hasAttribute(RESTORED) && refreshesInPlace(doc)) {
            refresh();
        }
    });

    return true;
}
