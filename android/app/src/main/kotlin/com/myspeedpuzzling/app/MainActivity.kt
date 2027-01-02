package com.myspeedpuzzling.app

import android.content.Intent
import android.content.res.Configuration
import android.graphics.Color
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.view.MotionEvent
import android.view.View
import androidx.appcompat.app.AppCompatDelegate
import androidx.activity.SystemBarStyle
import androidx.activity.enableEdgeToEdge
import androidx.core.net.toUri
import androidx.core.splashscreen.SplashScreen.Companion.installSplashScreen
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.lifecycleScope
import com.myspeedpuzzling.app.live.LiveCardComponent
import com.myspeedpuzzling.app.live.LiveCardIntents
import com.myspeedpuzzling.app.live.LiveCardKind
import com.myspeedpuzzling.app.live.LiveCardNotifications
import com.myspeedpuzzling.app.live.LiveCardTaps
import com.myspeedpuzzling.app.live.LiveCards
import com.myspeedpuzzling.app.live.StopwatchTileService
import com.myspeedpuzzling.app.widget.redrawWidgets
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

    /** The menu under the card; null in a build without it */
    var sideMenu: SideMenu? = null
        private set

    /** The dark look; null in a build without it: the app stays light */
    var appLook: AppLook? = null
        private set

    override fun onCreate(savedInstanceState: Bundle?) {
        // A quick action that starts the stopwatch counts from here, not from when the page is there (openLiveCard)
        val openedAt = System.currentTimeMillis()
        // Before super.onCreate: switches MspTheme.Starting -> MspTheme. On a launch kept until the first page is on
        // screen (FirstPaint), never longer than FirstPaint.MAX_HOLD_MS. Not on a recreation (a configuration change
        // the activity does not handle): no splash shows then, and the condition would hold back its first frames
        val splash = installSplashScreen()
        if (savedInstanceState == null) {
            FirstPaint.start()
            splash.setKeepOnScreenCondition { FirstPaint.keepSplash() }
        }
        // Light until the look says otherwise (AppLook): dark status and navigation bar icons on a dark-mode phone too
        enableEdgeToEdge(
            statusBarStyle = SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT),
            navigationBarStyle = SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT)
        )
        // Before the first view: also those a restored activity makes inside super.onCreate
        if (BuildConfig.DARK_LOOK) appLook = AppLook(this).also { it.start() }
        super.onCreate(savedInstanceState)
        ScreenReader.follow(this, owner = this)

        shownLanguage = resources.configuration.locales[0].language
        setContentView(R.layout.activity_main)
        // A new activity has a new bottom bar: the Profile tab's picture is set again by the next auth-state report
        ProfileTabAvatar.forget()
        TabBarStyle.apply(findViewById(R.id.bottom_nav))
        findViewById<View>(R.id.root).applyDefaultImeWindowInsets()
        SideInsets.applyToNavigatorHosts(card = findViewById(R.id.card), tabBar = findViewById(R.id.bottom_nav))

        if (BuildConfig.SIDE_MENU) {
            sideMenu = SideMenu(this, findViewById(R.id.root), findViewById(R.id.card))
            // Restored with the activity it would load at once, beside the page in front: it comes again after the tabs
            if (savedInstanceState != null) sideMenu?.letGo()
        }

        appLook?.paintBars()

        bottomNavigationController = HotwireBottomNavigationController(
            activity = this,
            view = findViewById<BottomNavigationView>(R.id.bottom_nav),
            lazyLoadTabs = true
        )
        savedInstanceState?.let { holdHiddenTabs(front = it.getInt(SELECTED_TAB).coerceIn(tabs.indices)) }
        bottomNavigationController.load(tabs, savedInstanceState?.getInt(SELECTED_TAB) ?: 0)
        var shownTab = bottomNavigationController.currentTab
        val backToHome = BackToHome { goHome() }
        backToHome.tabShown(shownTab.configuration.name)
        onBackPressedDispatcher.addCallback(backToHome)
        // Back is held only for the page of the tab in front (HeldBack)
        bottomNavigationController.setOnTabSelectedListener { _, tab ->
            ShellTrail.tabSelected(tab.configuration.name)
            // First: until then a tab held back has no navigator for anything below
            letGo(tab)
            backToTheMenuOnceLeft(left = shownTab, shown = tab)
            shownTab = tab
            sideMenu?.close()
            appLook?.follow()
            backToHome.tabShown(tab.configuration.name)
            // Its page may be minutes old: it brings itself up to date (ShownAgain, native_page_refresh.js)
            tellShownAgain(tab)
            HeldBack.refreshAll()
            resumeAccountDrop(tab)
            // A tab showing "No connection" tries again when shown while the phone is online (ConnectionReturn)
            if (!retryFailedPreload(tab.configuration.name)) retryWhenOnline(tab, selected = true)
            if (isFrontPageTracked()) FrontPage.update(this)
            emptyPage.shown("tab")
        }
        // Replaces Hotwire's own reselect listener (it clears the tab): AddFlow.reselect - back to the root, else the page's
        // re-tap link or the top (F9, F11)
        findViewById<BottomNavigationView>(R.id.bottom_nav).setOnItemReselectedListener { item ->
            val tab = tabs[item.itemId]
            if (tab.configuration.name in emptying) return@setOnItemReselectedListener
            val navigator = delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.navigator
            navigator?.reselect(tab.configuration.startLocation) { startOverInFront(tab, navigator) }
        }

        // Quick actions (long press on the icon) and a link or quick action that launched the app
        // (docs/features/mobile-apps/links-and-quick-actions.md)
        AppShortcuts.publish(this)
        // Not when restored, and not when started again from Recents: that relaunch carries the old intent, and a
        // sign-in link opened twice says "already used" (review S6)
        // A tapped push that launched the app the same way (the old push must not open again either)
        if (savedInstanceState == null && intent.flags and Intent.FLAG_ACTIVITY_LAUNCHED_FROM_HISTORY == 0) {
            if (!openLiveCard(intent, openedAt)) openPush(intent)
            openIncoming(intent)
            openWidget(intent)
        }
        // A phone that stopped the app by force took the lock screen cards with it
        if (savedInstanceState == null) LiveCards.of(this).restore()
        // Only in a build with -Pmsp.sentryTestHooks=true (crash-reporting.md "As built")
        CrashReporting.testHook(this, intent)

        WebViewVersionCompatibility.displayUpdateDialogIfOutdated(
            activity = this,
            requiredVersion = WebViewInfo.REQUIRED_WEBVIEW_VERSION
        )
    }

    // A start-over put off while the activity could not navigate: the tab that reported, and whether it was a sign-out
    private var resetPendingReporter: String? = null
    private var resetPendingSignedOut = false

    override fun onStart() {
        // The system may have changed the configuration while the app was behind, without telling the activity
        AppLanguage.keep(this)
        RenderProcessWatch.cameToFront()
        super.onStart()
        sideMenu?.onStart()
        sideMenu?.refreshUnseen()
        // Back in front: the tab in front's page brings itself up to date (ShownAgain) - never the hidden tabs' pages
        if (::bottomNavigationController.isInitialized) tellShownAgain(bottomNavigationController.currentTab)
        resetPendingReporter?.let { reporter ->
            val signedOut = resetPendingSignedOut
            resetPendingReporter = null
            resetPendingSignedOut = false
            startOtherTabsOver(reporter, signedOut)
        }
        // Tab restarts put off while the activity could not navigate (TabStartOver.Poll.DEFER)
        val deferred = deferredStartOver.toMap()
        deferredStartOver.clear()
        deferred.forEach { (name, thens) ->
            tabs.firstOrNull { it.configuration.name == name }?.let { tab -> startOver(tab) { thens.forEach { it() } } }
        }
        // An account-switch drop put off while the app was away (whenFrontSettled)
        startOverHandler.post { resumeAccountDrop(bottomNavigationController.currentTab) }
        // Tab preload goes on in the foreground only
        preloadPlan.onForeground()?.let { schedulePreload(it) }
        // Back online: the page in front tries again by itself; back in front: so does one showing "No connection"
        // while the phone is online (ConnectionReturn)
        connectionWatch.start()
        if (::bottomNavigationController.isInitialized) {
            startOverHandler.post { retryWhenOnline(bottomNavigationController.currentTab) }
        }
    }

    // The screen in front watches for a page that does not move under the finger (DeadScroll) - it only looks, the
    // touch goes on as always. A sheet or the drawer is a window of its own: never seen here
    override fun dispatchTouchEvent(event: MotionEvent): Boolean {
        if (::bottomNavigationController.isInitialized) {
            (delegate.currentNavigator?.currentDestination as? MspWebFragment)?.takeIf { it.isResumed }?.deadScroll?.onTouch(event)
        }
        return super.dispatchTouchEvent(event)
    }

    override fun onStop() {
        connectionWatch.stop()
        preloadHandler.removeCallbacksAndMessages(null)
        preloadPlan.onBackground()
        RenderProcessWatch.leftFront()
        super.onStop()
    }

    override fun onDestroy() {
        startOverHandler.removeCallbacksAndMessages(null)
        preloadHandler.removeCallbacksAndMessages(null)
        sideMenu?.onDestroy()
        super.onDestroy()
    }

    override fun onTrimMemory(level: Int) {
        super.onTrimMemory(level)
        // The menu's page goes first when the phone runs short of memory behind the app
        if (level >= android.content.ComponentCallbacks2.TRIM_MEMORY_BACKGROUND) sideMenu?.letGo()
    }

    override fun onResume() {
        super.onResume()
        FrontPage.update(this)
        emptyPage.shown("app")
        // Purchases that completed while the app was away (H row G24) - kept for the paywall's next `connect`;
        // Play's declined-payment messages once per process (H row G26)
        storeBilling?.let { billing ->
            lifecycleScope.launch {
                billing.refreshOwned()
                billing.showInAppMessagesOnce(this@MainActivity)
            }
        }
    }

    override fun onPause() {
        FrontPage.clear()
        emptyPage.stop()
        super.onPause()
    }

    private var shownLanguage: String? = null

    /**
     * The language changed: chosen in the app's menu (AppLanguage), or the phone's while none was ever chosen. The first
     * must not recreate the activity (the tabs' WebViews live in it), so what is already on screen or handed to the system
     * takes the new texts here; every other native text is read when it is shown. The second recreates it, as ever.
     */
    override fun onConfigurationChanged(newConfig: Configuration) {
        // First: AppCompat remembers the language it finds here, and compares the next choice with it
        AppLanguage.keep(this)
        super.onConfigurationChanged(newConfig)
        // The phone turned dark or light (`auto`)
        appLook?.follow()
        val language = resources.configuration.locales[0].language
        if (language == shownLanguage) return
        shownLanguage = language
        sideMenu?.languageChanged()
        if (AppCompatDelegate.getApplicationLocales().isEmpty) {
            recreate()
            return
        }
        val menu = findViewById<BottomNavigationView>(R.id.bottom_nav).menu
        mainTabs().forEachIndexed { index, tab -> if (index < menu.size()) menu.getItem(index).title = tab.title }
        AppShortcuts.publish(this)
        if (PushNotifications.isAvailable(this)) PushNotifications.createChannels(this)
        LiveCardNotifications.createChannels(this)
        StopwatchTileService.rename(this)
        lifecycleScope.launch { redrawWidgets(applicationContext, language) }
    }

    /** The page in front counts for push suppression only while the app is resumed (FrontPage) */
    fun isFrontPageTracked() = lifecycle.currentState.isAtLeast(Lifecycle.State.RESUMED)

    override fun onNewIntent(intent: Intent) {
        val openedAt = System.currentTimeMillis()
        super.onNewIntent(intent)
        // The Custom Tab fallback of social sign-in comes back through the app's custom scheme
        if (nativeSignIn.handleCallbackIntent(intent)) return
        CrashReporting.testHook(this, intent)
        if (!openLiveCard(intent, openedAt)) openPush(intent)
        openIncoming(intent)
        openWidget(intent)
    }

    /** The page that last asked to be told of a tap (LiveCardComponent) */
    var liveCardPage = java.lang.ref.WeakReference<LiveCardComponent>(null)

    /**
     * A tap on the lock screen card or its button, "Start stopwatch" in the quick settings or on the app's icon
     * (docs/features/mobile-apps/lock-screen.md "As built on Android"): opens the page and keeps the moment for it - the page
     * starts or continues the stopwatch, never the app. Only through our non-exported alias, like a push. True = it was one.
     */
    private fun openLiveCard(intent: Intent?, openedAt: Long): Boolean {
        if (intent?.action != LiveCardIntents.ACTION || intent.component?.className != PushNotifications.OPEN_ALIAS) return false
        // Used up: a recreation of the activity must not start it again
        setIntent(Intent(Intent.ACTION_MAIN))

        if (intent.getStringExtra(LiveCardIntents.EXTRA_TAP) == "start") {
            val url = IncomingLinks.shortcutUrl(AppShortcuts.STOPWATCH, BuildConfig.BASE_URL) ?: return true
            val tab = tabFor(url) ?: LiveCardKind.STOPWATCH.tab
            LiveCardTaps.shared.start(intent.getLongExtra(LiveCardIntents.EXTRA_AT, openedAt), tab)
            openInTab(tabs.indexOfFirst { it.configuration.name == tab }, tab, url)
            return true
        }

        val path = PushNotifications.openablePath(intent.component?.className, intent.getStringExtra(PushNotifications.EXTRA_PATH)) ?: return true
        val card = intent.getStringExtra(LiveCardIntents.EXTRA_CARD)
        val continues = card != null && intent.hasExtra(LiveCardIntents.EXTRA_TAP)
        if (card != null && continues) LiveCardTaps.shared.`continue`(card, openedAt, path)

        val url = BuildConfig.BASE_URL + path
        val tab = tabFor(url) ?: (LiveCardKind.of(intent.getStringExtra(LiveCardIntents.EXTRA_KIND)) ?: LiveCardKind.STOPWATCH).tab
        val load = { openInTab(tabs.indexOfFirst { it.configuration.name == tab }, tab, url) }

        // Its page is in front already: nothing to load, the running clock stays as it is - unless it cannot take the
        // "Continue" (it did not ask for taps, or a page of another tab asked after it): then loading it hands it over
        val front = if (delegate.currentNavigator?.isReady() == true) delegate.currentNavigator?.currentDestination?.location else null
        if (LiveCardTaps.leadsTo(path, front)) {
            sideMenu?.close()
            findViewById<View>(R.id.root).post { if (continues && liveCardPage.get()?.offerTap(this) != true) load() }
        } else {
            load()
        }
        return true
    }

    /** The tab the path configuration names for [url] */
    private fun tabFor(url: String): String? = (Hotwire.config.pathConfiguration.properties(url)["tab"] as? String)
        ?.takeIf { name -> tabs.any { it.configuration.name == name } }

    /**
     * A tap on the home-screen widget (docs/features/mobile-apps/widget.md): the community's live feed
     * (`/native/widget/open` redirects to it in the player's language) in the tab the widget names - through the links'
     * routeWhenTabSettled, like a push. The widget only names a tab, never a URL.
     */
    private fun openWidget(intent: Intent?) {
        val tab = CommunityWidgetIntents.takeTab(intent) ?: return
        val show = CommunityWidgetIntents.takeShow(intent)
        val period = CommunityWidgetIntents.takePeriod(intent)
        val index = tabs.indexOfFirst { it.configuration.name == tab }
        if (index < 0) return

        val url = BuildConfig.BASE_URL + CommunityWidgetIntents.openPath(show, period)
        openInTab(index, tab, url)
    }

    /**
     * A tap on a push (docs/features/mobile-apps/push-notifications.md): its page on our site, in the tab the path
     * configuration names for it, else the push's own tab (PushCategory::tab() on the server) - through the links'
     * routeWhenTabSettled, which waits for a tab that was never opened. Only a path on our site, never a URL.
     */
    private fun openPush(intent: Intent?) {
        // Only a tap on our own notification - the non-exported alias - never another app's intent (R3-6)
        val path = PushNotifications.openablePath(
            arrivedVia = intent?.component?.className,
            path = intent?.getStringExtra(PushNotifications.EXTRA_PATH)
        ) ?: return
        val pushTab = intent?.getStringExtra(PushNotifications.EXTRA_TAB)
        // Used up: a recreation of the activity must not open it again
        intent?.removeExtra(PushNotifications.EXTRA_PATH)

        val url = BuildConfig.BASE_URL + path
        val tab = tabFor(url) ?: pushTab
        val index = tabs.indexOfFirst { it.configuration.name == tab }
        if (index < 0 || tab == null) return

        openInTab(index, tab, url)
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

        openInTab(index, tab, url)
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
     * Opens a URL from outside (link, quick action, push, widget) in its tab - IncomingRouting has the why: the tab is
     * selected only when another one is in front (re-selecting the front tab pops it to its root, and that pop raced
     * the routed page into a blank screen), and the URL waits until the tab shows a finished real page.
     */
    private fun openInTab(index: Int, tab: String, url: String) {
        val root = findViewById<View>(R.id.root)
        sideMenu?.close()
        root.post {
            val current = tabs.indexOf(bottomNavigationController.currentTab)
            if (IncomingRouting.needsTabSelection(current, index)) {
                bottomNavigationController.selectTab(index)
            }
            routeWhenTabSettled(root, tab, url, attempt = 0)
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

        when (IncomingRouting.step(
            frontTab = navigator?.configuration?.name,
            targetTab = tab,
            navigatorReady = navigator?.isReady() == true,
            sessionReady = session?.isReady == true,
            progress = session?.webView?.progress ?: 0,
            visitLocation = session?.currentVisit?.location,
            attempt = attempt
        )) {
            IncomingRouting.Step.ROUTE -> navigator?.let { routeIncoming(it, url) }
            IncomingRouting.Step.WAIT -> root.postDelayed({ routeWhenTabSettled(root, tab, url, attempt + 1) }, IncomingRouting.POLL_MS)
            IncomingRouting.Step.DROP -> Unit
        }
    }

    /**
     * Pushed on the settled tab - except a guest's quick action into the Add tab, which replaces the tab's sign-in gate
     * (AddFlow.incomingMove): one gate, with the quick action's words. The tab is settled here (no visit running), the
     * one moment a REPLACE of a visible first screen does not leave it blank in Hotwire Android 1.4.1.
     */
    private fun routeIncoming(navigator: dev.hotwire.navigation.navigator.Navigator, url: String) {
        if (url == IncomingLinks.shortcutUrl(AppShortcuts.STOPWATCH, BuildConfig.BASE_URL)) LiveCardTaps.shared.startSent()
        val atRoot = navigator.isReady() && navigator.isAtStartDestination()
        val move = AddFlow.incomingMove(
            url = url,
            isAddTab = AddFlow.isAddTab(navigator.configuration.startLocation),
            atRoot = atRoot,
            rootIsAddForm = atRoot && navigator.session.webView.url
                ?.let { Hotwire.config.pathConfiguration.properties(it)["add_form"] == true } == true
        )
        if (move == AddFlow.Move.REPLACE) {
            navigator.route(url, dev.hotwire.core.turbo.visit.VisitOptions(action = dev.hotwire.core.turbo.visit.VisitAction.REPLACE))
        } else {
            navigator.route(url)
        }
    }

    /**
     * After a sign-in or sign-out (AuthStateComponent) every tab except the one whose page [reporter] reported starts
     * over from its start URL - the server redirects it to the right page for the new state - the tab in front included
     * (the player may have switched tabs before the report arrived). Which tabs and how: [TabStartOver.plan]. Tabs never
     * opened have nothing to reset; a tab restored after an activity recreation and not selected since is reset too.
     */
    fun startOtherTabsOver(reporter: String, signedOut: Boolean = false) {
        // Navigation is ignored once the state is saved (the player pressed Home while the page finished loading):
        // remember it and run it when the activity is in front again
        if (!canNavigate()) {
            resetPendingReporter = reporter
            resetPendingSignedOut = resetPendingSignedOut || signedOut
            return
        }
        sideMenu?.contentsChanged()

        val current = bottomNavigationController.currentTab
        val plan = TabStartOver.plan(
            tabs = tabs.map { it.configuration.name },
            reporter = reporter,
            front = current.configuration.name,
            signedOut = signedOut
        )
        fun tabNamed(name: String) = tabs.firstOrNull { it.configuration.name == name }

        // Signed out on another tab than Home (the menu sheet is on every tab): the welcome page belongs to Home - go
        // there once Home started over (hidden: a reset of the tab in front stays blank in Hotwire Android 1.4.1), then
        // the tab in front before starts over too (now hidden)
        val home = tabNamed("home")
        if (plan.landAtHome && home != null) {
            startOver(home) {
                // Only when another tab is in front (the player may have gone Home meanwhile): re-selecting the tab in
                // front fires the reselect listener (pop / root tap), like every programmatic selection (IncomingRouting)
                if (IncomingRouting.needsTabSelection(tabs.indexOf(bottomNavigationController.currentTab), tabs.indexOf(home))) {
                    bottomNavigationController.selectTab(tabs.indexOf(home))
                }
                startOverHandler.post { plan.afterHome.mapNotNull(::tabNamed).forEach { startOver(it) } }
            }
        }
        plan.hidden.mapNotNull(::tabNamed).forEach { startOver(it) }
        plan.front?.let(::tabNamed)?.let { startOver(it) }
    }

    /**
     * The tab in front starts over where it is: back to its first screen, which is replaced by the tab's start URL.
     * Not [dev.hotwire.navigation.navigator.Navigator.reset] - in front that leaves the tab blank (Hotwire Android
     * 1.4.1). Its page loads in front: its report counts (not marked as loaded hidden).
     */
    private fun startOverInFront(tab: dev.hotwire.navigation.tabs.HotwireBottomTab, navigator: dev.hotwire.navigation.navigator.Navigator) {
        val name = tab.configuration.name
        loadedHidden -= name
        // One waits there already (two quick reports): it takes the start URL once, after both (TabStartOver.FrontChains)
        if (!frontChains.begin(name)) {
            android.util.Log.d("MspTabStartOver", "$name in front: joins the start-over waiting there")
            return
        }
        val replaceRoot = {
            frontChains.end(name)
            android.util.Log.d("MspTabStartOver", "$name in front: start URL routed (REPLACE)")
            ShellTrail.tabStartedOver(name, inFront = true)
            navigator.route(
                tab.configuration.startLocation,
                dev.hotwire.core.turbo.visit.VisitOptions(action = dev.hotwire.core.turbo.visit.VisitAction.REPLACE)
            )
        }
        // Deeper in: back to the first screen first (its restore visit starts at once). The replace waits until no
        // visit runs there (TabStartOver.frontPoll) - routed during one it leaves the tab blank (walked)
        if (navigator.isReady() && !navigator.isAtStartDestination()) navigator.clearAll()
        pollFrontStartOver(tab, navigator, replaceRoot, attempt = 0)
    }

    private fun pollFrontStartOver(
        tab: dev.hotwire.navigation.tabs.HotwireBottomTab,
        navigator: dev.hotwire.navigation.navigator.Navigator,
        replaceRoot: () -> Unit,
        attempt: Int
    ) {
        val name = tab.configuration.name
        when {
            // The player moved on meanwhile: it starts over hidden instead
            tab != bottomNavigationController.currentTab -> {
                frontChains.end(name)
                startOver(tab)
            }
            !canNavigate() -> {
                frontChains.end(name)
                deferredStartOver.getOrPut(name) { mutableListOf() }
            }
            TabStartOver.frontPoll(
                navigatorReady = navigator.isReady(),
                atFirstScreen = navigator.isReady() && navigator.isAtStartDestination(),
                visitRunning = name in visitsRunning.values,
                sessionReady = navigator.session.isReady,
                progress = navigator.session.webView.progress,
                visitLocation = navigator.session.currentVisit?.location,
                attempt = attempt
            ) == TabStartOver.FrontPoll.ROUTE -> replaceRoot()
            else -> startOverHandler.postDelayed({ pollFrontStartOver(tab, navigator, replaceRoot, attempt + 1) }, TabStartOver.POLL_MS)
        }
    }

    /**
     * Another account signed in over the last one and [navigator]'s page at [location] reported it: the previous
     * account's pages under it go (TabStartOver.previousAccount). Hidden: the tab starts over. In front: once no visit
     * runs there (the reporting page may still be loading) and no sheet is up, back to the first screen - its restore
     * visit loads it as the new account - and, once that settled too, the page in front pushed again on top. A visit is
     * never cut off (TabStartOver.frontPoll's waits), a sheet never closed under the player's fingers (an Auth0-legacy
     * account's "Set a fresh password?" sheet reports the switch), and the drop is never lost: the player leaving the
     * tab or the app puts it off until the tab is in front again (TabStartOver.accountDropWait).
     */
    fun dropPreviousAccountPages(navigator: dev.hotwire.navigation.navigator.Navigator, location: String) {
        val tab = tabs.firstOrNull { it.configuration.name == navigator.configuration.name } ?: return
        if (!isFrontNavigator(navigator)) {
            android.util.Log.d("MspTabStartOver", "previous account's pages in ${tab.configuration.name}: hidden, starts over")
            startOver(tab)
            return
        }
        whenFrontSettled(tab, navigator, atFirstScreen = false) {
            // Decided now, on what is in front now: after a sheet closed, that is the page under it (the sheet's own URL
            // is never pushed again)
            val top = navigator.currentDestination?.location ?: location
            val step = TabStartOver.previousAccount(atFirstScreen = navigator.isAtStartDestination(), inFront = true, location = top)
            android.util.Log.d("MspTabStartOver", "previous account's pages in ${tab.configuration.name}: $step")
            when (step) {
                TabStartOver.PreviousAccount.NOTHING, TabStartOver.PreviousAccount.START_OVER_HIDDEN -> Unit
                TabStartOver.PreviousAccount.CLEAR -> navigator.clearAll()
                TabStartOver.PreviousAccount.CLEAR_THEN_PUSH -> {
                    navigator.clearAll()
                    whenFrontSettled(tab, navigator, atFirstScreen = true) { navigator.route(top) }
                }
            }
        }
    }

    // Account-switch drops put off while their tab was not in front (or the app could not navigate): tab -> the step
    private val accountDropPending = mutableMapOf<String, () -> Unit>()

    /** A put-off account-switch drop of [tab] goes on now that it is in front (tab selected, activity started) */
    private fun resumeAccountDrop(tab: dev.hotwire.navigation.tabs.HotwireBottomTab) {
        accountDropPending.remove(tab.configuration.name)?.invoke()
    }

    /** A sheet or dialog is up over [tab]'s pages (the sign-in sheet, "Set a fresh password?") */
    private fun sheetUp(tab: dev.hotwire.navigation.tabs.HotwireBottomTab): Boolean =
        delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.childFragmentManager?.fragments
            ?.any { it is androidx.fragment.app.DialogFragment } == true

    /**
     * Runs [then] once [tab] is in front with no sheet up and no visit running there (and, with [atFirstScreen], back on
     * its first screen) - TabStartOver.frontPoll's hard and soft waits. A tab not in front, or an activity that cannot
     * navigate, keeps it for later (resumeAccountDrop); a sheet is waited out (TabStartOver.accountDropWait).
     */
    private fun whenFrontSettled(
        tab: dev.hotwire.navigation.tabs.HotwireBottomTab,
        navigator: dev.hotwire.navigation.navigator.Navigator,
        atFirstScreen: Boolean,
        attempt: Int = 0,
        then: () -> Unit
    ) {
        when (TabStartOver.accountDropWait(
            inFront = tab == bottomNavigationController.currentTab,
            canNavigate = canNavigate(),
            sheetUp = sheetUp(tab)
        )) {
            TabStartOver.AccountDropWait.LATER -> {
                accountDropPending[tab.configuration.name] = { whenFrontSettled(tab, navigator, atFirstScreen, 0, then) }
                return
            }
            TabStartOver.AccountDropWait.SHEET -> {
                startOverHandler.postDelayed({ whenFrontSettled(tab, navigator, atFirstScreen, attempt, then) }, TabStartOver.SHEET_POLL_MS)
                return
            }
            TabStartOver.AccountDropWait.GO -> Unit
        }
        val ready = navigator.isReady()
        if (TabStartOver.frontPoll(
                navigatorReady = ready,
                atFirstScreen = !atFirstScreen || (ready && navigator.isAtStartDestination()),
                visitRunning = tab.configuration.name in visitsRunning.values,
                sessionReady = navigator.session.isReady,
                progress = navigator.session.webView.progress,
                visitLocation = navigator.session.currentVisit?.location,
                attempt = attempt
            ) == TabStartOver.FrontPoll.ROUTE
        ) {
            then()
        } else {
            startOverHandler.postDelayed({ whenFrontSettled(tab, navigator, atFirstScreen, attempt + 1, then) }, TabStartOver.POLL_MS)
        }
    }

    // Start-overs in front still waiting for their REPLACE (TabStartOver.FrontChains)
    private val frontChains = TabStartOver.FrontChains()

    // Full-screen pages with a visit (or cold boot) running -> their tab (MspWebFragment): a replace waits for them.
    // Per page, so a page replaced mid-load (its end never reported, MspWebFragment.onDestroy) leaves no stale entry
    private val visitsRunning = mutableMapOf<Any, String>()

    /** A full-screen [page]'s visit or cold boot starts in [navigator]'s tab (MspWebFragment) */
    fun pageVisitStarted(navigator: dev.hotwire.navigation.navigator.Navigator, page: Any) {
        visitsRunning[page] = navigator.configuration.name
    }

    /** A full-screen [page]'s visit completed or failed, or the page is gone (MspWebFragment) */
    fun visitSettled(page: Any) {
        visitsRunning.remove(page)
    }

    // TabStartOver: one poll chain per tab (name -> what runs once it is reset or given up), chains put off while the
    // activity cannot navigate, and the handler whose callbacks die with the activity
    private val startOverHandler = Handler(Looper.getMainLooper())
    private val startingOver = mutableMapOf<String, MutableList<() -> Unit>>()
    private val deferredStartOver = mutableMapOf<String, MutableList<() -> Unit>>()

    // Hidden tabs whose pages are being popped. Hotwire asks "at the first screen?" before it lets go of the WebView, so a
    // second pop overlapping the first would take the first screen too and leave the tab blank
    private val emptying = mutableSetOf<String>()

    /** [clear] pops [name]'s pages and says when it is done; given up after 2 s (a page that never lets go of its WebView) */
    private fun emptyTab(name: String, clear: (done: () -> Unit) -> Unit) {
        if (!emptying.add(name)) return
        startOverHandler.postDelayed({ emptying -= name }, TabStartOver.POLL_MS * TabStartOver.MAX_ATTEMPTS)
        clear { emptying -= name }
    }

    private fun canNavigate() = lifecycle.currentState.isAtLeast(Lifecycle.State.STARTED) && !supportFragmentManager.isStateSaved

    private fun startOver(tab: dev.hotwire.navigation.tabs.HotwireBottomTab, then: () -> Unit = {}) {
        val name = tab.configuration.name
        // A chain already runs for this tab: wait for it
        startingOver[name]?.let { it.add(then); return }

        // Held back after a restore: its old pages must not come back later, so it starts now, to be started over
        if (name in heldTabs) {
            if (hostOf(tab)?.childFragmentManager?.fragments.isNullOrEmpty()) letGo(tab) else preloadTab(name)
        }
        val host = delegate.findNavigatorHost(tab.configuration.navigatorHostId) ?: return then()
        val navigator = host.navigator
        val step = TabStartOver.step(
            navigatorReady = navigator.isReady(),
            // Pages only: an open sheet or dialog is no reason to build a tab never selected
            hasPages = host.childFragmentManager.fragments.any { it !is androidx.fragment.app.DialogFragment },
            inFront = tab == bottomNavigationController.currentTab,
            preloading = name in preloadedTabs
        )
        if (step == TabStartOver.Step.NOTHING) return then()
        if (step == TabStartOver.Step.IN_FRONT) {
            startOverInFront(tab, navigator)
            return then()
        }

        if (step == TabStartOver.Step.BUILD_THEN_RESET) {
            // Restored after an activity recreation, never selected since (TabStartOver): build its graph while hidden
            val front = bottomNavigationController.currentTab
            delegate.setCurrentNavigator(tab.configuration)
            delegate.setCurrentNavigator(front.configuration)
            HeldBack.refreshAll()
        }
        startingOver[name] = mutableListOf(then)
        pollStartOver(tab, navigator, attempt = 0)
    }

    private fun pollStartOver(
        tab: dev.hotwire.navigation.tabs.HotwireBottomTab,
        navigator: dev.hotwire.navigation.navigator.Navigator,
        attempt: Int
    ) {
        val name = tab.configuration.name
        // Me on its way back to its menu (backToTheMenuOnceLeft), or an earlier start-over: after it
        if (name in emptying) {
            startOverHandler.postDelayed({ pollStartOver(tab, navigator, attempt + 1) }, TabStartOver.POLL_MS)
            return
        }
        when (TabStartOver.poll(
            inFront = tab == bottomNavigationController.currentTab,
            canNavigate = canNavigate(),
            navigatorReady = navigator.isReady(),
            attempt = attempt
        )) {
            TabStartOver.Poll.RESET -> {
                // Hidden here (TabStartOver.poll): its pages may still report the old state until it is reloaded
                loadedHidden += name
                ShellTrail.tabStartedOver(name, inFront = false)
                emptyTab(name) { done -> navigator.reset(done) }
                startingOver.remove(name)?.forEach { it() }
            }
            TabStartOver.Poll.IN_FRONT -> {
                // The player tapped it while it waited
                startOverInFront(tab, navigator)
                startingOver.remove(name)?.forEach { it() }
            }
            TabStartOver.Poll.WAIT -> startOverHandler.postDelayed({ pollStartOver(tab, navigator, attempt + 1) }, TabStartOver.POLL_MS)
            TabStartOver.Poll.DEFER -> deferredStartOver.getOrPut(name) { mutableListOf() }.addAll(startingOver.remove(name).orEmpty())
            TabStartOver.Poll.DROP -> startingOver.remove(name)?.forEach { it() }
        }
    }

    // TabPreload: the plan of this activity, its timer (dies with the activity) and the tabs it started
    private var preloadPlan = TabPreload.Plan()
    private val preloadHandler = Handler(Looper.getMainLooper())
    private val preloadedTabs = mutableSetOf<String>()
    private val preloadSelected = mutableSetOf<String>()

    // Restored tabs that wait for the page in front (holdHiddenTabs). Until it is let go the delegate does not know a
    // tab's host: findNavigatorHost() answers null
    private val heldTabs = mutableSetOf<String>()

    private fun hostOf(tab: dev.hotwire.navigation.tabs.HotwireBottomTab) =
        supportFragmentManager.findFragmentById(tab.configuration.navigatorHostId) as? dev.hotwire.navigation.navigator.NavigatorHost

    /**
     * After an activity recreation (Android ended the app behind another one, a new font size) every tab comes back with its
     * pages and would load them at once, the page in front among them. The hidden ones stay below "started" - no view, no
     * visit - until the page in front has rendered (TabPreload lets them go one by one) or the player opens them.
     * The limit is saved with the host, so the tab in front gets its own back: it may have been held the last time.
     */
    private fun holdHiddenTabs(front: Int) {
        val transaction = supportFragmentManager.beginTransaction()
        tabs.forEachIndexed { index, tab ->
            val host = hostOf(tab) ?: return@forEachIndexed
            transaction.setMaxLifecycle(host, if (index == front) Lifecycle.State.RESUMED else Lifecycle.State.CREATED)
            if (index != front) heldTabs += tab.configuration.name
        }
        transaction.commitNow()

        val home = tabs.first { it.configuration.name == TabPreload.HOME }
        preloadPlan = TabPreload.Plan(TabPreload.afterRestore(homeHasPages = hostOf(home)?.childFragmentManager?.fragments?.isNotEmpty() == true))
    }

    /** A held tab starts now: its host registers with the delegate, which builds its graph when it is the current one */
    private fun letGo(tab: dev.hotwire.navigation.tabs.HotwireBottomTab) {
        if (!heldTabs.remove(tab.configuration.name)) return
        val host = hostOf(tab) ?: return
        // State loss is no loss here: every restore sets the limits anew
        supportFragmentManager.beginTransaction().setMaxLifecycle(host, Lifecycle.State.RESUMED).commitNowAllowingStateLoss()
    }

    /** Whether [navigator] belongs to the tab in front (selected), whatever its readiness */
    fun isFrontNavigator(navigator: dev.hotwire.navigation.navigator.Navigator): Boolean =
        ::bottomNavigationController.isInitialized &&
            navigator.configuration.name == bottomNavigationController.currentTab.configuration.name

    // Tabs whose current load the app started while they were hidden - TabPreload, a start-over (AuthStateTracker.counts)
    private val loadedHidden = mutableSetOf<String>()

    /** A visit (or cold boot) starts in [navigator]'s tab - a page, a sheet (MspWebFragments): in front, the tab is the player's again */
    fun visitStarted(navigator: dev.hotwire.navigation.navigator.Navigator) {
        if (isFrontNavigator(navigator)) loadedHidden -= navigator.configuration.name
    }

    /** The player went from [left] to [shown]: Me goes back to its menu while it is hidden (MeTab) */
    private fun backToTheMenuOnceLeft(left: dev.hotwire.navigation.tabs.HotwireBottomTab, shown: dev.hotwire.navigation.tabs.HotwireBottomTab) {
        val navigator = delegate.findNavigatorHost(left.configuration.navigatorHostId)?.navigator?.takeIf { it.isReady() } ?: return
        if (!MeTab.asks(left = left.configuration.name, shown = shown.configuration.name, atMenu = navigator.isAtStartDestination())) return
        navigator.session.webView.evaluateJavascript(MeTab.QUESTION) { answer ->
            if (!MeTab.goesBackToTheMenu(answer, inFront = isFrontNavigator(navigator), canNavigate = canNavigate())) return@evaluateJavascript
            // A start-over is on it already (a sign-out)
            if (MeTab.NAME in startingOver || MeTab.NAME in emptying) return@evaluateJavascript
            // The menu loads hidden, by the app's own doing (AuthStateTracker.counts)
            loadedHidden += MeTab.NAME
            emptyTab(MeTab.NAME) { done -> navigator.clearAll(done) }
        }
    }

    /**
     * Tells the page of [tab] that it is shown again (ShownAgain): only that tab's page - the WebViews of the hidden tabs
     * stay `visible` to their pages, so the page cannot tell by itself
     */
    private fun tellShownAgain(tab: dev.hotwire.navigation.tabs.HotwireBottomTab) {
        val host = delegate.findNavigatorHost(tab.configuration.navigatorHostId) ?: return
        val webView = runCatching { host.navigator.session.webView }.getOrNull() ?: return
        webView.evaluateJavascript(ShownAgain.SCRIPT, null)
    }

    /** Whether a report of a page in [navigator]'s tab counts - not one the app loaded in a hidden tab by itself, nor the menu's page */
    fun reportCounts(navigator: dev.hotwire.navigation.navigator.Navigator): Boolean = navigator.configuration.name != SideMenu.NAME && AuthStateTracker.counts(
        inFront = isFrontNavigator(navigator),
        appLoadedHidden = navigator.configuration.name in loadedHidden
    )

    /** A page rendered (MspWebFragment): one in the tab in front starts / resumes the tab preload */
    fun pageRendered(navigator: dev.hotwire.navigation.navigator.Navigator) {
        if (!isFrontNavigator(navigator)) return
        emptyPage.shown("visit")
        preloadPlan.onFrontRendered()?.let { schedulePreload(it) }
    }

    // A loaded page that still shows only white (EmptyPage)
    private val emptyPage by lazy {
        EmptyPage.Watch(this) { by ->
            if (!::bottomNavigationController.isInitialized) return@Watch null
            (delegate.currentNavigator?.currentDestination as? MspWebFragment)?.shownPage(by)
        }
    }

    private fun schedulePreload(delayMs: Long) {
        preloadHandler.postDelayed({ runPreload() }, delayMs)
    }

    private fun runPreload() {
        val tick = preloadPlan.tick { name ->
            val tab = tabs.firstOrNull { it.configuration.name == name }
            val host = tab?.let { hostOf(it) }
            if (tab == null || host == null) {
                TabPreload.Step.SKIP
            } else {
                TabPreload.step(
                    inFront = tab == bottomNavigationController.currentTab,
                    started = name !in heldTabs && (host.navigator.isReady() || host.childFragmentManager.fragments.isNotEmpty()),
                    canNavigate = canNavigate(),
                    frontShowsError = (delegate.currentNavigator?.currentDestination as? ShowsErrorScreen)?.showsErrorScreen == true
                )
            }
        }
        tick.load?.let { preloadTab(it) }
        tick.nextDelayMs?.let { schedulePreload(it) }
    }

    /**
     * A preloaded tab first selected while it shows the error screen (the hidden load failed - offline then): it tries
     * again at once, as "Try again" would, instead of showing the old failure - true when it did
     */
    private fun retryFailedPreload(name: String): Boolean {
        if (name !in preloadedTabs || !preloadSelected.add(name)) return false
        val tab = tabs.firstOrNull { it.configuration.name == name } ?: return false
        val page = delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.navigator?.currentDestination
        if ((page as? ShowsErrorScreen)?.showsErrorScreen == true) {
            (page as? dev.hotwire.navigation.fragments.HotwireWebFragment)?.refresh(displayProgress = true)
            return true
        }
        return false
    }

    // The phone's network while the activity is started (ConnectionReturn): back online, the tab in front tries again
    private val connectionWatch by lazy {
        ConnectionWatch(this) {
            if (::bottomNavigationController.isInitialized && canNavigate()) retryWhenOnline(bottomNavigationController.currentTab, online = true)
        }
    }

    /**
     * The page in front in [tab] (a sheet over it included) tries again when it shows "No connection" (or "too slow")
     * and the phone is online - never a hidden tab's page: that one waits until it is shown (ConnectionReturn)
     */
    private fun retryWhenOnline(
        tab: dev.hotwire.navigation.tabs.HotwireBottomTab,
        online: Boolean = connectionWatch.isOnline(),
        // The tab-selected listener runs before the controller's current tab is the new one
        selected: Boolean = false
    ) {
        if (!selected && tab != bottomNavigationController.currentTab) return
        val page = delegate.findNavigatorHost(tab.configuration.navigatorHostId)?.navigator?.currentDestination as? ShowsErrorScreen ?: return
        if (page.retryWhenOnline(online)) {
            android.util.Log.d("MspConnection", "${tab.configuration.name}: tries again (online)")
        }
    }

    /**
     * Loads a hidden tab's start location: its navigation graph built as selecting it would do it, the tab in front
     * selected again at once - nothing on screen changes (the hosts' visibility is the bottom bar's, untouched).
     */
    private fun preloadTab(name: String) {
        val tab = tabs.firstOrNull { it.configuration.name == name } ?: return
        val front = bottomNavigationController.currentTab
        preloadedTabs += name
        loadedHidden += name
        delegate.setCurrentNavigator(tab.configuration)
        letGo(tab)
        delegate.setCurrentNavigator(front.configuration)
        HeldBack.refreshAll()
    }

    /** Back on another tab's first page (BackToHome): Home as it was left, a page opened there included */
    private fun goHome() {
        val home = tabs.indexOfFirst { it.configuration.name == BackToHome.HOME }
        if (IncomingRouting.needsTabSelection(tabs.indexOf(bottomNavigationController.currentTab), home)) {
            bottomNavigationController.selectTab(home)
        }
    }

    /** The top bar's logo goes Home (TopBar.kt): that tab, back on its first screen (the Hub) */
    fun selectTabNamed(name: String) {
        val index = tabs.indexOfFirst { it.configuration.name == name }
        if (index < 0) return
        if (IncomingRouting.needsTabSelection(tabs.indexOf(bottomNavigationController.currentTab), index)) {
            bottomNavigationController.selectTab(index)
        }
        if (name in emptying) return
        delegate.findNavigatorHost(tabs[index].configuration.navigatorHostId)?.navigator?.takeIf { it.isReady() }?.clearAll()
    }

    /** The Profile tab's icon = the signed-in player's picture (TopBar.kt ProfileTabAvatar) */
    fun showProfileAvatar(signedIn: Boolean, avatarUrl: String?, initials: String?) {
        val index = tabs.indexOfFirst { it.configuration.name == "profile" }
        if (index < 0) return
        ProfileTabAvatar.apply(this, findViewById(R.id.bottom_nav), index, signedIn, avatarUrl, initials)
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putInt(SELECTED_TAB, tabs.indexOf(bottomNavigationController.currentTab))
    }

    override fun navigatorConfigurations() =
        if (BuildConfig.SIDE_MENU) tabs.navigatorConfigurations + SideMenu.configuration else tabs.navigatorConfigurations

    private val storeBilling get() = (application as MspApplication).storeBilling

    private companion object {
        const val SELECTED_TAB = "selected_tab"
    }
}
