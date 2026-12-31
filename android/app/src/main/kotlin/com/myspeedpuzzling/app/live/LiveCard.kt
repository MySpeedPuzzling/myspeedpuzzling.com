package com.myspeedpuzzling.app.live

import org.json.JSONException
import org.json.JSONObject

/**
 * The lock screen card as the page or the server sends it (docs/features/mobile-apps/lock-screen.md "The contract"). The
 * words come ready made; the app only draws. Unknown fields are ignored, a missing optional one is null - but a card
 * without an id, a known kind, a rev or a title is none, and one of another format version is left to a newer app.
 */
data class LiveCard(
    val id: String,
    val kind: LiveCardKind,
    val rev: Long,
    val title: String,
    val left: LiveCardSide?,
    val right: LiveCardSide?,
    val progress: LiveCardProgress?,
    val button: String?,
    val action: LiveCardAction,
    val path: String?,
    val line: LiveCardLine?,
    val goneAtMs: Long?,
    /** As it came: this is what the app keeps, so an update of the app reads fields this one did not know */
    val json: String
) {
    /**
     * Gets the chip in Android 16's status bar and cannot be swiped away before Android 14: a stopwatch, also a stopped one, and a
     * round with a clock on either side (before the start it stands on the right). A round that is over is an ordinary notification
     */
    val goesOn: Boolean get() = kind == LiveCardKind.STOPWATCH || left?.clock != null || right?.clock != null

    companion object {
        private const val VERSION = 1

        fun parse(json: String?): LiveCard? = try {
            json?.let { of(JSONObject(it)) }
        } catch (e: JSONException) {
            null
        }

        fun of(json: JSONObject): LiveCard? {
            if ((json.number("v") ?: VERSION.toLong()) != VERSION.toLong()) return null
            val line = json.optJSONObject("line")?.let { line -> line.words("title")?.let { LiveCardLine(it, line.words("text")) } }

            return LiveCard(
                id = json.words("id") ?: return null,
                kind = LiveCardKind.of(json.words("kind")) ?: return null,
                rev = json.number("rev") ?: return null,
                title = json.words("title") ?: line?.title ?: return null,
                left = side(json.optJSONObject("left")),
                right = side(json.optJSONObject("right")),
                progress = json.optJSONObject("progress")?.let { progress ->
                    val from = progress.number("fromMs")
                    val to = progress.number("toMs")
                    if (from != null && to != null && to > from) LiveCardProgress(from, to) else null
                },
                button = json.words("button"),
                action = if (json.words("action") == LiveCardAction.CONTINUE.wire) LiveCardAction.CONTINUE else LiveCardAction.OPEN,
                path = json.words("path"),
                line = line,
                goneAtMs = json.number("goneAtMs"),
                json = json.toString()
            )
        }

        private fun side(json: JSONObject?): LiveCardSide? {
            json ?: return null
            val clock = json.optJSONObject("clock")?.let { clock ->
                val at = clock.number("atMs") ?: return@let null
                when (clock.words("mode")) {
                    "up" -> LiveCardClock(down = false, atMs = at)
                    "down" -> LiveCardClock(down = true, atMs = at)
                    else -> null
                }
            }
            return LiveCardSide(label = json.words("label"), text = json.words("text"), clock = clock)
        }

        /** A text with something in it; JSON's null is no text (Android's optString answers "null" for it) */
        private fun JSONObject.words(name: String): String? = (opt(name) as? String)?.takeIf { it.isNotBlank() }

        private fun JSONObject.number(name: String): Long? = (opt(name) as? Number)?.toLong()
    }
}

/**
 * One card of each kind at a time, each in a channel of its own, so the person can switch one off in the phone's settings.
 * [tab] = where its page opens when the path configuration names no tab. The wire and channel names never change.
 */
enum class LiveCardKind(val wire: String, val channel: String, val notificationId: Int, val tab: String) {
    STOPWATCH("stopwatch", "live-stopwatch", 7101, "add"),
    ROUND("round", "live-round", 7102, "home");

    companion object {
        fun of(wire: String?): LiveCardKind? = entries.firstOrNull { it.wire == wire }
    }
}

enum class LiveCardAction(val wire: String) { OPEN("open"), CONTINUE("continue") }

/** Counts up from [atMs], or [down] to it; milliseconds since 1970 */
data class LiveCardClock(val down: Boolean, val atMs: Long)

data class LiveCardSide(val label: String?, val text: String?, val clock: LiveCardClock?)

data class LiveCardProgress(val fromMs: Long, val toMs: Long)

/** The two lines of Android's notification */
data class LiveCardLine(val title: String, val text: String?)
