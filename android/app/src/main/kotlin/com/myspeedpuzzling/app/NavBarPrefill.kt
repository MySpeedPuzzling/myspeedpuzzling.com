package com.myspeedpuzzling.app

import android.os.Handler
import android.os.Looper
import android.view.MenuItem
import androidx.appcompat.widget.Toolbar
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
 * A tab never shown yet (the Add tab's first tap - it is not preloaded, TabPreload) has no buttons of its own: it starts
 * with the last tab root's bar of any tab - the actions are the same on every page (v5, native/_nav_buttons.html.twig),
 * only the logo is a tab root's. Before, its first screen kept an empty white bar until the page connected.
 *
 * Main thread only (bridge messages and fragment callbacks arrive there).
 */
object NavBarPrefill {
    /** Tab name -> the buttons its last full-screen page sent */
    private val lastByTab = mutableMapOf<String, List<NavButtons.Button>>()
    /** The bar a tab root (one with the logo) of any tab sent last, else any full-screen page's */
    private var lastRoot: List<NavButtons.Button>? = null
    private var lastAny: List<NavButtons.Button>? = null
    private val shown = WeakHashMap<Toolbar, Shown>()
    private val main = Handler(Looper.getMainLooper())

    /** What a toolbar shows before its page connects */
    class Shown(
        val actions: List<NavButtons.Button>,
        val items: Map<String, MenuItem>,
        val badges: Map<String, ToolbarBadge>,
        /** A drawer shell's leading ☰ (and the logo after it), LeadingBar */
        val leading: NavButtons.Leading? = null,
    ) {
        /** The id of an action (or the leading ☰) tapped before the page connected */
        var pendingTap: String? = null

        fun remove(toolbar: Toolbar) {
            badges.values.forEach { it.release() }
            items.values.forEach { toolbar.menu.removeItem(it.itemId) }
            leading ?: return
            LeadingBar.clear(toolbar)
            // A ☰ in the navigation slot no page can answer; a pushed screen's Back is Hotwire's and stays
            if (leading.navigation != null) {
                toolbar.navigationIcon = null
                toolbar.navigationContentDescription = null
                toolbar.setNavigationOnClickListener(null)
            }
        }
    }

    /** [shared]: also the starting bar of a tab never shown - only a page whose reports count (AuthStateTracker) */
    fun remember(tab: String, buttons: List<NavButtons.Button>, shared: Boolean = true) {
        lastByTab[tab] = buttons
        if (!shared) return
        lastAny = buttons
        if (buttons.any { it.style == "logo" }) lastRoot = buttons
    }

    /** Signed in / out or another account: the bar differs (Sign in vs Messages and Bell) */
    fun forget() {
        lastByTab.clear()
        lastRoot = null
        lastAny = null
    }

    /** The buttons a new screen of [tab] starts with: the tab's own last ones, else a tab root's of any tab */
    fun buttonsFor(tab: String): List<NavButtons.Button>? = lastByTab[tab] ?: lastRoot ?: lastAny

    fun show(toolbar: Toolbar, tab: String, atTabRoot: Boolean, onMenuTap: () -> Unit = {}, onTabTap: (String) -> Unit) {
        val plan = NavButtons.prefill(buttonsFor(tab) ?: return, atTabRoot, inAdd = tab == "add") ?: return
        // Drawn once more (the app's look changed): a tap on the ones before still waits for the page
        val tapped = take(toolbar)?.also { it.remove(toolbar) }?.pendingTap
        val context = toolbar.context

        plan.logo?.let { logo ->
            if (toolbar.navigationIcon == null) {
                toolbar.navigationIcon = Palette.barLogo(context)
                toolbar.navigationContentDescription = logo.title
                toolbar.setNavigationOnClickListener { logo.tab?.let(onTabTap) }
            }
        }

        lateinit var state: Shown
        // A drawer shell's ☰ on the left: tapped before the page connects, it is replayed then (the logo after it
        // switches to Home at once, natively)
        plan.leading?.let { leading ->
            LeadingBar.apply(toolbar, leading) { button ->
                val tab = button.tab
                when {
                    button.style == NavButtons.SIDE_MENU_STYLE -> onMenuTap()
                    tab != null -> onTabTap(tab)
                    else -> state.pendingTap = button.id
                }
            }
        }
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
        state = Shown(plan.actions, items, badges, plan.leading).apply { pendingTap = tapped }
        shown[toolbar] = state

        // The counts known now (another tab's page may have changed them since)
        badges.forEach { (id, badge) ->
            val button = plan.actions.first { it.id == id }
            val count = NavBadgeStore.count(id)
            val dot = NavBadgeStore.dot(id)
            val label = NavButtons.badgeLabel(button.title, button.badgeLabel, count, dot, button.dotLabel)
            items[id]?.contentDescription = label
            badge.show(NavButtons.badgeText(count), label, dot)
        }
    }

    /** Still waiting for its page to connect */
    fun isShown(toolbar: Toolbar): Boolean = shown.containsKey(toolbar)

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
