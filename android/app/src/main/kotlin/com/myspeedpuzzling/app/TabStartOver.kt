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
 * selecting it would do), then the reset as soon as the navigator is ready. Signing out on another tab than Home selects
 * Home only after Home started over (a reset of the tab in front stays blank in Hotwire Android 1.4.1).
 */
object TabStartOver {
    /** Readiness is checked every [POLL_MS] ms, at most [MAX_ATTEMPTS] times (2 s). */
    const val POLL_MS = 100L
    const val MAX_ATTEMPTS = 20

    enum class Step { RESET, BUILD_THEN_RESET, NOTHING }

    /**
     * @param navigatorReady the tab's `Navigator.isReady()`
     * @param hasPages the tab's navigator host holds page fragments: opened before, maybe restored after a recreation
     * @param inFront the tab is the one shown - never reset there (Hotwire Android 1.4.1 leaves it blank)
     * @param preloading the tab preload (TabPreload) started this tab: its first page may still be on its way (a sign-in
     *  link opened at launch signs in while the hidden tabs load as a guest) - it starts over once its navigator is ready
     */
    fun step(navigatorReady: Boolean, hasPages: Boolean, inFront: Boolean, preloading: Boolean = false): Step = when {
        inFront -> Step.NOTHING
        navigatorReady -> Step.RESET
        hasPages || preloading -> Step.BUILD_THEN_RESET
        else -> Step.NOTHING
    }

    /**
     * RESET now; WAIT and check again; DEFER until the activity is started again (no navigation after its state is
     * saved - the player pressed Home); DROP: the tab came to the front meanwhile (a reset there leaves it blank) or it
     * never got ready.
     */
    enum class Poll { RESET, WAIT, DEFER, DROP }

    fun poll(inFront: Boolean, canNavigate: Boolean, navigatorReady: Boolean, attempt: Int): Poll = when {
        inFront -> Poll.DROP
        !canNavigate -> Poll.DEFER
        navigatorReady -> Poll.RESET
        attempt < MAX_ATTEMPTS -> Poll.WAIT
        else -> Poll.DROP
    }
}
