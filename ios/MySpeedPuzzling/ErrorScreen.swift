import HotwireNative
import SwiftUI
import UIKit

/// The screen shown when a page cannot be loaded (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP12): a
/// friendly, localized message per kind of failure and "Try again" - instead of Hotwire's English "Error loading page"
/// with the technical description. Installed with `Hotwire.config.makeCustomErrorView` (AppDelegate).
struct ErrorScreen: ErrorPresentableView {
    let error: HotwireNativeError
    let handler: ErrorPresenter.Handler?
    /// The page that failed (SceneController hands it over - Hotwire's factory gets only the error)
    let pageURL: URL?

    /// Set by SceneController right before it presents the error; read once by the factory in AppDelegate
    static var pendingPageURL: URL?

    static func takePendingPageURL() -> URL? {
        defer { pendingPageURL = nil }
        return pendingPageURL
    }

    /// Hotwire hosts the error view in a UIHostingController<AnyView> child of the visitable (ErrorPresenter)
    static func isShown(on viewController: UIViewController) -> Bool {
        viewController.children.contains { $0 is UIHostingController<AnyView> }
    }

    private enum Phase: Equatable {
        case checking
        case plain
        /// Nothing answered: the reason, nil while it is looked for (LoadReason.swift)
        case reason(LoadReason?)
        case blocked(BlockReport)
    }

    @State private var phase: Phase
    @State private var mailFailed = false
    @State private var showsFinding = false

    init(error: HotwireNativeError, pageURL: URL? = nil, handler: ErrorPresenter.Handler?) {
        self.error = error
        self.pageURL = pageURL
        self.handler = handler
        // A refusal or a page without Turbo may be the site's protection answering instead of the page: one extra
        // request tells (BlockCheck.swift). A 429 is a limit by itself.
        if let limit = BlockClassifier.limitReport(statusCode: error.statusCode) {
            _phase = State(initialValue: .blocked(limit))
        } else if BlockClassifier.shouldProbe(statusCode: error.statusCode, turboMissing: error.isTurboMissing) {
            _phase = State(initialValue: .checking)
        } else if ErrorKind(error) == .slow {
            _phase = State(initialValue: .reason(.page))
        } else if ConnectionReturn.retries(ErrorKind(error)) {
            _phase = State(initialValue: .reason(nil))
        } else {
            _phase = State(initialValue: .plain)
        }
    }

    var body: some View {
        Group {
            switch phase {
            case .checking:
                ProgressView()
                    .accessibilityLabel(AppLanguage.text("blocked.checking"))
            case .plain:
                scrolling { plain }
            case .reason(let reason):
                scrolling { reasonView(reason) }
            case .blocked(let report):
                scrolling { blocked(report) }
            }
        }
        .padding(32)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(Color.palette(Palette.page))
        .task {
            // The reason is known already. Never loaded again by itself: the server is slow as it is, the player decides
            if ErrorKind(error) == .slow { return }
            if case .reason = phase { return await findReason() }
            guard phase == .checking else { return }
            let report = await withCheckedContinuation { continuation in
                BlockProbe.shared.check(pageURL: pageURL) { continuation.resume(returning: $0) }
            }
            phase = report.map { .blocked($0) } ?? .plain
        }
        .alert(AppLanguage.text("blocked.mail_failed.title"), isPresented: $mailFailed) {
            Button(AppLanguage.text("blocked.mail_failed.ok"), role: .cancel) {}
        } message: {
            Text(String(format: AppLanguage.text("blocked.mail_failed.message"), SupportMail.address))
        }
    }

    /// Large text sizes need more than a screen: it scrolls, and stays in the middle while it fits
    private func scrolling(@ViewBuilder _ content: () -> some View) -> some View {
        let content = content()
        return GeometryReader { screen in
            ScrollView {
                // 480: a readable line and a button of a sensible width on an iPad; no phone is as wide
                content.frame(maxWidth: 480).frame(maxWidth: .infinity, minHeight: screen.size.height)
            }
            .scrollBounceBehavior(.basedOnSize)
        }
    }

    private var plain: some View {
        let kind = ErrorKind(error)

        return VStack(spacing: 16) {
            Image(systemName: kind.symbol)
                .font(.system(size: 44, weight: .regular))
                .foregroundColor(.palette(Palette.barTint))
                .accessibilityHidden(true)

            Text(kind.title)
                .font(.title2.weight(.semibold))
                .multilineTextAlignment(.center)

            Text(kind.message)
                .font(.body)
                .foregroundColor(.secondary)
                .multilineTextAlignment(.center)

            // Trying again cannot help a missing page or a refused one
            if handler != nil, kind.canRetry {
                primaryButton(AppLanguage.text("error.retry"), action: retry)
                    .padding(.top, 8)
            }
        }
    }

    /// What happened as far as the app can tell, what helps, and always a way to try again
    private func reasonView(_ reason: LoadReason?) -> some View {
        VStack(spacing: 16) {
            Group {
                if let reason {
                    Image(systemName: reason.symbol)
                        .font(.system(size: 44, weight: .regular))
                        .foregroundColor(.palette(Palette.barTint))
                } else {
                    ProgressView().controlSize(.large)
                }
            }
            .frame(height: 52)
            .accessibilityHidden(true)

            Text(AppLanguage.text(reason?.titleKey ?? "error.reason.finding.title"))
                .font(.title2.weight(.semibold))
                .multilineTextAlignment(.center)
                .accessibilityIdentifier("error-reason-\(reason?.rawValue ?? "finding")")

            Text(AppLanguage.text(reason?.messageKey ?? "error.reason.finding.message"))
                .font(.body)
                .foregroundColor(.secondary)
                .multilineTextAlignment(.center)

            VStack(spacing: 12) {
                if handler != nil {
                    primaryButton(AppLanguage.text("error.retry"), action: retry)
                }
                if reason == .page {
                    secondaryButton(AppLanguage.text("blocked.support"), action: reportPage)
                }
            }
            .padding(.top, 8)
        }
        // A server that answers at once loads the page again by itself: no text flashes by before that
        .opacity(reason == nil && !showsFinding ? 0 : 1)
    }

    /// Runs while the screen is shown (SwiftUI ends it when it goes): finds the reason, then keeps checking quietly and
    /// loads the page once the server answers
    private func findReason() async {
        Task {
            try? await Task.sleep(for: .seconds(0.6))
            showsFinding = true
        }
        var attempt = 0
        var wasDown = false
        while !Task.isCancelled {
            // A system prompt over the app, the app in the background: later
            guard UIApplication.shared.applicationState == .active else {
                try? await Task.sleep(for: .seconds(1))
                continue
            }
            let reason = await LoadReasonCheck.shared.run(online: ConnectionWatch.isPhoneOnline)
            guard !Task.isCancelled else { return }
            if reason == .page {
                switch await loadByItself(afterOutage: wasDown) {
                case .loads: return
                case .waited: continue
                // The server answers and the page still fails: the player decides from here
                case .refused: return show(reason)
                }
            }
            show(reason)
            wasDown = true
            try? await Task.sleep(for: .seconds(reason == .offline ? LoadRecheck.offlinePause : LoadRecheck.pause(attempt: attempt)))
            if reason != .offline { attempt += 1 }
        }
    }

    private enum ByItself {
        case loads, refused
        /// It had to wait: the answer is old, ask again before trying
        case waited
    }

    /// Tries the page again by itself when it may: in front (not under a sheet), in the open app, not too soon
    private func loadByItself(afterOutage: Bool) async -> ByItself {
        guard let pageURL else { return .refused }
        var waited = 0
        while !Task.isCancelled {
            guard let wait = LoadAutoRetry.wait(pageURL, afterOutage: afterOutage) else { return .refused }
            if wait == 0, UIApplication.shared.applicationState == .active, LoadAutoRetry.isInFront(pageURL) {
                if waited > 5 { return .waited }
                guard LoadAutoRetry.retryInFront(pageURL) else { return .refused }
                LoadAutoRetry.tried(pageURL)
                return .loads
            }
            try? await Task.sleep(for: .seconds(1))
            waited += 1
            // Never left on "Finding out why…"
            if waited > 5, phase == .reason(nil) { show(.page) }
        }
        return .refused
    }

    private func show(_ reason: LoadReason) {
        guard phase != .reason(reason) else { return }
        phase = .reason(reason)
        CrashReporting.breadcrumb("error-screen", "reason \(reason.rawValue)")
        // Said without moving VoiceOver away from Try again
        if let pageURL, LoadAutoRetry.isInFront(pageURL) {
            UIAccessibility.post(notification: .announcement, argument: AppLanguage.text(reason.titleKey))
        }
    }

    /// "Blocked by the site's protection": what happened (neutral - nobody did anything wrong), Verify for a check a
    /// person can pass, Try again, Contact support
    private func blocked(_ report: BlockReport) -> some View {
        VStack(spacing: 16) {
            Image(systemName: "shield.lefthalf.filled")
                .font(.system(size: 44, weight: .regular))
                .foregroundColor(.palette(Palette.barTint))
                .accessibilityHidden(true)

            Text(AppLanguage.text("blocked.title"))
                .font(.title2.weight(.semibold))
                .multilineTextAlignment(.center)

            Text(AppLanguage.text(Self.messageKey(report.kind)))
                .font(.body)
                .foregroundColor(.secondary)
                .multilineTextAlignment(.center)

            VStack(spacing: 12) {
                if report.kind.canVerify {
                    primaryButton(AppLanguage.text("blocked.verify"), action: verify)
                    if handler != nil {
                        secondaryButton(AppLanguage.text("error.retry"), action: retry)
                    }
                } else if handler != nil {
                    primaryButton(AppLanguage.text("error.retry"), action: retry)
                }

                secondaryButton(AppLanguage.text("blocked.support")) {
                    contactSupport(report)
                }
            }
            .padding(.top, 8)
        }
    }

    static func messageKey(_ kind: BlockKind) -> String {
        switch kind {
        case .captcha, .challenge: return "blocked.verify.message"
        case .banned, .blocked: return "blocked.blocked.message"
        case .limited: return "blocked.limited.message"
        }
    }

    private func primaryButton(_ title: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Text(title)
                .font(.headline)
                .padding(.horizontal, 28)
                .padding(.vertical, 12)
                .background(Color.palette(Palette.coral))
                .foregroundColor(.palette(Palette.onCoral))
                .clipShape(Capsule())
        }
    }

    private func secondaryButton(_ title: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Text(title)
                .font(.headline)
                .foregroundColor(.palette(Palette.barTint))
                .padding(.horizontal, 20)
                .padding(.vertical, 8)
        }
    }

    private func retry() {
        BlockProbe.shared.forget()
        if let pageURL { LoadAutoRetry.triedByHand(pageURL, kind: ErrorKind(error)) }
        handler?()
    }

    private func verify() {
        let url = BlockClassifier.probeURL(for: pageURL, baseURL: Environment.baseURL)
        VerifyViewController.present(url: url) {
            handler?()
        }
    }

    private func reportPage() {
        mail(report: nil, subject: "error.mail.subject", intro: "error.mail.intro")
    }

    private func contactSupport(_ report: BlockReport) {
        mail(report: report, subject: "blocked.mail.subject", intro: "blocked.mail.intro")
    }

    private func mail(report: BlockReport?, subject: String, intro: String) {
        let info = Bundle.main.infoDictionary
        let version = "\(info?["CFBundleShortVersionString"] as? String ?? "?") (\(info?["CFBundleVersion"] as? String ?? "?"))"
        let details = SupportMail.details(report: report, pageURL: pageURL, platform: "iOS", appVersion: version, now: Date())
        guard let url = SupportMail.url(
            subject: AppLanguage.text(subject),
            intro: AppLanguage.text(intro),
            details: details
        ) else { return }

        UIApplication.shared.open(url) { opened in
            guard !opened else { return }
            // No mail app (or none set up): the address and the details go to the clipboard instead
            UIPasteboard.general.string = SupportMail.address + "\n\n" + details
            mailFailed = true
        }
    }
}

extension HotwireNativeError {
    /// The page loaded but Turbo did not start on it - e.g. a check page of the site's protection. Hotwire's own 30 s
    /// timeout reports "not ready" before "not present", and SceneController shows only the first of the two
    var isTurboMissing: Bool {
        if case .load(.notPresent) = self { return true }
        if case .load(.notReady) = self { return true }
        return false
    }

    /// Ours, not Hotwire's: the page ended its process again right after it came back (EndedPageLoop)
    static let pageKeepsEnding = HotwireNativeError.web(WebError(errorCode: ErrorKind.keepsEndingCode, message: "The page keeps ending"))
}

/// What went wrong, in the words the player sees. Also the `kind` the visit-error beacon reports.
enum ErrorKind: String {
    case offline, timeout, notFound = "not_found", forbidden, server, generic, ended
    /// Our server was there and the page took too long (the website's native_visit_limit.js, `slowStatus`)
    case slow

    /// Nobody's real answer: the page gives a visit up with it after 12 s, and Hotwire asks for nothing again
    static let slowStatus = 599

    /// No code of URLError's or Turbo's
    static let keepsEndingCode = -730_100

    init(_ error: HotwireNativeError) {
        switch error {
        case .web(let webError):
            // Offline only when the device or the network says so; a TLS failure or an odd status is ours to fix
            if webError.errorCode == Self.keepsEndingCode {
                self = .ended
            } else if webError.isTimeout {
                self = .timeout
            } else if webError.isOffline || webError.isConnectionError || webError.errorCode == 0 {
                self = .offline
            } else {
                self = .generic
            }
        case .http(let httpError):
            switch httpError.statusCode {
            case 404, 410: self = .notFound
            case 401, 403: self = .forbidden
            case Self.slowStatus: self = .slow
            case 500...599: self = .server
            default: self = .generic
            }
        case .load:
            self = .generic
        }
    }

    var canRetry: Bool {
        self != .notFound && self != .forbidden
    }

    var symbol: String {
        switch self {
        case .offline: return "wifi.slash"
        case .timeout: return "hourglass"
        case .notFound: return "questionmark.circle"
        case .forbidden: return "lock"
        case .server, .generic, .ended, .slow: return "exclamationmark.triangle"
        }
    }

    var title: String {
        AppLanguage.text(self == .slow ? LoadReason.page.titleKey : "error.\(rawValue).title")
    }

    var message: String {
        AppLanguage.text(self == .slow ? LoadReason.page.messageKey : "error.\(rawValue).message")
    }
}
