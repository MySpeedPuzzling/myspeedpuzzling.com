import HotwireNative
import UIKit
import WidgetKit

/// Bridge component "widget" (docs/features/mobile-apps/widget.md "My puzzling on iOS", web: native_widget_controller.js):
/// every page loaded from the server tells the personal home-screen widgets ("My puzzling", "Puzzlers I follow") the signed-in player's read-only token, or
/// that nobody is signed in. It goes into the Keychain the widget shares (Shared/WidgetAuth.swift); the widget is redrawn
/// only when something changed. The token is never logged: the crash trail keeps a message's component and event only
/// (CrashReporting), and Hotwire writes whole messages in a Debug build alone.
///
/// A page the app loaded in a hidden tab by itself does not speak, as for `auth-state`: it may come from before a sign-in
/// or sign-out finished.
final class WidgetComponent: BridgeComponent {
    override class var name: String { "widget" }

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: TokenData = message.data() else { return }

        Task { @MainActor in
            guard TabStartOver.reportCounts(self.delegate?.destination as? UIViewController) else { return }
            let change = WidgetAuth(store: KeychainWidgetCredentialStore())
                .accept(WidgetAuth.credential(token: data.token, account: data.account))
            if change != .none { PersonalWidget.reload() }
        }
    }

    struct TokenData: Decodable {
        let token: String?
        let account: String?
    }
}

enum PersonalWidget {
    /// Asks WidgetKit for new timelines of My puzzling and Puzzlers I follow; nothing happens for a kind not placed
    static func reload() {
        WidgetKinds.personal.forEach { WidgetCenter.shared.reloadTimelines(ofKind: $0) }
    }
}
