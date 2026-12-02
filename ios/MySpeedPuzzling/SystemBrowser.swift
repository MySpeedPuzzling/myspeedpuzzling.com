import HotwireNative
import UIKit
import WebKit

/// Downloads, print sheets and pages without Turbo open in the system browser (docs/features/mobile-apps/native-chrome.md
/// WP13): the path configuration marks them `open_externally`. Safari has no session of the app, so for anything but
/// the app's own hand-off URLs (`/native/browser/...`) the shell first asks the server for a one-time URL with the
/// WebView's cookies (`POST /native/browser-ticket`) - a signed-in player's export then opens in Safari without signing
/// Safari in. If that fails, the URL itself opens (a guest page, or the browser's own sign-in).
final class SystemBrowserRouteDecisionHandler: RouteDecisionHandler {
    let name = "system-browser"

    func matches(proposal: VisitProposal, configuration: Navigator.Configuration) -> Bool {
        proposal.properties["open_externally"] as? Bool == true && proposal.url.host == configuration.startLocation.host
    }

    func handle(proposal: VisitProposal, configuration: Navigator.Configuration, navigator: Navigating) -> Router.Decision {
        SystemBrowser.open(proposal.url)
        return .cancel
    }
}

/// Bridge component "system-browser": its presence tells the site that this shell opens `open_externally` URLs in the
/// system browser (the site then shows e.g. "Open in browser for offline use"). It takes no messages.
final class SystemBrowserComponent: BridgeComponent {
    override class var name: String { "system-browser" }

    override func onReceive(message: Message) {}
}

enum SystemBrowser {
    static func open(_ url: URL) {
        if url.path.hasPrefix("/native/browser/") {
            UIApplication.shared.open(url)
            return
        }

        Task { @MainActor in
            let ticket = await ticketURL(for: url)
            _ = await UIApplication.shared.open(ticket ?? url)
        }
    }

    @MainActor private static func ticketURL(for url: URL) async -> URL? {
        guard let host = Environment.baseURL.host,
              var components = URLComponents(url: Environment.baseURL, resolvingAgainstBaseURL: false) else { return nil }
        components.path = "/native/browser-ticket"
        guard let endpoint = components.url else { return nil }

        let cookies = await WKWebsiteDataStore.default().httpCookieStore.allCookies().filter { cookie in
            let domain = cookie.domain.hasPrefix(".") ? String(cookie.domain.dropFirst()) : cookie.domain
            return host == domain || host.hasSuffix("." + domain)
        }

        var request = URLRequest(url: endpoint, timeoutInterval: 10)
        request.httpMethod = "POST"
        request.httpShouldHandleCookies = false
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("1", forHTTPHeaderField: "X-MSP-Native")
        request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
        HTTPCookie.requestHeaderFields(with: cookies).forEach { request.setValue($0.value, forHTTPHeaderField: $0.key) }
        request.httpBody = try? JSONSerialization.data(withJSONObject: ["url": url.absoluteString])

        guard let (data, response) = try? await URLSession.shared.data(for: request),
              (response as? HTTPURLResponse)?.statusCode == 200,
              let json = try? JSONSerialization.jsonObject(with: data) as? [String: Any],
              let path = json["url"] as? String,
              path.hasPrefix("/"), !path.hasPrefix("//") else { return nil }

        return URL(string: path, relativeTo: Environment.baseURL)?.absoluteURL
    }
}
