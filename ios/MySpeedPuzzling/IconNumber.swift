import HotwireNative
import UserNotifications

/// Bridge component "icon-number" (docs/features/mobile-apps/push-notifications.md "The number on the iPhone's icon"): only a
/// name. This app can take the number away again, so the site may send one with a push message.
final class IconNumberCapability: BridgeComponent {
    override class var name: String { "icon-number" }

    override func onReceive(message: Message) {}
}

/// The number on the app's icon: unread messages and news, the two counts of the top bar. Set at every report of the counts,
/// also an unchanged one: a push message may have put another number there while the app was away.
@MainActor
enum IconNumber {
    /// Pure: signed out = none; nil = nobody has said yet, the icon stays as it is
    nonisolated static func number(signedIn: Bool?, counts: [String: Int]) -> Int? {
        if signedIn == false { return 0 }
        let known = ["messages", "notifications"].compactMap { counts[$0] }
        return known.isEmpty ? nil : known.reduce(0) { $0 + max($1, 0) }
    }

    private static var signedIn: Bool?

    /// For the tests
    static var write: (Int) -> Void = { UNUserNotificationCenter.current().setBadgeCount($0) }

    static func heard(signedIn: Bool) {
        self.signedIn = signedIn
        show()
    }

    static func show() {
        guard let number = number(signedIn: signedIn, counts: NavBadgeStore.shared.counts) else { return }
        write(number)
    }
}
