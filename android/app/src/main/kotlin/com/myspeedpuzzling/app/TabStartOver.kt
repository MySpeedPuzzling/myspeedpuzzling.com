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
 * Home only after Home started over (a reset of the tab in front stays blank in Hotwire Android 1.4.1). Which tabs start
 * over: [plan] - every tab but the one that reported, the tab in front included (MainActivity.startOverInFront).
 */
object TabStartOver {
    /** Readiness is checked every [POLL_MS] ms, at most [MAX_ATTEMPTS] times (2 s). */
    const val POLL_MS = 100L
    const val MAX_ATTEMPTS = 20

    /**
     * Which tabs start over after a counted auth-state report (MainActivity.startOtherTabsOver).
     *
     * @param hidden start over hidden now
     * @param front the tab in front starts over where it is - the player switched tabs before the report arrived (#594
     *  review): it is not the tab that reported, so it still shows the old account's (or a guest's) page
     * @param landAtHome Home starts over hidden, is selected, then [afterHome] start over (hidden by then)
     */
    data class Plan(
        val hidden: List<String>,
        val front: String? = null,
        val landAtHome: Boolean = false,
        val afterHome: List<String> = emptyList(),
    )

    /**
     * Every tab except the one that **reported** starts over - not "except the one in front": signed in, out or as
     * someone else on tab A, then a quick tap on tab B before A's page reported, B is in front and still old, while A
     * already shows the new state. The tab that reported is the one whose page the player's own visit loaded.
     *
     * One exception, a sign-out reported by another tab than Home: its page is the welcome page (`replace_root`), which
     * belongs to Home - Home starts over and is selected (as before), and the tab that reported starts over too. When
     * the player already tapped Home, Home starts over where it is.
     *
     * @param tabs every tab's name, in bar order
     * @param reporter the tab whose page reported the change (a sheet belongs to its tab)
     * @param front the tab in front now
     */
    fun plan(tabs: List<String>, reporter: String, front: String, signedOut: Boolean, home: String = "home"): Plan {
        val signedOutElsewhere = signedOut && home in tabs && reporter != home
        return when {
            signedOutElsewhere && front != home ->
                Plan(hidden = tabs - home - front, landAtHome = true, afterHome = listOf(front))
            signedOutElsewhere -> Plan(hidden = tabs - home, front = home)
            else -> Plan(hidden = tabs - reporter - front, front = front.takeIf { it != reporter })
        }
    }

    enum class Step { RESET, BUILD_THEN_RESET, IN_FRONT, NOTHING }

    /**
     * @param navigatorReady the tab's `Navigator.isReady()`
     * @param hasPages the tab's navigator host holds page fragments: opened before, maybe restored after a recreation
     * @param inFront the tab is the one shown - never reset there (Hotwire Android 1.4.1 leaves it blank): it starts
     *  over where it is (MainActivity.startOverInFront)
     * @param preloading the tab preload (TabPreload) started this tab: its first page may still be on its way (a sign-in
     *  link opened at launch signs in while the hidden tabs load as a guest) - it starts over once its navigator is ready
     */
    fun step(navigatorReady: Boolean, hasPages: Boolean, inFront: Boolean, preloading: Boolean = false): Step = when {
        inFront -> Step.IN_FRONT
        navigatorReady -> Step.RESET
        hasPages || preloading -> Step.BUILD_THEN_RESET
        else -> Step.NOTHING
    }

    /** The soft wait of [frontPoll]: 2 s; the hard one: 20 s (as IncomingRouting's wait for a tab's first page) */
    const val FRONT_SOFT_ATTEMPTS = 20
    const val FRONT_HARD_ATTEMPTS = 200

    enum class FrontPoll { ROUTE, WAIT }

    /**
     * Whether the tab in front takes its start URL now (MainActivity.startOverInFront, checked every [POLL_MS] ms). A
     * replace routed while a visit runs leaves the tab blank in Hotwire Android 1.4.1 (walked: a pushed page popped by
     * `clearAll`, whose first screen's restore visit was still running), and a re-tap at the root only scrolls - so:
     * - **hard** conditions - on its first screen, no visit of its own running, not still the start URL before its
     *   redirect - are waited for up to [FRONT_HARD_ATTEMPTS] (20 s: a slow phone network), then it goes anyway (also
     *   the way out of a visit whose end was never reported);
     * - **soft** ones - the session ready, the WebView's progress at 100 - only up to [FRONT_SOFT_ATTEMPTS] (2 s).
     */
    fun frontPoll(
        navigatorReady: Boolean,
        atFirstScreen: Boolean,
        visitRunning: Boolean,
        sessionReady: Boolean,
        progress: Int,
        visitLocation: String?,
        attempt: Int
    ): FrontPoll {
        val hard = navigatorReady && atFirstScreen && !visitRunning &&
            visitLocation != null && !visitLocation.contains("/native/tab/")
        val soft = sessionReady && progress == 100
        return when {
            hard && (soft || attempt >= FRONT_SOFT_ATTEMPTS) -> FrontPoll.ROUTE
            navigatorReady && attempt >= FRONT_HARD_ATTEMPTS -> FrontPoll.ROUTE
            else -> FrontPoll.WAIT
        }
    }

    enum class PreviousAccount { NOTHING, START_OVER_HIDDEN, CLEAR, CLEAR_THEN_PUSH }

    /**
     * Another account signed in over the last one (the e-mailed sign-in link of another address) - what happens to the
     * tab whose page reported it (MainActivity.dropPreviousAccountPages). The other tabs start over ([plan]); the
     * reporter's own page is the new account's, but the pages under it were the previous account's, and Back reached
     * them. The tab's first screen must stay its start page (re-tap, the logo and AddFlow count on it; Hotwire Android
     * cannot make another page the start destination), so:
     * - at its first screen: nothing under it;
     * - hidden (the player switched tabs before the report): it starts over from its start URL like the others;
     * - in front: back to the first screen (its restore visit loads it fresh, as the new account), then this page's URL
     *   pushed again on top - never a single-use URL (the sign-in link's own check page), then the first screen only.
     */
    fun previousAccount(atFirstScreen: Boolean, inFront: Boolean, location: String): PreviousAccount = when {
        atFirstScreen -> PreviousAccount.NOTHING
        !inFront -> PreviousAccount.START_OVER_HIDDEN
        isSingleUse(location) -> PreviousAccount.CLEAR
        else -> PreviousAccount.CLEAR_THEN_PUSH
    }

    enum class AccountDropWait { GO, SHEET, LATER }

    /** How often a drop waiting for a sheet to close checks again (a sheet stays up while the player types) */
    const val SHEET_POLL_MS = 300L

    /**
     * Whether the account-switch drop of the reporting tab (MainActivity.whenFrontSettled) may go on to its visit waits:
     * - LATER: the tab is not in front, or the activity cannot navigate (the player left the tab or the app before the
     *   reporting page settled) - kept for that tab and run when it is in front again, never dropped;
     * - SHEET: a sheet or dialog is up over the tab - an Auth0-legacy account's "Set a fresh password?" sheet reports
     *   the switch - checked again until it is gone: `clearAll()` would close it under the player's fingers;
     * - GO: wait for no visit running ([frontPoll]), then act.
     */
    fun accountDropWait(inFront: Boolean, canNavigate: Boolean, sheetUp: Boolean): AccountDropWait = when {
        !inFront || !canNavigate -> AccountDropWait.LATER
        sheetUp -> AccountDropWait.SHEET
        else -> AccountDropWait.GO
    }

    /** The sign-in link's check page (`/login-link/check`): asked again it says "already used" */
    fun isSingleUse(location: String): Boolean = location.substringBefore('?').contains("/login-link/")

    /**
     * The tabs whose start-over in front is still waiting to take its start URL ([frontPoll]). Two counted reports in a
     * row (a state change, then an account change) each asked the tab in front to start over: both polled, and both
     * REPLACEd it - the page loaded twice. A second request while one waits joins it: the one REPLACE comes after both
     * reports, so it loads the newest state. Once the REPLACE was routed the chain has ended, and a later report starts a
     * new one - its page may already belong to the next account.
     */
    class FrontChains {
        private val waiting = mutableSetOf<String>()

        /** True: a new chain starts for [tab]; false: one is waiting there - this request is part of it */
        @Synchronized
        fun begin(tab: String): Boolean = waiting.add(tab)

        /** The chain ended: its REPLACE was routed, or it went hidden / was put off (a fresh start-over follows then) */
        @Synchronized
        fun end(tab: String) {
            waiting.remove(tab)
        }
    }

    /**
     * RESET now; IN_FRONT: the tab came to the front meanwhile (the player tapped it) - it starts over where it is (a
     * reset there leaves it blank), never left on the old page; WAIT and check again; DEFER until the activity is
     * started again (no navigation after its state is saved - the player pressed Home); DROP: it never got ready.
     */
    enum class Poll { RESET, IN_FRONT, WAIT, DEFER, DROP }

    fun poll(inFront: Boolean, canNavigate: Boolean, navigatorReady: Boolean, attempt: Int): Poll = when {
        !canNavigate -> Poll.DEFER
        inFront && navigatorReady -> Poll.IN_FRONT
        navigatorReady -> Poll.RESET
        attempt < MAX_ATTEMPTS -> Poll.WAIT
        else -> Poll.DROP
    }
}
