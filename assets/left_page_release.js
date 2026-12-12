// What kept a page alive after Turbo replaced it. Turbo swaps <body> on every visit but the document lives on - in the
// apps one document per tab for the whole session - so anything still holding an element of the page that went holds,
// through the element's parents, that whole <body>: every node, listener and controller of the page. Measured
// 2026-12-12 with the iOS app's user agent on a production build (docs/features/mobile-apps/performance.md): every page
// visited stayed - 7,900 DOM nodes and 0.4 MB of JS heap per visit, 950,000 nodes and 54 MB after 120 visits, in each
// of the app's five tabs. Two holders are cut here, once the old <body> is out of the document:
//
// - Bootstrap 5.2 keeps every instance in a module-wide Map keyed by its element (dom/data.js), a Modal also a `resize`
//   handler on window - both until dispose(). Controllers that create an instance dispose it in disconnect()
//   (disposeBootstrapInstance()); the sweep catches the rest - instances Bootstrap's data API made on a click (a
//   dropdown toggle, a collapse) and controllers that never let go.
// - Chromium (the Android WebView) registers every <img> whose srcset / sizes or <picture> source depends on the
//   viewport with the document's media query matcher and lets go only when the picture stops depending on it - never
//   when the picture leaves the document. A page with one such picture (avatars, badges, the puzzle picture) stayed
//   for the document's life. Taking srcset / sizes / media off the pictures of the page that went lets go of them.

// A transition of Bootstrap 5.2 ends in a callback on the instance (`_queueCallback`): one disposed before it ran meets
// an emptied instance and throws (the apps' error beacon reported it, puzzle_filters_controller.js). The longest
// transition is 0.35 s and Bootstrap's own fallback timer fires 5 ms after it.
export const TRANSITION_SETTLED_MS = 600;

/** True while the instance has a show / hide on its way */
function isTransitioning(instance, element) {
    if (instance._isTransitioning === true) {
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

    if (isTransitioning(instance, instance._element)) {
        setTimer(dispose, TRANSITION_SETTLED_MS);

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

/**
 * Takes the viewport-dependent attributes off the pictures of a page that went (see the top): returns how many pictures
 * it changed. Only ever for a <body> out of the document - Turbo's copy for Back is a clone made before this runs.
 */
export function releaseResponsivePictures(root) {
    if (!root || typeof root.querySelectorAll !== 'function') {
        return 0;
    }

    let changed = 0;

    for (const element of root.querySelectorAll('img[srcset], img[sizes], picture source')) {
        let touched = false;
        for (const attribute of ['srcset', 'sizes', 'media']) {
            if (element.hasAttribute(attribute)) {
                element.removeAttribute(attribute);
                touched = true;
            }
        }
        if (touched) {
            changed++;
        }
    }

    return changed;
}

/**
 * After every Turbo render that replaced <body> (a visit, Back, a restored copy), the old body is let go of - a little
 * later: a controller's disconnect() and any transition of the page that went have run first, and Turbo has made its
 * copy of the page for Back (it clones the old body a task after the render may already have happened). A morph (the
 * same body stays) is left alone.
 */
export function installLeftPageRelease(doc, components, setTimer = (callback, ms) => window.setTimeout(callback, ms)) {
    let outgoing = null;

    doc.addEventListener('turbo:before-render', () => {
        outgoing = doc.body;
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
                releaseBootstrapInstances(body, components, setTimer);
            } catch {
                // Never in the way of a page load
            }

            try {
                releaseResponsivePictures(body);
            } catch {
                // Never in the way of a page load
            }
        }, TRANSITION_SETTLED_MS);
    });
}
