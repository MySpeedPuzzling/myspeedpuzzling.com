package com.myspeedpuzzling.app

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.Typeface
import android.graphics.drawable.Drawable
import android.os.Handler
import android.os.Looper
import android.util.LruCache
import android.util.TypedValue
import android.view.Gravity
import android.view.Menu
import android.view.MenuItem
import android.view.View
import android.widget.TextView
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import androidx.core.graphics.drawable.RoundedBitmapDrawableFactory
import androidx.core.view.ViewCompat
import androidx.lifecycle.LifecycleOwner
import com.google.android.material.appbar.MaterialToolbar
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.navigation.destinations.HotwireDestination
import java.net.HttpURLConnection
import java.net.URL
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "button" (docs/features/mobile-apps/native-chrome.md "Top bar", web: native_nav_buttons_controller.js):
 * the page's native top bar. `connect` brings the layout and the buttons (id, title, side, style, icon name, the
 * avatar's picture); a tap replies with the button's id and the page clicks its own element. Every page sends a list,
 * an empty one too, so a screen never keeps an older page's buttons; only what was added here is removed.
 *
 * Layouts: `no-title` (the top bar of shells advertising `top-bar`, TopBar.kt: no title text - the page's <h1> is the
 * title; the screen keeps the page title as its accessibility pane title), `standard` (avatar left as the navigation
 * icon, centred title, actions right), `search` (a search field fills the middle), `large-title` (a large title left,
 * every action right with the avatar last). The left of the toolbar is Back on pushed screens: a left avatar or logo
 * takes the navigation icon only on a tab's first screen. A button with `tab` switches to that tab itself; style
 * `logo` is the bundled logo. A button with `badge` (shells advertising `nav-badges`, NavBadges.kt) shows its unread
 * count; `badges` brings new counts while the page is open, and every tab's toolbar follows them (NavBadgeStore).
 */
class NavButtonComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private val addedIds = mutableListOf<Int>()
    private var addedView: View? = null

    /** The actions that carry a badge, by button id */
    private val badged = mutableMapOf<String, Pair<NavButtons.Button, ToolbarBadge>>()
    private val badgedItems = mutableMapOf<String, MenuItem>()

    private fun counts(): Boolean =
        (delegate.destination.fragment.activity as? MainActivity)?.reportCounts(delegate.destination.navigator) == true

    /** No title text in the bar (layout `no-title`): Hotwire writes the page title again after every visit */
    private var hideTitle = false
    private var titleObservedFor: LifecycleOwner? = null

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event == "badges") {
            // A page the app loaded in a hidden tab by itself may be from before a sign-in / sign-out (AuthStateTracker)
            if (!counts()) return
            try {
                val json = JSONObject(message.jsonData)
                NavBadgeStore.update(NavButtons.badgesOf(json), NavButtons.dotsOf(json))
            } catch (e: JSONException) {
                // A malformed update changes nothing
            }
            return
        }
        if (message.event != "connect") return

        var pageTitle: String? = null
        val (layout, placeholder, buttons) = try {
            val json = JSONObject(message.jsonData)
            pageTitle = json.text("title")
            val list = json.getJSONArray("buttons")
            Triple(
                json.optString("layout", "standard"),
                json.optString("searchPlaceholder"),
                (0 until list.length()).map { index ->
                    val button = list.getJSONObject(index)
                    NavButtons.Button(
                        id = button.getString("id"),
                        title = button.getString("title"),
                        side = button.optString("side", "right"),
                        androidImage = button.text("androidImage"),
                        style = button.optString("style", "icon"),
                        imageUrl = button.text("imageUrl"),
                        initials = button.text("initials"),
                        tab = button.text("tab"),
                        badge = if (button.has("badge") && !button.isNull("badge")) button.optInt("badge") else null,
                        badgeLabel = button.text("badgeLabel"),
                        dot = if (button.has("dot") && !button.isNull("dot")) button.optBoolean("dot") else null,
                        dotLabel = button.text("dotLabel")
                    )
                }
            )
        } catch (e: JSONException) {
            return
        }

        show(layout, placeholder, buttons, pageTitle)
    }

    private class Bar(val layout: String, val placeholder: String, val buttons: List<NavButtons.Button>, val pageTitle: String?)

    private var bar: Bar? = null

    /** The app's look changed (AppLook): the same buttons once more, in the colours of now */
    fun repaint() {
        val bar = bar ?: return
        val toolbar = delegate.destination.toolbarForNavigation() ?: return
        NavBarPrefill.drop(toolbar)
        LeadingBar.clear(toolbar)
        show(bar.layout, bar.placeholder, bar.buttons, bar.pageTitle)
    }

    private fun JSONObject.text(name: String): String? = NavButtons.text(this, name)

    private fun show(layout: String, placeholder: String, buttons: List<NavButtons.Button>, pageTitle: String?) {
        val toolbar = delegate.destination.toolbarForNavigation() ?: return
        bar = Bar(layout, placeholder, buttons, pageTitle)
        (delegate.destination as? MspWebFragment)?.navButtons = this
        val context = Palette.host(toolbar.context)
        val actions = NavButtons.actions(buttons)

        // A full-screen page's bar is its tab's starting bar for the next screens (NavBarPrefill, R2-2)
        val fullScreen = delegate.destination is MspWebFragment
        // The bar of a page the app loaded in a hidden tab by itself stays its tab's own: it may be from before a sign-in
        // / sign-out, so it never becomes another tab's starting bar (AuthStateTracker.counts)
        val speaks = counts()
        if (fullScreen) NavBarPrefill.remember(delegate.destination.navigator.configuration.name, buttons, shared = speaks)
        // What the screen showed before this page connected: kept as it is when the same, else removed
        val prefill = NavBarPrefill.take(toolbar)
        val adopt = prefill != null && NavButtons.sameActions(prefill.actions, actions)
        if (prefill != null && !adopt) prefill.remove(toolbar)

        badged.values.forEach { (_, badge) -> badge.release() }
        badged.clear()
        badgedItems.clear()
        // The ids of an earlier view's toolbar are the pre-filled ones on a new view: removed only when not kept
        if (!adopt) addedIds.forEach { toolbar.menu.removeItem(it) }
        addedIds.clear()
        // The page's counts first, so the new actions (and every other tab's) draw them
        NavBadgeStore.observe(this)
        if (speaks) {
            NavBadgeStore.update(
                buttons.mapNotNull { button -> button.badge?.let { button.id to it } }.toMap(),
                buttons.mapNotNull { button -> button.dot?.let { button.id to it } }.toMap()
            )
        }
        addedView?.let { toolbar.removeView(it) }
        addedView = null

        hideTitle = layout == "no-title"
        // Our full-screen pages leave the title to this component (MspWebFragment): an older layout gets it here
        if (!hideTitle && delegate.destination is MspWebFragment) {
            toolbar.title = pageTitle.orEmpty()
        }
        if (hideTitle) {
            toolbar.title = ""
            observeTitle()
            // TalkBack still names the screen
            delegate.destination.fragment.view?.let { ViewCompat.setAccessibilityPaneTitle(it, pageTitle.orEmpty()) }
        }
        // Only a tab's first screen trades Back for an avatar or the logo
        val atTabRoot = delegate.destination.navigator.isAtStartDestination()

        (toolbar as? MaterialToolbar)?.isTitleCentered = layout == "standard" && buttons.isNotEmpty()

        // A drawer shell's ☰ on the left (LeadingBar): the navigation icon on a tab's first screen (the logo after it),
        // after Hotwire's Back on a pushed one
        val leading = NavButtons.leading(buttons, atTabRoot, inAdd = delegate.destination.navigator.configuration.name == "add")
        if (leading?.navigation?.style == NavButtons.SIDE_MENU_STYLE) (delegate.destination.fragment.activity as? MainActivity)?.sideMenu?.signShown()
        if (leading != null) {
            LeadingBar.apply(toolbar, leading) { tap(it) }
        } else {
            LeadingBar.clear(toolbar)
        }

        val logo = buttons.firstOrNull { it.style == "logo" && it.side == "left" }.takeIf { leading == null }
        val avatar = buttons.firstOrNull { it.style == "avatar" }
        // A tab's first screen whose page no longer brings a logo or avatar (replaced by another page): clear what an
        // earlier page set there - a pushed screen keeps Hotwire's Up, which this never touches
        if (atTabRoot && leading == null && listOfNotNull(logo, avatar).none { NavButtons.takesNavigationIcon(it, atTabRoot) }) {
            toolbar.navigationIcon = null
            toolbar.navigationContentDescription = null
            toolbar.setNavigationOnClickListener(null)
        }
        if (logo != null && NavButtons.takesNavigationIcon(logo, atTabRoot)) {
            toolbar.navigationIcon = Palette.barLogo(context)
            toolbar.navigationContentDescription = logo.title
            toolbar.setNavigationOnClickListener { tap(logo) }
        }

        if (avatar != null && NavButtons.takesNavigationIcon(avatar, atTabRoot)) {
            toolbar.navigationContentDescription = avatar.title
            toolbar.setNavigationOnClickListener { tap(avatar) }
            loadAvatar(context, avatar) { toolbar.navigationIcon = it }
        }

        buttons.firstOrNull { it.side == "center" }?.let { search ->
            toolbar.title = ""
            val field = searchField(context, placeholder.ifEmpty { search.title }) { tap(search.id) }
            toolbar.addView(field, Toolbar.LayoutParams(Toolbar.LayoutParams.MATCH_PARENT, dp(context, 40)).apply {
                gravity = Gravity.CENTER_VERTICAL
                marginEnd = dp(context, 8)
            })
            addedView = field
        }

        if (layout == "large-title") {
            toolbar.setTitleTextAppearance(context, com.google.android.material.R.style.TextAppearance_Material3_HeadlineSmall)
        }

        if (prefill != null && adopt) {
            // The same actions: keep the items and their badges, answer their taps from now on
            actions.forEach { button ->
                val item = prefill.items.getValue(button.id)
                item.setOnMenuItemClickListener {
                    tap(button)
                    true
                }
                addedIds.add(item.itemId)
                prefill.badges[button.id]?.let { badge ->
                    badged[button.id] = button to badge
                    badgedItems[button.id] = item
                }
            }
        } else {
            actions.forEachIndexed { index, button ->
                val item = NavButtons.addAction(toolbar, index, button) { tap(button) }
                if (button.style == "avatar") {
                    loadAvatar(context, button) { item.icon = it }
                }
                if (button.badge != null) {
                    badged[button.id] = button to ToolbarBadge(toolbar)
                    badgedItems[button.id] = item
                }
                addedIds.add(item.itemId)
            }
        }
        showBadges()
        // After the buttons on the left, which may be new
        (delegate.destination as? MspWebFragment)?.pageName?.place(toolbar)

        // Tapped before the page connected: now the page can answer
        prefill?.pendingTap?.let { id -> buttons.firstOrNull { it.id == id }?.let { tap(it) } }
    }

    /** The counts changed (this page, another tab, a live update): redraw this toolbar's badges in place */
    fun showBadges() {
        badged.forEach { (id, entry) ->
            val (button, badge) = entry
            val count = NavBadgeStore.count(id)
            val dot = NavBadgeStore.dot(id)
            val label = NavButtons.badgeLabel(button.title, button.badgeLabel, count, dot, button.dotLabel)
            // The description first: the badge finds the action's view by it
            badgedItems[id]?.contentDescription = label
            badge.show(NavButtons.badgeText(count), label, dot)
        }
    }

    /** Hotwire writes the page title into the toolbar after each visit: clear it again while the layout hides it */
    private fun observeTitle() {
        // Once per view: Back to this screen recreates the fragment's view (and its toolbar)
        val owner = delegate.destination.fragment.viewLifecycleOwner
        if (titleObservedFor === owner) return
        titleObservedFor = owner
        delegate.destination.fragmentViewModel.title.observe(owner) {
            if (hideTitle) delegate.destination.toolbarForNavigation()?.title = ""
        }
    }

    /** A button naming a tab switches to it natively (the logo → Home); every other one the page handles */
    private fun tap(button: NavButtons.Button) {
        val tab = button.tab
        val activity = delegate.destination.fragment.activity as? MainActivity
        // The app opens this menu itself, the page hears of no tap
        if (button.style == NavButtons.SIDE_MENU_STYLE) {
            activity?.sideMenu?.open()
            return
        }
        if (tab != null && activity != null) {
            activity.selectTabNamed(tab)
            return
        }
        tap(button.id)
    }

    private fun tap(id: String) {
        replyTo("connect", JSONObject().put("id", id).toString())
    }

    private fun loadAvatar(context: Context, button: NavButtons.Button, apply: (Drawable) -> Unit) {
        val fallback = button.initials?.let { Avatars.initials(context, it) }
            ?: ContextCompat.getDrawable(context, R.drawable.ic_nav_account)
        fallback?.let(apply)

        val url = button.imageUrl ?: return
        if (!NavButtons.isOwnImageHost(url, BuildConfig.BASE_URL)) return

        Avatars.load(context, url) { drawable -> drawable?.let(apply) }
    }

    private fun searchField(context: Context, placeholder: String, onTap: () -> Unit): View =
        TextView(context).apply {
            text = placeholder
            setTextColor(Palette.color(context, R.attr.mspSearchHint))
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 15f)
            setCompoundDrawablesRelativeWithIntrinsicBounds(R.drawable.ic_nav_search, 0, 0, 0)
            compoundDrawablePadding = dp(context, 8)
            gravity = Gravity.CENTER_VERTICAL
            setPadding(dp(context, 12), 0, dp(context, 12), 0)
            background = ContextCompat.getDrawable(context, R.drawable.bg_search_field)
            isSingleLine = true
            contentDescription = placeholder
            setOnClickListener { onTap() }
        }

    private fun dp(context: Context, value: Int): Int = (value * context.resources.displayMetrics.density).toInt()
}

/** The signed-in player's picture for the bar: downloaded once per URL (cached for the process), round. */
object Avatars {
    private val cache = LruCache<String, Bitmap>(8)
    private val main = Handler(Looper.getMainLooper())

    fun load(context: Context, url: String, onLoaded: (Drawable?) -> Unit) {
        cache.get(url)?.let {
            onLoaded(round(context, it))
            return
        }

        Thread {
            val bitmap = try {
                val connection = URL(url).openConnection() as HttpURLConnection
                connection.connectTimeout = 10_000
                connection.readTimeout = 15_000
                connection.setRequestProperty("User-Agent", Hotwire.config.userAgent)
                val decoded = if (connection.responseCode == 200) connection.inputStream.use { BitmapFactory.decodeStream(it) } else null
                connection.disconnect()
                decoded
            } catch (e: Exception) {
                null
            }
            bitmap?.let { cache.put(url, it) }
            main.post { onLoaded(bitmap?.let { round(context, it) }) }
        }.start()
    }

    fun initials(context: Context, initials: String): Drawable {
        val size = (32 * context.resources.displayMetrics.density).toInt()
        val bitmap = Bitmap.createBitmap(size, size, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val paint = Paint(Paint.ANTI_ALIAS_FLAG)
        paint.color = Palette.color(context, R.attr.mspCoral)
        canvas.drawCircle(size / 2f, size / 2f, size / 2f, paint)
        paint.color = Palette.color(context, R.attr.mspOnCoral)
        paint.textSize = size * 0.45f
        paint.typeface = Typeface.DEFAULT_BOLD
        paint.textAlign = Paint.Align.CENTER
        val baseline = size / 2f - (paint.descent() + paint.ascent()) / 2f
        canvas.drawText(initials.take(1), size / 2f, baseline, paint)
        return round(context, bitmap)
    }

    private fun round(context: Context, bitmap: Bitmap): Drawable {
        val size = (32 * context.resources.displayMetrics.density).toInt()
        val scaled = Bitmap.createScaledBitmap(bitmap, size, size, true)
        return RoundedBitmapDrawableFactory.create(context.resources, scaled).apply { isCircular = true }
    }
}

/** Pure helpers of NavButtonComponent (JVM-tested). */
object NavButtons {
    data class Button(
        val id: String,
        val title: String,
        val side: String,
        val androidImage: String?,
        val style: String = "icon",
        val imageUrl: String? = null,
        val initials: String? = null,
        val tab: String? = null,
        /** The unread count (0 = none) of a button that can carry a badge; null for the others */
        val badge: Int? = null,
        /** The spoken label with a badge, `%count%` = the badge text */
        val badgeLabel: String? = null,
        /**
         * A dot without a number while the count is 0 (Notifications: new finishes of followed puzzlers only); servers
         * before 2026-12-19 send none
         */
        val dot: Boolean? = null,
        /** The spoken label with the dot */
        val dotLabel: String? = null
    )

    /** The view of the toolbar action whose description is [label] (the toolbar lays its actions out in an ActionMenuView) */
    fun actionView(toolbar: android.view.ViewGroup, label: String): View? {
        val menuView = (0 until toolbar.childCount).map { toolbar.getChildAt(it) }
            .firstOrNull { it is androidx.appcompat.widget.ActionMenuView } as? android.view.ViewGroup ?: return null
        return (0 until menuView.childCount).map { menuView.getChildAt(it) }
            .firstOrNull { it.contentDescription?.toString() == label }
    }

    /**
     * A badge offset on a toolbar action: Material's own [base] plus the toolbar offset its toolbar helper adds
     * (`mtrl_badge_toolbar_action_menu_item_*_offset`, 12 dp = `msp_badge_toolbar_offset`) - towards the icon, so the
     * last action's badge stays on screen (ToolbarBadge)
     */
    fun toolbarBadgeOffset(base: Int, toolbarOffset: Int): Int = base + maxOf(0, toolbarOffset)

    /**
     * How far a badge spanning [start]..[end] (toolbar coordinates, px) must move inwards to keep [margin] from both ends of
     * a bar [width] wide - 0 when it already does. A larger horizontal offset moves Material's badge towards its anchor's
     * middle on either side (LTR: left, RTL: right), so one positive amount serves both (ToolbarBadge.place)
     */
    fun badgeInwardShift(start: Int, end: Int, width: Int, margin: Int): Int {
        val pastEnd = end - (width - margin)
        val pastStart = margin - start
        return maxOf(0, pastEnd, pastStart)
    }

    /** 0 (or less) = no badge, 1-9 as they are, then "9+" */
    fun badgeText(count: Int): String? = when {
        count <= 0 -> null
        count > 9 -> "9+"
        else -> count.toString()
    }

    /**
     * What TalkBack says: the page's label ("Messages, unread: %count%") with the badge text, else the dot's label
     * ("Notifications, new finishes") with a dot, else the title
     */
    fun badgeLabel(title: String, template: String?, count: Int, dot: Boolean = false, dotLabel: String? = null): String {
        val text = badgeText(count)
        if (text == null) return if (dot && !dotLabel.isNullOrEmpty()) dotLabel else title
        if (template == null || !template.contains("%count%")) return title
        return template.replace("%count%", text)
    }

    /** The dots of the `badges` message (`{badges: [{id, badge, dot}]}`): only the badges that carry one */
    fun dotsOf(json: JSONObject): Map<String, Boolean> {
        val list = json.optJSONArray("badges") ?: return emptyMap()
        return (0 until list.length()).mapNotNull { index ->
            val badge = list.optJSONObject(index) ?: return@mapNotNull null
            val id = text(badge, "id") ?: return@mapNotNull null
            if (!badge.has("dot") || badge.isNull("dot")) null else id to badge.optBoolean("dot")
        }.toMap()
    }

    /** The `badges` message: `{badges: [{id, badge}]}` */
    fun badgesOf(json: JSONObject): Map<String, Int> {
        val list = json.optJSONArray("badges") ?: return emptyMap()
        return (0 until list.length()).mapNotNull { index ->
            val badge = list.optJSONObject(index) ?: return@mapNotNull null
            val id = text(badge, "id") ?: return@mapNotNull null
            if (badge.isNull("badge")) null else id to badge.optInt("badge")
        }.toMap()
    }

    /** Whether new counts change anything (a page repeating the known counts redraws nothing) */
    fun countsChange(known: Map<String, Int>, new: Map<String, Int>): Boolean = new.any { (id, count) -> known[id] != count }

    /** The bundled icons a page may name; anything else shows the title. */
    private val icons = mapOf(
        "search" to R.drawable.ic_nav_search,
        "notifications" to R.drawable.ic_nav_notifications,
        "notifications_unread" to R.drawable.ic_nav_notifications_unread,
        "scan" to R.drawable.ic_nav_scan,
        "messages" to R.drawable.ic_nav_messages,
        "messages_unread" to R.drawable.ic_nav_messages_unread,
        "share" to R.drawable.ic_nav_share,
        "more" to R.drawable.ic_nav_more,
        "menu" to R.drawable.ic_nav_menu,
        "account" to R.drawable.ic_nav_account,
    )

    /**
     * An optional text of the page's JSON: the page sends `null` for a missing one (a guest's avatar has no initials
     * nor picture), and Android's optString() turns that into the text "null" - the guest avatar showed an "n".
     */
    fun text(json: JSONObject, name: String): String? = if (json.isNull(name)) null else json.optString(name).ifEmpty { null }

    /**
     * Only a tab's first screen trades Back for the avatar or the logo: on a pushed screen (a tab-root page opened from
     * another page, the Search quick action) the toolbar keeps Up
     */
    fun takesNavigationIcon(button: Button, atTabRoot: Boolean) =
        atTabRoot && button.side == "left" && (button.style == "avatar" || button.style == "logo")

    fun iconFor(name: String?): Int? = name?.let { icons[it] }

    /**
     * The menu ☰ of shells advertising `nav-drawer` (NavDrawerCapability, Jan 2026-12-11): a leading button, never an
     * action - on a tab's first screen the navigation icon with the logo right after it, on a pushed screen right after
     * Back (Material's bar has one navigation slot, so the second leading button is ours: LeadingBar).
     */
    const val DRAWER_STYLE = "drawer"

    /** The ☰ of the menu under the card (SideMenu): only on a tab's first screen, as the navigation icon, and never in Add */
    const val SIDE_MENU_STYLE = "side-menu"

    /** The leading part of a drawer shell's bar: [navigation] replaces the navigation icon (null = Hotwire's Back stays), [after] sits right after it */
    data class Leading(val navigation: Button?, val after: Button?)

    /** Null when the page sends no leading ☰ (an older layout, a sheet): the left stays as before */
    fun leading(buttons: List<Button>, atTabRoot: Boolean, inAdd: Boolean = false): Leading? {
        val sideMenu = buttons.firstOrNull { it.style == SIDE_MENU_STYLE }
        if (sideMenu != null) {
            if (!atTabRoot || inAdd) return null
            return Leading(navigation = sideMenu, after = buttons.firstOrNull { it.style == "logo" && it.side == "left" })
        }
        val drawer = buttons.firstOrNull { it.style == DRAWER_STYLE && it.side == "left" } ?: return null
        val logo = buttons.firstOrNull { it.style == "logo" && it.side == "left" }
        return if (atTabRoot) Leading(navigation = drawer, after = logo) else Leading(navigation = null, after = drawer)
    }

    /** Left ones first, then the right ones; the toolbar lays them out from the left of its action area. */
    fun ordered(buttons: List<Button>): List<Button> =
        buttons.filter { it.side == "left" } + buttons.filter { it.side != "left" }

    /**
     * The buttons that become toolbar actions (not the left avatar or logo - the navigation icon -, not the leading ☰,
     * nor the search field)
     */
    fun actions(buttons: List<Button>): List<Button> =
        ordered(buttons.filter { it.style != SIDE_MENU_STYLE && (it.side == "right" || (it.side == "left" && it.style != "avatar" && it.style != "logo" && it.style != DRAWER_STYLE)) })

    const val MENU_ID_BASE = 0x4d5000

    /** One toolbar action, the page's or a pre-filled one: icon (it carries its colours), description, always shown */
    fun addAction(toolbar: androidx.appcompat.widget.Toolbar, index: Int, button: Button, onTap: () -> Unit): MenuItem =
        toolbar.menu.add(Menu.NONE, MENU_ID_BASE + index, index, Palette.barWords(toolbar.context, button.title)).apply {
            iconFor(button.androidImage)?.let { icon = androidx.core.content.ContextCompat.getDrawable(Palette.host(toolbar.context), it) }
            contentDescription = button.title
            setShowAsAction(MenuItem.SHOW_AS_ACTION_ALWAYS)
            setOnMenuItemClickListener {
                onTap()
                true
            }
        }

    /** The same actions in the same order; the counts may differ - the badges draw the current ones (NavBadgeStore) */
    fun sameActions(a: List<Button>, b: List<Button>): Boolean =
        a.map { it.copy(badge = it.badge?.let { 0 }, dot = null) } == b.map { it.copy(badge = it.badge?.let { 0 }, dot = null) }

    /**
     * What a new screen pre-fills from its tab's last bar (NavBarPrefill): the actions, the logo on a tab's first screen
     * and, for a drawer shell, the leading ☰ ([leading]; its logo then sits after the ☰, not in [logo])
     */
    data class Prefill(val logo: Button?, val actions: List<Button>, val leading: Leading? = null)

    /**
     * Only the top bar's own kind of buttons: icons and text (no picture to load, no search field), the logo only where
     * it takes the navigation icon. Null when there is nothing to show or the bar is of an older layout.
     */
    fun prefill(last: List<Button>, atTabRoot: Boolean, inAdd: Boolean = false): Prefill? {
        if (last.any { it.side == "center" || it.style == "avatar" }) return null
        val actions = actions(last)
        // A drawer shell's bar: the ☰ (and the logo after it on a tab's first screen) come from the leading plan. A
        // pushed screen's bar is remembered too: it holds the ☰ but no logo - a tab root pre-fills only what it had
        leading(last, atTabRoot, inAdd)?.let { leading ->
            val after = leading.after?.takeIf { it.style != "logo" || it.tab != null }
            return Prefill(logo = null, actions = actions, leading = leading.copy(after = after))
        }
        val logo = last.firstOrNull { it.style == "logo" && takesNavigationIcon(it, atTabRoot) && it.tab != null }
        if (actions.isEmpty() && logo == null) return null
        return Prefill(logo, actions)
    }

    /** A picture of the app's own site or its image host only (`img.myspeedpuzzling.com`, localhost in debug). */
    fun isOwnImageHost(url: String, baseUrl: String): Boolean {
        val parsed = try { java.net.URI(url) } catch (e: Exception) { return false }
        val host = parsed.host ?: return false
        val scheme = parsed.scheme
        val own = try { java.net.URI(baseUrl).host } catch (e: Exception) { null } ?: return false
        val site = own.split(".").takeLast(2).joinToString(".")
        return (scheme == "https" || scheme == "http") && (host == own || host == site || host.endsWith(".$site"))
    }
}
