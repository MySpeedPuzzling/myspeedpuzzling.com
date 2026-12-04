import AuthenticationServices
import HotwireNative
import UIKit

/// "Continue with Google/Microsoft/Apple/Facebook" (docs/features/mobile-apps/social-sign-in.md).
///
/// Google refuses OAuth inside a WebView, so the provider flow runs in the system authentication session
/// (`ASWebAuthenticationSession`, Safari's cookies - often already signed in to Google). The web page
/// (Stimulus `native-social-sign-in`) sends `start` with a provider and the challenge of a verifier cookie it got
/// from the server; this component builds the start URL itself - it never opens a URL the page hands it - and
/// replies with what came back through the custom scheme: a hand-off token, a failure code, or "cancelled".
/// The page then lets the server check the token against the verifier cookie and sign the WebView in.
///
/// Where the result comes back (social-sign-in.md, "Verified https callback"): when the page asks for it (`callback:
/// "https"`, the server's per-platform switch), through the claimed https URL
/// `<site>/native/auth/callback` - Apple lets a session catch an https callback only for a host associated with the app
/// as web credentials domain (MySpeedPuzzling.entitlements + /.well-known/apple-app-site-association), so no other app
/// can receive the token. Otherwise through the custom scheme, which the server then guards with its confirmation page.
/// The scheme is not registered in Info.plist: the session catches the redirect on its own, a registration would
/// only let any web page or app open us with it.
final class SocialSignInComponent: BridgeComponent {
    override class var name: String { "social-sign-in" }

    /// Matches NativeAuthBinding::CALLBACK_SCHEME on the server.
    static let callbackScheme = "com.myspeedpuzzling.app"

    static let providers: Set<String> = ["google", "microsoft", "apple", "facebook"]

    /// Matches NativeAuthCallback::HTTPS_PATH on the server.
    static let httpsCallbackPath = "/native/auth/callback"

    private var session: ASWebAuthenticationSession?
    /// The request of a running https attempt - kept for the fallback to the custom scheme
    private var current: StartData?
    private var startedAt: Date?
    /// After an https attempt that ended as "cancelled" (a real cancel, or our callback page shown because the
    /// association is missing) while the server still accepts the custom scheme, or that failed at once: the custom
    /// scheme for the rest of this app run - unless the server says it has no scheme fallback (`callbackHost`)
    private static var httpsUnavailableThisRun = false
    private let contextProvider = PresentationContextProvider()

    override func onReceive(message: Message) {
        guard message.event == "start" else { return }

        guard let data: StartData = message.data() else {
            respond(Reply(error: "provider_error"))
            return
        }

        let httpsHost = Self.callbackHost(requested: data.callback, schemeFallback: data.schemeFallback, latched: Self.httpsUnavailableThisRun, baseURL: Environment.baseURL)

        // One sheet at a time: a second tap while the sheet is up is ignored by the page as well
        guard session == nil else { return }

        if !open(data, httpsHost: httpsHost) {
            respond(Reply(error: "provider_error"))
        }
    }

    /// Opens the sign-in sheet; false when it could not even start. An https attempt that cannot start falls back to the
    /// custom scheme at once (same challenge - the WebView's verifier cookie still holds).
    private func open(_ data: StartData, httpsHost: String?) -> Bool {
        guard let url = Self.startURL(baseURL: Environment.baseURL, provider: data.provider, challenge: data.challenge, returnPath: data.returnPath, httpsCallback: httpsHost != nil) else {
            return false
        }

        let completion: ASWebAuthenticationSession.CompletionHandler = { [weak self] callbackURL, error in
            Task { @MainActor in
                self?.finish(callbackURL: callbackURL, error: error)
            }
        }
        // The Callback API (iOS 17.4+, the deployment target) takes the claimed https callback too
        let callback: ASWebAuthenticationSession.Callback = if let httpsHost {
            .https(host: httpsHost, path: Self.httpsCallbackPath)
        } else {
            .customScheme(Self.callbackScheme)
        }
        let session = ASWebAuthenticationSession(url: url, callback: callback, completionHandler: completion)
        session.prefersEphemeralWebBrowserSession = false
        contextProvider.window = (delegate?.destination as? UIViewController)?.view.window
        session.presentationContextProvider = contextProvider
        self.session = session
        current = httpsHost == nil ? nil : data
        startedAt = Date()

        if session.start() {
            return true
        }

        self.session = nil
        current = nil
        return httpsHost != nil && open(data, httpsHost: nil)
    }

    private func finish(callbackURL: URL?, error: Error?) {
        session = nil
        let httpsAttempt = current
        let elapsed = startedAt.map { Date().timeIntervalSince($0) } ?? .infinity
        current = nil
        startedAt = nil

        if let httpsAttempt, let error {
            switch Self.outcomeOfFailedHttpsAttempt(error: error, elapsed: elapsed) {
            case .retryWithScheme:
                // The association is not in place (iOS reports it as canceledLogin, at once, before any sheet):
                // once more with the custom scheme, so the sign-in is never lost - the server guards that mode with
                // its confirmation page, or refuses it where the platform's scheme fallback is off
                Self.httpsUnavailableThisRun = true
                if !open(httpsAttempt, httpsHost: nil) {
                    respond(Reply(error: "provider_error"))
                }
                return
            case .cancelled:
                // A real cancel - or the sheet showed our "did not reach the app" page and the player closed it:
                // the next attempt in this app run uses the custom scheme, where the server still has it (review R3-2:
                // with the fallback switched off a cancel stays a cancel, and the next tap tries https again)
                if Self.latchesAfterCancel(schemeFallback: httpsAttempt.schemeFallback) {
                    Self.httpsUnavailableThisRun = true
                }
            }
        }

        if let error = error as? ASWebAuthenticationSessionError, error.code == .canceledLogin {
            respond(Reply(cancelled: true))
            return
        }

        guard let callbackURL else {
            respond(Reply(error: "provider_error"))
            return
        }

        respond(Self.reply(for: callbackURL))
    }

    private func respond(_ data: Reply) {
        Task {
            try? await reply(to: "start", with: data)
        }
    }

    /// The host of the claimed https callback when the page asked for it - else nil (custom scheme).
    static func httpsCallbackHost(requested: String?, baseURL: URL) -> String? {
        guard requested == "https", baseURL.scheme == "https", let host = baseURL.host, !host.isEmpty else {
            return nil
        }
        return host
    }

    /// The https callback's host for this attempt, or nil for the custom scheme (review R3-2). The run's latch only
    /// counts while the server still accepts the custom scheme: `schemeFallback: false` (begin's answer) means a
    /// scheme attempt would only meet the "update the app" refusal, so https is tried every time. A page without the
    /// field (older server) keeps the latch as before.
    static func callbackHost(requested: String?, schemeFallback: Bool?, latched: Bool, baseURL: URL) -> String? {
        if latched && schemeFallback != false {
            return nil
        }
        return httpsCallbackHost(requested: requested, baseURL: baseURL)
    }

    /// A cancelled https sheet switches the run to the custom scheme only where the server has that fallback (or does
    /// not say - older servers)
    static func latchesAfterCancel(schemeFallback: Bool?) -> Bool {
        schemeFallback != false
    }

    enum HttpsFailure: Equatable {
        case retryWithScheme
        case cancelled
    }

    /// How an https attempt that ended with an error is read (review B1). A missing association arrives as
    /// `canceledLogin` too ("Application … is not associated with domain … Using HTTPS callbacks requires Associated
    /// Domains using the webcredentials service type", Apple Developer Forums 823278/805416) - but at once, before any
    /// sheet, and with a reason. Nobody cancels a sheet within a second of tapping the button, so: any other error, a
    /// cancel that carries a failure reason or names the association, or a cancel faster than `instantFailure` = retry
    /// with the custom scheme. Everything else is the player's own cancel.
    static func outcomeOfFailedHttpsAttempt(error: Error, elapsed: TimeInterval) -> HttpsFailure {
        guard let sessionError = error as? ASWebAuthenticationSessionError, sessionError.code == .canceledLogin else {
            return .retryWithScheme
        }

        let nsError = error as NSError
        let text = [nsError.localizedFailureReason, nsError.localizedDescription].compactMap { $0 }.joined(separator: " ")
        if nsError.localizedFailureReason != nil || text.localizedCaseInsensitiveContains("associated") || elapsed < instantFailure {
            return .retryWithScheme
        }

        return .cancelled
    }

    static let instantFailure: TimeInterval = 1.0

    /// The start URL on the app's own site, from validated parts only.
    static func startURL(baseURL: URL, provider: String, challenge: String, returnPath: String?, httpsCallback: Bool = false) -> URL? {
        guard providers.contains(provider),
              challenge.range(of: "^[A-Za-z0-9_-]{43}$", options: .regularExpression) != nil,
              var components = URLComponents(url: baseURL, resolvingAgainstBaseURL: false) else {
            return nil
        }

        components.path = "/native/auth/\(provider)/start"
        var query = [URLQueryItem(name: "challenge", value: challenge)]
        // A path on this site only - the server validates it again (ReturnUrl) before it is ever used
        if let returnPath, returnPath.hasPrefix("/"), !returnPath.hasPrefix("//") {
            query.append(URLQueryItem(name: "return", value: returnPath))
        }
        // The server answers with the https callback from then on (NativeAuthCallback)
        if httpsCallback {
            query.append(URLQueryItem(name: "callback", value: "https"))
        }
        components.queryItems = query

        return components.url
    }

    /// What the custom scheme brought back: `?token=…` or `?error=<code>`, nothing else is passed on.
    static func reply(for callbackURL: URL) -> Reply {
        let items = URLComponents(url: callbackURL, resolvingAgainstBaseURL: false)?.queryItems ?? []
        let value: (String) -> String? = { name in items.first(where: { $0.name == name })?.value }

        if let token = value("token"), token.range(of: "^[a-f0-9]{64}$", options: .regularExpression) != nil {
            return Reply(token: token)
        }

        if let error = value("error"), error.range(of: "^[a-z_]{1,40}$", options: .regularExpression) != nil {
            return Reply(error: error)
        }

        return Reply(error: "provider_error")
    }

    struct StartData: Decodable {
        let provider: String
        let challenge: String
        let returnPath: String?
        /// "https" when the server wants the claimed https callback (begin's answer); absent from older pages
        let callback: String?
        /// Whether the server still accepts the custom scheme from this platform (begin's answer, review R3-2); absent
        /// from older pages = as if true
        let schemeFallback: Bool?
    }

    struct Reply: Encodable, Equatable {
        var token: String?
        var error: String?
        var cancelled: Bool?
    }
}

private final class PresentationContextProvider: NSObject, ASWebAuthenticationPresentationContextProviding {
    weak var window: UIWindow?

    func presentationAnchor(for session: ASWebAuthenticationSession) -> ASPresentationAnchor {
        window ?? ASPresentationAnchor()
    }
}
