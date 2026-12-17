import UIKit

/// The stuck-screen watchdog (docs/features/mobile-apps/crash-reporting.md "Stuck screen watchdog"): a web screen in
/// front with no rendered page after `limit` seconds of the app in the foreground sends one warning event (CrashReporting
/// `reportStuckScreen`). Not a crash, so no console reports it - the 2026-12-09 "sometimes freezes" reports were a blank
/// screen.
///
/// Counted only while all of these hold: the screen is in the window, it is the top of its stack and nothing is
/// presented over that stack (the screen under a sheet waits), and the app is active. A tab loaded in the background
/// (TabPreload) never appeared, the native search screen is not a `MspWebViewController`: both never count. A sheet's
/// own screen in front counts like any other. A rendered page or an error screen (it has its own visit-error beacon) ends
/// the watch until the screen loads again (Back, a reload - a page under Hotwire's screenshot that never comes is as dead
/// as a blank one); the report ends it for good - at most one per screen instance.
///
/// The clock is pure (StuckScreenTests); `StuckScreenWatch` drives it once a second while the screen is shown.
struct StuckScreenClock: Equatable {
    /// Longer than a slow phone connection needs for a page and its files (18-26 s seen in the reports of pages that came)
    static let limit: TimeInterval = 30
    /// One tick never adds more than this: the app suspended in the background (no ticks) or a frozen main thread is not
    /// time the player looked at the screen
    static let maxStep: TimeInterval = 2

    private(set) var waited: TimeInterval = 0
    private(set) var countingSince: Date?
    /// Ended (rendered, error screen) or reported: does not count until a load starts, after a report never again
    private(set) var isFinished = false
    private(set) var hasReported = false

    /// The conditions at `now`: counts the time since the last update when it was counting then; true once - the
    /// moment to report
    mutating func update(counting: Bool, now: Date) -> Bool {
        guard !isFinished else { return false }
        if let since = countingSince {
            waited += min(max(0, now.timeIntervalSince(since)), Self.maxStep)
        }
        countingSince = counting ? now : nil
        guard waited >= Self.limit else { return false }
        isFinished = true
        hasReported = true
        countingSince = nil
        return true
    }

    /// A load started on the screen: `limit` from now
    mutating func restart() {
        guard !hasReported else { return }
        isFinished = false
        waited = 0
        countingSince = nil
    }

    mutating func finish() {
        isFinished = true
        countingSince = nil
    }
}

/// How far the screen's visit got when it was reported
enum StuckVisitStage: String {
    /// The screen exists (its visit was proposed and accepted) but no visit ever started on it
    case proposed
    /// The visit started: the web view was handed to the screen or the loading state shown
    case started
}

/// Drives a screen's StuckScreenClock (MspWebViewController): a 1 s timer while the screen is shown and unfinished
@MainActor
final class StuckScreenWatch {
    static let tick: TimeInterval = 1

    private var clock = StuckScreenClock()
    private var isShown = false
    private var timer: Timer?
    private var lifecycleObservers: [NSObjectProtocol] = []
    /// In front right now (MspWebViewController: window, top of the stack, nothing presented over it)
    private let isInFront: () -> Bool
    private let report: (_ waited: TimeInterval) -> Void

    init(isInFront: @escaping () -> Bool, report: @escaping (_ waited: TimeInterval) -> Void) {
        self.isInFront = isInFront
        self.report = report
    }

    var isFinished: Bool { clock.isFinished }

    /// A visit of this screen starts (the first one before it appears)
    func loadStarted() {
        clock.restart()
        if isShown { startTimer() }
    }

    func screenAppeared() {
        isShown = true
        startTimer()
    }

    private func startTimer() {
        guard !clock.isFinished, timer == nil else { return }
        // A screen always disappears before it goes (popped, dismissed), which stops the timer; should it not, the
        // timer ends itself on the first tick without its watch
        let timer = Timer(timeInterval: Self.tick, repeats: true) { [weak self] timer in
            guard let self else {
                timer.invalidate()
                return
            }
            MainActor.assumeIsolated { self.evaluate() }
        }
        RunLoop.main.add(timer, forMode: .common)
        self.timer = timer
        // Paused at once when the app leaves the foreground, not only at the next tick
        let center = NotificationCenter.default
        for name in [UIApplication.willResignActiveNotification, UIApplication.didBecomeActiveNotification] {
            lifecycleObservers.append(center.addObserver(forName: name, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.evaluate() }
            })
        }
        evaluate()
    }

    /// Left the screen (another screen pushed, another tab, popped): the time stops, the watch stays for its return
    func screenDisappeared() {
        isShown = false
        _ = clock.update(counting: false, now: Date())
        stopTimer()
    }

    /// A page rendered, or the error screen is shown: nothing to report for this screen any more
    func finish() {
        clock.finish()
        stopTimer()
    }

    private func evaluate() {
        let counting = UIApplication.shared.applicationState == .active && isInFront()
        guard clock.update(counting: counting, now: Date()) else {
            if clock.isFinished { stopTimer() }
            return
        }
        stopTimer()
        report(clock.waited)
    }

    private func stopTimer() {
        timer?.invalidate()
        timer = nil
        lifecycleObservers.forEach(NotificationCenter.default.removeObserver)
        lifecycleObservers = []
    }
}
