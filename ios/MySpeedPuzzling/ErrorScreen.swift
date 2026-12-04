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
        case blocked(BlockReport)
    }

    @State private var phase: Phase
    @State private var mailFailed = false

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
        } else {
            _phase = State(initialValue: .plain)
        }
    }

    var body: some View {
        Group {
            switch phase {
            case .checking:
                ProgressView()
                    .accessibilityLabel(NSLocalizedString("blocked.checking", comment: "Error screen while checking"))
            case .plain:
                plain
            case .blocked(let report):
                blocked(report)
            }
        }
        .padding(32)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(Color(.systemBackground))
        .task {
            guard phase == .checking else { return }
            let report = await withCheckedContinuation { continuation in
                BlockProbe.shared.check(pageURL: pageURL) { continuation.resume(returning: $0) }
            }
            phase = report.map { .blocked($0) } ?? .plain
        }
        .alert(NSLocalizedString("blocked.mail_failed.title", comment: "No mail app alert"), isPresented: $mailFailed) {
            Button(NSLocalizedString("blocked.mail_failed.ok", comment: "No mail app alert button"), role: .cancel) {}
        } message: {
            Text(String(format: NSLocalizedString("blocked.mail_failed.message", comment: "No mail app alert text"), SupportMail.address))
        }
    }

    private var plain: some View {
        let kind = ErrorKind(error)

        return VStack(spacing: 16) {
            Image(systemName: kind.symbol)
                .font(.system(size: 44, weight: .regular))
                .foregroundColor(Brand.primary)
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
                primaryButton(NSLocalizedString("error.retry", comment: "Error screen button"), action: retry)
                    .padding(.top, 8)
            }
        }
    }

    /// "Blocked by the site's protection": what happened (neutral - nobody did anything wrong), Verify for a check a
    /// person can pass, Try again, Contact support
    private func blocked(_ report: BlockReport) -> some View {
        VStack(spacing: 16) {
            Image(systemName: "shield.lefthalf.filled")
                .font(.system(size: 44, weight: .regular))
                .foregroundColor(Brand.primary)
                .accessibilityHidden(true)

            Text(NSLocalizedString("blocked.title", comment: "Blocked screen title"))
                .font(.title2.weight(.semibold))
                .multilineTextAlignment(.center)

            Text(NSLocalizedString(Self.messageKey(report.kind), comment: "Blocked screen text"))
                .font(.body)
                .foregroundColor(.secondary)
                .multilineTextAlignment(.center)

            VStack(spacing: 12) {
                if report.kind.canVerify {
                    primaryButton(NSLocalizedString("blocked.verify", comment: "Blocked screen button"), action: verify)
                    if handler != nil {
                        secondaryButton(NSLocalizedString("error.retry", comment: "Error screen button"), action: retry)
                    }
                } else if handler != nil {
                    primaryButton(NSLocalizedString("error.retry", comment: "Error screen button"), action: retry)
                }

                secondaryButton(NSLocalizedString("blocked.support", comment: "Blocked screen button")) {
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
                .background(Brand.primary)
                .foregroundColor(.white)
                .clipShape(Capsule())
        }
    }

    private func secondaryButton(_ title: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Text(title)
                .font(.headline)
                .foregroundColor(Brand.primary)
                .padding(.horizontal, 20)
                .padding(.vertical, 8)
        }
    }

    private func retry() {
        BlockProbe.shared.forget()
        handler?()
    }

    private func verify() {
        let url = BlockClassifier.probeURL(for: pageURL, baseURL: Environment.baseURL)
        VerifyViewController.present(url: url) {
            handler?()
        }
    }

    private func contactSupport(_ report: BlockReport) {
        let info = Bundle.main.infoDictionary
        let version = "\(info?["CFBundleShortVersionString"] as? String ?? "?") (\(info?["CFBundleVersion"] as? String ?? "?"))"
        let details = SupportMail.details(report: report, pageURL: pageURL, platform: "iOS", appVersion: version, now: Date())
        guard let url = SupportMail.url(
            subject: NSLocalizedString("blocked.mail.subject", comment: "Support e-mail subject"),
            intro: NSLocalizedString("blocked.mail.intro", comment: "Support e-mail first line"),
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
}

/// What went wrong, in the words the player sees. Also the `kind` the visit-error beacon reports.
enum ErrorKind: String {
    case offline, timeout, notFound = "not_found", forbidden, server, generic

    init(_ error: HotwireNativeError) {
        switch error {
        case .web(let webError):
            // Offline only when the device or the network says so; a TLS failure or an odd status is ours to fix
            if webError.isTimeout {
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
        case .server, .generic: return "exclamationmark.triangle"
        }
    }

    var title: String {
        NSLocalizedString("error.\(rawValue).title", comment: "Error screen title")
    }

    var message: String {
        NSLocalizedString("error.\(rawValue).message", comment: "Error screen text")
    }
}

enum Brand {
    /// The site's brand red ($primary in assets/styles/_variables.scss)
    static let primary = Color(red: 254 / 255, green: 105 / 255, blue: 106 / 255)
    static let primaryUIColor = UIColor(red: 254 / 255, green: 105 / 255, blue: 106 / 255, alpha: 1)
}
