package com.myspeedpuzzling.app.live

import com.myspeedpuzzling.app.PushNotifications
import org.json.JSONObject
import java.net.URI
import java.net.URISyntaxException

/**
 * "Start" from the tile or the icon's quick action, "Continue" from the card: only the moment, for the page that does it
 * (docs/features/mobile-apps/lock-screen.md "Who may change what"). Handed out once, within [FRESH_MS], and only to the page
 * it is meant for: a `continue` to the page the card leads to, a `start` in the tab it was sent to and not before it was sent
 * there - the page that happens to be open must not take it. In memory only. Main thread only.
 */
class LiveCardTaps(private val now: () -> Long = System::currentTimeMillis) {
    data class Tap(val action: String, val id: String?, val atMs: Long, val tab: String?, val path: String?)

    private var waiting: Tap? = null
    private var sent = false

    fun start(atMs: Long, tab: String) = keep(Tap("start", null, atMs, tab, null), sent = false)

    fun `continue`(card: String, atMs: Long, path: String) = keep(Tap("continue", card, atMs, null, path), sent = true)

    private fun keep(tap: Tap, sent: Boolean) {
        waiting = tap
        this.sent = sent
    }

    /** The app now opens the page of the start */
    fun startSent() {
        if (waiting?.action == "start") sent = true
    }

    /** The tap for the page at [location] in [tab] - to be told [given] once the page has it */
    fun waitingFor(location: String?, tab: String): Tap? {
        val tap = waiting ?: return null
        if (now() - tap.atMs !in 0..FRESH_MS) {
            waiting = null
            return null
        }
        return tap.takeIf { sent && (if (it.path == null) it.tab == tab else leadsTo(it.path, location)) }
    }

    fun given(tap: Tap) {
        if (waiting === tap) waiting = null
    }

    /** Somebody else is signed in: their stopwatch is not this one. A start belongs to whoever holds the phone */
    fun forgetContinue() {
        if (waiting?.action == "continue") waiting = null
    }

    companion object {
        const val FRESH_MS = 10 * 60 * 1000L

        /** The app's one */
        val shared = LiveCardTaps()

        /** The answer to `connect` and `tap` */
        fun answer(allowed: Boolean, tap: Tap?): String = JSONObject()
            .put("allowed", allowed)
            .put("tap", tap?.let { JSONObject().put("action", it.action).put("id", it.id ?: JSONObject.NULL).put("atMs", it.atMs) } ?: JSONObject.NULL)
            .toString()

        /** Whether the page at [location] is the one [path] leads to - also in another language, by the id at its end */
        fun leadsTo(path: String, location: String?): Boolean {
            val at = try {
                location?.let { URI(it).rawPath }
            } catch (e: URISyntaxException) {
                null
            } ?: return false
            val page = PushNotifications.decodedSegments(at) ?: return false
            val target = PushNotifications.decodedSegments(path) ?: return false
            return page == target || (page.lastOrNull() == target.lastOrNull() && target.lastOrNull()?.let(ID::matches) == true)
        }

        private val ID = Regex("[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}")
    }
}
