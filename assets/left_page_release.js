// What kept a page alive after Turbo replaced it. Turbo swaps <body> on every visit but the document lives on - in the
// apps one document per tab for the whole session - so anything still holding an element of the page that went holds,
// through the element's parents, that whole <body>: every node, listener and controller of the page. Measured
// 2026-12-12 with the iOS app's user agent on a production build (docs/features/mobile-apps/performance.md): every page
// visited stayed - 7,900 DOM nodes and 0.4 MB of JS heap per visit, 950,000 nodes and 54 MB after 120 visits, in each
// of the app's five tabs. What is cut here and by its callers:
//
// - Bootstrap 5.2 keeps every instance in a module-wide Map keyed by its element (dom/data.js), a Modal also a `resize`
//   handler on window - both until dispose(). Controllers that create an instance dispose it in disconnect()
//   (disposeBootstrapInstance()); the sweep catches the rest - instances Bootstrap's data API made on a click (a
//   dropdown toggle, a collapse) and controllers that never let go.
//   A Modal's dispose() takes every Modal `resize` handler off window (EventHandler.off(window, '.bs.modal')), the live
//   page's too - so Modals of the page that goes are disposed right before Turbo replaces it (page_replaced.js), before the
//   next page's controllers make theirs. One still in a show / hide then waits for it like the rest (rare: the live page's
//   dialog would then not re-centre on a window resize while open).
// - Chromium (the Android WebView) registers every <img> whose srcset / sizes or <picture> source depends on the
//   viewport with the document's media query matcher and lets go only when the picture stops depending on it. A picture
//   that was in the document is let go of when its page goes; one in a copy that was never shown - Turbo's copies of
//   pages for Back - is not, so each such copy stayed for the document's life. native_page_cache.js calls
//   releaseResponsivePictures() for every copy it drops (measured in real Chromium, docs/features/mobile-apps/performance.md).

import { whenPageIsReplaced } from './page_replaced.js';

// A transition of Bootstrap 5.2 ends in a callback on the instance (`_queueCallback`): one disposed before it ran meets
// an emptied instance and throws (the apps' error beacon reported it, filter_sheet_controller.js). The longest
// transition is 0.35 s and Bootstrap's own fallback timer fires 5 ms after it.
export const TRANSITION_SETTLED_MS = 600;

// A window that finished opening while it waited may be closing by then (its form's answer closes it): looked at again, at
// most this often - never for ever, a flag of a page that went may stay on
const MAX_WAITS = 4;

/** True while the instance has a show / hide on its way */
function isTransitioning(instance, element) {
    if (instance._isTransitioning === true) {
        return true;
    }

    // A closed Modal has one more to come: its flag is off already while the grey behind it still fades
    if (instance._isShown === false && instance._backdrop?._isAppended === true) {
        return true;
    }

    return element instanceof Element
        && (element.classList.contains('showing') || element.classList.contains('hiding') || element.classList.contains('collapsing'));
}

/**
 * Disposes a Bootstrap instance now - or, when a show / hide is still on its way, once it has ended. Never throws:
 * the page is going anyway.
 */
export function disposeBootstrapInstance(instance, setTimer = (callback, ms) => window.setTimeout(callback, ms)) {
    if (!instance || typeof instance.dispose !== 'function') {
        return;
    }

    const dispose = () => {
        try {
            // A disposed instance has nulled its fields: dispose() twice would throw
            if (instance._element !== null && instance._element !== undefined) {
                instance.dispose();
            }
        } catch {
            // Never in the way of a page change
        }
    };

    let waits = 0;
    const disposeOnceSettled = () => {
        if (instance._element && instance._isShown === false && isTransitioning(instance, instance._element) && ++waits < MAX_WAITS) {
            setTimer(disposeOnceSettled, TRANSITION_SETTLED_MS);

            return;
        }

        dispose();
    };

    if (isTransitioning(instance, instance._element)) {
        if (typeof instance._showElement === 'function') {
            // A Modal left while the grey behind it still fades in: its next step would show it - and because its page is
            // gone, Bootstrap would append it to the next page's <body>, open and with nobody to close it
            instance._showElement = () => {};
        }

        setTimer(disposeOnceSettled, TRANSITION_SETTLED_MS);

        return;
    }

    dispose();
}

/** Disposes every instance of the given Bootstrap components on `root` and inside it; returns how many it found */
export function releaseBootstrapInstances(root, components, setTimer) {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return 0;
    }

    let found = 0;
    const elements = [root, ...root.querySelectorAll('*')];

    for (const element of elements) {
        for (const component of components) {
            let instance = null;
            try {
                instance = component.getInstance(element);
            } catch {
                instance = null;
            }

            if (instance) {
                found++;
                disposeBootstrapInstance(instance, setTimer);
            }
        }
    }

    return found;
}

// A picture that asks for nothing: what a let-go picture shows instead of its own file
export const EMPTY_PICTURE = 'data:image/gif;base64,R0lGODlhAQABAAAAACH5BAEKAAEALAAAAAABAAEAAAICTAEAOw==';

/**
 * Takes the viewport-dependent attributes off the pictures of a copy of a page that will never be shown (see the top):
 * returns how many pictures it changed. Without srcset Chromium would load the plain `src` of each picture (the 1x file
 * on a 2x / 3x phone - 2 requests per picture measured); without `src` at all it keeps the picture again. So `src`
 * becomes EMPTY_PICTURE, the fallback <img> of a <picture> too. Only ever for a copy that is dropped - never a page
 * that is shown or may be shown again.
 */
export function releaseResponsivePictures(root) {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return 0;
    }

    let changed = 0;

    for (const element of root.querySelectorAll('img[srcset], img[sizes], picture source, picture img')) {
        let touched = false;
        for (const attribute of ['srcset', 'sizes', 'media']) {
            if (element.hasAttribute(attribute)) {
                element.removeAttribute(attribute);
                touched = true;
            }
        }
        if (element.tagName === 'IMG' && element.getAttribute('src') !== EMPTY_PICTURE) {
            element.setAttribute('src', EMPTY_PICTURE);
            touched = true;
        }
        if (touched) {
            changed++;
        }
    }

    return changed;
}

/**
 * After every Turbo render that replaced <body> (a visit, Back, a restored copy), the Bootstrap instances of the old body
 * are let go of - a little later: a controller's disconnect() and any transition of the page that went have run first.
 * Modals right before the render (see the top). A morph (the same body stays) is left alone, and so is a visit that only
 * corrects the address: its page stays too, with windows that have to open.
 */
export function installLeftPageRelease(doc, components, setTimer = (callback, ms) => window.setTimeout(callback, ms)) {
    let outgoing = null;
    const modals = components.filter((component) => component.NAME === 'modal');
    const others = components.filter((component) => component.NAME !== 'modal');

    whenPageIsReplaced(doc, (body, renderMethod) => {
        outgoing = body;

        if (renderMethod !== 'morph' && modals.length > 0) {
            releaseBootstrapInstances(body, modals, setTimer);
        }
    });

    doc.addEventListener('turbo:render', () => {
        const body = outgoing;
        outgoing = null;

        if (!body || body.isConnected) {
            return;
        }

        setTimer(() => {
            // Back at this body before the timer (it would be connected again): leave it as it is
            if (body.isConnected) {
                return;
            }

            try {
                releaseBootstrapInstances(body, others, setTimer);
            } catch {
                // Never in the way of a page load
            }
        }, TRANSITION_SETTLED_MS);
    });
}
