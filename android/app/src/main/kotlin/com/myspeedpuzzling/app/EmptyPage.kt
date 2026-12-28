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
 * and a page with nothing in it is loaded again, once until it was seen with something on it.
 *
 * The look: the page's area on this screen copied into 96 x 192 pixels, on the phone, never stored or sent.
 */
object EmptyPage {
    const val MESSAGE = "Page stays empty"

    /** After a page is shown; a load, a fade or a slow picture is long over by the last one */
    val looksAtMs = listOf(2_000L, 4_000L, 7_000L)

    /** PixelCopy reads about 2 x 2 points for each of these and nothing between them: at 24 x 48 a thin line of text could vanish */
    const val WIDTH = 96
    const val HEIGHT = 192
    private const val ANSWER_MS = 3_000L
    private const val AGAIN_MS = 3_600_000L

    /** The dark look's ground (`mspPage`, palette.xml; pinned by PaletteTest) */
    const val DARK_GROUND = 0xFF0F1526.toInt()

    /** One light colour from edge to edge, or the dark look's ground - black is a video or the scanner before its first picture */
    fun isEmpty(pixels: IntArray): Boolean {
        val first = pixels.firstOrNull() ?: return false
        fun channel(pixel: Int, shift: Int) = pixel shr shift and 0xFF
        val onDarkGround = listOf(16, 8, 0).all { kotlin.math.abs(channel(first, it) - channel(DARK_GROUND, it)) <= 2 }
        return listOf(16, 8, 0).all { shift ->
            val base = channel(first, shift)
            (base >= 0xE0 || onDarkGround) && pixels.all { kotlin.math.abs(channel(it, shift) - base) <= 2 }
        }
    }

    /** What the page says of itself; null fields: it did not answer */
    data class Facts(val answered: Boolean, val text: Int = -1, val elements: Int = -1, val height: Int = -1, val scrollY: Int = -1, val readyState: String = "none", val visibility: String = "none") {
        /** Nothing in the document: loading it again loses nothing */
        val nothingInside: Boolean get() = answered && text == 0 && elements == 0 && readyState == "complete"
    }

    const val FACTS_SCRIPT = """(function(){var b=document.body;return JSON.stringify({text:b?(b.innerText||'').trim().length:0,
elements:b?b.querySelectorAll('img,svg,canvas,video,iframe,input,select,textarea').length:0,height:b?b.scrollHeight:0,scroll_y:Math.round(scrollY),ready:document.readyState,visibility:document.visibilityState});})()"""

    fun parse(answer: String?): Facts = runCatching {
        val json = JSONObject(JSONTokener(answer).nextValue() as String)
        Facts(
            true, json.getInt("text"), json.getInt("elements"), json.getInt("height"), json.getInt("scroll_y"),
            json.getString("ready"), json.getString("visibility")
        )
    }.getOrDefault(Facts(false))

    /** The page in front as MainActivity knows it */
    class Page(
        val screen: Any,
        /** The address itself, kept on the phone: which page was loaded again */
        val location: String,
        val path: String,
        val tab: String,
        val webView: WebView,
        /** Where the page belongs on this screen, whoever holds the web view */
        val area: View,
        val holder: String,
        val shownBy: String,
        val loadAgain: () -> Unit
    )

    fun kind(holder: String, facts: Facts): String = when {
        holder != "self" -> "web view elsewhere"
        !facts.answered -> "no answer"
        facts.nothingInside -> "nothing inside"
        else -> "not painted"
    }

    fun event(page: Page, kind: String, facts: Facts, loadedAgain: Boolean): SentryEvent = SentryEvent().apply {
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
                "elements" to facts.elements,
                "height" to facts.height,
                "scroll_y" to facts.scrollY,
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

        /** When each kind was last reported: one tells, an hour long */
        private val reportedAt = mutableMapOf<String, Long>()

        /** Pages loaded again for being empty: once, until a look finds something on them - never in a loop */
        private val loadedAgain = mutableSetOf<String>()

        /** Answers that arrive after [stop] belong to an older page shown */
        private var generation = 0

        /** A page is shown: looks from now on, whatever looks still ran are over */
        fun shown(by: String) {
            stop()
            if (!(Sentry.isEnabled() || BuildConfig.DEBUG)) return
            val mine = generation
            handler.postDelayed({ look(mine, by, 0, null) }, looksAtMs[0])
        }

        fun stop() {
            generation++
            handler.removeCallbacksAndMessages(null)
        }

        /** Diagnostics must never take the app down: a failure is logged and dropped. Nothing runs for an older page shown */
        private fun safely(mine: Int, run: () -> Unit) {
            if (mine != generation) return
            try {
                run()
            } catch (e: Exception) {
                Log.w(TAG, "look failed", e)
            }
        }

        private fun look(mine: Int, by: String, index: Int, before: Any?): Unit = safely(mine) {
            val page = front(by) ?: return@safely
            if (before != null && page.screen !== before) return@safely
            pixels(mine, page.area) { pixels ->
                if (!isEmpty(pixels)) {
                    loadedAgain.remove(page.location)
                    return@pixels
                }
                val next = looksAtMs.getOrNull(index + 1)
                if (next == null) return@pixels ask(mine, page)
                handler.postDelayed({ look(mine, by, index + 1, page.screen) }, next - looksAtMs[index])
            }
        }

        private fun pixels(mine: Int, view: View, then: (IntArray) -> Unit) {
            val at = IntArray(2)
            view.getLocationInWindow(at)
            val area = Rect(at[0], at[1], at[0] + view.width, at[1] + view.height)
            if (!area.intersect(0, 0, activity.window.decorView.width, activity.window.decorView.height)) return
            val bitmap = Bitmap.createBitmap(WIDTH, HEIGHT, Bitmap.Config.ARGB_8888)
            PixelCopy.request(activity.window, area, bitmap, { result ->
                safely(mine) {
                    if (result != PixelCopy.SUCCESS) return@safely
                    val pixels = IntArray(WIDTH * HEIGHT)
                    bitmap.getPixels(pixels, 0, WIDTH, 0, 0, WIDTH, HEIGHT)
                    then(pixels)
                }
                bitmap.recycle()
            }, handler)
        }

        private fun ask(mine: Int, page: Page) {
            var told = false
            fun tell(facts: Facts) = safely(mine) {
                if (told) return@safely
                told = true
                report(page, facts)
            }
            handler.postDelayed({ tell(Facts(false)) }, ANSWER_MS)
            page.webView.evaluateJavascript(FACTS_SCRIPT) { tell(parse(it)) }
        }

        private fun report(page: Page, facts: Facts) {
            if (front(page.shownBy)?.screen !== page.screen) return
            val kind = kind(page.holder, facts)
            val loadAgain = kind == "nothing inside" && loadedAgain.add(page.location)
            Log.w(TAG, "$MESSAGE: $kind, ${page.path}, shown by ${page.shownBy}, $facts")
            // Several tabs may be empty at once: one report tells, every one of them is loaded again
            val now = SystemClock.elapsedRealtime()
            if (Sentry.isEnabled() && reportedAt[kind]?.let { now - it < AGAIN_MS } != true) {
                reportedAt[kind] = now
                Sentry.captureEvent(event(page, kind, facts, loadAgain))
            }
            if (loadAgain) page.loadAgain()
        }
    }

    private const val TAG = "EmptyPage"
}
