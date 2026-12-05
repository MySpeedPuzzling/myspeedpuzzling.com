// The apps load a page again in the same WebView - Android's re-tap of the Add tab (a fresh form), pull to refresh,
// Try again on the error screen - by loading its URL anew (Hotwire's cold boot). Turbo hands `history.scrollRestoration`
// back to "auto" when a page unloads (its pageWillUnload), so the WebView put the new page where the old one was
// scrolled: the fresh, empty add form opened at its Save button (release QA 2026-12-04, native-chrome.md "QA fixes").
// In the apps such a load starts at the top. Back stays a Turbo restore visit with its own scroll position.
export function keepScrollRestorationManualInApps() {
    const manual = () => {
        try {
            window.history.scrollRestoration = 'manual';
        } catch {
            // Read-only in some embedded views: the WebView keeps its default
        }
    };

    // Registered after Turbo's own listener (Turbo starts when app.js imports it): ours runs last
    window.addEventListener('beforeunload', manual);
    window.addEventListener('pagehide', manual);
}

// In the apps a page is put in place at once (`scroll-behavior: auto` on html.native-app, _native-app.scss): a new
// page at its top or #anchor, Back at the old position. A link to a place on the same page (`href="#…"`: "my row" in a
// leaderboard, an event's registration, a guide's contents) is a jump the player asked for and stays smooth, as on the
// web: smooth for this one scroll only, back to instant once it ends or the page is left.
export function keepInPageJumpsSmoothInApps() {
    const root = document.documentElement;
    let restore = null;

    const instantAgain = () => {
        if (restore === null) {
            return;
        }
        window.clearTimeout(restore);
        restore = null;
        root.style.removeProperty('scroll-behavior');
        window.removeEventListener('scrollend', instantAgain);
    };

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || !(event.target instanceof Element)) {
            return;
        }

        const link = event.target.closest('a[href^="#"]');
        const id = link?.getAttribute('href').slice(1);

        if (!id || link.hasAttribute('data-bs-toggle') || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        let target = null;
        try {
            target = document.getElementById(decodeURIComponent(id));
        } catch {
            // A malformed escape: not a place on this page
        }

        if (target === null) {
            return;
        }

        instantAgain();
        // Read by the browser's own jump right after this click
        root.style.scrollBehavior = 'smooth';
        window.addEventListener('scrollend', instantAgain);
        restore = window.setTimeout(instantAgain, 1500);
    });

    // Another page: instant again (an anchor on this page is no visit in the apps - Hotwire's adapter scrolls to it)
    document.addEventListener('turbo:visit', (event) => {
        const next = new URL(event.detail.url, window.location.href);

        if (next.pathname !== window.location.pathname || next.search !== window.location.search) {
            instantAgain();
        }
    });
}
