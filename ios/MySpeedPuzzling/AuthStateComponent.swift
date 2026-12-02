import HotwireNative
import UIKit

/// Signed in or not, as the page in front of the player was rendered (docs/features/mobile-apps/native-chrome.md,
/// web: assets/controllers/native_auth_state_controller.js). Every tab has its own WebView, so after signing out the
/// other tabs would keep the old account's pages: when the state differs from the last one heard, every other tab
/// starts over from its start URL (`onChange`, SceneController). The first report after launch is only the baseline.
final class AuthStateComponent: BridgeComponent {
    override class var name: String { "auth-state" }

    /// Set by SceneController: start the other tabs over.
    @MainActor static var onChange: (() -> Void)?

    @MainActor private static var lastKnown: Bool?

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: StateData = message.data() else { return }

        Task { @MainActor in
            if Self.record(signedIn: data.signedIn) {
                Self.onChange?()
            }
        }
    }

    /// Remembers the state; true when it changed (not for the first report).
    @MainActor static func record(signedIn: Bool) -> Bool {
        defer { lastKnown = signedIn }
        guard let lastKnown else { return false }
        return lastKnown != signedIn
    }

    struct StateData: Decodable {
        let signedIn: Bool
    }
}
