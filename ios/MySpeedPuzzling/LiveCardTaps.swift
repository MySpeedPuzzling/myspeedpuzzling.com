import HotwireNative
import UIKit

/// A tap on the card or a start from outside the app: opens its page and hands the noted moment to it, once
/// (lock-screen.md "The bridge component `live-card`").
@MainActor
final class LiveCardTaps {
    static let shared = LiveCardTaps()

    private var desk = LiveCardTapDesk()

    /// Set by SceneController once the tabs exist
    weak var tabBarController: HotwireTabBarController?

    /// A tap on the card or its button
    func open(_ contexts: Set<UIOpenURLContext>) -> Bool {
        let now = Date()
        guard let link = contexts.lazy.compactMap({ LiveCardLink(url: $0.url) }).first else { return false }
        guard let url = LiveCardPath.url(link.path, baseURL: Environment.baseURL) else { return true }
        let tab = LiveCardTapDesk.tab(kind: link.kind)
        if link.continues {
            desk.put(LiveCardTap(action: .continue, id: link.id, atMs: now.milliseconds), page: url)
            deliver(orOpen: url, tab: tab)
        } else {
            go(to: url, tab: tab)
        }
        return true
    }

    /// A start noted by the intent (StartStopwatchIntent), looked for whenever the app comes to the front
    func openNotedStart() {
        guard tabBarController != nil, UIApplication.shared.applicationState != .background,
              let tap = StartTapStore.take(), tap.isFresh(at: Date()),
              let url = IncomingLinks.shortcutURL(type: IncomingLinks.shortcutTypePrefix + "stopwatch", baseURL: Environment.baseURL) else { return }
        desk.put(tap, page: nil)
        deliver(orOpen: url, tab: LiveCardTapDesk.tab(kind: "stopwatch"))
    }

    /// For the page that asks (`connect`, `tap`)
    func take(for page: URL?) -> LiveCardTap? {
        desk.take(for: page, now: Date())
    }

    /// The answer never reached the page
    func putBack(_ tap: LiveCardTap, page: URL?) {
        desk.put(tap, page: tap.action == .continue ? page : nil)
    }

    private func deliver(orOpen url: URL, tab: String) {
        Task {
            if await LiveCardComponent.giveTap() {
                SideMenu.shared?.close()
            } else {
                go(to: url, tab: tab)
            }
        }
    }

    private func go(to url: URL, tab: String) {
        guard let controller = tabBarController else { return }
        // Already there: not a second copy of the page over it. It takes a waiting tap when it connects
        if let front = LiveCardComponent.pageInFront(of: controller), LiveCardTapDesk.samePage(front, url) {
            SideMenu.shared?.close()
            return
        }
        controller.openIncoming(url, fallbackTab: tab)
    }
}

/// The one tap that waits for its page (LiveCardTapsTests)
struct LiveCardTapDesk {
    private var waiting: (tap: LiveCardTap, page: URL?)?

    /// - page: the only page that may have it; nil = any page that stays (`isFinal`)
    mutating func put(_ tap: LiveCardTap, page: URL?) {
        waiting = (tap, page)
    }

    /// Out of the desk with it: a tap is given once
    mutating func take(for page: URL?, now: Date) -> LiveCardTap? {
        guard let waiting else { return nil }
        guard waiting.tap.isFresh(at: now) else {
            self.waiting = nil
            return nil
        }
        if let only = waiting.page {
            guard let page, Self.samePage(only, page) else { return nil }
        } else if !Self.isFinal(page) {
            return nil
        }
        self.waiting = nil
        return waiting.tap
    }

    /// The start opens /native/shortcut/stopwatch, which redirects: Turbo shows the answer under that address first and then
    /// visits the real one. The page in between would start it and be gone, the one that stays would show 0:00
    private static func isFinal(_ page: URL?) -> Bool {
        guard let page else { return false }
        return page.pathComponents.dropFirst().first != "native"
    }

    /// By the path alone: a page may have got a query on its way
    static func samePage(_ one: URL, _ other: URL) -> Bool {
        one.host == other.host && trimmed(one.path) == trimmed(other.path)
    }

    /// Where a page opens that the path configuration names no tab for: the stopwatch where its quick action does, a round
    /// where its push does (PushCategory::tab())
    static func tab(kind: String) -> String {
        kind == "stopwatch" ? "add" : "home"
    }

    private static func trimmed(_ path: String) -> String {
        path.count > 1 && path.hasSuffix("/") ? String(path.dropLast()) : path
    }
}
