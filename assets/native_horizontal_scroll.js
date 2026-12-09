// Horizontal strips in the Android app (docs/features/mobile-apps/polish.md "Horizontal strips and pull-to-refresh").
// Hotwire Android's pull-to-refresh (a SwipeRefreshLayout around the WebView) takes over any drag that moves a few
// pixels down while the page is at its very top, unless the touch started inside an element its own touchstart listener
// counts as scrollable: it only counts vertical scrollers, or anything inside `[data-native-prevent-pull-to-refresh]`.
// A sideways swipe on a strip (Trending, At events this week, Your events, chips) drifts down a little, so the layout
// took it and the WebView got a cancel: the strip stuck, jumped back to its snap point, cards drew over each other
// (tester report 2026-12-09, real phones). Hotwire listens on `document` in the bubble phase; this listener runs first
// (capture on window) and marks the horizontal scroller the touch is in. A pull that starts outside a strip still
// refreshes. Passive and fail-open: it never blocks a tap or a scroll.
const ATTRIBUTE = 'data-native-prevent-pull-to-refresh';

export function horizontalScrollerOf(target, win = window) {
    let element = target instanceof win.Element ? target : null;
    const stop = element ? [element.ownerDocument.body, element.ownerDocument.documentElement] : [];

    while (element && !stop.includes(element)) {
        if (element.scrollWidth > element.clientWidth) {
            const overflowX = win.getComputedStyle(element).overflowX;

            if (overflowX === 'auto' || overflowX === 'scroll') {
                return element;
            }
        }

        element = element.parentElement;
    }

    return null;
}

export function installNativeHorizontalScroll(win = window) {
    win.addEventListener('touchstart', (event) => {
        try {
            const scroller = horizontalScrollerOf(event.target, win);

            if (scroller && !scroller.hasAttribute(ATTRIBUTE)) {
                scroller.setAttribute(ATTRIBUTE, '');
            }
        } catch {
            // Fail open: the pull-to-refresh behaves as before
        }
    }, { capture: true, passive: true });
}
