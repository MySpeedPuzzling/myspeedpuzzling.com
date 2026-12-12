// A tap on a push opens its page with `?pushed=<id>` (docs/features/mobile-apps/push-notifications.md "Opens"): the
// server records the open from that request; the address drops the marker right away, so a link copied or shared from
// the page never carries it. history.replaceState keeps Turbo's state (as home_feed_controller and site_search do).
export const PUSH_OPEN_MARKER = 'pushed';

export function urlWithoutPushOpenMarker(href) {
    const url = new URL(href);

    if (!url.searchParams.has(PUSH_OPEN_MARKER)) {
        return null;
    }

    url.searchParams.delete(PUSH_OPEN_MARKER);

    return url.pathname + url.search + url.hash;
}

export function installPushOpenMarkerCleanup(doc, win) {
    doc.addEventListener('turbo:load', () => {
        try {
            const clean = urlWithoutPushOpenMarker(win.location.href);

            if (clean !== null) {
                win.history.replaceState(win.history.state, '', clean);
            }
        } catch {
            // The address keeps the marker - nothing else depends on it
        }
    });
}
