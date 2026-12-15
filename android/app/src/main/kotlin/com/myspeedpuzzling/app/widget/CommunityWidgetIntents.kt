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
    private const val EXTRA_PERIOD = "msp_period"
    const val COMMUNITY = "community"
    const val PROFILE = "profile"
    const val HOME = "home"

    /**
     * [show]: what the widget showed (WidgetMode.key) - `/native/widget/open?show=` picks the page for it; [period]: the
     * month or year of "My puzzling" (StatsPeriod.key)
     */
    fun openTab(context: Context, tab: String, show: String? = null, period: String? = null): Intent = Intent(context, MainActivity::class.java)
        .putExtra(EXTRA_TAB, tab)
        .apply { show?.let { putExtra(EXTRA_SHOW, it) } }
        .apply { period?.let { putExtra(EXTRA_PERIOD, it) } }
        .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)

    /**
     * The path a widget tap opens: the community widget's as before, a personal widget's with what it showed, "My
     * puzzling" with its period - only the named values, so the path never carries anything else from the intent
     */
    fun openPath(show: String?, period: String? = null): String {
        val mode = WidgetMode.entries.firstOrNull { it.key == show && it.personal } ?: return OPEN_PATH
        val named = StatsPeriod.entries.firstOrNull { it.key == period }?.takeIf { mode == WidgetMode.ME }
        return "$OPEN_PATH?show=${mode.key}" + (named?.let { "&period=${it.key}" } ?: "")
    }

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

    /** The period the tapped "My puzzling" showed, used up with the tab (null = every other widget) */
    fun takePeriod(intent: Intent?): String? {
        val period = intent?.getStringExtra(EXTRA_PERIOD) ?: return null
        intent.removeExtra(EXTRA_PERIOD)
        return period
    }
}
