package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.widget.CommunityWidgetWorker
import com.myspeedpuzzling.app.widget.WidgetAuthStore
import com.myspeedpuzzling.app.widget.WidgetTokenChange
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "widget" (docs/features/mobile-apps/widget.md "Personal widget", web: native_widget_controller.js):
 * every page tells the personal home-screen widget the signed-in account's token, or that nobody is signed in. Stored
 * only when it changed (WidgetAuthStore); another account or a sign-out drops the previous numbers at once and redraws
 * the widgets. The token never goes into a log or a breadcrumb (ShellTrail.bridge records the event name only).
 *
 * A page the app loaded in a hidden tab by itself does not speak (as for auth-state): it may come from before a sign-in
 * or sign-out finished.
 */
class WidgetComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "connect") return

        val (token, account) = try {
            val json = JSONObject(message.jsonData)
            val token = if (json.isNull("token")) null else json.optString("token").ifEmpty { null }
            val account = if (json.isNull("account")) null else json.optString("account").ifEmpty { null }
            token to account
        } catch (e: JSONException) {
            return
        }

        val activity = delegate.destination.fragment.activity as? MainActivity ?: return
        if (!activity.reportCounts(delegate.destination.navigator)) return

        val context = activity.applicationContext
        val store = WidgetAuthStore(context)
        when (store.accept(token, account)) {
            WidgetTokenChange.NONE -> if (token != null && store.personalJson() == null) CommunityWidgetWorker.refreshPersonal(context)
            WidgetTokenChange.REFRESHED -> if (store.personalJson() == null) CommunityWidgetWorker.refreshPersonal(context)
            WidgetTokenChange.NEW_ACCOUNT, WidgetTokenChange.SIGNED_OUT -> CommunityWidgetWorker.refreshPersonal(context, redrawFirst = true)
        }
    }

    companion object {
        const val NAME = "widget"
    }
}
