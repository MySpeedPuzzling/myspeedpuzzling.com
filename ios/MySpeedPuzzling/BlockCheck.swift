import Foundation
import HotwireNative
import WebKit

/// "Blocked by the site's protection" (docs/features/mobile-apps/native-chrome.md): the site's edge sometimes answers a
/// page with its own response instead of the page - a refusal (403), a check a person can pass (an HTTP 200 page with a
/// Turnstile widget and no Turbo, which Hotwire reports as "Turbo not present") or a limit (429). Hotwire hands the
/// shell only the status code, so after such a failure the shell sends ONE extra request for the same page and reads
/// what answered it. Nothing here gets past the protection: the request is an ordinary one, blocked like any other.
enum BlockKind: String, Equatable {
    /// A check a person passes once per network (the site's IP-bound check page): Verify opens it in a plain web view
    case captcha
    /// A check whose pass is a cookie of this app's web views (shared cookie store): Verify as well
    case challenge
    /// The edge refuses this network for now
    case banned
    /// The site's bot protection refuses this request
    case blocked
    /// Too many requests from this network in a short time
    case limited

    var canVerify: Bool {
        self == .captcha || self == .challenge
    }
}

/// What answered the extra request, as far as the shell can tell without any knowledge of the protection's rules.
struct BlockReport: Equatable {
    let kind: BlockKind
    /// The bot protection's own short reason (`X-Blocked-Reason`), passed on verbatim to support - never interpreted
    let reason: String?
    /// The public address the block page shows, when it shows one (no outside service is ever asked)
    let ip: String?
    let status: Int
}

enum BlockClassifier {
    /// The header the edge's CrowdSec bouncer can name its remediation in (`ban` / `captcha`)
    static let remediationHeader = "x-msp-remediation"
    /// The header the site's bot protection puts on every page it answers itself
    static let reasonHeader = "x-blocked-reason"

    /// Which failures are worth the extra request: a refusal (401/403) and a page that loaded without Turbo. A 429 is a
    /// limit by itself (`limitReport`), and another request would only add to the count.
    static func shouldProbe(statusCode: Int?, turboMissing: Bool) -> Bool {
        turboMissing || statusCode == 401 || statusCode == 403
    }

    static func limitReport(statusCode: Int?) -> BlockReport? {
        statusCode == 429 ? BlockReport(kind: .limited, reason: nil, ip: nil, status: 429) : nil
    }

    /// `headers` with lowercased names. Positive signals first (the headers each layer sends), the page's shape last.
    static func classify(status: Int, headers: [String: String], body: String) -> BlockReport? {
        let remediation = headers[remediationHeader]?.trimmingCharacters(in: .whitespaces).lowercased()
        let reason = headers[reasonHeader].flatMap(sanitizedReason)
        let hasReason = headers[reasonHeader] != nil

        func report(_ kind: BlockKind) -> BlockReport {
            BlockReport(kind: kind, reason: reason, ip: publicAddress(inPage: body), status: status)
        }

        if remediation == "ban" { return report(.banned) }
        if remediation == "captcha" { return report(.captcha) }

        if hasReason {
            if status == 429 { return report(.limited) }
            return hasTurnstileWidget(body) ? report(.challenge) : report(.blocked)
        }

        if status == 429 { return report(.limited) }
        // The site's own pages (a real 403, a page whose script failed) are never a block
        if isSitePage(body) { return nil }
        if status == 200 && hasTurnstileWidget(body) { return report(.captcha) }
        // An HTML refusal that is neither the site's page nor the bot protection's: the edge's ban page
        if status == 403 && looksLikeHTML(body) { return report(.banned) }

        return nil
    }

    /// Every layout the apps visit carries this meta (NativeSnapshotCacheTest); no edge page does
    static func isSitePage(_ body: String) -> Bool {
        body.contains("name=\"turbo-cache-control\"")
    }

    static func hasTurnstileWidget(_ body: String) -> Bool {
        body.contains("cf-turnstile")
    }

    static func looksLikeHTML(_ body: String) -> Bool {
        let start = body.prefix(512).lowercased()
        return start.contains("<!doctype html") || start.contains("<html")
    }

    /// A short token, as the header is meant to be read by people - anything else is dropped
    static func sanitizedReason(_ value: String) -> String? {
        let trimmed = value.trimmingCharacters(in: .whitespaces)
        guard !trimmed.isEmpty, trimmed.count <= 64,
              trimmed.unicodeScalars.allSatisfy({ CharacterSet.alphanumerics.contains($0) || "_-.:".unicodeScalars.contains($0) }),
              trimmed.allSatisfy(\.isASCII) else { return nil }
        return trimmed
    }

    /// The address a block page prints for the visitor (the page's visible text only - no styles, scripts or tags)
    static func publicAddress(inPage body: String) -> String? {
        var text = body
        for pattern in ["<style[\\s\\S]*?</style>", "<script[\\s\\S]*?</script>", "<!--[\\s\\S]*?-->", "<[^>]*>"] {
            text = text.replacingOccurrences(of: pattern, with: " ", options: [.regularExpression, .caseInsensitive])
        }

        if let range = text.range(of: "(?<![0-9.])(?:[0-9]{1,3}\\.){3}[0-9]{1,3}(?![0-9.])", options: .regularExpression) {
            let candidate = String(text[range])
            if candidate.split(separator: ".").allSatisfy({ (Int($0) ?? 256) <= 255 }) { return candidate }
        }

        var searchRange = text.startIndex..<text.endIndex
        while let range = text.range(of: "(?<![0-9A-Fa-f:])[0-9A-Fa-f:]{3,39}(?![0-9A-Fa-f:])", options: .regularExpression, range: searchRange) {
            let candidate = String(text[range])
            if isIPv6(candidate) { return candidate.lowercased() }
            searchRange = range.upperBound..<text.endIndex
        }

        return nil
    }

    static func isIPv6(_ value: String) -> Bool {
        guard value.contains(":"), value.filter({ $0 == ":" }).count >= 2 else { return false }
        var address = in6_addr()
        return value.withCString { inet_pton(AF_INET6, $0, &address) } == 1
    }

    /// The page the extra request asks for: the failed page on our own site, without its query (a link's token stays
    /// out of a second request); any other host → the site's root
    static func probeURL(for pageURL: URL?, baseURL: URL) -> URL {
        guard let pageURL,
              pageURL.host?.lowercased() == baseURL.host?.lowercased(),
              pageURL.scheme == baseURL.scheme,
              var components = URLComponents(url: pageURL, resolvingAgainstBaseURL: false) else {
            return baseURL
        }
        components.query = nil
        components.fragment = nil
        return components.url ?? baseURL
    }
}

/// The extra request. Same identity as the app's other native requests (the visit-error beacon): the app's user agent
/// (`Hotwire.config.userAgent`), the WebView's cookies for the site, an HTML Accept and the device's languages - so it
/// is judged like the page load it repeats. GET (a check page answers only that), redirects not followed (a redirect
/// came from the site itself), 8 s at most. One at a time: tabs failing together share it.
final class BlockProbe: NSObject, URLSessionTaskDelegate {
    static let shared = BlockProbe()

    private var waiting: [(BlockReport?) -> Void] = []
    private var lastBlock: (report: BlockReport, at: Date)?
    private lazy var session = URLSession(configuration: .ephemeral, delegate: self, delegateQueue: .main)

    /// Calls back on the main queue: a report, or nil when the failure was not a block (or the check failed)
    func check(pageURL: URL?, completion: @escaping (BlockReport?) -> Void) {
        dispatchPrecondition(condition: .onQueue(.main))

        // A block is the network's, not the page's: a second tab failing right after reuses it
        if let lastBlock, Date().timeIntervalSince(lastBlock.at) < 5 {
            completion(lastBlock.report)
            return
        }

        waiting.append(completion)
        guard waiting.count == 1 else { return }

        let url = BlockClassifier.probeURL(for: pageURL, baseURL: Environment.baseURL)
        WKWebsiteDataStore.default().httpCookieStore.getAllCookies { [weak self] cookies in
            self?.send(url: url, cookies: cookies)
        }
    }

    /// After Verify or a retry: the next failure is checked afresh
    func forget() {
        lastBlock = nil
    }

    private func send(url: URL, cookies: [HTTPCookie]) {
        var request = URLRequest(url: url, cachePolicy: .reloadIgnoringLocalAndRemoteCacheData, timeoutInterval: 8)
        request.httpMethod = "GET"
        request.httpShouldHandleCookies = false
        request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
        request.setValue("text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8", forHTTPHeaderField: "Accept")
        request.setValue(Self.acceptLanguage(Locale.preferredLanguages), forHTTPHeaderField: "Accept-Language")
        let matching = cookies.filter { Self.cookie($0, matches: url) }
        if let header = HTTPCookie.requestHeaderFields(with: matching)["Cookie"] {
            request.setValue(header, forHTTPHeaderField: "Cookie")
        }

        session.dataTask(with: request) { [weak self] data, response, _ in
            var report: BlockReport?
            if let http = response as? HTTPURLResponse {
                var headers: [String: String] = [:]
                for (name, value) in http.allHeaderFields {
                    if let name = name as? String, let value = value as? String { headers[name.lowercased()] = value }
                }
                let body = data.map { String(decoding: $0.prefix(524_288), as: UTF8.self) } ?? ""
                report = BlockClassifier.classify(status: http.statusCode, headers: headers, body: body)
            }
            self?.finish(report)
        }.resume()
    }

    private func finish(_ report: BlockReport?) {
        if let report { lastBlock = (report, Date()) }
        let callbacks = waiting
        waiting = []
        callbacks.forEach { $0(report) }
    }

    // A redirect is the site's own answer: it is returned as is
    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse,
                    newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }

    static func cookie(_ cookie: HTTPCookie, matches url: URL) -> Bool {
        guard let host = url.host?.lowercased() else { return false }
        let domain = cookie.domain.lowercased()
        let bare = domain.hasPrefix(".") ? String(domain.dropFirst()) : domain
        let domainMatches = host == bare || host.hasSuffix("." + bare)
        let pathMatches = url.path.isEmpty || url.path.hasPrefix(cookie.path)
        let notExpired = cookie.expiresDate.map { $0 > Date() } ?? true
        return domainMatches && pathMatches && notExpired && (!cookie.isSecure || url.scheme == "https")
    }

    /// "cs-CZ, en;q=0.9, …" - like the WebView's own header
    static func acceptLanguage(_ languages: [String]) -> String {
        let tags = languages.prefix(5)
        guard !tags.isEmpty else { return "en" }
        return tags.enumerated().map { index, tag in
            index == 0 ? tag : "\(tag);q=\(String(format: "%.1f", max(0.1, 1.0 - Double(index) * 0.1)))"
        }.joined(separator: ", ")
    }
}

/// The e-mail to support (Value\SupportContact::EMAIL on the server): a localized first line, then the details support
/// needs in plain English - nothing the player did not see or could not delete before sending.
enum SupportMail {
    static let address = "support@myspeedpuzzling.com"

    static func details(report: BlockReport?, pageURL: URL?, platform: String, appVersion: String, now: Date) -> String {
        var lines = ["App: \(platform) \(appVersion)"]
        if let report {
            lines.append("Block: \(report.kind.rawValue)")
            lines.append("Status: \(report.status)")
            if let reason = report.reason { lines.append("Reason: \(reason)") }
            if let ip = report.ip { lines.append("IP: \(ip)") }
        }
        if let path = pageURL?.path, !path.isEmpty { lines.append("Page: \(path)") }
        let formatter = ISO8601DateFormatter()
        formatter.formatOptions = [.withInternetDateTime]
        lines.append("Time: \(formatter.string(from: now))")
        return lines.joined(separator: "\n")
    }

    static func url(subject: String, intro: String, details: String) -> URL? {
        URL(string: "mailto:\(address)?subject=\(encode(subject))&body=\(encode(intro + "\n\n" + details + "\n"))")
    }

    /// RFC 6068: everything but the unreserved characters percent-encoded (a space is %20, never "+")
    static func encode(_ value: String) -> String {
        var unreserved = CharacterSet(charactersIn: "abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789")
        unreserved.insert(charactersIn: "-._~")
        return value.addingPercentEncoding(withAllowedCharacters: unreserved) ?? ""
    }
}

/// A page without Turbo is reported at once instead of after 30 s: Hotwire iOS 1.3.1's turbo.js waits
/// `TURBO_LOAD_TIMEOUT` (30 s) for Turbo before it reports "Turbo not present" - with the edge's check page that was a
/// blank spinner for half a minute before the blocked screen. Once a page in the main frame has loaded, has no Turbo
/// and is not one of the site's pages (the meta every layout the apps visit has), this calls the same
/// `turboNative.pageLoadFailed()` the timeout calls. A page of the site is never touched (its meta is in the HTML head).
/// Pinned by BlockCheckTests (Hotwire's script must still have that function).
enum TurboLessPage {
    static let source = """
        (function () {
          if (window.top !== window) return;
          function check() {
            if (window.Turbo || window.Turbolinks) return;
            if (document.querySelector('meta[name="turbo-cache-control"]')) return;
            if (window.turboNative && typeof window.turboNative.pageLoadFailed === 'function') {
              window.turboNative.pageLoadFailed();
            }
          }
          function later() { setTimeout(check, 1000); }
          if (document.readyState === 'complete') { later(); } else { window.addEventListener('load', later, { once: true }); }
        })();
        """

    static var script: WKUserScript {
        WKUserScript(source: source, injectionTime: .atDocumentEnd, forMainFrameOnly: true)
    }
}
