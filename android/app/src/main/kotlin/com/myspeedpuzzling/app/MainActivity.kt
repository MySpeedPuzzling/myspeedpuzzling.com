package com.myspeedpuzzling.app

import android.content.Intent
import android.graphics.Color
import android.os.Bundle
import android.view.View
import androidx.activity.SystemBarStyle
import androidx.activity.enableEdgeToEdge
import androidx.core.net.toUri
import androidx.core.splashscreen.SplashScreen.Companion.installSplashScreen
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import com.google.android.material.bottomnavigation.BottomNavigationView
import dev.hotwire.core.config.Hotwire
import com.myspeedpuzzling.app.widget.CommunityWidgetIntents
import dev.hotwire.core.turbo.webview.WebViewInfo
import dev.hotwire.core.turbo.webview.WebViewVersionCompatibility
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.tabs.HotwireBottomNavigationController
import dev.hotwire.navigation.tabs.navigatorConfigurations
import dev.hotwire.navigation.util.applyDefaultImeWindowInsets
import kotlinx.coroutines.launch

class MainActivity : HotwireActivity() {
    private lateinit var bottomNavigationController: HotwireBottomNavigationController
    private val tabs by lazy { mainTabs() }

    // Social sign-in in the Auth Tab; its result launcher must exist before the activity starts
    val nativeSignIn = NativeSignIn(this)

    // Push notifications: the Android 13+ prompt's launcher must exist before the activity starts (PushNotifications)
    val pushPermission = PushPermission(this)

    override fun onCreate(savedInstanceState: Bundle?) {
        installSplashScreen() // before super.onCreate: switches MspTheme.Starting -> MspTheme
        // Light only (MspTheme): dark status and navigation bar icons on a dark-mode phone too
        enableEdgeToEdge(
            statusBarStyle = SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT),
            navigationBarStyle = SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT)
        )
        super.onCreate(savedInstanceState)

        setContentView(R.layout.activity_main)
        findViewById<View>(R.id.root).applyDefaultImeWindowInsets()
        SideInsets.applyToNavigatorHosts(findViewById(R.id.root))

        bottomNavigationController = HotwireBottomNavigationController(
            activity = this,
            view = findViewById<BottomNavigationView>(R.id.bottom_nav),
            lazyLoadTabs = true
        )
        bottomNavigationController.load(tabs, savedInstanceState?.getInt(SELECTED_TAB) ?: 0)
        // Replaces Hotwire's own reselect listener (it clears the tab): the Add tab starts over (AddFlow.kt)
        findViewById<BottomNavigationView>(R.id.bottom_nav).setOnItemReselectedListener { item ->
            val tab = tabs[item.itemId]
            delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.navigator?.reselect(tab.configuration.startLocation)
        }

        // Quick actions (long press on the icon) and a link or quick action that launched the app
        // (docs/features/mobile-apps/links-and-quick-actions.md)
        AppShortcuts.publish(this)
        // Not when restored, and not when started again from Recents: that relaunch carries the old intent, and a
        // sign-in link opened twice says "already used" (review S6)
        // A tapped push that launched the app the same way (the old push must not open again either)
        if (savedInstanceState == null && intent.flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY == 0) {
            openPush(intent)
            openIncoming(intent)
            openWidget(intent)
        }

        WebViewVersionCompatibility.displayUpdateDialogIfOutdated(
            activity = this,
            requiredVersion = WebViewInfo.REQUIRED_WEBVIEW_VERSION
        )
    }

    private var resetPending = false

    override fun onStart() {
        super.onStart()
        if (resetPending) {
            resetPending = false
            startOtherTabsOver()
        }
    }

    override fun onResume() {
        super.onResume()
        // Purchases that completed while the app was away (H row G24) - kept for the paywall's next `connect`;
        // Play's declined-payment messages once per process (H row G26)
        storeBilling?.let { billing ->
            lifecycleScope.launch {
                billing.refreshOwned()
                billing.showInAppMessagesOnce(this@MainActivity)
            }
        }
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        // The Custom Tab fallback of social sign-in comes back through the app's custom scheme
        if (nativeSignIn.handleCallbackIntent(intent)) return
        openPush(intent)
        openIncoming(intent)
        openWidget(intent)
    }

    /**
     * A tap on the home-screen widget (docs/features/mobile-apps/widget.md): the community's live feed
     * (`/native/widget/open` redirects to it in the player's language) in the tab the widget names - through the links'
     * routeWhenTabSettled, like a push. The widget only names a tab, never a URL.
     */
    private fun openWidget(intent: Intent?) {
        val tab = CommunityWidgetIntents.takeTab(intent) ?: return
        val index = tabs.indexOfFirst { it.configuration.name == tab }
        if (index < 0) return

        val url = BuildConfig.BASE_URL + CommunityWidgetIntents.OPEN_PATH
        val root = findViewById<View>(R.id.root)
        root.post {
            bottomNavigationController.selectTab(index)
            routeWhenTabSettled(root, tab, url, attempt = 0)
        }
    }

    /**
     * A tap on a push (docs/features/mobile-apps/push-notifications.md): its page on our site, in the tab the path
     * configuration names for it, else the push's own tab (PushCategory::tab() on the server) - through the links'
     * routeWhenTabSettled, which waits for a tab that was never opened. Only a path on our site, never a URL.
     */
    private fun openPush(intent: Intent?) {
        val path = PushNotifications.safePath(intent?.getStringExtra(PushNotifications.EXTRA_PATH)) ?: return
        val pushTab = intent?.getStringExtra(PushNotifications.EXTRA_TAB)
        // Used up: a recreation of the activity must not open it again
        intent?.removeExtra(PushNotifications.EXTRA_PATH)

        val url = BuildConfig.BASE_URL + path
        val tab = (Hotwire.config.pathConfiguration.properties(url)["tab"] as? String)
            ?.takeIf { name -> tabs.any { it.configuration.name == name } } ?: pushTab
        val index = tabs.indexOfFirst { it.configuration.name == tab }
        if (index < 0 || tab == null) return

        val root = findViewById<View>(R.id.root)
        root.post {
            bottomNavigationController.selectTab(index)
            routeWhenTabSettled(root, tab, url, attempt = 0)
        }
    }

    /**
     * A link (App Links) or a quick action: opened on the app's own site in the tab the path configuration names for it
     * (property `tab`). Anything without a tab is not ours to open and is ignored.
     */
    private fun openIncoming(intent: Intent?) {
        val url = when (intent?.action) {
            AppShortcuts.ACTION -> intent.getStringExtra(AppShortcuts.EXTRA_NAME)?.let { IncomingLinks.shortcutUrl(it, BuildConfig.BASE_URL) }
            Intent.ACTION_VIEW -> intent.dataString?.let { IncomingLinks.appUrl(it, BuildConfig.LINK_HOST, BuildConfig.BASE_URL) }
            else -> null
        } ?: return

        // Used up: a recreation of the activity must not open it again
        setIntent(Intent(Intent.ACTION_MAIN))

        val tab = Hotwire.config.pathConfiguration.properties(url)["tab"] as? String
        val index = tabs.indexOfFirst { it.configuration.name == tab }
        if (index < 0 || tab == null) {
            // A link on our host that the app does not open (an explicit intent from another app): the browser shows it
            if (intent?.action == Intent.ACTION_VIEW) openInBrowser(intent.data)
            return
        }

        val root = findViewById<View>(R.id.root)
        root.post {
            bottomNavigationController.selectTab(index)
            routeWhenTabSettled(root, tab, url, attempt = 0)
        }
    }

    private fun openInBrowser(uri: android.net.Uri?) {
        uri ?: return
        val browser = packageManager.resolveActivity(
            Intent(Intent.ACTION_VIEW, "https://example.com".toUri()),
            android.content.pm.PackageManager.MATCH_DEFAULT_ONLY
        )?.activityInfo?.packageName ?: return
        if (browser == packageName) return
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).setPackage(browser))
        } catch (e: android.content.ActivityNotFoundException) {
            // No browser: nothing to show it in
        }
    }

    /**
     * A tab opened for the first time loads `/native/tab/<name>`, whose redirect REPLACEs the top page and then cold
     * boots the real page: a visit routed before that is replaced or left blank (seen on the emulator). So the URL waits
     * until the tab's session shows a finished real page - checked every 100 ms, routed anyway after 20 s if that tab is
     * still in front (the player may have moved on: then the link is dropped).
     */
    private fun routeWhenTabSettled(root: View, tab: String, url: String, attempt: Int) {
        val navigator = delegate.currentNavigator
        val session = navigator?.session
        val settled = navigator != null && session != null &&
            navigator.configuration.name == tab &&
            navigator.isReady() &&
            session.isReady &&
            session.webView.progress == 100 &&
            session.currentVisit?.location?.contains("/native/tab/") == false

        when {
            settled -> navigator?.route(url)
            attempt < 200 -> root.postDelayed({ routeWhenTabSettled(root, tab, url, attempt + 1) }, 100)
            navigator?.configuration?.name == tab -> navigator?.route(url)
        }
    }

    /**
     * After a sign-in or sign-out (AuthStateComponent) every tab except the one in front starts over from its start
     * URL - the server redirects it to the right page for the new state. Tabs never opened have nothing to reset.
     */
    fun startOtherTabsOver() {
        // Navigation is ignored once the state is saved (the player pressed Home while the page finished loading):
        // remember it and run it when the activity is in front again
        if (!lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED)) {
            resetPending = true
            return
        }

        val current = bottomNavigationController.currentTab

        tabs.filter { it != current }.forEach { tab ->
            val navigator = delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.navigator
            if (navigator?.isReady() == true) {
                navigator.reset()
            }
        }
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putInt(SELECTED_TAB, tabs.indexOf(bottomNavigationController.currentTab))
    }

    override fun navigatorConfigurations() = tabs.navigatorConfigurations

    private val storeBilling get() = (application as MspApplication).storeBilling

    private companion object {
        const val SELECTED_TAB = "selected_tab"
    }
}
