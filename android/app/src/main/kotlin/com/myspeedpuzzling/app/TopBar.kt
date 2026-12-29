package com.myspeedpuzzling.app

import android.content.Context
import android.graphics.drawable.Drawable
import androidx.core.content.ContextCompat
import androidx.core.view.get
import androidx.core.view.size
import com.google.android.material.bottomnavigation.BottomNavigationView
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination

/**
 * The top bar of Jan's decision (2026-12-02, docs/features/mobile-apps/native-chrome.md "Top bar"): no title text, on
 * the tab roots the logo left (to Home) and Search, Messages, Notifications / Sign in and the menu ☰ right; the
 * player's picture is the Profile tab's icon. The server sends that bar only to shells advertising this name. Handles
 * no message - NavButtonComponent draws the bar, AuthStateComponent brings the picture.
 */
class TopBarCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "top-bar"
    }
}

/**
 * The navigation drawer of Jan's decision (2026-12-11, native-chrome.md "Navigation drawer"): the server sends the menu
 * ☰ as a leading button (LeadingBar) and opens the menu as a side sheet from the start edge (MspWebSideSheetFragment,
 * path configuration `hotwire://fragment/web/modal/drawer`) only to shells advertising this name - older builds keep the
 * ☰ on the right and the bottom sheet. Handles no message.
 */
class NavDrawerCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "nav-drawer"
    }
}

/**
 * The Profile tab's icon: the signed-in player's picture (round, cached by Avatars), the initial on the brand colour
 * until it loads or without a picture, ringed when the tab is selected (TabBarStyle.profileIcon); the person glyph
 * (ic_tab_profile) for a guest. The bar tints no icon (TabBarStyle), so the picture keeps its colours.
 */
object ProfileTabAvatar {
    private var shown: String? = null
    private var again: (() -> Unit)? = null

    fun apply(context: Context, bottomNav: BottomNavigationView, profileIndex: Int, signedIn: Boolean, avatarUrl: String?, initials: String?) {
        val key = if (signedIn) "${avatarUrl.orEmpty()}|${initials.orEmpty()}" else "guest"
        if (key == shown) return
        shown = key
        again = { apply(context, bottomNav, profileIndex, signedIn, avatarUrl, initials) }

        if (profileIndex !in 0 until bottomNav.menu.size) return
        val item = bottomNav.menu[profileIndex]

        if (!signedIn) {
            item.icon = ContextCompat.getDrawable(context, R.drawable.ic_tab_profile)
            return
        }

        fun show(drawable: Drawable) {
            if (shown != key) return
            item.icon = TabBarStyle.profileIcon(context, drawable)
        }

        show(Avatars.initials(context, initials ?: "?"))

        val url = avatarUrl ?: return
        if (!NavButtons.isOwnImageHost(url, BuildConfig.BASE_URL)) return
        Avatars.load(context, url) { drawable -> drawable?.let { show(it) } }
    }

    /** The ring in the colours of now, or a guest's icon (TabBarStyle.repaint has just put the tab's own icon back) */
    fun repaint() {
        shown ?: return
        shown = null
        again?.invoke()
    }

    fun forget() {
        shown = null
        again = null
    }
}
