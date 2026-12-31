package com.myspeedpuzzling.app.live

import org.json.JSONException
import org.json.JSONObject

/**
 * A card in an FCM data message, under the one key [KEY]: `{"event": "start" | "update", "card": {…}}` or
 * `{"event": "end", "id": "…", "rev": n}`, or an end with the whole card as Apple's has it. The events are Apple's; a start and
 * an update mean the same here, since the first may never arrive. The message must carry no `notification`: the system would show that one itself and
 * not wake the app.
 */
sealed interface LiveCardPush {
    data class Show(val card: LiveCard) : LiveCardPush
    data class End(val id: String, val rev: Long?) : LiveCardPush

    companion object {
        const val KEY = "live_card"

        fun parse(data: String): LiveCardPush? = try {
            val json = JSONObject(data)
            when (json.opt("event")) {
                "start", "update" -> json.optJSONObject("card")?.let(LiveCard::of)?.let(::Show)
                "end" -> (if (json.opt("id") is String) json else json.optJSONObject("card"))?.let { end ->
                    (end.opt("id") as? String)?.let { End(it, (end.opt("rev") as? Number)?.toLong()) }
                }
                else -> null
            }
        } catch (e: JSONException) {
            null
        }
    }
}
