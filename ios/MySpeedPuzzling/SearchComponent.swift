import HotwireNative
import UIKit

/// Bridge component "search" (docs/features/site-search.md, contract in docs/features/mobile-apps/native-chrome.md;
/// web: native_search_controller.js): the web part of the native search screen (SearchScreen). The page sends
/// `connect` once with its texts and whether the scanner is locked for this player; the screen answers by replying to
/// it - the field's text on every change, Search on the keyboard, the scan button. `fill` brings a text the page chose
/// (a recent search, a scanned code) into the field. What the scan button opens (the camera or the members-only modal)
/// is the page's decision, never the shell's.
final class SearchComponent: BridgeComponent {
    override class var name: String { "search" }

    override func onReceive(message: Message) {
        switch message.event {
        case "connect":
            guard let data: SearchBridge.ConnectData = message.data() else { return }
            Task { @MainActor in
                (self.delegate?.destination as? SearchScreen)?.connected(to: self, data: data)
            }
        case "fill":
            guard let data: SearchBridge.FillData = message.data() else { return }
            Task { @MainActor in
                (self.delegate?.destination as? SearchScreen)?.fill(data.query)
            }
        default:
            break
        }
    }

    /// The field changed / Search / scan - a reply to the page's `connect`
    func send(_ reply: SearchBridge.Reply) {
        Task {
            _ = try? await self.reply(to: "connect", with: reply)
        }
    }
}

/// The search screen's decisions, apart from UIKit (SearchBridgeTests)
enum SearchBridge {
    struct ConnectData: Decodable, Equatable {
        let placeholder: String?
        let scanTitle: String?
        let scanLocked: Bool?
        let query: String?
    }

    struct FillData: Decodable {
        let query: String
    }

    struct Reply: Encodable, Equatable {
        let action: String
        let query: String?

        static func query(_ text: String) -> Reply { Reply(action: "query", query: text) }
        static func submit(_ text: String) -> Reply { Reply(action: "submit", query: text) }
        static let scan = Reply(action: "scan", query: nil)
    }

    /// What happens when the page connects: the page started with a text (`?q=`) and the field is still empty - the
    /// field takes it; the person typed before the page was there - the page gets the field's text. Nil = nothing to do.
    enum OnConnect: Equatable {
        case showInField(String)
        case sendToPage(String)
    }

    static func onConnect(fieldText: String, pageQuery: String?) -> OnConnect? {
        let field = normalized(fieldText)
        let page = normalized(pageQuery ?? "")

        if field == page {
            return nil
        }
        if field.isEmpty {
            return .showInField(page)
        }

        return .sendToPage(field)
    }

    /// The text a `fill` puts into the field - nil when the field already says it (no echo, the caret stays)
    static func fillText(current: String, incoming: String) -> String? {
        let text = normalized(incoming)

        return text == normalized(current) ? nil : text
    }

    /// SiteSearch::MAX_LENGTH - the page cuts longer text, so does the field
    static let maxLength = 100

    static func normalized(_ text: String) -> String {
        let collapsed = text.split(whereSeparator: { $0.isWhitespace }).joined(separator: " ")

        return String(collapsed.prefix(maxLength))
    }
}
