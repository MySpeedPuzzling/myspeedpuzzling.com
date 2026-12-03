package com.myspeedpuzzling.app

/**
 * When a link, quick action, push or widget tap (opened from outside, MainActivity) is routed into its tab - the pure
 * decisions, JVM-tested (IncomingRoutingTest).
 *
 * Two races left a blank page (seen on the emulator and on production 2026-12-02):
 * - **The tab already in front**: selecting it again fires the bottom bar's reselect listener, which pops the tab to its
 *   root (Navigator.reselect / clearAll). The link was routed at the same time: the popped root's restore visit and
 *   the pushed page's visit shared the tab's one WebView, the pushed page never got its visit and stayed blank - and
 *   the tab stayed broken until the app restarted. So the tab is selected only when it is not in front; the link goes
 *   on top of what the tab shows (as on iOS, where a programmatic selection never resets a tab).
 * - **A tab never opened**: its start URL (`/native/tab/<name>`) redirects and the redirect replaces the top page, so
 *   the link waits until the tab shows a finished real page (MainActivity.routeWhenTabSettled).
 */
object IncomingRouting {
    /** Checked every [POLL_MS] ms, at most [MAX_ATTEMPTS] times (20 s). */
    const val POLL_MS = 100L
    const val MAX_ATTEMPTS = 200

    enum class Step { ROUTE, WAIT, DROP }

    /** Select the target tab only when another one is in front: re-selecting the front tab resets it (see above). */
    fun needsTabSelection(currentIndex: Int, targetIndex: Int): Boolean = currentIndex != targetIndex

    /**
     * One check of the target tab: route now, check again later, or drop the link (the player moved to another tab
     * while it waited).
     */
    fun step(
        frontTab: String?,
        targetTab: String,
        navigatorReady: Boolean,
        sessionReady: Boolean,
        progress: Int,
        visitLocation: String?,
        attempt: Int
    ): Step {
        val inFront = frontTab == targetTab
        val settled = inFront && navigatorReady && sessionReady && progress == 100 &&
            visitLocation != null && !visitLocation.contains("/native/tab/")

        return when {
            settled -> Step.ROUTE
            attempt < MAX_ATTEMPTS -> Step.WAIT
            inFront -> Step.ROUTE
            else -> Step.DROP
        }
    }
}
