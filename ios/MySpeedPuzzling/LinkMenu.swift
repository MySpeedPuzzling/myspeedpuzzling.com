import HotwireNative
import UIKit

/// Bridge component "link-menu": only a name - the server then lets a long press on a link reach WebKit's context
/// menu (html.native-link-menu, `_native-app.scss`), and UIController answers it with LinkMenu's menu
final class LinkMenuCapability: BridgeComponent {
    override class var name: String { "link-menu" }

    override func onReceive(message: Message) {}
}

/// The long-press link menu (docs/features/mobile-apps/native-chrome.md "Link menu"): a long press on a link to a
/// page lifts the link and shows Open, Copy Link and Share… - the system's context menu with its own haptic, as Mail
/// or Messages do it, never Safari's sheet (no Reading List, no preview of the page).
/// Which links: the page leaves the callout on only for links that are navigations (WebKit asks UIController only for
/// those); this checks the address - http(s) only, and for the app's own site the path configuration's
/// `link_menu: false` (sign-in, secrets, `/native/`, downloads - NativePathConfiguration) - both server-side rules.
enum LinkMenu {
    /// Query parameters of the app's own flow (where Back returns to), never part of an address worth sharing
    static let flowQueryItems: Set<String> = ["return", "return_title"]

    /// Pure (LinkMenuTests): whether a long-pressed link gets the menu
    static func offersMenu(for url: URL, baseURL: URL, linkMenuOff: (URL) -> Bool) -> Bool {
        guard let scheme = url.scheme?.lowercased(), ["http", "https"].contains(scheme), url.host?.isEmpty == false else { return false }
        return isOwnSite(url, baseURL: baseURL) ? !linkMenuOff(url) : true
    }

    /// Pure (LinkMenuTests): the address Copy Link and Share… hand over - a link to the app's own site without the
    /// app's flow parameters; any other link as it is
    static func shareableURL(_ url: URL, baseURL: URL) -> URL {
        guard isOwnSite(url, baseURL: baseURL),
              var components = URLComponents(url: url, resolvingAgainstBaseURL: false),
              let items = components.queryItems else { return url }
        let kept = items.filter { !flowQueryItems.contains($0.name) }
        components.queryItems = kept.isEmpty ? nil : kept
        return components.url ?? url
    }

    static func isOwnSite(_ url: URL, baseURL: URL) -> Bool {
        url.host?.lowercased() == baseURL.host?.lowercased() && url.port == baseURL.port
    }

    /// A link that gets no menu: nothing at all. Handing WebKit nil instead would show its own link menu
    static var none: UIContextMenuConfiguration {
        UIContextMenuConfiguration(identifier: nil, previewProvider: nil) { _ in UIMenu(children: []) }
    }

    /// Open (as a tap would - the navigator's routing), Copy Link, Share… (the system share sheet)
    @MainActor
    static func configuration(for url: URL, open: @escaping (URL) -> Void, share: @escaping (URL) -> Void) -> UIContextMenuConfiguration {
        let shareable = shareableURL(url, baseURL: Environment.baseURL)

        return UIContextMenuConfiguration(identifier: url as NSURL, previewProvider: nil) { _ in
            UIMenu(children: [
                UIAction(title: NSLocalizedString("link_menu.open", comment: "Link menu"), image: UIImage(systemName: "arrow.up.right.square")) { _ in
                    open(url)
                },
                UIAction(title: NSLocalizedString("link_menu.copy", comment: "Link menu"), image: UIImage(systemName: "doc.on.doc")) { _ in
                    UIPasteboard.general.url = shareable
                },
                UIAction(title: NSLocalizedString("link_menu.share", comment: "Link menu"), image: UIImage(systemName: "square.and.arrow.up")) { _ in
                    share(shareable)
                },
            ])
        }
    }
}
