package com.myspeedpuzzling.app.widget

import android.content.Context
import android.content.Intent
import com.myspeedpuzzling.app.MainActivity

/**
 * A tap on the widget opens MainActivity with the tab to show as an extra - an explicit intent, never a URL
 * (docs/features/mobile-apps/widget.md). MainActivity asks takeTab() in onCreate and onNewIntent.
 */
object CommunityWidgetIntents {
    private const val EXTRA_TAB = "msp_tab"
    private const val EXTRA_SHOW = "msp_show"
    const val COMMUNITY = "community"
    const val PROFILE = "profile"
    const val HOME = "home"

    /** [show]: what the widget showed (WidgetMode.key) - `/native/widget/open?show=` picks the page for it */
    fun openTab(context: Context, tab: String, show: String? = null): Intent = Intent(context, MainActivity::class.java)
        .putExtra(EXTRA_TAB, tab)
        .apply { show?.let { putExtra(EXTRA_SHOW, it) } }
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)

    /** The path a widget tap opens: the community widget's as before, a personal widget's with what it showed */
    fun openPath(show: String?): String = if (show == null || show == WidgetMode.COMMUNITY.key) OPEN_PATH else "$OPEN_PATH?show=$show"

    /** Locale-free; the server redirects it to the live activity feed in the player's language */
    const val OPEN_PATH = "/native/widget/open"

    /**
     * The tab a widget tap asks for, null for every other intent. Used up: a recreation of the activity must not open
     * it again (MainActivity also skips an intent replayed from Recents).
     */
    fun takeTab(intent: Intent?): String? {
        val name = intent?.getStringExtra(EXTRA_TAB) ?: return null
        intent.removeExtra(EXTRA_TAB)
        return name
    }

    /** What the tapped widget showed, used up with the tab (null = the community widget or an older widget) */
    fun takeShow(intent: Intent?): String? {
        val show = intent?.getStringExtra(EXTRA_SHOW) ?: return null
        intent.removeExtra(EXTRA_SHOW)
        return show
    }
}
