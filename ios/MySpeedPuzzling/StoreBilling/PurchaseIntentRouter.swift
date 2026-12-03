import HotwireNative
import UIKit

/// App Store-initiated purchases (StoreKit 2 `PurchaseIntent`: a promoted subscription bought from the App Store page,
/// docs/features/mobile-apps/store-billing-bridge.md "Outside the page"). The app never buys the intent's product
/// itself: a purchase must carry a signed-in player's appAccountToken, which only the paywall page has. So an intent only
/// opens `/native/membership/open?plan=…` in the Profile tab; the server sends a guest to sign in first and a signed-in
/// player to the membership page (the paywall with that plan chosen, or the status page while the store switch is off),
/// where the player buys through the `store-subscription` component as always.
@MainActor
final class PurchaseIntentRouter {
    static let shared = PurchaseIntentRouter()

    /// NativeMembershipOpenController on the server; compiled into the app - never rename.
    nonisolated static let openPath = "native/membership/open"
    nonisolated static let tab = "profile"

    private var pending: URL?
    private var sceneObserver: NSObjectProtocol?

    /// The URL an intent for `productId` opens: the plan only for one of our products, else the membership page alone.
    nonisolated static func url(productId: String, baseURL: URL) -> URL {
        let url = baseURL.appendingPathComponent(openPath)
        guard let plan = StoreSubscriptionContract.plan(of: productId),
              var components = URLComponents(url: url, resolvingAgainstBaseURL: false) else {
            return url
        }
        components.queryItems = [URLQueryItem(name: "plan", value: plan)]
        return components.url ?? url
    }

    func open(productId: String) {
        pending = Self.url(productId: productId, baseURL: Environment.baseURL)
        openPending()
    }

    /// The listener starts at launch, before the scene and its tabs exist: an intent that launched the app waits for
    /// the scene to become active.
    private func openPending() {
        guard let url = pending else { return }
        guard let controller = Self.tabBarController() else {
            if sceneObserver == nil {
                sceneObserver = NotificationCenter.default.addObserver(forName: UIScene.didActivateNotification, object: nil, queue: .main) { _ in
                    MainActor.assumeIsolated { PurchaseIntentRouter.shared.openPending() }
                }
            }
            return
        }
        pending = nil
        if let sceneObserver {
            NotificationCenter.default.removeObserver(sceneObserver)
            self.sceneObserver = nil
        }
        controller.openIncoming(url, fallbackTab: Self.tab)
    }

    private static func tabBarController() -> HotwireTabBarController? {
        UIApplication.shared.connectedScenes
            .compactMap { $0 as? UIWindowScene }
            .flatMap(\.windows)
            .lazy
            .compactMap { $0.rootViewController as? HotwireTabBarController }
            .first
    }
}
