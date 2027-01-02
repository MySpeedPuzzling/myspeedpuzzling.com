package com.myspeedpuzzling.app

import android.app.Application
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeComponentFactory
import com.myspeedpuzzling.app.billing.PlayBillingClientGateway
import com.myspeedpuzzling.app.billing.StoreBilling
import com.myspeedpuzzling.app.billing.StoreSubscriptionComponent
import com.myspeedpuzzling.app.live.LiveCardComponent
import com.myspeedpuzzling.app.live.LiveCardNotifications
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.logging.HotwireLogLevel
import dev.hotwire.core.turbo.config.PathConfiguration
import dev.hotwire.navigation.config.defaultFragmentDestination
import dev.hotwire.navigation.config.registerBridgeComponents
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.config.registerFragmentDestinations
import dev.hotwire.navigation.config.registerRouteDecisionHandlers
import dev.hotwire.navigation.routing.AppNavigationRouteDecisionHandler
import dev.hotwire.navigation.routing.BrowserTabRouteDecisionHandler
import dev.hotwire.navigation.routing.SystemNavigationRouteDecisionHandler

class MspApplication : Application() {
    /** One Play Billing client per process (H section 15.4); null in a library-only build (BuildConfig.STORE_BILLING). */
    val storeBilling: StoreBilling? by lazy {
        if (BuildConfig.STORE_BILLING) StoreBilling(PlayBillingClientGateway(this)) else null
    }

    override fun onCreate() {
        super.onCreate()
        // First, so a crash anywhere after this is reported (crash-reporting.md; release builds - debug only with a DSN)
        CrashReporting.start(this)

        // Pictures shared an hour ago or earlier
        Thread { PictureInbox.removeOld(cacheDir) }.start()

        // The site recognises the app by this prefix (AppUserAgent.kt, src/Services/PlatformDetector.php)
        Hotwire.config.makeCustomWebView = { context -> MspWebView(context) }
        Hotwire.config.applicationUserAgentPrefix = AppUserAgent.prefix(BuildConfig.VERSION_NAME, BuildConfig.VERSION_CODE)
        Hotwire.config.webViewDebuggingEnabled = BuildConfig.DEBUG || BuildConfig.STORE_SHOTS
        Hotwire.config.logger.logLevel = if (BuildConfig.DEBUG) HotwireLogLevel.DEBUG else HotwireLogLevel.NONE
        // Hotwire tells the app of a dead WebView renderer only in its log: reported from there (RenderProcessWatch)
        Hotwire.config.logger = RenderProcessWatch(Hotwire.config.logger)

        // Native features the web asks for by name (assets/native_bridge.js); the names go into the user agent, so
        // the site shows e.g. the social sign-in buttons only to a shell that can run them
        val components = mutableListOf<BridgeComponentFactory<HotwireDestination, BridgeComponent<HotwireDestination>>>(
            BridgeComponentFactory("social-sign-in", ::SocialSignInComponent),
            BridgeComponentFactory("auth-state", ::AuthStateComponent),
            // The personal home-screen widget's token (widget.md "Personal widget")
            BridgeComponentFactory("widget", ::WidgetComponent), // = WidgetComponent.NAME
            // The language chosen in the menu (AppLanguage.kt, native-chrome.md "Choosing the language")
            BridgeComponentFactory("app-language", ::AppLanguageComponent), // = AppLanguageComponent.NAME
            BridgeComponentFactory("button", ::NavButtonComponent),
            BridgeComponentFactory("top-bar", ::TopBarCapability), // = TopBarCapability.NAME
            BridgeComponentFactory("top-bar-lift", ::TopBarLiftCapability), // = TopBarLiftCapability.NAME
            BridgeComponentFactory("nav-badges", ::NavBadgesCapability), // = NavBadgesCapability.NAME
            // ☰ on the left and the menu as a side sheet from the start edge (TopBar.kt, native-chrome.md "Navigation drawer")
            BridgeComponentFactory("nav-drawer", ::NavDrawerCapability), // = NavDrawerCapability.NAME
            BridgeComponentFactory("system-browser", ::SystemBrowserComponent),
            BridgeComponentFactory("share", ::ShareComponent),
            BridgeComponentFactory("haptic", ::HapticComponent),
            BridgeComponentFactory("overlay", ::OverlayComponent), // = OverlayComponent.NAME
            // A window of the page inside a sheet scrolls and closes with Back (OverlayComponent.kt, rc-fixes.md)
            BridgeComponentFactory("sheet-windows", ::SheetWindowsCapability), // = SheetWindowsCapability.NAME
            // Back asks before typed text is lost (LeaveGuardComponent.kt, native-chrome.md "Back over unsaved text")
            BridgeComponentFactory("leave-guard", ::LeaveGuardComponent), // = LeaveGuardComponent.NAME
            // The verb on the button of a question of the page (QuestionButton.kt, native-chrome.md)
            BridgeComponentFactory("question-button", ::QuestionButtonComponent), // = QuestionButtonComponent.NAME
            // The page's name in the bar once its heading is out of sight (PageName.kt, native-chrome.md)
            BridgeComponentFactory("page-name", ::PageNameComponent), // = PageNameComponent.NAME
            BridgeComponentFactory("app-settings", ::AppSettingsComponent), // = AppSettingsComponent.NAME
            // Google Play's rating window after a saved result (ReviewPromptComponent.kt, review-prompt.md)
            BridgeComponentFactory("review-prompt", ::ReviewPromptComponent), // = ReviewPromptComponent.NAME
            // The native search screen (MspSearchFragment, docs/features/site-search.md)
            BridgeComponentFactory("search", ::SearchComponent), // = SearchComponent.NAME
            // The page of a tab shown again hears it from the shell (ShownAgain.kt, native-chrome.md "Fresh when shown again")
            BridgeComponentFactory("shown-again", ::ShownAgainCapability), // = ShownAgainCapability.NAME
            // A link to another tab's start URL switches to that tab (TabLinks.kt, native-chrome.md "Links to a tab")
            BridgeComponentFactory("tab-links", ::TabLinksCapability), // = TabLinksCapability.NAME
            // A long press on a link: Open, Copy link, Share (LinkMenuComponent.kt, native-chrome.md "Link menu")
            BridgeComponentFactory("link-menu", ::LinkMenuComponent), // = LinkMenuComponent.NAME
            // The lists behind ⋯ as Google's sheet (ActionListComponent.kt, action-lists.md "In the apps")
            BridgeComponentFactory("action-list", ::ActionListComponent), // = ActionListComponent.NAME
            // A long press on a picture of the site: Share, Save, Copy image (ImageMenuComponent.kt, native-chrome.md "Image menu")
            BridgeComponentFactory("image-menu", ::ImageMenuComponent), // = ImageMenuComponent.NAME
            // A result's share sheet: Copy image, Save image (ImageActionsComponent.kt, native-chrome.md "Image actions")
            BridgeComponentFactory("image-actions", ::ImageActionsComponent), // = ImageActionsComponent.NAME
            // Pictures straight from the page, several at once (PictureShareComponent.kt, share-studio.md)
            BridgeComponentFactory("picture-share", ::PictureShareComponent), // = PictureShareComponent.NAME
            // The file picker's camera works: the add form's "Take photo" tile (PhotoCamera.kt, docs/features/result-photos.md)
            BridgeComponentFactory("photo-camera", ::PhotoCameraCapability), // = PhotoCameraCapability.NAME
            // The running stopwatch and the round one is in on the lock screen (live/, lock-screen.md)
            BridgeComponentFactory("live-card", ::LiveCardComponent), // = LiveCardComponent.NAME
        )
        // Also without Firebase: the page draws the cards, a push only changes them
        LiveCardNotifications.createChannels(this)
        // In-app purchases (store-billing-bridge.md) only in a build with store billing on - `-Pmsp.storeBilling=false`
        // makes the library-only bundle, whose user agent must not offer them
        if (BuildConfig.STORE_BILLING) {
            components += BridgeComponentFactory("store-subscription", ::StoreSubscriptionComponent) // = StoreBillingContract.COMPONENT_NAME
        }
        // The dark look (AppLook.kt), off until the walk is done: its name makes the site dark
        if (BuildConfig.DARK_LOOK) {
            components += BridgeComponentFactory(AppearanceComponent.NAME, ::AppearanceComponent)
            components += BridgeComponentFactory(PurpleAppearanceCapability.NAME, ::PurpleAppearanceCapability)
        }
        // The menu under the card (SideMenu.kt), off until Jan has said yes to it on his own phone
        if (BuildConfig.SIDE_MENU) {
            components += BridgeComponentFactory(SideMenu.NAME, ::SideMenuCapability)
        }
        // Push notifications only with a Firebase config in the build (google-services.json) - else no push is offered
        if (PushNotifications.isAvailable(this)) {
            components += BridgeComponentFactory("push", ::PushComponent)
            PushNotifications.createChannels(this)
        }

        // Downloads, print sheets and Turbo-less pages go to the system browser (SystemBrowser.kt); the rest as Hotwire
        // does by default. All behind RouteWhenReady: a visit for a navigator without a graph is dropped instead of
        // crashing Hotwire (#707)
        Hotwire.registerRouteDecisionHandlers(
            RouteWhenReadyDecisionHandler(
                listOfNotNull(
                    // First: whatever the menu's page wants opens on the tab in front (SideMenu.kt)
                    if (BuildConfig.SIDE_MENU) SideMenuRouteDecisionHandler() else null,
                    SystemBrowserRouteDecisionHandler(),
                    TabLinksRouteDecisionHandler(),
                    AddFlowRouteDecisionHandler(),
                    AppNavigationRouteDecisionHandler(),
                    BrowserTabRouteDecisionHandler(),
                    SystemNavigationRouteDecisionHandler()
                )
            )
        )
        // Only a shell whose browser has Auth Tab can receive the https callback; the server asks only those for it
        if (NativeSignIn.authTabBrowser(this) != null) {
            components += BridgeComponentFactory(SocialSignInHttpsCapability.NAME, ::SocialSignInHttpsCapability)
        }
        Hotwire.registerBridgeComponents(*components.toTypedArray())

        // Hotwire's web screens with our error screen (MspWebFragments.kt), for the URIs the path configuration serves
        Hotwire.defaultFragmentDestination = MspWebFragment::class
        Hotwire.registerFragmentDestinations(
            MspWebFragment::class,
            MspWebBottomSheetFragment::class,
            MspWebSideSheetFragment::class,
            MspSearchFragment::class
        )

        // Per-URL behaviour (push/modal/refresh) comes from the server, so it changes without a release.
        // The bundled copy is only the first-launch fallback. It is a copy of what the server serves, pinned by
        // tests/Controller/Native/BundledPathConfigurationTest.php (regenerate with UPDATE_BUNDLED_PATH_CONFIGURATION=1).
        Hotwire.loadPathConfiguration(
            context = this,
            location = PathConfiguration.Location(
                assetFilePath = "json/path-configuration.json",
                remoteFileUrl = "${BuildConfig.BASE_URL}/native/path-configuration/android_v1.json"
            )
        )
    }
}
