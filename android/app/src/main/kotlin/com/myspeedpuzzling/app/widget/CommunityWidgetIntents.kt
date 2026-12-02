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
    const val COMMUNITY = "community"

    fun openTab(context: Context, tab: String): Intent = Intent(context, MainActivity::class.java)
        .putExtra(EXTRA_TAB, tab)
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)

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
}
