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
 * tabs would keep the old account's pages: when the state differs from the last one heard - signed in or out, or another
 * account (the e-mailed sign-in link of another address signs in without a sign-out) - MainActivity starts every other
 * tab over from its start URL. The first report after launch is only the baseline.
 */
class AuthStateComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        if (message.event != "connect") return

        val (signedIn, account) = try {
            val json = JSONObject(message.jsonData)
            // `account`: the player's id (empty for a guest; a page from before it existed sends none)
            json.getBoolean("signedIn") to (if (json.isNull("account")) null else json.optString("account").ifEmpty { null })
        } catch (e: JSONException) {
            return
        }

        // The Profile tab's icon (shells with the top bar) - never a reason to start the tabs over
        val activity = delegate.destination.fragment.activity as? MainActivity
        try {
            val json = JSONObject(message.jsonData)
            val initials = if (json.isNull("initials")) null else json.optString("initials").ifEmpty { null }
            val avatar = if (json.isNull("avatar")) null else json.optString("avatar").ifEmpty { null }
            // A server without the top bar sends no picture data: leave the icon alone
            if (!signedIn || initials != null) activity?.showProfileAvatar(signedIn, avatar, initials)
        } catch (e: JSONException) {
            // keep the icon
        }

        if (AuthStateTracker.record(signedIn, account)) {
            // Another bar now (Sign in vs Messages and Bell): no screen starts with the old one
            NavBarPrefill.forget()
            // The WebView writes its cookies to disk on its own schedule: an app closed right after signing in came
            // back signed out (seen on the emulator) - store the new session now
            // flush() writes to disk: off the main thread
            Thread { android.webkit.CookieManager.getInstance().flush() }.start()
            (delegate.destination.fragment.activity as? MainActivity)?.startOtherTabsOver(signedOut = !signedIn)
        }
    }
}

/** The last state heard, for the whole process (one activity, all tabs). */
object AuthStateTracker {
    private var lastKnown: Boolean? = null
    private var lastAccount: String? = null

    /**
     * Remembers the state; true when it changed (never for the first report). Another account counts only when both
     * reports name one - a page rendered before the server sent `account` names none.
     */
    @Synchronized
    fun record(signedIn: Boolean, account: String? = null): Boolean {
        val previous = lastKnown
        val previousAccount = lastAccount
        lastKnown = signedIn
        if (account != null || !signedIn) lastAccount = account

        if (previous == null) return false
        if (previous != signedIn) return true
        return signedIn && account != null && previousAccount != null && account != previousAccount
    }

    @Synchronized
    internal fun forget() {
        lastKnown = null
        lastAccount = null
    }
}
