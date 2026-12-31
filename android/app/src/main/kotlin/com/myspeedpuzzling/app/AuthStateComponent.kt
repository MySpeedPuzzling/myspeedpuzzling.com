package com.myspeedpuzzling.app

import com.myspeedpuzzling.app.live.LiveCardTaps
import com.myspeedpuzzling.app.live.LiveCards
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
 *
 * A page the app loaded in a hidden tab by itself (TabPreload, a tab starting over) does not speak: it may have been
 * requested before a sign-in or sign-out finished - a cold start by a sign-in link signs in while the hidden tabs load
 * as a guest - and its late report would flip the state back, start the tabs over again and reset the Profile tab's
 * picture. Its own start-over brings the right page. Any other page still speaks after the player switched tabs before
 * it connected (signed out from the ☰ sheet, then a quick tap on another tab) - see [AuthStateTracker.counts] and
 * MainActivity.reportCounts.
 */
class AuthStateComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "connect") return

        val (signedIn, account) = try {
            val json = JSONObject(message.jsonData)
            // `account`: the player's id (empty for a guest; a page from before it existed sends none)
            json.getBoolean("signedIn") to (if (json.isNull("account")) null else json.optString("account").ifEmpty { null })
        } catch (e: JSONException) {
            return
        }

        val activity = delegate.destination.fragment.activity as? MainActivity
        // Not a page the app loaded in a hidden tab by itself (above); a detached screen has no say either
        if (activity == null || !activity.reportCounts(delegate.destination.navigator)) return

        // The Profile tab's icon (shells with the top bar) - never a reason to start the tabs over
        try {
            val json = JSONObject(message.jsonData)
            val initials = if (json.isNull("initials")) null else json.optString("initials").ifEmpty { null }
            val avatar = if (json.isNull("avatar")) null else json.optString("avatar").ifEmpty { null }
            // A server without the top bar sends no picture data: leave the icon alone
            if (!signedIn || initials != null) activity?.showProfileAvatar(signedIn, avatar, initials)
        } catch (e: JSONException) {
            // keep the icon
        }

        // Every report, not only a change: the account may have changed while the app was closed (LiveCards.account)
        LiveCards.of(activity).account(signedIn, account)

        val change = AuthStateTracker.recordChange(signedIn, account)
        if (change != AuthStateTracker.Change.NONE) {
            // Another bar now (Sign in vs Messages and Bell): no screen starts with the old one
            NavBarPrefill.forget()
            LiveCardTaps.shared.forgetContinue()
            // The WebView writes its cookies to disk on its own schedule: an app closed right after signing in came
            // back signed out (seen on the emulator) - store the new session now
            // flush() writes to disk: off the main thread
            Thread { android.webkit.CookieManager.getInstance().flush() }.start()
            // Every tab but this page's own starts over - also the one in front when the player switched tabs before
            // this page reported (TabStartOver.plan)
            activity.startOtherTabsOver(reporter = delegate.destination.navigator.configuration.name, signedOut = !signedIn)
            // Another account by the e-mailed link: the pages under this one were the previous account's - Back must not
            // reach them (MainActivity.dropPreviousAccountPages)
            if (change == AuthStateTracker.Change.SWITCHED_ACCOUNT) {
                activity.dropPreviousAccountPages(delegate.destination.navigator, delegate.destination.location)
            }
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
    fun record(signedIn: Boolean, account: String? = null): Boolean = recordChange(signedIn, account) != Change.NONE

    /** What a report changed: nothing, signed in or out, or another account signed in over the last one */
    enum class Change { NONE, SIGNED_IN_OR_OUT, SWITCHED_ACCOUNT }

    /** [record], telling a sign-in or sign-out apart from a switch of account (signed in before and after) */
    @Synchronized
    fun recordChange(signedIn: Boolean, account: String? = null): Change {
        val previous = lastKnown
        val previousAccount = lastAccount
        lastKnown = signedIn
        if (account != null || !signedIn) lastAccount = account

        return when {
            previous == null -> Change.NONE
            previous != signedIn -> Change.SIGNED_IN_OR_OUT
            signedIn && account != null && previousAccount != null && account != previousAccount -> Change.SWITCHED_ACCOUNT
            else -> Change.NONE
        }
    }

    /**
     * Whether a page's report counts (auth state, the cross-tab top bar, badges): the page's tab is in front, or its tab
     * is not one the app loaded hidden by itself. A page of a tab the app loaded hidden (TabPreload, a tab starting
     * over - until a visit starts there in front) changes nothing, not even the Profile tab's icon. Every other page
     * counts wherever it connects: a sign-out from the ☰ sheet or a sign-in sheet followed by a quick tap on another
     * tab, the page after it routed into a tab now hidden, a tab restored after a recreation.
     *
     * @param appLoadedHidden the app started the tab's current load while the tab was hidden
     */
    fun counts(inFront: Boolean, appLoadedHidden: Boolean): Boolean = inFront || !appLoadedHidden

    @Synchronized
    internal fun forget() {
        lastKnown = null
        lastAccount = null
    }
}
