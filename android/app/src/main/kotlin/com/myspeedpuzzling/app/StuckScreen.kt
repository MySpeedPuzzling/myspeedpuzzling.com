package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import android.util.Log
import io.sentry.Sentry
import io.sentry.SentryEvent
import io.sentry.SentryLevel

/**
 * The stuck-screen watchdog (docs/features/mobile-apps/crash-reporting.md "Stuck screen watchdog"): a web screen that is
 * in front and has no rendered page after [LIMIT_MS] of foreground time sends one warning event "Screen stuck without a
 * page" - the blank restored tab of 2026-12-09 (#707/#709: a screen that never got a visit) and any visit that hangs.
 *
 * Counted only while the screen is in front: its tab selected, it the top of its tab (no sheet, no pushed screen over
 * it), the app in the foreground. Hidden and preloaded tabs' screens are resumed too (Hotwire only hides their hosts),
 * so the Fragment lifecycle cannot say "in front" - MspWebFragment asks MainActivity on every tick. A rendered page, an
 * error screen (it has its own visit-error beacon) or the screen going away settles it; at most one event per screen.
 */
object StuckScreen {
    /** As on iOS: at 15 s most reports were slow connections whose page came a few seconds later */
    const val LIMIT_MS = 30_000L
    const val TICK_MS = 1_000L
    const val MESSAGE = "Screen stuck without a page"

    /** How far the screen's own visit got */
    enum class Progress(val key: String) {
        NEVER_STARTED("never started"),
        COLD_BOOT_STARTED("cold boot started"),
        VISIT_STARTED("visit started"),
        PAGE_LOADED("page loaded, not rendered"),

        /**
         * Turbo's "request finished" is said when the answer's headers are in, and also when the request failed or was given
         * up: so the page may still be coming in, or Hotwire is asking for it again before it shows the error screen
         */
        REQUEST_ENDED("request ended, not rendered"),
    }

    enum class Tick { WAIT, FIRE, DONE }

    /** The pure state of one screen's watch: foreground-in-front time, settled or not. Clock injected (StuckScreenTest) */
    class Watch(private val limitMs: Long = LIMIT_MS) {
        var waitedMs = 0L
            private set
        var progress = Progress.NEVER_STARTED
            private set
        var settled = false
            private set
        private var lastTickAt: Long? = null

        fun progressed(to: Progress) {
            if (to.ordinal > progress.ordinal) progress = to
        }

        /** Every [TICK_MS] while the screen is started; only time in front counts */
        fun tick(now: Long, inFront: Boolean): Tick {
            if (settled) return Tick.DONE
            val last = lastTickAt
            lastTickAt = if (inFront) now else null
            if (inFront && last != null) waitedMs += (now - last).coerceAtLeast(0)
            if (waitedMs < limitMs) return Tick.WAIT
            settled = true
            return Tick.FIRE
        }

        /** The app went to the background (the screen stopped): the time away does not count */
        fun pause() {
            lastTickAt = null
        }

        /** Rendered, error screen, gone: never fires (anymore). True when it was still waiting */
        fun settle(): Boolean {
            if (settled) return false
            settled = true
            return true
        }
    }

    data class Report(
        val path: String,
        val tab: String,
        val progress: Progress,
        val secondsWaited: Long,
        val webView: String,
        val sessionReady: Boolean,
        val lastProposal: String?,
        /** The page's own last loading stage in this tab (ShellTrail.pageStage), e.g. "page started 14 s ago" */
        val pageStage: String = "none",
    )

    /**
     * One Sentry issue per way of being stuck, whatever the page (the path is a tag): grouped by path, one problem was an
     * issue and an e-mail per page and language. The guests' welcome page keeps its own: the stores' test robots open it.
     */
    fun fingerprint(path: String, progress: Progress): List<String> =
        listOf("screen-stuck", if (path.endsWith("/welcome")) path else progress.key)

    /** The Sentry event of a stuck screen */
    fun event(report: Report): SentryEvent = SentryEvent().apply {
        level = SentryLevel.WARNING
        message = io.sentry.protocol.Message().apply { message = MESSAGE }
        fingerprints = fingerprint(report.path, report.progress)
        setTag("screen.path", report.path)
        setTag("screen.tab", report.tab)
        setTag("screen.visit", report.progress.key)
        setTag("screen.webview", report.webView)
        setTag("screen.page", report.pageStage.substringBefore(" ago").replace(Regex(""" \d+ s$"""), ""))
        contexts.put(
            "stuck_screen",
            mapOf(
                "path" to report.path,
                "tab" to report.tab,
                "visit" to report.progress.key,
                "seconds_waited" to report.secondsWaited,
                "webview" to report.webView,
                "session_ready" to report.sessionReady,
                "last_proposal_in_tab" to (report.lastProposal ?: "none"),
                "page_stage" to report.pageStage,
            )
        )
    }

    /**
     * One screen's watch on the main thread: [inFront] asked every tick, [report] builds the event's facts when it
     * fires. Started / paused with the screen (onStart / onStop), settled by the screen's callbacks.
     */
    class Ticker(
        private val name: () -> String,
        private val inFront: () -> Boolean,
        private val report: (Watch) -> Report,
        private val clock: () -> Long = android.os.SystemClock::elapsedRealtime,
    ) {
        val watch = Watch()
        private val handler = Handler(Looper.getMainLooper())
        private val tick = object : Runnable {
            override fun run() {
                val front = try {
                    inFront()
                } catch (e: Exception) {
                    false
                }
                when (watch.tick(clock(), front)) {
                    Tick.WAIT -> handler.postDelayed(this, TICK_MS)
                    Tick.DONE -> Unit
                    Tick.FIRE -> fire()
                }
            }
        }

        fun armed() {
            // A screen's view is created again after a pushed screen is popped: settled already, nothing to watch
            if (!watch.settled && Sentry.isEnabled()) Log.d(TAG, "armed: ${name()}")
        }

        fun resume() {
            if (watch.settled || !Sentry.isEnabled()) return
            handler.removeCallbacks(tick)
            handler.post(tick)
        }

        fun pause() {
            handler.removeCallbacks(tick)
            watch.pause()
        }

        fun settle(why: String) {
            handler.removeCallbacks(tick)
            if (watch.settle() && Sentry.isEnabled()) Log.d(TAG, "cleared ($why): ${name()}")
        }

        // Diagnostics must never take the app down: a failure here is logged and dropped
        private fun fire() {
            try {
                val facts = report(watch)
                Log.w(TAG, "fired: ${facts.path} in ${facts.tab}, ${facts.progress.key}, ${facts.secondsWaited} s, webview ${facts.webView}")
                Sentry.captureEvent(event(facts))
            } catch (e: Exception) {
                Log.w(TAG, "stuck-screen report failed", e)
            }
        }
    }

    private const val TAG = "StuckScreen"
}
