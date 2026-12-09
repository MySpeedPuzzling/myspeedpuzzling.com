package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "search" (docs/features/site-search.md, contract in docs/features/mobile-apps/native-chrome.md;
 * web: native_search_controller.js): the web part of the native search screen (MspSearchFragment). The page sends
 * `connect` once with its texts and whether the scanner is locked for this player; the screen answers by replying to
 * it - the field's text on every change, Search on the keyboard, the scan button. `fill` brings a text the page chose
 * (a recent search, a scanned code) into the field. What the scan button opens (the camera or the members-only modal)
 * is the page's decision, never the shell's.
 */
class SearchComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        val screen = delegate.destination.fragment as? MspSearchFragment ?: return

        when (message.event) {
            EVENT_CONNECT -> screen.connected(this, SearchBridge.connectData(message.jsonData))
            EVENT_FILL -> SearchBridge.fillQuery(message.jsonData)?.let { screen.fill(it) }
        }
    }

    /** The field changed / Search / scan - a reply to the page's `connect` */
    fun send(reply: String) {
        replyTo(EVENT_CONNECT, reply)
    }

    companion object {
        const val NAME = "search"
        const val EVENT_CONNECT = "connect"
        const val EVENT_FILL = "fill"
    }
}

/** The search screen's decisions, apart from the views (SearchBridgeTest) */
object SearchBridge {
    /** SiteSearch::MAX_LENGTH - the page cuts longer text, so does the field */
    const val MAX_LENGTH = 100

    data class ConnectData(
        val placeholder: String?,
        val scanTitle: String?,
        val scanLocked: Boolean,
        val query: String,
    )

    sealed interface OnConnect {
        data class ShowInField(val text: String) : OnConnect
        data class SendToPage(val text: String) : OnConnect
    }

    fun connectData(jsonData: String): ConnectData = try {
        val json = JSONObject(jsonData)
        ConnectData(
            placeholder = json.optString("placeholder").takeIf { it.isNotBlank() },
            scanTitle = json.optString("scanTitle").takeIf { it.isNotBlank() },
            scanLocked = json.optBoolean("scanLocked", false),
            query = json.optString("query"),
        )
    } catch (e: JSONException) {
        ConnectData(null, null, scanLocked = false, query = "")
    }

    fun fillQuery(jsonData: String): String? = try {
        JSONObject(jsonData).takeIf { it.has("query") }?.optString("query")
    } catch (e: JSONException) {
        null
    }

    fun query(text: String): String = JSONObject().put("action", "query").put("query", normalized(text)).toString()

    fun submit(text: String): String = JSONObject().put("action", "submit").put("query", normalized(text)).toString()

    fun scan(): String = JSONObject().put("action", "scan").toString()

    /**
     * What happens when the page connects: the page started with a text (`?q=`) and the field is still empty - the
     * field takes it; the person typed before the page was there - the page gets the field's text. Null = nothing.
     */
    fun onConnect(fieldText: String, pageQuery: String?): OnConnect? {
        val field = normalized(fieldText)
        val page = normalized(pageQuery.orEmpty())

        return when {
            field == page -> null
            field.isEmpty() -> OnConnect.ShowInField(page)
            else -> OnConnect.SendToPage(field)
        }
    }

    /** The text a `fill` puts into the field - null when the field already says it (no echo, the caret stays) */
    fun fillText(current: String, incoming: String): String? {
        val text = normalized(incoming)

        return if (text == normalized(current)) null else text
    }

    fun normalized(text: String): String = text.trim().split(Regex("\\s+")).filter { it.isNotEmpty() }.joinToString(" ").take(MAX_LENGTH)
}
