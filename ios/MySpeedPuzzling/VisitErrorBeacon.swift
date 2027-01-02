import Foundation
import HotwireNative

/// Tells our server that a page failed to load in the app (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP12):
/// the URL, the kind of failure, the HTTP status, the app version (in the user agent). Fire and forget; offline it cannot
/// arrive and is not retried, and a slow server the page has reported itself (native_visit_limit.js, kind `slow_server`).
/// Crashes, hangs and stuck screens go to Sentry instead (CrashReporting.swift, #708); there the failure is a breadcrumb only.
enum VisitErrorBeacon {
    static func send(url: URL, error: HotwireNativeError) {
        let kind = ErrorKind(error)
        guard kind != .offline, kind != .slow,
              var components = URLComponents(url: Environment.baseURL, resolvingAgainstBaseURL: false) else { return }
        components.path = "/native/visit-error"
        guard let endpoint = components.url else { return }

        var request = URLRequest(url: endpoint, timeoutInterval: 10)
        request.httpMethod = "POST"
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue(Hotwire.config.userAgent, forHTTPHeaderField: "User-Agent")
        request.httpBody = try? JSONSerialization.data(withJSONObject: [
            "url": url.absoluteString,
            "kind": kind.rawValue,
            "status": error.statusCode ?? 0,
        ])
        request.httpShouldHandleCookies = false

        URLSession.shared.dataTask(with: request).resume()
    }
}
