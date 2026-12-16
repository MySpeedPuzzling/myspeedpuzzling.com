package com.myspeedpuzzling.app

import android.content.Context
import android.os.Handler
import android.os.Looper
import android.util.Log
import dev.hotwire.core.turbo.errors.WebError
import dev.hotwire.core.turbo.session.Session
import dev.hotwire.core.turbo.webview.HotwireWebView

/**
 * No endless loading (docs/features/mobile-apps/native-chrome.md): the first page of a web view, and every page loaded
 * again from the start, ends in the error screen when the server never answers. Android's WebView has no limit of its own:
 * the loading logo stayed for more than three minutes. Later pages are Turbo's visits, the website limits those
 * (assets/native_visit_limit.js). iOS: LoadLimit.swift.
 */
object FirstPageLimit {
    /** Without any answer; the same as on iOS */
    const val ANSWER_MS = 16_000L

    /** Once the page comes in: without anything new. A slow connection that still delivers is never cut off */
    const val STALL_MS = 40_000L

    const val TICK_MS = 1_000L

    /** WebView reports this much before the server has answered */
    private const val PROGRESS_BEFORE_ANSWER = 10

    /** One load's time, with the clock injected (FirstPageLimitTest). Only time with the app open counts */
    class Watch {
        private var waitedMs = 0L
        private var lastTickAt: Long? = null
        private var lastProgress: Int? = null

        /** Whether the load has run out of time */
        fun tick(now: Long, open: Boolean, progress: Int): Boolean {
            val last = lastTickAt
            lastTickAt = if (open) now else null
            if (progress != lastProgress) {
                lastProgress = progress
                waitedMs = 0
                return false
            }
            if (!open || last == null) return false
            waitedMs += (now - last).coerceAtLeast(0)
            return waitedMs >= if (progress > PROGRESS_BEFORE_ANSWER) STALL_MS else ANSWER_MS
        }
    }

    /** The limit of one screen's loads: [start] with each visit, [stop] once it rendered, failed or the screen is gone */
    class Clock(
        private val session: () -> Session,
        private val open: () -> Boolean,
        private val clock: () -> Long = android.os.SystemClock::elapsedRealtime,
    ) {
        private val handler = Handler(Looper.getMainLooper())
        private var watch: Watch? = null
        private val tick = object : Runnable {
            override fun run() {
                val running = watch ?: return
                val session = session()
                // Turbo runs: the page is in, or the visit is the website's to limit
                if (session.isReady) return stop()
                if (running.tick(clock(), open(), session.webView.progress)) giveUp(session) else handler.postDelayed(this, TICK_MS)
            }
        }

        fun start() {
            stop()
            watch = Watch()
            handler.postDelayed(tick, TICK_MS)
        }

        fun stop() {
            watch = null
            handler.removeCallbacks(tick)
        }

        /** What Hotwire does itself when the web view reports a failed load */
        private fun giveUp(session: Session) {
            stop()
            Log.i("FirstPageLimit", "no answer, progress ${session.webView.progress}")
            session.webView.stopLoading()
            session.reset()
            session.currentVisit?.callback?.onReceivedError(WebError.Timeout)
        }
    }
}

/**
 * A web view whose first load was given up has no address, and Hotwire 1.4.1's `refresh` does nothing without one: "Try
 * again" and pulling the error screen down were dead. It says about:blank then, as browsers do.
 */
class MspWebView(context: Context) : HotwireWebView(context, null) {
    override fun getUrl(): String = super.getUrl() ?: "about:blank"
}
