import HotwireNative
import UIKit

/// Bridge component "live-card" (docs/features/mobile-apps/lock-screen.md "The bridge component `live-card`"). The page sends
/// `connect`, `show`, `end` and `secret`, and leaves `tap` and `token` here to be answered whenever there is something
/// (Hotwire keeps the last message of each event, and the page keeps its callback).
///
/// A page the app loaded in a hidden tab by itself does not speak, as for `auth-state`: it may come from before a sign-in,
/// a sign-out or a stop.
final class LiveCardComponent: BridgeComponent {
    override class var name: String { "live-card" }

    @MainActor private static let open = NSHashTable<LiveCardComponent>.weakObjects()

    override func onReceive(message: Message) {
        // Before anything waits: the order in which the page sent them
        let show: ShowData? = message.event == "show" ? Self.read(message.jsonData) : nil
        let end: EndData? = message.event == "end" ? Self.read(message.jsonData) : nil
        let secret: SecretData? = message.event == "secret" ? Self.read(message.jsonData) : nil
        Task { @MainActor in
            Self.open.add(self)
            let speaks = TabStartOver.reportCounts(self.page)
            switch message.event {
            case "connect":
                await self.answerConnect(speaks: speaks)
            case "tap":
                if speaks { _ = await self.giveTap() }
            case "token":
                if speaks { LiveCardTokens.shared.handOver() }
            case "show":
                if speaks, let show { LiveCards.shared.show(show.card, tapped: show.tapped ?? false) }
            case "end":
                if speaks, let end { LiveCards.shared.end(id: end.id) }
            case "secret":
                if speaks, let secret { LiveCardTokens.shared.keep(secret: secret.secret) }
            default:
                break
            }
        }
    }

    /// A page may connect while it still slides in, not in front yet: its tap waited until now
    override func onViewDidAppear() {
        Task { @MainActor in _ = await self.giveTap() }
    }

    @MainActor private var page: UIViewController? { delegate?.destination as? UIViewController }
    @MainActor private var pageURL: URL? { (delegate?.destination as? Visitable)?.currentVisitableURL }
    @MainActor private var isInFront: Bool { (page as? MspWebViewController)?.isInFront ?? false }

    @MainActor private func answerConnect(speaks: Bool) async {
        let url = pageURL
        let tap = speaks && isInFront ? LiveCardTaps.shared.take(for: url) : nil
        let told = try? await reply(to: "connect", with: ConnectReply(allowed: LiveCards.shared.allowed, tap: tap))
        if told != true, let tap { LiveCardTaps.shared.putBack(tap, page: url) }
    }

    /// True when a waiting tap reached this page
    @MainActor private func giveTap() async -> Bool {
        guard isInFront, receivedMessage(for: "tap") != nil else { return false }
        let url = pageURL
        guard let tap = LiveCardTaps.shared.take(for: url) else { return false }
        guard (try? await reply(to: "tap", with: tap)) == true else {
            LiveCardTaps.shared.putBack(tap, page: url)
            return false
        }
        return true
    }

    /// The waiting tap to the page in front, if that page takes taps
    @MainActor static func giveTap() async -> Bool {
        for component in open.allObjects where await component.giveTap() { return true }
        return false
    }

    /// A token to an open page of a signed-in player: the one in front, else one under a sheet or in another tab
    @MainActor static func give(_ message: LiveCardTokens.Message) async -> Bool {
        let asking = open.allObjects.filter { $0.receivedMessage(for: "token") != nil && TabStartOver.reportCounts($0.page) }
        for component in asking.sorted(by: { $0.isInFront && !$1.isInFront }) {
            if (try? await component.reply(to: "token", with: message)) == true { return true }
        }
        return false
    }

    @MainActor static func pageInFront(of controller: HotwireTabBarController) -> URL? {
        guard let page = controller.activeNavigator.activeNavigationController.topViewController as? MspWebViewController, page.isInFront else { return nil }
        return page.currentVisitableURL
    }

    /// With the plain decoder ActivityKit uses for a push, so both ways read a card the same
    nonisolated static func read<T: Decodable>(_ json: String) -> T? {
        try? JSONDecoder().decode(T.self, from: Data(json.utf8))
    }

    struct ShowData: Decodable {
        let card: LiveCard
        let tapped: Bool?
    }

    struct EndData: Decodable {
        let id: String
    }

    struct SecretData: Decodable {
        let secret: String?
    }

    struct ConnectReply: Encodable {
        let allowed: Bool
        let tap: LiveCardTap?

        func encode(to encoder: Encoder) throws {
            var container = encoder.container(keyedBy: CodingKeys.self)
            try container.encode(allowed, forKey: .allowed)
            try container.encode(tap, forKey: .tap)
        }

        private enum CodingKeys: String, CodingKey { case allowed, tap }
    }
}
