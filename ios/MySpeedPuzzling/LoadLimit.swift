import UIKit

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

    /// A second more than the request's own limit, which fails first where iOS keeps to it
    static let firstAnswer = Int(silence) + 1

    static func limited(_ request: URLRequest) -> URLRequest {
        var request = request
        request.timeoutInterval = min(request.timeoutInterval, silence)
        return request
    }
}

/// The app's own limit for the first answer. iOS sends a request nobody answers again (up to three in all), and on iOS 27
/// each of them starts the request's 15 s again: the error screen came after 40 s. Counts seconds with the app open only: a
/// suspended app waited for nothing.
@MainActor
final class AnswerClock {
    private var timer: Timer?
    private var seconds = 0
    private var limit = LoadLimit.firstAnswer
    private var onSilence: (@MainActor () -> Void)?

    var isRunning: Bool { timer != nil }

    func start(limit: Int = LoadLimit.firstAnswer, onSilence: @escaping @MainActor () -> Void) {
        stop()
        self.limit = limit
        self.onSilence = onSilence
        // .common: goes on while the player scrolls
        let timer = Timer(timeInterval: 1, repeats: true) { [weak self] timer in
            MainActor.assumeIsolated {
                guard let self else { return timer.invalidate() }
                self.tick(open: UIApplication.shared.applicationState != .background)
            }
        }
        RunLoop.main.add(timer, forMode: .common)
        self.timer = timer
    }

    func tick(open: Bool) {
        guard isRunning, open else { return }
        seconds += 1
        guard seconds >= limit else { return }
        let silent = onSilence
        stop()
        silent?()
    }

    /// The server sent the browser on: the next address gets the whole time
    func answeredWithARedirect() {
        seconds = 0
    }

    func stop() {
        timer?.invalidate()
        timer = nil
        seconds = 0
        onSilence = nil
    }
}
