import HotwireNative
import UIKit

/// Signed in or not, as the page in front of the player was rendered (docs/features/mobile-apps/native-chrome.md,
/// web: assets/controllers/native_auth_state_controller.js). Every tab has its own WebView, so after signing out the
/// other tabs would keep the old account's pages: when the state differs from the last one heard - signed in or out, or
/// another account - every other tab starts over from its start URL (`onChange`, SceneController). The first report
/// after launch is only the baseline.
final class AuthStateComponent: BridgeComponent {
    override class var name: String { "auth-state" }

    /// Set by SceneController: start the other tabs over.
    @MainActor static var onChange: ((_ signedIn: Bool) -> Void)?

    /// Set by SceneController: the Profile tab's icon (TopBar.swift ProfileTabAvatar) - never a reason to reset tabs
    @MainActor static var onAvatar: ((_ signedIn: Bool, _ avatar: String?, _ initials: String?) -> Void)?

    @MainActor private static var lastKnown: Bool?
    @MainActor private static var lastAccount: String?

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: StateData = message.data() else { return }

        Task { @MainActor in
            Self.onAvatar?(data.signedIn, data.avatar, data.initials)
            if Self.record(signedIn: data.signedIn, account: data.account.flatMap { $0.isEmpty ? nil : $0 }) {
                Self.onChange?(data.signedIn)
            }
        }
    }

    /// Remembers the state; true when it changed (not for the first report). Another account counts only when both
    /// reports name one - a page rendered before the server sent `account` names none.
    @MainActor static func record(signedIn: Bool, account: String? = nil) -> Bool {
        let previous = lastKnown
        let previousAccount = lastAccount
        lastKnown = signedIn
        if account != nil || !signedIn { lastAccount = account }

        guard let previous else { return false }
        if previous != signedIn { return true }
        guard signedIn, let account, let previousAccount else { return false }
        return account != previousAccount
    }

    @MainActor static func forget() {
        lastKnown = nil
        lastAccount = nil
    }

    struct StateData: Decodable {
        let signedIn: Bool
        /// The player's id, empty for a guest (the e-mailed sign-in link of another address switches accounts)
        let account: String?
        /// The player's picture and initial for the Profile tab's icon (shells with the top bar)
        let avatar: String?
        let initials: String?
    }
}
