import HotwireNative
import SwiftUI

/// The screen shown when a page cannot be loaded (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP12): a
/// friendly, localized message per kind of failure and "Try again" - instead of Hotwire's English "Error loading page"
/// with the technical description. Installed with `Hotwire.config.makeCustomErrorView` (AppDelegate).
struct ErrorScreen: ErrorPresentableView {
    let error: HotwireNativeError
    let handler: ErrorPresenter.Handler?

    var body: some View {
        let kind = ErrorKind(error)

        VStack(spacing: 16) {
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
            if let handler, kind.canRetry {
                Button(action: handler) {
                    Text(NSLocalizedString("error.retry", comment: "Error screen button"))
                        .font(.headline)
                        .padding(.horizontal, 28)
                        .padding(.vertical, 12)
                        .background(Brand.primary)
                        .foregroundColor(.white)
                        .clipShape(Capsule())
                }
                .padding(.top, 8)
            }
        }
        .padding(32)
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(Color(.systemBackground))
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
