package com.myspeedpuzzling.app

import android.os.SystemClock
import android.util.Log
import android.view.MotionEvent
import android.view.View
import android.webkit.WebView
import io.sentry.Sentry
import io.sentry.SentryEvent
import io.sentry.SentryLevel
import org.json.JSONObject
import org.json.JSONTokener

/**
 * "Page does not scroll" (docs/features/mobile-apps/crash-reporting.md): the player drags a page that is taller than
 * the screen up and down, nothing moves, the page's buttons still work. Two Samsung testers saw it on builds 1304-1370
 * and Sentry had nothing: no crash, no error, the shell busy with nothing. The cause found on the emulator was a photo
 * viewer's scroll lock (`html.lg-on`, overflow hidden) left on the tab's document by a page left with the viewer open
 * (assets/viewer_lock.js) - this signal tells the next lock the page makes, of any kind, with what the page and the shell
 * looked like. Never while Hotwire's Back screenshot or the loading view covers the WebView (the shared WebView may
 * still hold the previous document then).
 *
 * MainActivity hands every touch of the window to the screen in front (MspWebFragment): a vertical drag of
 * [MIN_DRAG_DP] up over its WebView (the page should go down) is dead when the page stood where it stood at the start
 * of the drag before - the WebView's own scrollY cannot say it at the end of a drag: on the locked page of the
 * emulator it read 142-576 px at the finger's lift and 0 again at the next touch, the page itself never moving. A drag
 * down is never dead (the pull-to-refresh at the top) but shows a page that moves; the first drag of a page has nothing
 * to compare with and is never dead either. The first dead drag puts a small
 * touch counter into the page; at [DEAD_DRAGS] dead drags within [WINDOW_MS] the page is asked once what it looks
 * like. Only a page with room to scroll
 * that is not at its end, nothing open over it (a modal, a viewer, the search), and that saw the finger (or nothing at
 * all) but no scroll of any element - an inner scroller that moved is not the page being stuck - is reported: one
 * warning event per screen, at most one per app run (a lock on the tab's document would otherwise send one per page).
 * A sheet or the drawer is its own window: its touches never come here.
 */
object DeadScroll {
    const val MESSAGE = "Page does not scroll"
    const val MIN_DRAG_DP = 48f
    const val DEAD_DRAGS = 3
    const val WINDOW_MS = 30_000L

    // A page is "taller than the screen" and "not at its end" by more than this many CSS pixels
    const val ROOM_PX = 100

    // A page asked this many times without a report (an inner scroller moved, a drag on a widget that keeps it) is left
    // alone until its next page. A check that found a page with no room left or something open over it does not count:
    // the end of a long page and a modal are what every player meets many times on a tab's first screen, which lives
    // the whole app run - three of them made that screen silent for good (round two, 2026-12-12)
    const val MAX_CHECKS = 3

    /**
     * NONE: no vertical drag (a tap, a sideways swipe). Every other kind is a vertical drag and the next one's "before".
     * FIRST: nothing to compare with yet (the first drag of a page - never suspicious, so no page gets the probe just
     * for being touched). DOWN: a drag down on a page that stood still (the pull-to-refresh at the top: nothing to tell).
     */
    enum class Drag { NONE, FIRST, DOWN, LIVE, DEAD }

    /**
     * One finished gesture: [dy]/[dx] how far the finger went (down = positive); the WebView's scrollY at the start of
     * the previous vertical drag ([lastDragStart], null for none yet) and of this one ([dragStart])
     */
    fun classify(dx: Float, dy: Float, minPx: Float, lastDragStart: Int?, dragStart: Int): Drag = when {
        kotlin.math.abs(dy) < minPx -> Drag.NONE
        kotlin.math.abs(dy) < 2 * kotlin.math.abs(dx) -> Drag.NONE
        lastDragStart == null -> Drag.FIRST
        // The page moved since the last drag: it scrolls
        lastDragStart != dragStart -> Drag.LIVE
        dy > 0 -> Drag.DOWN
        else -> Drag.DEAD
    }

    enum class Step { NOTHING, PROBE, CHECK }

    /** One screen's dead drags. Clock injected (DeadScrollTest) */
    class Watch(private val deadDrags: Int = DEAD_DRAGS, private val windowMs: Long = WINDOW_MS) {
        private val dead = ArrayDeque<Long>()
        var probed = false
            private set
        var checks = 0
            private set
        var settled = false
            private set
        private var checking = false

        fun drag(kind: Drag, now: Long): Step {
            if (settled || checking || (kind != Drag.LIVE && kind != Drag.DEAD)) return Step.NOTHING
            if (kind == Drag.LIVE) {
                // The page scrolls: whatever was dead before was its end or a moment
                dead.clear()
                return Step.NOTHING
            }
            while (dead.isNotEmpty() && now - dead.first() > windowMs) dead.removeFirst()
            dead.addLast(now)
            if (!probed) {
                probed = true
                return Step.PROBE
            }
            if (dead.size < deadDrags) return Step.NOTHING
            dead.clear()
            checks++
            checking = true
            return Step.CHECK
        }

        /**
         * The page answered: [report] true settles the screen, false waits for new dead drags (up to [MAX_CHECKS] that
         * [counts] - a page at its end or with an overlay open is no page the detector cannot judge)
         */
        fun checked(report: Boolean, counts: Boolean = true) {
            checking = false
            // The next check counts the finger afresh (the page may have scrolled before it locked)
            probed = false
            if (!counts) checks--
            if (report || checks >= MAX_CHECKS) settled = true
        }

        /**
         * A new page in this screen (a visit, a restored copy): its drags start afresh and it may be asked again - a
         * lock the previous page could not be judged on is still told on the next one
         */
        fun newPage() {
            dead.clear()
            checking = false
            probed = false
            checks = 0
            settled = false
        }
    }

    /** What the page said at the check (FACTS_SCRIPT) */
    data class PageFacts(
        val htmlClass: String,
        val bodyClass: String,
        val htmlStyle: String,
        val bodyStyle: String,
        val htmlComputed: String,
        val bodyComputed: String,
        val scrollHeight: Int,
        val innerHeight: Int,
        val scrollY: Int,
        val overlays: String,
        val probe: Probe?,
    ) {
        val roomToScroll: Boolean get() = scrollHeight > innerHeight + ROOM_PX && scrollY + innerHeight < scrollHeight - ROOM_PX
    }

    /** The touch counter of PROBE_SCRIPT since the first dead drag */
    data class Probe(
        val start: Int,
        val move: Int,
        val prevented: Int,
        val cancel: Int,
        val end: Int,
        val scroll: Int,
        /** Touches that started on a fixed layer, a canvas or under touch-action without vertical panning */
        val held: Int = 0,
    ) {
        override fun toString() = "start $start, move $move, prevented $prevented, cancel $cancel, end $end, scroll $scroll, held $held"
    }

    /** evaluateJavascript's answer: a JSON string holding the facts' JSON. Null when the page said nothing usable */
    fun parse(answer: String?): PageFacts? = try {
        val text = answer?.let { JSONTokener(it).nextValue() as? String }
        text?.let { JSONObject(it) }?.let { json ->
            PageFacts(
                htmlClass = json.optString("html_class"),
                bodyClass = json.optString("body_class"),
                htmlStyle = json.optString("html_style"),
                bodyStyle = json.optString("body_style"),
                htmlComputed = json.optString("html_computed"),
                bodyComputed = json.optString("body_computed"),
                scrollHeight = json.optInt("scroll_height"),
                innerHeight = json.optInt("inner_height"),
                scrollY = json.optInt("scroll_y"),
                overlays = json.optString("overlays"),
                probe = json.optJSONObject("probe")?.let { p ->
                    Probe(p.optInt("start"), p.optInt("move"), p.optInt("prevented"), p.optInt("cancel"), p.optInt("end"), p.optInt("scroll"), p.optInt("held"))
                },
            )
        }
    } catch (e: Exception) {
        null
    }

    /**
     * Whether what the page says is a page that should have scrolled. Never while Hotwire's Back screenshot or the
     * loading view covers the WebView: the player sees another page than the one the shared WebView holds
     */
    fun worthReport(facts: PageFacts, screenshotShown: Boolean = false, progressShown: Boolean = false): Boolean =
        !screenshotShown &&
            !progressShown &&
            facts.roomToScroll &&
            facts.overlays.isEmpty() &&
            // An inner scroller (a list in a box) moved: the drags were its, not the page's. A drag that started on a
            // sheet, a chart or a drag handle is that widget's by design
            (facts.probe == null || (facts.probe.scroll == 0 && facts.probe.held == 0))

    /**
     * Whether a check without a report uses up one of the page's [MAX_CHECKS]: not when the page had no room left to
     * scroll (its end, a short page) or something open over it - states every player meets many times on a long-lived
     * screen, and no reason to stop watching it
     */
    fun countsAsCheck(facts: PageFacts?): Boolean = facts == null || (facts.roomToScroll && facts.overlays.isEmpty())

    /** Where the touches ended up, for the tag: the page never saw them, it stopped them, or it saw them and did not move */
    fun touchVerdict(probe: Probe?): String = when {
        probe == null -> "no probe"
        probe.move == 0 && probe.start == 0 -> "page saw no touch"
        probe.prevented > 0 -> "page prevented"
        probe.cancel > 0 -> "cancelled"
        else -> "page saw touches"
    }

    data class Report(
        val path: String,
        val tab: String,
        val facts: PageFacts,
        val screenshotShown: Boolean,
        val progressShown: Boolean,
        val webView: String,
        val pageStage: String,
        val appInFront: Boolean,
    )

    /** The Sentry event; grouped by its cause's shape (the root's overflow + where the touches went), not per page */
    fun event(report: Report): SentryEvent = SentryEvent().apply {
        val facts = report.facts
        val lock = "${facts.htmlComputed.substringBefore('/')}/${facts.bodyComputed.substringBefore('/')}"
        val touches = touchVerdict(facts.probe)
        level = SentryLevel.WARNING
        message = io.sentry.protocol.Message().apply { message = MESSAGE }
        fingerprints = listOf("page-does-not-scroll", lock, touches)
        setTag("scroll.path", report.path)
        setTag("scroll.tab", report.tab)
        setTag("scroll.overflow", lock)
        setTag("scroll.touches", touches)
        setTag("scroll.screenshot", report.screenshotShown.toString())
        setTag("screen.webview", report.webView)
        contexts.put(
            "dead_scroll",
            mapOf(
                "path" to report.path,
                "tab" to report.tab,
                "html_class" to facts.htmlClass,
                "body_class" to facts.bodyClass,
                "html_style" to facts.htmlStyle,
                "body_style" to facts.bodyStyle,
                "html_computed" to facts.htmlComputed,
                "body_computed" to facts.bodyComputed,
                "scroll_height" to facts.scrollHeight,
                "inner_height" to facts.innerHeight,
                "scroll_y" to facts.scrollY,
                "touches" to (facts.probe?.toString() ?: "no probe"),
                "screenshot_shown" to report.screenshotShown,
                "progress_shown" to report.progressShown,
                "webview" to report.webView,
                "page_stage" to report.pageStage,
                "app_in_front" to report.appInFront,
            )
        )
    }

    // Counts what the page sees of the finger from now on: capture listeners see every touch first, the bubble one on
    // window whether the page's own handlers prevented the move; scroll in the capture phase = an element scrolling under
    // the finger (while a touch is down or up to a second after it - the fling): a list, a strip, the page's own scroll
    // moved by a script (an anchor kept while a stream renders, a "scroll to the new posts") are not the finger's.
    // `held`: touches that started on something that keeps the drag by design - inside a fixed layer (a sheet, an
    // overlay), a canvas (charts pan and zoom) or under `touch-action` without vertical panning (drag handles, editors).
    // Passive: it never changes how the page scrolls. Installed once per document, zeroed per screen.
    const val PROBE_SCRIPT = """(function(){var p=window.__mspDeadScroll;if(p){for(var k in p)p[k]=0;return 'zeroed';}
p=window.__mspDeadScroll={start:0,move:0,prevented:0,cancel:0,end:0,scroll:0,held:0};var o={capture:true,passive:true},down=0,up=0;
function holds(e){for(;e&&e.nodeType===1&&e!==document.body;e=e.parentElement){if(e.tagName==='CANVAS')return true;
var s=getComputedStyle(e);if(s.position==='fixed')return true;var t=s.touchAction;
if(t==='none'||(t!=='auto'&&t!=='manipulation'&&t.indexOf('pan-y')<0))return true;}return false;}
addEventListener('touchstart',function(e){p.start++;down++;try{if(holds(e.target))p.held++;}catch(x){}},o);addEventListener('touchmove',function(){p.move++},o);
addEventListener('touchmove',function(e){if(e.defaultPrevented)p.prevented++},{passive:true});
function lift(){down=Math.max(0,down-1);up=Date.now();}
addEventListener('touchcancel',function(){p.cancel++;lift();},o);addEventListener('touchend',function(){p.end++;lift();},o);
document.addEventListener('scroll',function(e){if(e.target!==document&&(down>0||Date.now()-up<1000))p.scroll++},o);return 'installed';})()"""

    // The page's shape at the check: classes and inline styles of <html>/<body> (no url(), cut at 200 characters - the
    // event goes through ReportScrubber too), their computed overflow / touch-action / position, heights, what is open
    const val FACTS_SCRIPT = """(function(){var h=document.documentElement,b=document.body;
function cut(s){s=String(s||'').replace(/url\([^)]*\)/g,'url()');return s.length>200?s.slice(0,200)+'...':s;}
function cs(e){if(!e)return '';var s=getComputedStyle(e);return s.overflowY+'/'+s.touchAction+'/'+s.position;}
var open=[];if(document.querySelector('.modal.show'))open.push('modal');if(document.querySelector('.offcanvas.show,.offcanvas.showing'))open.push('offcanvas');
if(h.classList.contains('ev-sheet-open'))open.push('sheet');
if(document.querySelector('dialog[open]'))open.push('dialog');if(document.querySelector('.lg-container.lg-show'))open.push('viewer');
if(b&&b.classList.contains('global-search-shown'))open.push('search');
return JSON.stringify({html_class:cut(h.className),body_class:cut(b&&b.className),html_style:cut(h.getAttribute('style')),
body_style:cut(b&&b.getAttribute('style')),html_computed:cs(h),body_computed:cs(b),
scroll_height:Math.max(h.scrollHeight,b?b.scrollHeight:0),inner_height:innerHeight,scroll_y:Math.round(scrollY),
overlays:open.join(','),probe:window.__mspDeadScroll||null});})()"""

    @Volatile
    private var reportedThisRun = false

    /**
     * One screen's detector on the main thread: MainActivity hands it the window's touches while the screen is in
     * front ([onTouch]); [webView] is the screen's WebView while attached, [covered] whether Hotwire's screenshot or
     * the loading view is over it (drags then tell nothing about the page), [report] adds the shell's facts at the end.
     */
    class Tracker(
        private val webView: () -> WebView?,
        private val covered: () -> Boolean,
        private val report: (PageFacts) -> Report,
        private val clock: () -> Long = SystemClock::elapsedRealtime,
    ) {
        val watch = Watch()
        private var downX = 0f
        private var downY = 0f
        private var dragStart = 0
        private var lastDragStart: Int? = null
        private var tracking = false

        fun newPage() {
            watch.newPage()
            lastDragStart = null
        }

        // Diagnostics must never take the app down or change a touch: failures are logged and dropped
        fun onTouch(event: MotionEvent) {
            // Debug builds watch without Sentry too: the log line is how the detector is walked on an emulator
            if (watch.settled || reportedThisRun || !(Sentry.isEnabled() || BuildConfig.DEBUG)) return
            try {
                val view = webView() ?: return
                when (event.actionMasked) {
                    MotionEvent.ACTION_DOWN -> {
                        tracking = isOver(view, event.rawX, event.rawY)
                        downX = event.rawX
                        downY = event.rawY
                        dragStart = view.scrollY
                    }
                    MotionEvent.ACTION_POINTER_DOWN, MotionEvent.ACTION_CANCEL -> tracking = false
                    MotionEvent.ACTION_UP -> if (tracking) {
                        tracking = false
                        // A screenshot or the loading view over the WebView: the drags start afresh on the page
                        if (covered()) {
                            lastDragStart = null
                            return
                        }
                        val minPx = MIN_DRAG_DP * view.resources.displayMetrics.density
                        val kind = classify(event.rawX - downX, event.rawY - downY, minPx, lastDragStart, dragStart)
                        // Every vertical drag, either way, is the next one's "before"
                        if (kind != Drag.NONE) lastDragStart = dragStart
                        val step = watch.drag(kind, clock())
                        if (BuildConfig.DEBUG && kind != Drag.NONE) Log.d(TAG, "drag ${kind.name.lowercase()} -> ${step.name.lowercase()}")
                        when (step) {
                            Step.NOTHING -> Unit
                            Step.PROBE -> view.evaluateJavascript(PROBE_SCRIPT, null)
                            Step.CHECK -> view.evaluateJavascript(FACTS_SCRIPT) { answer -> checked(answer) }
                        }
                    }
                }
            } catch (e: Exception) {
                tracking = false
                Log.w(TAG, "dead-scroll watch failed", e)
            }
        }

        private fun checked(answer: String?) {
            try {
                val facts = parse(answer)
                val shell = facts?.let(report)
                val worth = facts != null && shell != null && !reportedThisRun &&
                    worthReport(facts, shell.screenshotShown, shell.progressShown)
                watch.checked(worth, counts = countsAsCheck(facts))
                if (!worth || shell == null) {
                    if (BuildConfig.DEBUG) Log.d(TAG, "checked, not reported: ${facts?.let { "room ${it.roomToScroll}, open '${it.overlays}', ${it.probe}, covered ${shell?.screenshotShown}/${shell?.progressShown}" } ?: "no answer"}")
                    return
                }
                reportedThisRun = true
                Log.w(TAG, "fired: ${shell.path} in ${shell.tab}, ${facts.htmlComputed} / ${facts.bodyComputed}, ${facts.probe}")
                Sentry.captureEvent(event(shell))
            } catch (e: Exception) {
                Log.w(TAG, "dead-scroll report failed", e)
            }
        }

        private fun isOver(view: View, x: Float, y: Float): Boolean {
            if (!view.isShown) return false
            val at = IntArray(2)
            view.getLocationOnScreen(at)
            return x >= at[0] && x < at[0] + view.width && y >= at[1] && y < at[1] + view.height
        }
    }

    private const val TAG = "DeadScroll"
}
