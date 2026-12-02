package com.myspeedpuzzling.app

import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "auth-state" (docs/features/mobile-apps/native-chrome.md, web: native_auth_state_controller.js):
 * signed in or not, as the page in front was rendered. Every tab has its own WebView, so after signing out the other
 * tabs would keep the old account's pages: when the state differs from the last one heard, MainActivity starts every
 * other tab over from its start URL. The first report after launch is only the baseline.
 */
class AuthStateComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        if (message.event != "connect") return

        val signedIn = try {
            JSONObject(message.jsonData).getBoolean("signedIn")
        } catch (e: JSONException) {
            return
        }

        if (AuthStateTracker.record(signedIn)) {
            (delegate.destination.fragment.activity as? MainActivity)?.startOtherTabsOver()
        }
    }
}

/** The last state heard, for the whole process (one activity, all tabs). */
object AuthStateTracker {
    private var lastKnown: Boolean? = null

    /** Remembers the state; true when it changed (never for the first report). */
    @Synchronized
    fun record(signedIn: Boolean): Boolean {
        val previous = lastKnown
        lastKnown = signedIn
        return previous != null && previous != signedIn
    }

    @Synchronized
    internal fun forget() {
        lastKnown = null
    }
}
