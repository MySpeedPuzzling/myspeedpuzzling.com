package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "app-language" (docs/features/mobile-apps/native-chrome.md "Choosing the language", web:
 * native_app_language_controller.js): pages tell the shell the language chosen in the menu. A page the app loaded in a
 * hidden tab by itself does not speak, as for auth-state: it may come from before the choice.
 */
class AppLanguageComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "connect") return

        val language = try {
            val json = JSONObject(message.jsonData)
            if (json.isNull("language")) null else json.optString("language").ifEmpty { null }
        } catch (e: JSONException) {
            return
        }

        val activity = delegate.destination.fragment.activity as? MainActivity ?: return
        // The menu's page is no tab, but the language is chosen there
        val navigator = delegate.destination.navigator
        if (navigator.configuration.name == SideMenu.NAME || activity.reportCounts(navigator)) AppLanguage.accept(language)
    }

    companion object {
        const val NAME = "app-language"
    }
}
