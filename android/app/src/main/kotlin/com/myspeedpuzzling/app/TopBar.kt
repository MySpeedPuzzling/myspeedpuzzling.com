package com.myspeedpuzzling.app

import android.annotation.SuppressLint
import android.content.Context
import android.content.res.ColorStateList
import android.graphics.drawable.Drawable
import android.view.View
import androidx.core.content.ContextCompat
import com.google.android.material.bottomnavigation.BottomNavigationView
import com.google.android.material.navigation.NavigationBarItemView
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
 * The Profile tab's icon: the signed-in player's picture (round, cached by Avatars), the initial on the brand colour
 * until it loads or without a picture, the default person icon for a guest. The bottom bar tints every icon - the
 * picture's own item view gets no tint.
 */
object ProfileTabAvatar {
    private var shown: String? = null

    // The bottom bar tints every icon alike and has no per-item switch: the picture's own item view (a Material class
    // marked library-internal, public in practice) is the only place to turn the tint off for one item
    @SuppressLint("RestrictedApi")
    fun apply(context: Context, bottomNav: BottomNavigationView, profileIndex: Int, signedIn: Boolean, avatarUrl: String?, initials: String?) {
        val key = if (signedIn) "${avatarUrl.orEmpty()}|${initials.orEmpty()}" else "guest"
        if (key == shown) return
        shown = key

        val item = bottomNav.menu.getItem(profileIndex) ?: return
        val itemView = bottomNav.findViewById<View>(item.itemId) as? NavigationBarItemView

        if (!signedIn) {
            item.icon = ContextCompat.getDrawable(context, R.drawable.ic_tab_profile)
            itemView?.setIconTintList(bottomNav.itemIconTintList)
            return
        }

        fun show(drawable: Drawable) {
            if (shown != key) return
            item.icon = drawable
            itemView?.setIconTintList(null as ColorStateList?)
        }

        show(Avatars.initials(context, initials ?: "?"))

        val url = avatarUrl ?: return
        if (!NavButtons.isOwnImageHost(url, BuildConfig.BASE_URL)) return
        Avatars.load(context, url) { drawable -> drawable?.let { show(it) } }
    }

    internal fun forget() {
        shown = null
    }
}
