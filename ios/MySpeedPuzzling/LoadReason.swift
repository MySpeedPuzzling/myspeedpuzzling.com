import Foundation
import UIKit

/// Why a page did not load, in words a player can act on (docs/features/mobile-apps/native-chrome.md "The reason on the
/// error screen"): when nothing answered, the error screen asks three things - does iOS see a network, does our server
/// answer a tiny request, does any other address on the internet. It says only what these answers show.
enum LoadReason: String, CaseIterable {
    /// iOS reports no network
    case offline
    /// A network, but nothing answers through it
    case connection
    /// The internet answers, our server does not (or answers the tiny request with an error)
    case server
    /// Our server answers, the page did not come: a fault of the page, the app, or a network that lets only small answers
    /// through - the app cannot tell which, so it names none
    case page
    /// The checks did not finish
    case unknown

    enum Answer {
        case works, broken, none
    }

    static func decide(online: Bool, server: Answer, internet: Bool) -> LoadReason {
        guard online || server != .none || internet else { return .offline }
        switch server {
        case .works: return .page
        case .broken: return .server
        case .none: return internet ? .server : .connection
        }
    }

    /// Any answer our own site gives below 500 shows it is up (the edge's refusals have a screen of their own)
    static func answer(status: Int?) -> Answer {
        guard let status else { return .none }
        return status < 500 ? .works : .broken
    }

    /// Apple's test page says exactly this; a Wi-Fi's sign-in page in its place does not
    static func isApplesSuccess(status: Int, body: String) -> Bool {
        status == 200 && body.contains("<TITLE>Success</TITLE>")
    }

    var titleKey: String { "error.reason.\(rawValue).title" }
    var messageKey: String { "error.reason.\(rawValue).message" }

    var symbol: String {
        switch self {
        case .offline: return "wifi.slash"
        case .connection: return "wifi.exclamationmark"
        case .server: return "hourglass"
        case .page, .unknown: return "exclamationmark.triangle"
        }
    }
}

/// The error screen's quiet checks while it is on screen: growing pauses, spread so that not every phone asks at once
/// when the server is back
enum LoadRecheck {
    static let pauses: [TimeInterval] = [15, 30, 60]
    /// Without a network the requests fail at once, on the phone
    static let offlinePause: TimeInterval = 5

    static func pause(attempt: Int, spread: Double = .random(in: 0.8...1.2)) -> TimeInterval {
        pauses[min(max(attempt, 0), pauses.count - 1)] * spread
    }
}

/// A page whose server answers is loaded again by itself, once: should it fail again, the player decides
@MainActor
enum LoadAutoRetry {
    static let window: TimeInterval = 120
    private static var last: [URL: Date] = [:]

    static func allows(_ url: URL?, now: Date = Date()) -> Bool {
        guard let url else { return false }
        last = last.filter { now.timeIntervalSince($0.value) < window }
        guard last[url] == nil else { return false }
        last[url] = now
        return true
    }

    /// Set by SceneController: tries the page again when it is the one in front and still shows its error screen
    static var retryInFront: ((URL?) -> Bool)?

    static func forget() { last = [:] }
}

/// The three questions. Nothing about the player is sent: no cookies, no page, no account.
final class LoadReasonCheck: NSObject, URLSessionTaskDelegate {
    static let shared = LoadReasonCheck()
    static let timeout: TimeInterval = 6

    /// Answers without touching the database, never cached (HealthCheckLivenessController)
    static var serverURL: URL { Environment.baseURL.appendingPathComponent("-/health-check/liveness") }
    /// What iOS itself asks to find out whether a network reaches the internet
    static let appleURL = URL(string: "https://captive.apple.com/hotspot-detect.html")!
    /// Our pictures' address is answered by Cloudflare, not by our server: a second opinion where Apple's is blocked
    static let edgeURL = URL(string: "https://img.myspeedpuzzling.com/")!

    /// The walks cut the rest of the internet off (NoEndlessLoadingTests)
    private static func internet(_ url: URL) -> URL {
#if DEBUG
        if UserDefaults.standard.bool(forKey: "MSPProbeNoInternet") { return URL(string: "http://localhost:9/")! }
#endif
        return url
    }

    private lazy var session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.timeoutIntervalForRequest = Self.timeout
        configuration.timeoutIntervalForResource = Self.timeout
        configuration.requestCachePolicy = .reloadIgnoringLocalAndRemoteCacheData
        configuration.httpCookieStorage = nil
        configuration.urlCache = nil
        return URLSession(configuration: configuration, delegate: self, delegateQueue: nil)
    }()

    func run(online: Bool) async -> LoadReason {
        async let server = get(Self.serverURL)
        async let apple = get(Self.internet(Self.appleURL))
        async let edge = get(Self.internet(Self.edgeURL))

        let answer = LoadReason.answer(status: await server?.status)
        // Our server answered: the rest of the internet does not matter
        if answer != .none { return Task.isCancelled ? .unknown : LoadReason.decide(online: online, server: answer, internet: true) }
        var internet = await apple.map { LoadReason.isApplesSuccess(status: $0.status, body: $0.body) } ?? false
        if !internet { internet = await edge != nil }
        return Task.isCancelled ? .unknown : LoadReason.decide(online: online, server: answer, internet: internet)
    }

    private func get(_ url: URL) async -> (status: Int, body: String)? {
        guard let (data, response) = try? await session.data(from: url), let http = response as? HTTPURLResponse else { return nil }
        return (http.statusCode, String(decoding: data.prefix(1024), as: UTF8.self))
    }

    /// A redirect is an answer, and a Wi-Fi's sign-in page is not followed
    func urlSession(_ session: URLSession, task: URLSessionTask, willPerformHTTPRedirection response: HTTPURLResponse, newRequest request: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}
