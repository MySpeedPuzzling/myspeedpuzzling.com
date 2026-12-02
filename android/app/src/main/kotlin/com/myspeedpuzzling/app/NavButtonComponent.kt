package com.myspeedpuzzling.app

import android.view.Menu
import android.view.MenuItem
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "button" (docs/features/mobile-apps/native-chrome.md, web: native_nav_buttons_controller.js): the
 * page's native bar buttons. `connect` brings the list (id, title, side, icon name); a tap replies with the button's
 * id and the page clicks its own element. Every page sends a list, an empty one too, so a screen never keeps an older
 * page's buttons; only the items added here are removed. Android puts all actions on the right of the toolbar (the
 * left is Back), the left ones first.
 */
class NavButtonComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private val addedIds = mutableListOf<Int>()

    override fun onReceive(message: Message) {
        if (message.event != "connect") return

        val buttons = try {
            val list = JSONObject(message.jsonData).getJSONArray("buttons")
            (0 until list.length()).map { index ->
                val button = list.getJSONObject(index)
                NavButtons.Button(
                    id = button.getString("id"),
                    title = button.getString("title"),
                    side = button.optString("side", "right"),
                    androidImage = button.optString("androidImage").ifEmpty { null }
                )
            }
        } catch (e: JSONException) {
            return
        }

        show(buttons)
    }

    private fun show(buttons: List<NavButtons.Button>) {
        val toolbar = delegate.destination.toolbarForNavigation() ?: return

        addedIds.forEach { toolbar.menu.removeItem(it) }
        addedIds.clear()

        NavButtons.ordered(buttons).forEachIndexed { index, button ->
            val itemId = MENU_ID_BASE + index
            toolbar.menu.add(Menu.NONE, itemId, index, button.title).apply {
                // The icons carry their colours (the site's text grey, a brand-red dot for unread)
                NavButtons.iconFor(button.androidImage)?.let { setIcon(it) }
                contentDescription = button.title
                setShowAsAction(MenuItem.SHOW_AS_ACTION_IF_ROOM)
                setOnMenuItemClickListener {
                    replyTo("connect", JSONObject().put("id", button.id).toString())
                    true
                }
            }
            addedIds.add(itemId)
        }
    }

    private companion object {
        const val MENU_ID_BASE = 0x4d5000
    }
}

/** Pure helpers of NavButtonComponent (JVM-tested). */
object NavButtons {
    data class Button(val id: String, val title: String, val side: String, val androidImage: String?)

    /** The bundled icons a page may name; anything else shows the title. */
    private val icons = mapOf(
        "search" to R.drawable.ic_nav_search,
        "notifications" to R.drawable.ic_nav_notifications,
        "notifications_unread" to R.drawable.ic_nav_notifications_unread,
        "scan" to R.drawable.ic_nav_scan,
        "messages" to R.drawable.ic_nav_messages,
        "messages_unread" to R.drawable.ic_nav_messages_unread,
        "share" to R.drawable.ic_nav_share,
        "more" to R.drawable.ic_nav_more,
    )

    fun iconFor(name: String?): Int? = name?.let { icons[it] }

    /** Left ones first, then the right ones; the toolbar lays them out from the left of its action area. */
    fun ordered(buttons: List<Button>): List<Button> =
        buttons.filter { it.side == "left" } + buttons.filter { it.side != "left" }
}
