package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import android.view.MenuItem
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import java.util.WeakHashMap

/**
 * A new screen's top bar starts with its tab's last known actions (R2-2, Night 2026-12-04, native-chrome.md): every
 * Hotwire screen inflates its own empty toolbar and NavButtonComponent fills it only once the page's `connect` arrives,
 * so Search / Messages / Bell / ☰ (and their badges) vanished and popped back in on every push, Back and cold start.
 *
 * - [remember]: the buttons a full-screen page of the tab sent last (NavButtonComponent);
 * - [show]: a new full-screen view (MspWebFragment.onViewCreated) gets those actions and, on a tab's first screen, the
 *   logo - never the avatar or search layouts of older pages;
 * - [take]: the page's `connect` takes the pre-filled actions over when they are the same (no redraw), else removes
 *   them; a tap on a pre-filled action is replayed then (a `tab` button - the logo - works at once, natively);
 * - [drop]: a page that failed or never connects loses them again.
 *
 * Main thread only (bridge messages and fragment callbacks arrive there).
 */
object NavBarPrefill {
    /** Tab name -> the buttons its last full-screen page sent */
    private val lastByTab = mutableMapOf<String, List<NavButtons.Button>>()
    private val shown = WeakHashMap<Toolbar, Shown>()
    private val main = Handler(Looper.getMainLooper())

    /** What a toolbar shows before its page connects */
    class Shown(
        val actions: List<NavButtons.Button>,
        val items: Map<String, MenuItem>,
        val badges: Map<String, ToolbarBadge>,
    ) {
        /** The id of an action tapped before the page connected */
        var pendingTap: String? = null

        fun remove(toolbar: Toolbar) {
            badges.values.forEach { it.release() }
            items.values.forEach { toolbar.menu.removeItem(it.itemId) }
        }
    }

    fun remember(tab: String, buttons: List<NavButtons.Button>) {
        lastByTab[tab] = buttons
    }

    /** Signed in / out or another account: the bar differs (Sign in vs Messages and Bell) */
    fun forget() {
        lastByTab.clear()
    }

    fun show(toolbar: Toolbar, tab: String, atTabRoot: Boolean, onTabTap: (String) -> Unit) {
        val plan = NavButtons.prefill(lastByTab[tab] ?: return, atTabRoot) ?: return
        drop(toolbar)
        val context = toolbar.context

        plan.logo?.let { logo ->
            if (toolbar.navigationIcon == null) {
                toolbar.navigationIcon = ContextCompat.getDrawable(context, R.drawable.bar_logo)
                toolbar.navigationContentDescription = logo.title
                toolbar.setNavigationOnClickListener { logo.tab?.let(onTabTap) }
            }
        }

        lateinit var state: Shown
        val items = mutableMapOf<String, MenuItem>()
        val badges = mutableMapOf<String, ToolbarBadge>()
        plan.actions.forEachIndexed { index, button ->
            val item = NavButtons.addAction(toolbar, index, button) {
                val tab = button.tab
                if (tab != null) onTabTap(tab) else state.pendingTap = button.id
            }
            items[button.id] = item
            if (button.badge != null) badges[button.id] = ToolbarBadge(toolbar)
        }
        state = Shown(plan.actions, items, badges)
        shown[toolbar] = state

        // The counts known now (another tab's page may have changed them since)
        badges.forEach { (id, badge) ->
            val button = plan.actions.first { it.id == id }
            val count = NavBadgeStore.count(id)
            val label = NavButtons.badgeLabel(button.title, button.badgeLabel, count)
            items[id]?.contentDescription = label
            badge.show(NavButtons.badgeText(count), label)
        }
    }

    /** The page connected: what was pre-filled on this toolbar, now the component's to keep or remove */
    fun take(toolbar: Toolbar): Shown? = shown.remove(toolbar)

    /** A page that failed (error screen) or never connected keeps no actions it cannot answer */
    fun drop(toolbar: Toolbar) {
        take(toolbar)?.remove(toolbar)
    }

    /** After a finished visit: a page without the `button` component (no `connect` coming) drops the pre-fill */
    fun dropIfNotConnected(toolbar: Toolbar) {
        main.postDelayed({ drop(toolbar) }, NO_CONNECT_MILLIS)
    }

    private const val NO_CONNECT_MILLIS = 1_500L
}
