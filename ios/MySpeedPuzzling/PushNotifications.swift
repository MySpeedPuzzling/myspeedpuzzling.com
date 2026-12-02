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

    /// One id per installation, made on first use - the server keys the device by it and forgets it on sign-out
    var installationId: String {
        if let id = UserDefaults.standard.string(forKey: Self.installationIdKey) {
            return id
        }
        let id = UUID().uuidString.lowercased()
        UserDefaults.standard.set(id, forKey: Self.installationIdKey)
        return id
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

    /// In the app: show the banner anyway - the page on screen is rarely the one the push is about
    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter,
        willPresent notification: UNNotification,
        withCompletionHandler completionHandler: @escaping (UNNotificationPresentationOptions) -> Void
    ) {
        completionHandler([.banner, .list, .sound])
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
