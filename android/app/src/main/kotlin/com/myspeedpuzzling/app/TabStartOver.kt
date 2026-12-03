package com.myspeedpuzzling.app

/**
 * How a hidden tab starts over after a sign-in, sign-out or account switch (MainActivity.startOtherTabsOver,
 * docs/features/mobile-apps/native-chrome.md WP14) - the pure decision, JVM-tested (TabStartOverTest).
 *
 * A tab whose navigator is ready is reset (`Navigator.reset()`: back to its start URL `/native/tab/<name>`). A tab
 * never opened has no page and nothing to reset (lazy tabs). The third case was missed (Jan's phone 2026-12-03: after
 * signing out the Profile tab still showed the old account's profile): **after the activity is recreated** - Android
 * ended the app in the background and the player came back, or the font size / language / density changed - the
 * fragments of every tab opened before come back with their pages, but Hotwire builds a tab's navigation graph only
 * when the tab is first selected, so until then its navigator is not ready and a reset was skipped. Selecting the tab
 * later restored its old back stack: the signed-out player saw the previous account's profile (a public page) and the
 * signed-in add form. Such a tab gets its graph built while hidden first (`setCurrentNavigator` to it and back - what
 * selecting it would do), then the reset as soon as the navigator is ready.
 */
object TabStartOver {
    /** Readiness is checked every [POLL_MS] ms, at most [MAX_ATTEMPTS] times (2 s). */
    const val POLL_MS = 100L
    const val MAX_ATTEMPTS = 20

    enum class Step { RESET, BUILD_THEN_RESET, NOTHING }

    /**
     * @param navigatorReady the tab's `Navigator.isReady()`
     * @param hasPages the tab's navigator host holds fragments (pages): opened before, maybe restored after a recreation
     */
    fun step(navigatorReady: Boolean, hasPages: Boolean): Step = when {
        navigatorReady -> Step.RESET
        hasPages -> Step.BUILD_THEN_RESET
        else -> Step.NOTHING
    }

    /** One readiness check of a tab whose graph was just built: reset it, check again later, or give up. */
    fun shouldRetry(navigatorReady: Boolean, attempt: Int): Boolean = !navigatorReady && attempt < MAX_ATTEMPTS
}
