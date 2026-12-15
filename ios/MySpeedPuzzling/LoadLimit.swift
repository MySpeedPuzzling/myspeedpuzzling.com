import Foundation

/// No endless loading (docs/features/mobile-apps/native-chrome.md "No endless loading"): a page the server never answers
/// ends in the error screen with "Try again". A web view's first page (the app's start, a tab, a sheet, a reload) is loaded
/// by WebKit, which waits 60 s by default; a page opened from there is Turbo's, limited by the website's
/// assets/native_visit_limit.js.
enum LoadLimit {
    /// Seconds without any data before a load fails as timed out. Not a limit for the whole page: while data arrives the
    /// time starts again, so a slow connection that delivers is never cut off.
    static let silence: TimeInterval = 15

    /// Hotwire's own check of a page whose visit failed in the web view (30 s by default); it then loads the page once more
    static let check: TimeInterval = 8

    static func limited(_ request: URLRequest) -> URLRequest {
        var request = request
        request.timeoutInterval = min(request.timeoutInterval, silence)
        return request
    }
}
