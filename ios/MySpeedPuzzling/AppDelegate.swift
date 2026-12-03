import HotwireNative
import UIKit
import UserNotifications
import WebKit

@main
final class AppDelegate: UIResponder, UIApplicationDelegate {
    func application(_ application: UIApplication, didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]?) -> Bool {
        UINavigationBar.appearance().scrollEdgeAppearance = .init()
        UITabBar.appearance().scrollEdgeAppearance = .init()
        // The brand colour on bar buttons and the selected tab (the app is light only - UIUserInterfaceStyle)
        UIView.appearance(whenContainedInInstancesOf: [UINavigationBar.self]).tintColor = Brand.primaryUIColor
        UITabBar.appearance().tintColor = Brand.primaryUIColor
        configureHotwire()
        // Before launch ends, so a tap that launched the app reaches it (PushNotifications)
        UNUserNotificationCenter.current().delegate = PushNotifications.shared
        // Renewals, Ask to Buy approvals and interrupted purchases are finished from launch on (H section 15.3).
        // Not while hosting unit tests: StoreKit would connect before the tests' SKTestSession exists
        if Environment.storeBillingEnabled && ProcessInfo.processInfo.environment["XCTestConfigurationFilePath"] == nil {
            StoreKitBilling.shared.startObservingTransactions()
        }
        return true
    }

    func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
        PushNotifications.shared.didRegister(deviceToken: deviceToken)
    }

    func application(_ application: UIApplication, didFailToRegisterForRemoteNotificationsWithError error: Error) {
        PushNotifications.shared.didFailToRegister()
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

        // The site recognises the app by this prefix (src/Services/PlatformDetector.php);
        // Hotwire Native adds "Hotwire Native iOS; Turbo Native iOS; bridge-components: [...]".
        let version = Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"
        Hotwire.config.applicationUserAgentPrefix = "MySpeedPuzzling iOS/\(version);"
        Hotwire.config.backButtonDisplayMode = .minimal
        // The web page starts below the navigation bar and ends above the tab bar instead of running behind them:
        // behind the bars the site's sticky header (search, menu) and the top of every page sat under the bar
        Hotwire.config.defaultViewController = { url in
            let controller = MspWebViewController(url: url)
            controller.edgesForExtendedLayout = []
            return controller
        }
        // Sheets get a close (✕) instead of Hotwire's Done (ModalClose.swift)
        Hotwire.config.showDoneButtonOnModals = false

        // A friendly, localized error screen with "Try again" (ErrorScreen) instead of Hotwire's English one
        Hotwire.config.makeCustomErrorView = { error, handler in
            ErrorScreen(error: error, handler: handler)
        }
        // No Safari-style link preview on a long press: an app's links do not peek
        Hotwire.config.makeCustomWebView = { configuration in
            // Camera previews (the web scanner, the online competition's page and studio) are <video playsinline>; an
            // iPhone's WKWebView honours playsinline only with this on - else the live picture goes full screen
            configuration.allowsInlineMediaPlayback = true
            let webView = WKWebView(frame: .zero, configuration: configuration)
            webView.allowsLinkPreview = false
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
            SystemBrowserComponent.self,
            ShareComponent.self,
            HapticComponent.self,
            PushComponent.self,
            AppSettingsComponent.self,
        ]
        // In-app purchases (store-billing-bridge.md) only in a build with store billing on - `MSP_STORE_BILLING=NO`
        // builds without them, and its user agent must not offer them
        if Environment.storeBillingEnabled {
            components.append(StoreSubscriptionComponent.self)
        }
        Hotwire.registerBridgeComponents(components)
        // Downloads, print sheets and Turbo-less pages go to the system browser (SystemBrowser.swift); the rest as
        // Hotwire does by default
        Hotwire.registerRouteDecisionHandlers([
            SystemBrowserRouteDecisionHandler(),
            AddFlowRouteDecisionHandler(),
            AppNavigationRouteDecisionHandler(),
            SafariViewControllerRouteDecisionHandler(),
            SystemNavigationRouteDecisionHandler(),
        ])
#if DEBUG
        Hotwire.config.debugLoggingEnabled = true
#endif
    }
}
