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
