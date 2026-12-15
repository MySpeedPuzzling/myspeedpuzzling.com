import Foundation
import Network
import UIKit

/// "No connection" goes away by itself once the connection is back (docs/features/mobile-apps/native-chrome.md "Back
/// online", Known issue #9): before, every tab that showed the error screen kept it until its own "Try again". Now the
/// page in front tries again when the phone is online again, and a tab showing the error tries again when it is shown
/// (tab selected, the app back in front) while the phone is online - what "Try again" does, at most once per occasion.
/// Only for the failures a connection can fix (no connection, too slow): a missing or refused page, a server error and
/// the site's protection stay until the player acts. Never a loop: a try that fails shows the screen again and waits for
/// the next occasion. Mirrors android/.../ConnectionReturn.kt.
enum ConnectionReturn {
    /// Whether an error screen of `kind` may try again by itself once the phone is online
    static func retries(_ kind: ErrorKind?) -> Bool {
        kind == .offline || kind == .timeout
    }

    /// Whether a page tries again now: it shows the error screen of a kind a connection can fix, no try of its own runs
    /// yet, and the phone is online
    static func shouldRetry(showsError: Bool, kind: ErrorKind?, retrying: Bool, online: Bool) -> Bool {
        showsError && retries(kind) && !retrying && online
    }

    /// Wait after the network is back before trying (a fresh Wi-Fi's DNS and routes settle)
    static let settle: TimeInterval = 0.6

    /// The phone's last known state: `report` says when it came back - offline before, online now. The first report is
    /// the starting point only (the app coming to the foreground has its own occasion).
    struct State {
        private var online: Bool?

        mutating func report(_ isOnline: Bool) -> Bool {
            let cameBack = online == false && isOnline
            online = isOnline
            return cameBack
        }

        /// Unknown counts as online: a try that fails only shows the screen again
        var isOnline: Bool { online != false }
    }
}

/// Watches the phone's network path (NWPathMonitor) for the app's lifetime and runs `onBack` on the main queue once it is
/// satisfied again and stayed so for `ConnectionReturn.settle`.
@MainActor
final class ConnectionWatch {
    private let monitor = NWPathMonitor()
    private var state = ConnectionReturn.State()
    private var pending: DispatchWorkItem?
    var onBack: (() -> Void)?

    var isOnline: Bool { state.isOnline }

    /// The same for the error screen (LoadReason.swift)
    private(set) static var isPhoneOnline = true

    func start() {
        monitor.pathUpdateHandler = { [weak self] path in
            let online = path.status == .satisfied
            DispatchQueue.main.async { self?.report(online) }
        }
        monitor.start(queue: DispatchQueue(label: "com.myspeedpuzzling.connection"))
    }

    private func report(_ online: Bool) {
        Self.isPhoneOnline = online
#if DEBUG
        // The walks: a simulator is as online as its Mac
        if UserDefaults.standard.bool(forKey: "MSPProbeOffline") { Self.isPhoneOnline = false }
#endif
        if state.report(online) {
            pending?.cancel()
            let work = DispatchWorkItem { [weak self] in self?.onBack?() }
            pending = work
            DispatchQueue.main.asyncAfter(deadline: .now() + ConnectionReturn.settle, execute: work)
        } else if !online {
            // Gone again before it settled
            pending?.cancel()
            pending = nil
        }
    }
}

/// The pages showing the error screen and how to try them again (SceneController.visitableDidFailRequest): the error
/// screen's own "Try again" - Hotwire's retry handler, then the screen goes
@MainActor
final class FailedPages {
    private struct Entry {
        weak var page: UIViewController?
        let kind: ErrorKind
        let retry: () -> Void
        var retrying = false
    }

    private var entries: [ObjectIdentifier: Entry] = [:]

    func failed(_ page: UIViewController, kind: ErrorKind, retry: @escaping () -> Void) {
        prune()
        entries[ObjectIdentifier(page)] = Entry(page: page, kind: kind, retry: retry)
    }

    /// Pages that left their stack go: Hotwire's retry handler holds its page, so `page` alone would never clear
    private func prune() {
        entries = entries.filter { $0.value.page?.navigationController != nil }
    }

    /// The page rendered (its visit, or the player's own "Try again"): nothing to try again
    func rendered(_ page: UIViewController) {
        entries[ObjectIdentifier(page)] = nil
    }

    /// Tries `page` again when it still shows a failure a connection can fix and the phone is online - true when it did
    @discardableResult
    func retry(_ page: UIViewController?, online: Bool) -> Bool {
        prune()
        guard let page, var entry = entries[ObjectIdentifier(page)], entry.page === page else { return false }
        guard ConnectionReturn.shouldRetry(showsError: ErrorScreen.isShown(on: page), kind: entry.kind, retrying: entry.retrying, online: online) else {
            return false
        }
        entry.retrying = true
        entries[ObjectIdentifier(page)] = entry
        entry.retry()
        return true
    }
}
