package com.myspeedpuzzling.app

/**
 * Tab preload (docs/features/mobile-apps/native-chrome.md "Tab preload"), as iOS `TabPreload` (LaunchCover.swift): after
 * the first page in front has rendered, the tabs a player opens most - Puzzles, Community, Profile - load in the
 * background one after another, so their first tap shows a page instead of a cold page load. The Add tab stays lazy:
 * its form should be fresh when it is opened, and the add form is never loaded behind the player's back.
 *
 * A tab loads its own start location (`/native/tab/<name>`, whatever page the server sends from there) by having its
 * navigation graph built while it stays hidden - what selecting it would do (MainActivity.preloadTab). The pure plan,
 * JVM-tested (TabPreloadTest):
 * - starts on the first page **rendered** in the tab in front (not on an error screen), [FIRST_DELAY_MS] later - the
 *   page in front gets the network and the CPU first - then [SPACING_MS] between tabs;
 * - a tab the player (or a link, push, widget) opened meanwhile is skipped - never loaded twice;
 * - after an activity recreation the hidden tabs wait here too, with the pages they had ([afterRestore],
 *   MainActivity.holdHiddenTabs): the page in front loads alone first;
 * - waits while the app is not in the foreground or the page in front shows an error screen, and goes on from the next
 *   page rendered in front / the next return to the foreground. Each tab loads at most once per activity.
 *
 * Like iOS: no rule for metered or slow connections and none for guests (their tabs answer with the sign-in prompts).
 * Main thread only.
 */
object TabPreload {
    val TABS = listOf("puzzles", "community", "profile")

    const val HOME = "home"

    /**
     * After an activity recreation: Home goes first when it had pages. Add is not in the list: its form comes back when the
     * player opens the tab
     */
    fun afterRestore(homeHasPages: Boolean): List<String> = if (homeHasPages) listOf(HOME) + TABS else TABS

    const val FIRST_DELAY_MS = 1_000L
    const val SPACING_MS = 600L

    enum class Step { LOAD, SKIP, WAIT }

    /**
     * @param inFront the tab is the one shown (selected: it loads by itself)
     * @param started the tab has its pages or its navigator is ready (opened), and is not held back after a recreation
     * @param canNavigate the activity is started and its state not saved (not in the background)
     * @param frontShowsError the page in front is an error screen
     */
    fun step(inFront: Boolean, started: Boolean, canNavigate: Boolean, frontShowsError: Boolean): Step = when {
        inFront || started -> Step.SKIP
        !canNavigate || frontShowsError -> Step.WAIT
        else -> Step.LOAD
    }

    /** What one timer tick does: the tab to load now (or none) and the delay until the next tick (or none) */
    data class Tick(val load: String?, val nextDelayMs: Long?)

    /** The tabs still to load, and whether a timer runs. One per activity. */
    class Plan(tabs: List<String> = TABS) {
        private val pending = ArrayDeque(tabs)
        private var rendered = false
        private var scheduled = false

        val isDone get() = pending.isEmpty()

        /** A page rendered in the tab in front: the delay for the timer to start, or null (one runs, or all done) */
        fun onFrontRendered(): Long? {
            rendered = true
            return scheduleIfIdle()
        }

        /** Back in the foreground: go on, once a page has rendered */
        fun onForeground(): Long? = if (rendered) scheduleIfIdle() else null

        /** In the background: the activity drops its timer */
        fun onBackground() {
            scheduled = false
        }

        fun tick(check: (String) -> Step): Tick {
            scheduled = false
            while (true) {
                val name = pending.firstOrNull() ?: return Tick(null, null)
                when (check(name)) {
                    Step.SKIP -> pending.removeFirst()
                    Step.WAIT -> return Tick(null, null)
                    Step.LOAD -> {
                        pending.removeFirst()
                        val next = if (pending.isEmpty()) null else SPACING_MS.also { scheduled = true }
                        return Tick(name, next)
                    }
                }
            }
        }

        private fun scheduleIfIdle(): Long? {
            if (scheduled || pending.isEmpty()) return null
            scheduled = true
            return FIRST_DELAY_MS
        }
    }
}
