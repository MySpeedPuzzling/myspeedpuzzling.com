// The photo viewer's scroll lock (lightGallery): opening a viewer puts `lg-on` on <html> (`.lg-on { overflow: hidden }`,
// styles/components/_gallery.scss) and only its own close takes it off. Turbo replaces <body> on a visit but never
// <html>: a viewer still open when the page is left (the apps' top bar ←, a tapped push, a tab starting over, swipe back
// on iOS) took its markup with the old body and left the lock on the next page - every page of that WebView then stayed
// put under the finger while its buttons still worked, until the app was closed (Android tester reports 2026-12-09/10,
// docs/features/mobile-apps/crash-reporting.md "Page does not scroll"). The viewers close themselves when their page goes
// (controllers/gallery_controller.js, photo_viewer_controller.js); this takes off a lock no shown viewer owns any more,
// on every page Turbo puts in place, whatever left it.

export const VIEWER_LOCK_CLASS = 'lg-on';

// lightGallery marks its container `lg-show` before it locks the page and keeps it until its close has finished
export const SHOWN_VIEWER = '.lg-container.lg-show';

/** True when <html> carried the viewer's lock with no viewer shown - and the lock is gone now */
export function releaseStaleViewerLock(doc = document) {
    const html = doc.documentElement;

    if (!html || !html.classList.contains(VIEWER_LOCK_CLASS) || doc.querySelector(SHOWN_VIEWER) !== null) {
        return false;
    }

    html.classList.remove(VIEWER_LOCK_CLASS);

    return true;
}

/** Every page Turbo renders (a visit, a restored copy, Back) starts without a lock nobody owns */
export function installViewerLockRelease(doc = document) {
    const release = () => {
        try {
            releaseStaleViewerLock(doc);
        } catch {
            // Never in the way of a page load
        }
    };

    doc.addEventListener('turbo:render', release);
    doc.addEventListener('turbo:load', release);
}
