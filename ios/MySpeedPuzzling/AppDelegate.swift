import HotwireNative
import UIKit
import UserNotifications
import WebKit

@main
final class AppDelegate: UIResponder, UIApplicationDelegate {
    func application(_ application: UIApplication, didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?) -> Bool {
        // First: a crash anywhere below is reported (CrashReporting.swift, docs/features/mobile-apps/crash-reporting.md)
        CrashReporting.start()
        // The top bar: the page's white in every state and transition, sheets too (TopBar.swift TopBarAppearance); on iOS
        // 26+ a tab's web screens set the system's Liquid Glass bar over it (GlassTopBar.swift, the factory below)
        GlassTopBar.applyAppearance()
        UITabBar.appearance().scrollEdgeAppearance = .init()
        // The brand colour on bar buttons, the tab bar's colours (TabBar.swift)
        UIView.appearance(whenContainedInInstancesOf: [UINavigationBar.self]).tintColor = Palette.barTint
        TabBarStyle.applyAppearance()
        configureHotwire()
        // Pictures shared an hour ago or earlier
        Task.detached(priority: .background) { PictureInbox.removeOld() }
        // Before launch ends, so a tap that launched the app reaches it (PushNotifications)
        UNUserNotificationCenter.current().delegate = PushNotifications.shared
        // Renewals, Ask to Buy approvals and interrupted purchases are finished from launch on (H section 15.3).
        // Not while hosting unit tests: StoreKit would connect before the tests' SKTestSession exists
        if Environment.storeBillingEnabled && ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] == nil {
            StoreKitBilling.shared.startObservingTransactions()
        }
        // The lock screen cards and their tokens - also when a push that started a card launched the app without a screen
        if ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] == nil {
            LiveCards.shared.start()
        }
        // "Start stopwatch" by voice, the Action button or Control Center (StartStopwatchIntent)
        StartStopwatchIntent.noted = { LiveCardTaps.shared.openNotedStart() }
        return true
    }

    func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
        PushNotifications.shared.didRegister(deviceToken: deviceToken)
    }

    func application(_ application: UIApplication, didFailToRegisterForRemoteNotificationsWithError error: Error) {
        PushNotifications.shared.didFailToRegister()
    }

    /// Portrait only on the iPhone (Jan 2026-12-04, docs/features/mobile-apps/native-chrome.md "Portrait only"): the app no
    /// longer turns with the phone - every sheet, the system browser sheets and the camera pages included. Locked here rather
    /// than in Info.plist: App Store upload validation refused a portrait-only UISupportedInterfaceOrientations (commit
    /// 84a54e098), and once the app runs this answer replaces that list.
    func application(_ application: UIApplication, supportedInterfaceOrientationsFor window: UIWindow?) -> UIInterfaceOrientationMask {
        AppOrientation.supported(on: UIDevice.current.userInterfaceIdiom)
    }

    func application(_ application: UIApplication, configurationForConnecting connectingSceneSession: UISceneSession, options: UIScene.ConnectionOptions) -> UISceneConfiguration {
        UISceneConfiguration(name: "Default Configuration", sessionRole: connectingSceneSession.role)
    }

    private func configureHotwire() {
        // Per-URL behaviour (push/modal/refresh) comes from the server, so it changes without a release.
        // The bundled copy is only the first-launch fallback. It is a copy of what the server serves, pinned by
        // tests/Controller/Native/BundledPathConfigurationTest.php (regenerate with UPDATE_BUNDLED_PATH_CONFIGURATION=1).
        Hotwire.loadPathConfiguration(from: [
            .file(Bundle.main.url(forResource: "path-configuration", withExtension: "json")!),
            .server(Environment.baseURL.appendingPathComponent("native/path-configuration/ios_v1.json")),
        ])

        // The site recognises the app by this prefix (AppUserAgent.swift, src/Services/PlatformDetector.php)
        Hotwire.config.applicationUserAgentPrefix = AppUserAgent.current
        Hotwire.config.backButtonDisplayMode = .minimal
        Hotwire.config.redirectResolutionTimeout = LoadLimit.check
        // On iOS 26+ a tab's page runs under the Liquid Glass top bar (GlassTopBar) and the floating glass tab bar
        // (GlassTabBar), told about both by insets, so it starts below the one and ends above the other at rest. Sheets
        // and iOS 17-18 keep the page below the solid top bar; before 26 it also ends above the classic tab bar
        Hotwire.config.defaultViewController = { url in
            let controller = MspWebViewController(url: url)
            let presented = Hotwire.config.pathConfiguration.properties(for: url).context == .modal
            controller.edgesForExtendedLayout = GlassTopBar.extendedEdges(presented: presented)
            if controller.edgesForExtendedLayout.contains(.top) {
                GlassTopBar.apply(to: controller.navigationItem)
            }
            return controller
        }
        // Sheets get a close (✕) instead of Hotwire's Done (ModalClose.swift)
        Hotwire.config.showDoneButtonOnModals = false

        // A friendly, localized error screen with "Try again" (ErrorScreen) instead of Hotwire's English one
        // and, when the site's protection answered instead of the page, a screen that says so (BlockCheck.swift)
        Hotwire.config.makeCustomErrorView = { error, handler in
            ErrorScreen(error: error, pageURL: ErrorScreen.takePendingPageURL(), handler: handler)
        }
        // The app's own web view: inline camera previews, the frame guard, the text size, the link menu's long press
        Hotwire.config.makeCustomWebView = { configuration in
            // Camera previews (the web scanner, the online competition's page and studio) are <video playsinline>; an
            // iPhone's WKWebView honours playsinline only with this on - else the live picture goes full screen
            configuration.allowsInlineMediaPlayback = true
            // Messages to the app only from the page itself - not from an iframe of another site (FrameGuard.swift).
            // Set before Hotwire's Bridge adds its handler (HotwireConfig.makeWebView runs this block first)
            let contentController = FrameGuardedUserContentController()
            contentController.addUserScript(ConfirmHints.script)
            // A page without Turbo (the edge's check page) fails at once, not after Hotwire's 30 s (BlockCheck.swift)
            contentController.addUserScript(TurboLessPage.script)
            contentController.add(ConfirmHints.handler, name: ConfirmHints.handlerName)
            // The strip behind an iPad's top bar dims with the page (TopStrip.swift). The page looks for the handler
            if TopStrip.isNeeded(on: UIDevice.current.userInterfaceIdiom) {
                contentController.add(TopStrip.handler, name: TopStrip.handlerName)
            }
            configuration.userContentController = contentController
            let webView = MspWebView(frame: .zero, configuration: configuration)
            // On for the link menu (LinkMenu.swift): WebKit asks UIController for a context menu only with this on - and
            // only where the page leaves the callout on (`_native-app.scss`: links that go to a page, in a shell with
            // `link-menu`). Every other link keeps the callout off, so no Safari sheet and no page preview anywhere
            webView.allowsLinkPreview = true
            // The page text follows the player's text size (PageTextSize.swift)
            PageTextSize.install(on: webView)
#if DEBUG
            webView.isInspectable = true
#endif
            return webView
        }

        // Native features the web asks for by name (assets/native_bridge.js); the names go into the user agent, so
        // the site shows e.g. the social sign-in buttons only to a shell that can run them
        var components: [BridgeComponent.Type] = [
            SocialSignInComponent.self,
            SocialSignInHttpsCapability.self,
            AuthStateComponent.self,
            NavButtonComponent.self,
            TopBarCapability.self,
            NavBadgesCapability.self,
            SystemBrowserComponent.self,
            ShareComponent.self,
            // A result's share sheet: Copy image, Save image (ImageActionsComponent.swift, native-chrome.md "Image actions")
            ImageActionsComponent.self,
            // Pictures straight from the page, several at once (PictureShareComponent.swift, share-studio.md)
            PictureShareComponent.self,
            HapticComponent.self,
            PushComponent.self,
            AppSettingsComponent.self,
            // The App Store's rating window after a saved result (ReviewPromptComponent.swift, review-prompt.md)
            ReviewPromptComponent.self,
            // The native search screen (SearchScreen, docs/features/site-search.md)
            SearchComponent.self,
            // A link to another tab's start URL switches to that tab (TabLinks.swift, native-chrome.md "Links to a tab")
            TabLinksCapability.self,
            // A long press on a link: Open, Copy Link, Share… (LinkMenu.swift, native-chrome.md "Link menu")
            LinkMenuCapability.self,
            // The My puzzling widget's read-only token (WidgetComponent.swift, widget.md "My puzzling on iOS")
            WidgetComponent.self,
            // The card on the lock screen and in the Dynamic Island (LiveCardComponent.swift, lock-screen.md)
            LiveCardComponent.self,
            // The language chosen in the menu (AppLanguageComponent.swift, native-chrome.md "Choosing the language")
            AppLanguageComponent.self,
            // Back asks before typed text is lost (LeaveGuardComponent.swift, native-chrome.md "Back over unsaved text")
            LeaveGuardComponent.self,
            // The page's name in the bar once its heading is out of sight (PageName.swift, native-chrome.md)
            PageNameComponent.self,
            // The number on the app's icon (IconNumber.swift, push-notifications.md)
            IconNumberCapability.self,
            // The lists behind ⋯ as Apple's menu (ActionListComponent.swift, action-lists.md "In the apps")
            ActionListComponent.self,
        ]
        // In-app purchases (store-billing-bridge.md) only in a build with store billing on - `MSP_STORE_BILLING=NO`
        // builds without them, and its user agent must not offer them
        if Environment.storeBillingEnabled {
            components.append(StoreSubscriptionComponent.self)
        }
        if Environment.darkLookEnabled {
            components.append(AppearanceComponent.self)
            components.append(PurpleAppearanceCapability.self)
        }
        if Environment.sideMenuEnabled {
            components.append(SideMenuCapability.self)
        }
        // The lists behind ⋯ as Apple's menu in a wide window too (ActionListComponent.swift, ipad.md)
        if WideActionListCapability.isNeeded(on: UIDevice.current.userInterfaceIdiom) {
            components.append(WideActionListCapability.self)
        }
        Hotwire.registerBridgeComponents(components)
        // Downloads, print sheets and Turbo-less pages go to the system browser (SystemBrowser.swift); the rest as
        // Hotwire does by default
        Hotwire.registerRouteDecisionHandlers([
            SystemBrowserRouteDecisionHandler(),
            TabLinksRouteDecisionHandler(),
            AddFlowRouteDecisionHandler(),
            QuickActionGateRouteDecisionHandler(),
            AppNavigationRouteDecisionHandler(),
            SafariViewControllerRouteDecisionHandler(),
            SystemNavigationRouteDecisionHandler(),
        ])
#if DEBUG
        Hotwire.config.debugLoggingEnabled = true
#endif
    }
}

/// The orientations the app shows (AppDelegate): on the iPhone portrait only, the button at the bottom; an iPad every one -
/// iPadOS turns the window whatever an app says (docs/features/mobile-apps/ipad.md)
enum AppOrientation {
    static func supported(on idiom: UIUserInterfaceIdiom) -> UIInterfaceOrientationMask {
        idiom == .pad ? .all : .portrait
    }
}
