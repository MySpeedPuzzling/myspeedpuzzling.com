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
    /// Cloudflare answers for our pictures' address, our server does not
    case server
    /// Our server answers the tiny request with an error
    case trouble
    /// Our server answers, the page did not come: a fault of the page, the app, or a network that lets only small answers
    /// through - the app cannot tell which, so it names none
    case page
    /// Only Apple's address answers: our server, or a network (a filter, a Wi-Fi before its sign-in) that keeps us out
    case unclear

    enum Answer {
        case works, broken, none
    }

    static func decide(online: Bool, server: Answer, edge: Bool, apple: Bool) -> LoadReason {
        switch server {
        case .works: return .page
        case .broken: return .trouble
        case .none:
            if edge { return .server }
            if apple { return .unclear }
            return online ? .connection : .offline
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

    /// Cloudflare's own answer for our pictures' address, never passed on to our server
    static func isCloudflares(status: Int, body: String) -> Bool {
        status == 200 && body.contains("h=img.myspeedpuzzling.com")
    }

    var titleKey: String { "error.reason.\(rawValue).title" }
    var messageKey: String { "error.reason.\(rawValue).message" }

    var symbol: String {
        switch self {
        case .offline: return "wifi.slash"
        case .connection: return "wifi.exclamationmark"
        case .server, .trouble: return "hourglass"
        case .page, .unclear: return "exclamationmark.triangle"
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

/// A page whose server answers is loaded again by itself - never in a visible loop of logo and error screen, also when the
/// server or the connection comes and goes: the tries of one address are counted across its error screens
@MainActor
enum LoadAutoRetry {
    static let window: TimeInterval = 600
    static let most = 3
    private static var tries: [URL: [Date]] = [:]

    /// Seconds until the page may be tried again by itself, 0 = now, nil = the player decides. `afterOutage`: the server
    /// was away while this error screen was shown, so a try makes sense sooner
    static func wait(_ url: URL, afterOutage: Bool, now: Date = Date()) -> TimeInterval? {
        let recent = (tries[url] ?? []).filter { now.timeIntervalSince($0) < window }
        guard let last = recent.last else { return 0 }
        guard recent.count < most else { return nil }
        let left = max(0, (afterOutage ? 60 : 120) - now.timeIntervalSince(last))
        return left > 0 && !afterOutage ? nil : left
    }

    static func tried(_ url: URL, now: Date = Date()) {
        tries = tries.mapValues { $0.filter { now.timeIntervalSince($0) < window } }.filter { !$0.value.isEmpty }
        tries[url, default: []].append(now)
    }

    /// "Try again" on an error screen. A slow server has just answered the page itself, so there is no dead connection to
    /// rescue: this try counts as the automatic one, and the person hears after one request. Every other kind keeps its rescue
    static func triedByHand(_ url: URL, kind: ErrorKind, now: Date = Date()) {
        if kind == .slow { tried(url, now: now) }
    }

    /// Set by SceneController: is this the page in front (not under a sheet, not in a hidden tab), and try it again
    static var isInFront: (URL) -> Bool = { _ in false }
    static var retryInFront: (URL) -> Bool = { _ in false }

    static func forget() { tries = [:] }
}

/// The three questions. Nothing about the player is sent: no cookies, no page, no account.
final class LoadReasonCheck: NSObject, URLSessionTaskDelegate {
    static let shared = LoadReasonCheck()
    /// Slow networks answer late: too short a wait would name the wrong reason
    static let timeout: TimeInterval = 10

    /// Answers without touching the database, never cached (HealthCheckLivenessController)
    static var serverURL: URL { Environment.baseURL.appendingPathComponent("-/health-check/liveness") }
    /// What iOS itself asks to find out whether a network reaches the internet
    static let appleURL = URL(string: "https://captive.apple.com/hotspot-detect.html")!
    /// Cloudflare answers this itself, our server is not asked (any other path of this address goes to it)
    static let edgeURL = URL(string: "https://img.myspeedpuzzling.com/cdn-cgi/trace")!

    /// The walks cut the rest of the internet off (NoEndlessLoadingTests)
    private static func internet(_ url: URL, _ key: String = "MSPProbeNoInternet") -> URL {
#if DEBUG
        if UserDefaults.standard.bool(forKey: "MSPProbeNoInternet") || UserDefaults.standard.bool(forKey: key) { return URL(string: "http://localhost:9/")! }
#endif
        return url
    }

    /// Made before the first three requests start at once: a lazy var is not safe from several threads
    private var session: URLSession!

    private override init() {
        super.init()
        let configuration = URLSessionConfiguration.ephemeral
        configuration.timeoutIntervalForRequest = Self.timeout
        configuration.timeoutIntervalForResource = Self.timeout
        configuration.requestCachePolicy = .reloadIgnoringLocalAndRemoteCacheData
        configuration.httpCookieStorage = nil
        configuration.urlCache = nil
        session = URLSession(configuration: configuration, delegate: self, delegateQueue: nil)
    }

    func run(online: Bool) async -> LoadReason {
        async let server = get(Self.serverURL)
        async let apple = get(Self.internet(Self.appleURL))
        async let edge = get(Self.internet(Self.edgeURL, "MSPProbeNoCloudflare"))

        let answer = LoadReason.answer(status: await server?.status)
        // Our server answered: the rest of the internet does not matter
        if answer != .none { return LoadReason.decide(online: online, server: answer, edge: false, apple: false) }
        let cloudflare = await edge.map { LoadReason.isCloudflares(status: $0.status, body: $0.body) } ?? false
        let success = await apple.map { LoadReason.isApplesSuccess(status: $0.status, body: $0.body) } ?? false
        return LoadReason.decide(online: online, server: answer, edge: cloudflare, apple: success)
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
