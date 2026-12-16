package com.myspeedpuzzling.app

import android.app.Activity
import android.graphics.Bitmap
import android.graphics.Rect
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.util.Log
import android.view.PixelCopy
import android.view.View
import android.webkit.WebView
import io.sentry.Sentry
import io.sentry.SentryEvent
import io.sentry.SentryLevel
import org.json.JSONObject
import org.json.JSONTokener

/**
 * A page that counts as loaded and still shows nothing but white (docs/features/mobile-apps/crash-reporting.md "Page
 * stays empty"): a player saw a blank tab on Android after using other apps, and nothing told us why. StuckScreen covers
 * a screen that never got a page; this one looks at what is really on the screen, a few seconds after a page is shown
 * (rendered, its tab selected, the app back in front). White at all three looks → one warning with the page's own facts,
 * and a page with nothing in it is loaded again, once an hour.
 *
 * The look: the web view's area copied into 24 x 48 pixels, on the phone, never stored or sent.
 */
object EmptyPage {
    const val MESSAGE = "Page stays empty"

    /** After a page is shown; a load, a fade or a slow picture is long over by the last one */
    val looksAtMs = listOf(2_000L, 4_000L, 7_000L)

    const val WIDTH = 24
    const val HEIGHT = 48
    private const val ANSWER_MS = 3_000L
    private const val AGAIN_MS = 3_600_000L

    /** One light colour from edge to edge. Text shrunk this far still leaves grey marks */
    fun isEmpty(pixels: IntArray): Boolean {
        val first = pixels.firstOrNull() ?: return false
        fun channel(pixel: Int, shift: Int) = pixel shr shift and 0xFF
        return listOf(16, 8, 0).all { shift ->
            val base = channel(first, shift)
            base >= 0xE0 && pixels.all { kotlin.math.abs(channel(it, shift) - base) <= 2 }
        }
    }

    /** What the page says of itself; null fields: it did not answer */
    data class Facts(val answered: Boolean, val text: Int = -1, val height: Int = -1, val readyState: String = "none", val visibility: String = "none") {
        /** Nothing in the document: loading it again loses nothing */
        val nothingInside: Boolean get() = answered && text == 0 && readyState == "complete"
    }

    const val FACTS_SCRIPT = """(function(){var b=document.body;return JSON.stringify({text:b?(b.innerText||'').trim().length+b.querySelectorAll('img,canvas,video,input,textarea').length:0,
height:b?b.scrollHeight:0,ready:document.readyState,visibility:document.visibilityState});})()"""

    fun parse(answer: String?): Facts = runCatching {
        val json = JSONObject(JSONTokener(answer).nextValue() as String)
        Facts(true, json.getInt("text"), json.getInt("height"), json.getString("ready"), json.getString("visibility"))
    }.getOrDefault(Facts(false))

    /** The page in front as MainActivity knows it */
    class Page(
        val screen: Any,
        val path: String,
        val tab: String,
        val webView: WebView,
        val holder: String,
        val shownBy: String,
        val loadAgain: () -> Unit
    )

    fun event(page: Page, facts: Facts, loadedAgain: Boolean): SentryEvent = SentryEvent().apply {
        val kind = when {
            page.holder != "self" -> "web view elsewhere"
            !facts.answered -> "no answer"
            facts.nothingInside -> "nothing inside"
            else -> "not painted"
        }
        level = SentryLevel.WARNING
        message = io.sentry.protocol.Message().apply { message = MESSAGE }
        fingerprints = listOf("page-stays-empty", kind)
        setTag("empty.kind", kind)
        setTag("empty.shown_by", page.shownBy)
        setTag("screen.path", page.path)
        setTag("screen.tab", page.tab)
        setTag("screen.webview", page.holder)
        contexts.put(
            "empty_page",
            mapOf(
                "path" to page.path,
                "text" to facts.text,
                "height" to facts.height,
                "ready_state" to facts.readyState,
                "visibility" to facts.visibility,
                "web_view" to "${page.webView.width}x${page.webView.height} shown ${page.webView.isShown} alpha ${page.webView.alpha}",
                "page_stage" to ShellTrail.lastPageStage(page.tab),
                "loaded_again" to loadedAgain,
            )
        )
    }

    /** [front]: the page in front, or null when there is none to judge (an error screen, a load running, a sheet) */
    class Watch(private val activity: Activity, private val front: (shownBy: String) -> Page?) {
        private val handler = Handler(Looper.getMainLooper())
        private var reportedAt: Long? = null

        /** Screens loaded again for being empty, by address: once an hour each, never in a loop */
        private val loadedAgainAt = mutableMapOf<String, Long>()

        /** A page is shown: looks from now on, whatever looks still ran are over */
        fun shown(by: String) {
            stop()
            if (!(Sentry.isEnabled() || BuildConfig.DEBUG)) return
            handler.postDelayed({ look(by, 0, null) }, looksAtMs[0])
        }

        fun stop() = handler.removeCallbacksAndMessages(null)

        // Diagnostics must never take the app down: failures are logged and dropped
        private fun look(by: String, index: Int, before: Any?) {
            try {
                val page = front(by) ?: return
                if (before != null && page.screen !== before) return
                pixels(page.webView) { pixels ->
                    if (pixels == null || !isEmpty(pixels)) return@pixels
                    val next = looksAtMs.getOrNull(index + 1)
                    if (next == null) return@pixels ask(page)
                    handler.postDelayed({ look(by, index + 1, page.screen) }, next - looksAtMs[index])
                }
            } catch (e: Exception) {
                Log.w(TAG, "look failed", e)
            }
        }

        private fun pixels(view: View, then: (IntArray?) -> Unit) {
            val at = IntArray(2)
            view.getLocationInWindow(at)
            val area = Rect(at[0], at[1], at[0] + view.width, at[1] + view.height)
            if (!area.intersect(0, 0, activity.window.decorView.width, activity.window.decorView.height)) return then(null)
            val bitmap = Bitmap.createBitmap(WIDTH, HEIGHT, Bitmap.Config.ARGB_8888)
            PixelCopy.request(activity.window, area, bitmap, { result ->
                val pixels = IntArray(WIDTH * HEIGHT)
                if (result == PixelCopy.SUCCESS) bitmap.getPixels(pixels, 0, WIDTH, 0, 0, WIDTH, HEIGHT)
                bitmap.recycle()
                then(pixels.takeIf { result == PixelCopy.SUCCESS })
            }, handler)
        }

        private fun ask(page: Page) {
            var told = false
            fun tell(facts: Facts) {
                if (told) return
                told = true
                report(page, facts)
            }
            handler.postDelayed({ tell(Facts(false)) }, ANSWER_MS)
            page.webView.evaluateJavascript(FACTS_SCRIPT) { tell(parse(it)) }
        }

        private fun report(page: Page, facts: Facts) {
            if (front(page.shownBy)?.screen !== page.screen) return
            val now = SystemClock.elapsedRealtime()
            val address = "${page.tab} ${page.path}"
            val loadAgain = facts.nothingInside && loadedAgainAt[address]?.let { now - it < AGAIN_MS } != true
            val event = event(page, facts, loadAgain)
            Log.w(TAG, "$MESSAGE: ${event.getTag("empty.kind")}, ${page.path}, shown by ${page.shownBy}, $facts")
            // Several tabs may be empty at once: one report tells, every one of them is loaded again
            if (Sentry.isEnabled() && reportedAt?.let { now - it < AGAIN_MS } != true) {
                reportedAt = now
                Sentry.captureEvent(event)
            }
            if (loadAgain) {
                loadedAgainAt[address] = now
                page.loadAgain()
            }
        }
    }

    private const val TAG = "EmptyPage"
}
