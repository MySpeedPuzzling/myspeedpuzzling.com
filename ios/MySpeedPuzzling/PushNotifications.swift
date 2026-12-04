import HotwireNative
import UIKit
import UserNotifications

/// Push notifications (docs/features/mobile-apps/push-notifications.md): the OS permission, the APNs device token and
/// what a tap on a push opens. The page asks for all of it through the `push` bridge component (PushComponent) - never
/// at launch. APNs directly, no Firebase SDK.
@MainActor
final class PushNotifications: NSObject {
    static let shared = PushNotifications()

    /// Debug builds (Xcode, simulator) hold sandbox tokens, TestFlight and App Store builds production ones -
    /// the same split as `aps-environment` in project.yml
    #if DEBUG
    static let environment = "sandbox"
    #else
    static let environment = "production"
    #endif

    private static let installationIdKey = "msp.push.installationId"

    private var token: String?
    private var tokenWaiters: [CheckedContinuation<String?, Never>] = []
    private var pendingTap: (path: String, tab: String?)?

    /// Set once the tabs are loaded (SceneController); a tap that came first (cold start) is opened then
    weak var tabBarController: HotwireTabBarController? {
        didSet { openPendingTap() }
    }

    private var settledInstallationId: String?
    /// The Keychain could not be read (not unlocked since the phone started): one id for this run until it can
    private var temporaryInstallationId: String?

    /// One id per installation, made on first use - the server keys the device by it and forgets it on sign-out. Kept
    /// in the Keychain for this device only (InstallationId.swift; the UserDefaults key is the old place, moved once)
    var installationId: String {
        if let settledInstallationId {
            return settledInstallationId
        }
        let resolved = InstallationId.resolve(keychain: InstallationId.Keychain(), defaults: .standard, legacyKey: Self.installationIdKey) {
            temporaryInstallationId ?? UUID().uuidString.lowercased()
        }
        if resolved.settled {
            settledInstallationId = resolved.id
        } else {
            temporaryInstallationId = resolved.id
        }
        return resolved.id
    }

    var appVersion: String {
        Bundle.main.object(forInfoDictionaryKey: "CFBundleShortVersionString") as? String ?? "0"
    }

    func permission() async -> String {
        Self.permission(for: await UNUserNotificationCenter.current().notificationSettings().authorizationStatus)
    }

    /// The OS prompt - shown once; after a "Don't Allow" only the Settings app can change it
    func requestPermission() async -> String {
        _ = try? await UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound, .badge])
        return await permission()
    }

    /// The APNs token, registering for it when needed (once per launch; iOS answers from its cache after the first)
    func deviceToken() async -> String? {
        if let token {
            return token
        }

        return await withCheckedContinuation { continuation in
            tokenWaiters.append(continuation)
            if tokenWaiters.count == 1 {
                UIApplication.shared.registerForRemoteNotifications()
                // No answer at all (no network at the first registration): the page tries again on its next load
                Task { @MainActor in
                    try? await Task.sleep(nanoseconds: 15_000_000_000)
                    self.finishWaiting(with: nil)
                }
            }
        }
    }

    func didRegister(deviceToken: Data) {
        token = deviceToken.map { String(format: "%02x", $0) }.joined()
        finishWaiting(with: token)
    }

    func didFailToRegister() {
        finishWaiting(with: nil)
    }

    /// A tap on a push: its tab, then its page. Only a path on our own site - never a URL a payload hands us.
    func open(userInfo: [AnyHashable: Any]) {
        guard let path = userInfo["path"] as? String, Self.isSafePath(path) else { return }
        pendingTap = (path, userInfo["tab"] as? String)
        openPendingTap()
    }

    static func isSafePath(_ path: String) -> Bool {
        path.hasPrefix("/") && !path.hasPrefix("//") && !path.contains("\\") && path.count < 2048
    }

    static func permission(for status: UNAuthorizationStatus) -> String {
        switch status {
        case .authorized, .provisional, .ephemeral: return "granted"
        case .denied: return "denied"
        default: return "undetermined"
        }
    }

    private func finishWaiting(with token: String?) {
        let waiters = tokenWaiters
        tokenWaiters = []
        waiters.forEach { $0.resume(returning: token) }
    }

    /// Through the links' router (IncomingLinks.swift `openIncoming`): the tab the path configuration names, else the
    /// push's own, and the wait for a tab that was never opened
    private func openPendingTap() {
        guard let controller = tabBarController, let tap = pendingTap,
              let url = URL(string: tap.path, relativeTo: Environment.baseURL)?.absoluteURL,
              url.host == Environment.baseURL.host else { return }
        pendingTap = nil

        controller.openIncoming(url, fallbackTab: tap.tab)
    }
}

extension PushNotifications: UNUserNotificationCenterDelegate {
    // The completion-handler variants on purpose: with the async ones the system completes the tap off the main
    // thread and UIKit aborts (state restoration snapshot) - seen on the simulator 2026-12-02

    /// In the app: show the banner anyway - the page on screen is rarely the one the push is about. Except a chat message
    /// for the conversation the player is reading: it appears in the page live, so no banner and no sound (PushPresentation)
    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        willPresent notification: UNNotification,
        withCompletionHandler completionHandler: @escaping (UNNotificationPresentationOptions) -> Void
    ) {
        let userInfo = notification.request.content.userInfo
        let category = userInfo["category"] as? String
        let path = userInfo["path"] as? String
        DispatchQueue.main.async {
            MainActor.assumeIsolated {
                let onScreen = UIApplication.shared.applicationState == .active
                    ? PushNotifications.shared.tabBarController?.visiblePageURL
                    : nil
                completionHandler(PushPresentation.options(category: category, path: path, visiblePage: onScreen))
            }
        }
    }

    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        didReceive response: UNNotificationResponse,
        withCompletionHandler completionHandler: @escaping () -> Void
    ) {
        let userInfo = response.notification.request.content.userInfo
        let path = userInfo["path"] as? String
        let tab = userInfo["tab"] as? String
        DispatchQueue.main.async {
            MainActor.assumeIsolated {
                var info: [AnyHashable: Any] = [:]
                info["path"] = path
                info["tab"] = tab
                PushNotifications.shared.open(userInfo: info)
            }
            completionHandler()
        }
    }
}

/// What a push that arrives while the app is open shows (review R1-9). Pure, unit-tested (PushPresentationTests).
enum PushPresentation {
    static let full: UNNotificationPresentationOptions = [.banner, .list, .sound]

    /// Nothing for a chat message (`category` messages) of the conversation on screen - the page shows it live, like
    /// Messages and WhatsApp do; it is not kept in the Notification Center either (it has been seen). Everything else
    /// as before. Compared by the conversation's id: the push's path carries the recipient's locale, the page maybe
    /// another one.
    static func options(category: String?, path: String?, visiblePage: URL?) -> UNNotificationPresentationOptions {
        guard category == "messages",
              let pushed = path.flatMap(conversationId(inPath:)),
              let visible = visiblePage.flatMap({ conversationId(inPath: $0.path) }),
              pushed == visible else {
            return full
        }
        return []
    }

    /// `/{locale}/messages/{conversationId}` (the route `conversation_detail`) → the id; nil for any other path
    static func conversationId(inPath path: String) -> String? {
        let parts = path.split(separator: "?", maxSplits: 1).first.map { $0.split(separator: "/", omittingEmptySubsequences: true) } ?? []
        guard parts.count == 3, parts[0].count == 2, parts[1] == "messages", !parts[2].isEmpty else { return nil }
        return String(parts[2]).lowercased()
    }
}

extension HotwireTabBarController {
    /// The page the player is looking at: the top screen of the tab in front - nil while a sheet (the menu, the sign-in
    /// sheet) or an alert covers it
    @MainActor var visiblePageURL: URL? {
        guard presentedViewController == nil else { return nil }
        let navigator = activeNavigator
        guard navigator.rootViewController.presentedViewController == nil,
              let top = navigator.rootViewController.topViewController as? Visitable else { return nil }
        return top.currentVisitableURL
    }
}
