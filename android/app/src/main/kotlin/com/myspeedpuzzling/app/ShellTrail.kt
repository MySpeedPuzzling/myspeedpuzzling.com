package com.myspeedpuzzling.app

import android.util.Log
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.logging.HotwireLogLevel
import dev.hotwire.core.logging.HotwireLogger
import io.sentry.Breadcrumb
import io.sentry.Sentry
import io.sentry.SentryEvent
import io.sentry.SentryLevel

/**
 * The shell's own breadcrumbs (docs/features/mobile-apps/crash-reporting.md "Breadcrumbs"): the trail that makes a crash
 * or a stuck screen debuggable. Every location goes in as its path template (ReportScrubber.pathTemplate) - never a
 * URL; bridge messages by component and event name only, never their data. Nothing is built while Sentry is off (debug
 * builds without a DSN).
 */
object ShellTrail {
    /** The last visit proposed per tab - the stuck-screen event says how far its tab got (StuckScreen) */
    private val lastProposals = mutableMapOf<String, String>()

    fun lastProposal(tab: String): String? = lastProposals[tab]

    fun visitProposed(tab: String, location: String, action: String, decision: String) = add {
        lastProposals[tab] = "${ReportScrubber.pathTemplate(location)} ($decision)"
        visit("visit proposed", tab, location, "action" to action, "decision" to decision)
    }

    /** RouteWhenReady dropped it: the tab has no navigation graph (#707) */
    fun visitDropped(tab: String, location: String) = add {
        lastProposals[tab] = "${ReportScrubber.pathTemplate(location)} (dropped)"
        visit("visit dropped (no navigation graph)", tab, location).apply { level = SentryLevel.WARNING }
    }

    fun visitStarted(tab: String, location: String, coldBoot: Boolean) =
        add { visit(if (coldBoot) "cold boot started" else "visit started", tab, location) }

    fun visitRendered(tab: String, location: String) = add { visit("visit rendered", tab, location) }

    fun visitCompleted(tab: String, location: String) = add { visit("visit completed", tab, location) }

    fun visitFailed(tab: String, location: String, kind: String, status: Int?) =
        add { visit("visit failed", tab, location, "kind" to kind, "status" to status).apply { level = SentryLevel.WARNING } }

    /** What the error screen told the player (LoadReason) */
    fun loadReason(reason: String) = add { crumb("app.error-screen", "reason $reason") }

    /** Not what it could not be told: that is nobody's business (ScreenReader.kt) */
    fun pageNotTold() = add { crumb("app.page", "a page could not be told") }

    fun tabSelected(tab: String) = add { crumb("app.tab", "tab selected", "tab" to tab) }

    fun tabStartedOver(tab: String, inFront: Boolean) = add { crumb("app.tab", "tab started over", "tab" to tab, "in_front" to inFront) }

    fun sheet(opened: Boolean, tab: String, location: String?) =
        add { crumb("app.sheet", if (opened) "sheet opened" else "sheet closed", "tab" to tab, "path" to ReportScrubber.pathTemplate(location)) }

    /** A bridge message from the page: its component and event name, never its data */
    fun bridge(message: Message) = add { crumb("app.bridge", "${message.component}: ${message.event}") }

    /** The last loading stage of each tab's page and when it came (StuckScreen: where a stuck page stopped) */
    private val lastPageStages = mutableMapOf<String, Pair<String, Long>>()

    fun lastPageStage(tab: String, now: Long = android.os.SystemClock.elapsedRealtime()): String =
        lastPageStages[tab]?.let { (stage, at) -> "$stage ${(now - at) / 1000} s ago" } ?: "none"

    /**
     * A page's own loading stage, from Hotwire's log (RenderProcessWatch): the document started arriving, became
     * visible, finished, Turbo answered - the difference between "the network never brought the page" and "the page
     * came but never started" (ANDROID-8). Only full page loads log them (cold boots), so a few per tab at most.
     */
    fun pageStage(tab: String, stage: String, detail: String?) = add {
        lastPageStages[tab] = stage to android.os.SystemClock.elapsedRealtime()
        crumb("app.page", stage, "tab" to tab, "detail" to detail).apply {
            if (stage.contains("error") || detail == "isReady: false") level = SentryLevel.WARNING
        }
    }

    fun renderProcessGone(didCrash: Boolean?) =
        add { crumb("app.webview", "WebView render process gone", "did_crash" to didCrash).apply { level = SentryLevel.ERROR } }

    // A visit breadcrumb: navigation type, the tab and the path template
    fun visit(message: String, tab: String, location: String, vararg data: Pair<String, Any?>): Breadcrumb =
        crumb("app.visit", message, "tab" to tab, "path" to ReportScrubber.pathTemplate(location), *data).apply { type = "navigation" }

    fun crumb(category: String, message: String, vararg data: Pair<String, Any?>): Breadcrumb = Breadcrumb().apply {
        this.category = category
        this.message = message
        data.forEach { (key, value) -> if (value != null) setData(key, value) }
    }

    // Called from navigation paths (RouteWhenReady, the visit callbacks): diagnostics never throw into them
    private inline fun add(build: () -> Breadcrumb) {
        try {
            if (!Sentry.isEnabled()) return
            Sentry.addBreadcrumb(build())
        } catch (e: Exception) {
            Log.w("ShellTrail", "breadcrumb failed", e)
        }
    }
}

/**
 * The WebView's render process is gone (it crashed, or Android ended it for memory) - reported as an event next to
 * Hotwire's own recovery (its session marks the WebView dead and the screen reloads on a new one). Hotwire Native 1.4.1
 * tells the app nothing about it but its log line `onRenderProcessGone` (Session.TurboWebViewClient), so this logger
 * sits in front of Hotwire's own and watches for that line; everything else goes on to Hotwire's logger unchanged.
 * One renderer serves every tab's WebView, so one death reaches several sessions: one event per [DEDUPE_MS].
 */
class RenderProcessWatch(
    private val inner: HotwireLogger,
    private val now: () -> Long = System::currentTimeMillis,
    private val inFrontForMs: () -> Long? = { timeInFront(android.os.SystemClock.elapsedRealtime()) },
) : HotwireLogger {
    override var logLevel: HotwireLogLevel
        get() = inner.logLevel
        set(value) {
            inner.logLevel = value
        }

    private var lastReportedAt: Long? = null

    override fun v(tag: String, msg: () -> String) = inner.v(tag, msg)

    override fun d(tag: String, msg: () -> String) {
        inner.d(tag, msg)
        try {
            watch(msg)
        } catch (e: Exception) {
            Log.w("RenderProcessWatch", "render-process report failed", e)
        } catch (e: OutOfMemoryError) {
            // Hotwire's line of a bridge message carries the whole message, and it is only known once it is built. No room
            // for it: not a line watched for here, and looking must never be what ends the app (Sentry ANDROID-Q)
            Log.w("RenderProcessWatch", "a log line too large to look at")
        }
    }

    private fun watch(msg: () -> String) {
        // Only while reporting: the line is built just to look at it
        if (!Sentry.isEnabled()) return
        val line = msg()
        pageStage(line)?.let { (tab, stage, detail) ->
            ShellTrail.pageStage(tab, stage, detail)
            return
        }
        if (!isRenderProcessGone(line)) return
        val didCrash = didCrash(line)
        ShellTrail.renderProcessGone(didCrash)
        // Android ending the renderer of an app in the background (memory) is ordinary: Hotwire reloads the pages and
        // the player never sees it (checked on the emulator 2026-12-11, every tab back). The app often hears of it only
        // on the return, 60-115 ms after it is in front again. Only a crash, or an end while the player has been looking
        // for a while (the page reloads under their eyes), is an event; the rest stays a breadcrumb (Jan: Sentry is for
        // what players feel - ANDROID-3)
        if (!isWorthAnEvent(didCrash, inFrontForMs())) return
        if (!shouldReport(now(), lastReportedAt)) return
        lastReportedAt = now()
        Log.w("RenderProcessWatch", "WebView render process gone (crash: $didCrash): reported")
        Sentry.captureEvent(SentryEvent().apply {
            level = SentryLevel.ERROR
            message = io.sentry.protocol.Message().apply { message = "WebView render process gone" }
            fingerprints = listOf("webview-render-process-gone", if (didCrash == true) "crash" else "killed")
            setTag("webview.did_crash", didCrash?.toString() ?: "unknown")
        })
    }

    override fun i(tag: String, msg: () -> String) = inner.i(tag, msg)

    override fun w(tag: String, msg: () -> String) = inner.w(tag, msg)

    override fun e(tag: String, throwable: Throwable?, msg: () -> String) = inner.e(tag, throwable, msg)

    companion object {
        const val DEDUPE_MS = 10_000L

        /** In front this long: an end heard now happened in front, not while the app was away */
        const val SETTLED_IN_FRONT_MS = 3_000L

        @Volatile private var inFrontSince: Long? = null

        /** MainActivity's onStart / onStop */
        fun cameToFront(now: Long = android.os.SystemClock.elapsedRealtime()) {
            inFrontSince = now
        }

        fun leftFront() {
            inFrontSince = null
        }

        /** How long the app's pages have been in front, null while they are not */
        fun timeInFront(now: Long): Long? = inFrontSince?.let { now - it }

        /** Hotwire's line: `onRenderProcessGone` padded, then the attributes - `[…, didCrash: true]` */
        fun isRenderProcessGone(line: String): Boolean = line.trimStart().startsWith("onRenderProcessGone")

        fun didCrash(line: String): Boolean? =
            Regex("""didCrash\W+(true|false)""").find(line)?.groupValues?.get(1)?.toBooleanStrictOrNull()

        /** Hotwire's lines for a page's own loading stages (Session.TurboWebViewClient / the JS adapter) */
        private val PAGE_STAGES = mapOf(
            "onPageStarted" to "page started",
            "onPageCommitVisible" to "page visible",
            "onPageFinished" to "page finished",
            "turboIsReady" to "turbo ready",
            "turboFailedToLoad" to "turbo failed to load",
            "onReceivedError" to "page error",
            "onReceivedHttpError" to "page http error",
        )

        private val SESSION = Regex("""session: ([a-z-]+)""")

        // Only these attributes leave the phone: never a location (it may carry a query) or a message text
        private val DETAIL = Regex("""(isReady|progress|errorCode|statusCode): ([A-Za-z0-9_-]+)""")

        /** (tab, stage, detail) of a stage line, null for any other line */
        fun pageStage(line: String): Triple<String, String, String?>? {
            val stage = PAGE_STAGES[line.trimStart().takeWhile { it.isLetter() }] ?: return null
            val tab = SESSION.find(line)?.groupValues?.get(1) ?: return null
            val detail = DETAIL.findAll(line).joinToString(", ") { "${it.groupValues[1]}: ${it.groupValues[2]}" }.ifEmpty { null }
            return Triple(tab, stage, detail)
        }

        fun isWorthAnEvent(didCrash: Boolean?, inFrontForMs: Long?): Boolean =
            didCrash == true || (inFrontForMs != null && inFrontForMs >= SETTLED_IN_FRONT_MS)

        /** The process's own importance: no lifecycle library needed, and right even before an activity exists */
        fun appInFront(): Boolean {
            val state = android.app.ActivityManager.RunningAppProcessInfo()
            android.app.ActivityManager.getMyMemoryState(state)
            return state.importance <= android.app.ActivityManager.RunningAppProcessInfo.IMPORTANCE_VISIBLE
        }

        fun shouldReport(now: Long, lastReportedAt: Long?): Boolean = lastReportedAt == null || now - lastReportedAt >= DEDUPE_MS
    }
}
