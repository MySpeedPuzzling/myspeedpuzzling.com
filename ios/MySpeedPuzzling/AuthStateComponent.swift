import HotwireNative
import UIKit

/// Signed in or not, as the page in front of the player was rendered (docs/features/mobile-apps/native-chrome.md,
/// web: assets/controllers/native_auth_state_controller.js). Every tab has its own WebView, so after signing out the
/// other tabs would keep the old account's pages: when the state differs from the last one heard - signed in or out, or
/// another account - every tab except the one whose page reported starts over from its start URL (`onChange`,
/// SceneController; the tab in front too - the player may have switched tabs before the report). The first report
/// after launch is only the baseline.
///
/// A page the app loaded in a hidden tab by itself (TabPreload, a tab starting over) does not speak - not for the state,
/// not for the Profile tab's picture (`TabStartOver.counts`, #594): it may have been requested before a sign-in or
/// sign-out finished, and its late report would flip the state back. A page that belongs to no tab (detached) neither.
final class AuthStateComponent: BridgeComponent {
    override class var name: String { "auth-state" }

    /// Set by SceneController: start every tab except `reporter` over.
    @MainActor static var onChange: ((_ signedIn: Bool, _ reporter: HotwireTab?) -> Void)?

    /// Set by SceneController: the Profile tab's icon (TopBar.swift ProfileTabAvatar) - never a reason to reset tabs
    @MainActor static var onAvatar: ((_ signedIn: Bool, _ avatar: String?, _ initials: String?) -> Void)?

    @MainActor private static var lastKnown: Bool?
    @MainActor private static var lastAccount: String?

    override func onReceive(message: Message) {
        guard message.event == "connect", let data: StateData = message.data() else { return }

        Task { @MainActor in
            // The tab of this page when its report counts (TabStartOver.reportingTab); without a SceneController (tests)
            // every report counts
            var reporter: HotwireTab?
            if let resolve = TabStartOver.reportingTab {
                guard let page = self.delegate?.destination as? UIViewController, let tab = resolve(page) else { return }
                reporter = tab
            }
            Self.onAvatar?(data.signedIn, data.avatar, data.initials)
            IconNumber.heard(signedIn: data.signedIn)
            // Signed out or somebody else: the lock screen cards go
            LiveCards.shared.heard(signedIn: data.signedIn, account: data.account)
            let change = Self.change(signedIn: data.signedIn, account: data.account.flatMap { $0.isEmpty ? nil : $0 })
            if change != .none {
                Self.onChange?(data.signedIn, reporter)
            }
            // Signed in as someone else (the e-mailed link of another address): the reporting page's own stack holds
            // the previous account's pages under it
            if change == .account, let page = self.delegate?.destination as? UIViewController {
                Self.onAccountSwitch?(page)
            }
        }
    }

    /// Set by SceneController: the reporting page's tab drops the previous account's pages below it
    @MainActor static var onAccountSwitch: ((_ reporterPage: UIViewController) -> Void)?

    enum Change: Equatable {
        /// The first report, or nothing new
        case none
        /// Signed in or out
        case state
        /// Signed in before and after, as another account
        case account
    }

    /// Remembers the state; true when it changed (not for the first report). Another account counts only when both
    /// reports name one - a page rendered before the server sent `account` names none.
    @MainActor static func record(signedIn: Bool, account: String? = nil) -> Bool {
        change(signedIn: signedIn, account: account) != .none
    }

    /// Remembers the state and says what changed (`record`'s rules)
    @MainActor static func change(signedIn: Bool, account: String? = nil) -> Change {
        let previous = lastKnown
        let previousAccount = lastAccount
        lastKnown = signedIn
        if account != nil || !signedIn { lastAccount = account }

        guard let previous else { return .none }
        if previous != signedIn { return .state }
        guard signedIn, let account, let previousAccount else { return .none }
        return account != previousAccount ? .account : .none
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
