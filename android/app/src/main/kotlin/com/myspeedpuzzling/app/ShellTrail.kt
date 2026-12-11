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

    fun tabSelected(tab: String) = add { crumb("app.tab", "tab selected", "tab" to tab) }

    fun tabStartedOver(tab: String, inFront: Boolean) = add { crumb("app.tab", "tab started over", "tab" to tab, "in_front" to inFront) }

    fun sheet(opened: Boolean, tab: String, location: String?) =
        add { crumb("app.sheet", if (opened) "sheet opened" else "sheet closed", "tab" to tab, "path" to ReportScrubber.pathTemplate(location)) }

    /** A bridge message from the page: its component and event name, never its data */
    fun bridge(message: Message) = add { crumb("app.bridge", "${message.component}: ${message.event}") }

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
    private val appInFront: () -> Boolean = Companion::appInFront,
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
        }
    }

    private fun watch(msg: () -> String) {
        // Only while reporting: the line is built just to look at it
        if (!Sentry.isEnabled()) return
        val line = msg()
        if (!isRenderProcessGone(line)) return
        val didCrash = didCrash(line)
        ShellTrail.renderProcessGone(didCrash)
        // Android ending the renderer of an app in the background (memory) is ordinary: Hotwire reloads the pages and
        // the player never sees it (checked on the emulator 2026-12-11, every tab back). Only a crash, or an end while
        // the app is in front (the page reloads under the player's eyes), is an event; the rest stays a breadcrumb
        // (Jan: Sentry is for what players feel - ANDROID-3)
        if (!isWorthAnEvent(didCrash, appInFront())) return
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

        /** Hotwire's line: `onRenderProcessGone` padded, then the attributes - `[…, didCrash: true]` */
        fun isRenderProcessGone(line: String): Boolean = line.trimStart().startsWith("onRenderProcessGone")

        fun didCrash(line: String): Boolean? =
            Regex("""didCrash\W+(true|false)""").find(line)?.groupValues?.get(1)?.toBooleanStrictOrNull()

        fun isWorthAnEvent(didCrash: Boolean?, appInFront: Boolean): Boolean = didCrash == true || appInFront

        /** The process's own importance: no lifecycle library needed, and right even before an activity exists */
        fun appInFront(): Boolean {
            val state = android.app.ActivityManager.RunningAppProcessInfo()
            android.app.ActivityManager.getMyMemoryState(state)
            return state.importance <= android.app.ActivityManager.RunningAppProcessInfo.IMPORTANCE_VISIBLE
        }

        fun shouldReport(now: Long, lastReportedAt: Long?): Boolean = lastReportedAt == null || now - lastReportedAt >= DEDUPE_MS
    }
}
