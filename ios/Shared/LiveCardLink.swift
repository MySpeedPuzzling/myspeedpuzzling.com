import Foundation

/// Where a tap on the card goes: `com.myspeedpuzzling.app:/live-card/<open|continue>?path=…&id=…&kind=…`. The widget
/// extension makes it, the app reads it (LiveCardTaps). iOS hands it to our own app only, the scheme is not registered;
/// the path is checked all the same, like a push's.
struct LiveCardLink: Equatable {
    /// The button says "Continue": its moment is handed to the page
    let continues: Bool
    let path: String
    let id: String
    let kind: String

    private static let scheme = "com.myspeedpuzzling.app"
    private static let openPath = "/live-card/open"
    private static let continuePath = "/live-card/continue"

    /// A tap on the card itself just opens its page
    init(card: LiveCard) {
        self.init(card: card, continues: false)
    }

    init(buttonOf card: LiveCard) {
        self.init(card: card, continues: card.continues)
    }

    private init(card: LiveCard, continues: Bool) {
        self.continues = continues
        path = card.path
        id = card.id
        kind = card.kind
    }

    var url: URL? {
        var components = URLComponents()
        components.scheme = Self.scheme
        components.path = continues ? Self.continuePath : Self.openPath
        components.queryItems = [
            URLQueryItem(name: "path", value: path),
            URLQueryItem(name: "id", value: id),
            URLQueryItem(name: "kind", value: kind),
        ]
        return components.url
    }

    init?(url: URL) {
        guard url.scheme == Self.scheme, url.host == nil,
              let components = URLComponents(url: url, resolvingAgainstBaseURL: false),
              [Self.openPath, Self.continuePath].contains(components.path) else { return nil }
        func value(_ name: String) -> String? {
            components.queryItems?.first { $0.name == name }?.value.flatMap { $0.isEmpty ? nil : $0 }
        }
        guard let path = value("path"), let id = value("id"), let kind = value("kind") else { return nil }
        continues = components.path == Self.continuePath
        self.path = path
        self.id = id
        self.kind = kind
    }
}
