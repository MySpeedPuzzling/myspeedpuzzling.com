package com.myspeedpuzzling.app

import android.app.UiModeManager
import android.content.Context
import android.content.res.Configuration
import android.content.res.Resources
import android.graphics.Color
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.webkit.CookieManager
import android.webkit.WebView
import androidx.appcompat.content.res.AppCompatResources
import androidx.appcompat.widget.Toolbar
import androidx.core.graphics.drawable.toDrawable
import androidx.core.view.WindowCompat
import com.google.android.material.appbar.MaterialToolbar
import com.google.android.material.bottomnavigation.BottomNavigationView
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.navigator.Navigator
import org.json.JSONException
import org.json.JSONObject

/**
 * Bridge component "appearance" (docs/features/mobile-apps/dark-mode.md): every page tells the shell the look chosen on this
 * phone (`setting`) and whether the page itself stays light (`page`). Registered only with `-Pmsp.darkLook=true`: its name
 * in the user agent is what makes the site dark.
 */
class AppearanceComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        if (message.event != "connect") return
        val said = try {
            val json = JSONObject(message.jsonData)
            Look.said(NavButtons.text(json, "setting"), NavButtons.text(json, "page"))
        } catch (e: JSONException) {
            null
        }
        (delegate.destination as? HasPageLook)?.pageLook?.said(said)
    }

    companion object {
        const val NAME = "appearance"
    }
}

/**
 * Bridge component "appearance-purple": only a name - the dark bars of this version are purple, so the site sends its purple dark look.
 * Without it the page is coral in the dark, as the bars of 1.4.0 are (PlatformDetector::PURPLE_APPEARANCE_COMPONENT)
 */
class PurpleAppearanceCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}

    companion object {
        const val NAME = "appearance-purple"
    }
}

/** A screen with a page of the site: it has a look of its own */
interface HasPageLook {
    val pageLook: PageLook

    /** Its look changed while its view was there: what was painted by hand is painted again */
    fun repaint(context: Context)
}

/**
 * Who has the say about a page's look: its message, whenever it comes. Without one after the wait the page is asked, once; the
 * answer counts only while nothing else has happened
 */
class LookWord {
    private var load = 0
    var heard = false
        private set

    fun loadStarted() {
        load++
        heard = false
    }

    fun came() {
        heard = true
    }

    /** null = no need to ask. Else: may this answer still be used? */
    fun question(): (() -> Boolean)? {
        if (heard) return null
        val asked = load
        return { !heard && load == asked }
    }
}

/** What one screen knows about its page's look */
class PageLook(private val activity: () -> MainActivity?, private val location: () -> String) {
    private val handler = Handler(Looper.getMainLooper())
    private var page: Look.Page = Look.Page.Loading
    private val word = LookWord()

    /** While it is on this screen: the one that can be asked */
    var webView: WebView? = null

    /** The look the screen's view was last painted in; null = no view */
    var painted: Look? = null

    private val addressIsLight: Boolean
        get() = Hotwire.config.pathConfiguration.properties(location())["look"] == "light"

    fun look(app: AppLook): Look = Look.of(Look.newest(page, app.setting), addressIsLight, app.setting, app.phoneIsDark)

    /** A load began: what was said before stands until the page says it again or is asked */
    fun loadStarted() {
        handler.removeCallbacksAndMessages(null)
        word.loadStarted()
    }

    fun rendered() {
        if (!BuildConfig.DARK_LOOK) return
        handler.removeCallbacksAndMessages(null)
        handler.postDelayed(::ask, WAIT_MS)
    }

    /**
     * No message from the page: its script comes late, or the message was lost (one whose address the page has changed meanwhile is
     * dropped). Its HTML knows. A page that is not ours is not asked, and without a usable answer everything stays as it is
     */
    private fun ask() {
        val stillCounts = word.question() ?: return
        val view = webView?.takeIf { FileChooserCamera.isOwnPage(it.url, BuildConfig.BASE_URL) } ?: return
        view.evaluateJavascript(Look.QUESTION) { answer ->
            if (stillCounts() && webView === view) Look.answered(answer?.trim('"'))?.let(::become)
        }
    }

    /** null = a message this version cannot read: as if nothing came */
    fun said(said: Look.Page.Said?) {
        said ?: return
        word.came()
        become(said)
    }

    fun gone() = handler.removeCallbacksAndMessages(null)

    private fun become(page: Look.Page) {
        this.page = page
        val app = activity()?.appLook ?: return
        app.remember(Look.remember(page, addressIsLight, app.setting))
        app.follow()
    }

    companion object {
        /** How long a loaded page may stay silent before it is asked: its own message is the usual way and comes at once */
        const val WAIT_MS = 1_500L
    }
}

/**
 * The look the app wears: that of the page in front of the tab in front. Android redraws nothing by itself here (the
 * activity is never recreated, the tabs' WebViews live in it), so the look is laid over the activity's theme and what is
 * already on the screen is painted again: the system bars' signs, the tab bar, the page's top bar. Everything made later -
 * a screen, a sheet, a dialog, a menu - takes the theme as it is then.
 */
class AppLook(private val activity: MainActivity) {
    private val store = activity.getSharedPreferences("look", Context.MODE_PRIVATE)
    private val light: Resources.Theme = activity.resources.newTheme().apply { applyStyle(R.style.MspTheme, true) }
    private var theme = Look.LIGHT
    private var bars = Look.LIGHT

    var setting: Look.Setting? = Look.Setting.of(store.getString(KEY, null))
        private set

    val phoneIsDark: Boolean
        get() = activity.resources.configuration.uiMode and Configuration.UI_MODE_NIGHT_MASK == Configuration.UI_MODE_NIGHT_YES

    /** Before a page is there: the look it will most likely have */
    private val expected get() = Look.of(Look.Page.Loading, addressIsLight = false, remembered = setting, phoneIsDark = phoneIsDark)

    /** Before the first view is made */
    fun start() {
        wearTheme(expected)
        // No page has ever spoken of a look (the site keeps it closed): the app is light, its next start picture too
        if (setting == null) tellTheNextLaunch()
    }

    /** After the first views are made: the bars in the look just started with */
    fun paintBars() {
        if (bars != theme) paintWindow(theme)
    }

    fun remember(setting: Look.Setting?) {
        if (setting == this.setting) return
        this.setting = setting
        store.edit().putString(KEY, setting?.word).apply()
        // The page keeps the choice in a cookie, and Android writes cookies to the disk only now and then: an app closed right
        // after choosing would start with the old one
        Thread { CookieManager.getInstance().flush() }.start()
        tellTheNextLaunch()
    }

    /**
     * The start picture is drawn before our code runs, in the look of the phone. Android 12+ keeps the choice for it (and
     * changes this app's configuration by it: `phoneIsDark` is the phone's own again once the choice is `auto`)
     */
    private fun tellTheNextLaunch() {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) return
        activity.getSystemService(UiModeManager::class.java).setApplicationNightMode(
            when (setting) {
                Look.Setting.AUTO -> UiModeManager.MODE_NIGHT_AUTO
                Look.Setting.DARK -> UiModeManager.MODE_NIGHT_YES
                Look.Setting.LIGHT, null -> UiModeManager.MODE_NIGHT_NO
            }
        )
    }

    /** A screen is about to make its view: in its own look, not in that of the page it covers */
    fun screenComes(screen: HasPageLook, navigator: Navigator) {
        if (activity.isFrontNavigator(navigator)) wearTheme(screen.pageLook.look(this))
        screen.pageLook.painted = theme
    }

    /** Hotwire's ← and ✕ are black pictures: in the dark they take the colour of the bar's other signs */
    fun paintWayOut(toolbar: Toolbar?) {
        val colour = if (theme == Look.DARK) Palette.color(activity, R.attr.mspBarIcon) else Color.BLACK
        (toolbar as? MaterialToolbar)?.setNavigationIconTint(colour)
    }

    /** The page in front changed, or its look, or the phone's */
    fun follow() {
        val navigator = activity.delegate.currentNavigator ?: return
        val screen = navigator.currentDestinationOrNull() as? HasPageLook
        val look = screen?.pageLook?.look(this) ?: expected
        wearTheme(look)
        // A sheet is a window of its own over the page: the bars stay the page's
        if (screen !is MspWebBottomSheetFragment && bars != look) paintWindow(look)
        if (screen != null && screen.pageLook.painted.let { it != null && it != look }) {
            screen.pageLook.painted = look
            screen.repaint(activity)
        }
        tell(navigator.session.webView)
    }

    /** The WebView answers the page's `prefers-color-scheme` by its theme, and looks at it only when it is told to */
    fun tell(webView: WebView) {
        if (webView.getTag(R.id.msp_look_told) == theme) return
        webView.setTag(R.id.msp_look_told, theme)
        webView.setBackgroundColor(Palette.color(activity, R.attr.mspPage))
        webView.dispatchConfigurationChanged(activity.resources.configuration)
    }

    private fun wearTheme(look: Look) {
        if (theme == look) return
        theme = look
        activity.theme.setTo(light)
        if (look == Look.DARK) activity.theme.applyStyle(R.style.MspDarkLook, true)
    }

    private fun paintWindow(look: Look) {
        bars = look
        val window = activity.window
        window.setBackgroundDrawable(Palette.color(activity, R.attr.mspPage).toDrawable())
        WindowCompat.getInsetsController(window, window.decorView).apply {
            isAppearanceLightStatusBars = look == Look.LIGHT
            isAppearanceLightNavigationBars = look == Look.LIGHT
        }
        activity.findViewById<BottomNavigationView>(R.id.bottom_nav)?.let { TabBarStyle.repaint(it, activity) }
        activity.sideMenu?.repaint()
    }

    companion object {
        private const val KEY = "setting"
    }
}

private fun Navigator.currentDestinationOrNull(): HotwireDestination? = if (isReady()) currentDestination else null
