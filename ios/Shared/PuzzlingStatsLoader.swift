import CryptoKit
import Foundation

/// What the widget may show. Never another player's numbers: they come with the account they belong to and are compared
/// with the Keychain's after every wait (docs/features/mobile-apps/widget.md "My puzzling on iOS")
enum PuzzlingState: Equatable {
    /// No token: nobody is signed in to the app, or the server refused the one there is
    case signedOut
    /// Signed in, but nothing to show: no connection yet, the phone not unlocked since it started, or an older server
    /// without `stats`
    case waiting
    case stats(PuzzlingStats, fetchedAt: Date)
}

/// The widget's own memory (its UserDefaults): the last numbers with their account, and the last refused token
struct PuzzlingStatsCache {
    private struct Saved: Codable {
        var account: String
        var fetchedAt: Date
        var payload: PersonalPayload
    }

    private struct Refused: Codable {
        /// A hash - the token itself stays in the Keychain
        var token: String
        var at: Date
    }

    /// The server may take a refused token again (a fault on our side): asked again after this long. A new token is
    /// asked at once.
    static let refusalHolds: TimeInterval = 6 * 60 * 60

    var defaults: UserDefaults = .standard
    private let savedKey = "my_puzzling_v1"
    private let refusedKey = "my_puzzling_refused_v1"

    init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
    }

    func stats(account: String) -> PuzzlingState? {
        guard let data = defaults.data(forKey: savedKey), let saved = try? JSONDecoder().decode(Saved.self, from: data),
              saved.account == account, let stats = saved.payload.stats else { return nil }
        return .stats(stats, fetchedAt: saved.fetchedAt)
    }

    func save(_ payload: PersonalPayload, account: String, fetchedAt: Date) {
        guard let data = try? JSONEncoder().encode(Saved(account: account, fetchedAt: fetchedAt, payload: payload)) else { return }
        defaults.set(data, forKey: savedKey)
    }

    /// Another player signed in: the first one's numbers go for good, not only out of sight
    func forgetStats(exceptOf account: String) {
        guard let data = defaults.data(forKey: savedKey) else { return }
        if (try? JSONDecoder().decode(Saved.self, from: data))?.account != account {
            forgetStats()
        }
    }

    func forgetStats() {
        defaults.removeObject(forKey: savedKey)
    }

    func refuse(_ token: String, at now: Date) {
        defaults.set(try? JSONEncoder().encode(Refused(token: Self.hash(token), at: now)), forKey: refusedKey)
    }

    /// Until when this very token is not worth asking with again, or nil
    func refusedUntil(_ token: String, now: Date) -> Date? {
        guard let data = defaults.data(forKey: refusedKey), let refused = try? JSONDecoder().decode(Refused.self, from: data),
              refused.token == Self.hash(token) else { return nil }
        let until = refused.at.addingTimeInterval(Self.refusalHolds)
        return until > now ? until : nil
    }

    private static func hash(_ token: String) -> String {
        SHA256.hash(data: Data(token.utf8)).map { String(format: "%02x", $0) }.joined()
    }
}

/// Fetches the player's numbers with the token of the Keychain. The Keychain is read again after the answer: a page may
/// have signed out or switched the account meanwhile, and then the answer (or its 401) belongs to nobody here.
struct PuzzlingStatsLoader {
    static let minimumRefresh: TimeInterval = 15 * 60
    static let maximumRefresh: TimeInterval = 6 * 60 * 60
    static let retryAfterFailure: TimeInterval = 15 * 60

    struct Answer {
        var status: Int
        var body: Data
    }

    struct Result {
        var state: PuzzlingState
        var nextRefresh: Date
    }

    var credentials: WidgetCredentialReading
    var cache: PuzzlingStatsCache
    /// Asks the server with this token
    var fetch: (_ token: String) async throws -> Answer
    var now: () -> Date = Date.init

    func load() async -> Result {
        // Twice is enough for a token replaced during the request; a third change waits for the app's own reload
        for _ in 0..<3 {
            switch credentials.read() {
            case .failed:
                return Result(state: .waiting, nextRefresh: now().addingTimeInterval(Self.retryAfterFailure))
            case .none:
                cache.forgetStats()
                return signedOut(until: now().addingTimeInterval(Self.maximumRefresh))
            case .found(let credential):
                cache.forgetStats(exceptOf: credential.account)
                if let until = cache.refusedUntil(credential.token, now: now()) {
                    cache.forgetStats()
                    return signedOut(until: until)
                }
                let answer = try? await fetch(credential.token)
                // Another account, a newer token or a sign-out since: this answer is not for who is signed in now
                guard credentials.read() == .found(credential) else { continue }
                return settle(answer, for: credential)
            }
        }
        return Result(state: .waiting, nextRefresh: now().addingTimeInterval(Self.retryAfterFailure))
    }

    /// The last numbers without asking the server (the widget gallery's preview)
    func remembered() -> PuzzlingState {
        switch credentials.read() {
        case .failed: return .waiting
        case .none: return .signedOut
        case .found(let credential): return cache.stats(account: credential.account) ?? .waiting
        }
    }

    private func settle(_ answer: Answer?, for credential: WidgetCredential) -> Result {
        if answer?.status == 401 {
            cache.refuse(credential.token, at: now())
            cache.forgetStats()
            return signedOut(until: now().addingTimeInterval(PuzzlingStatsCache.refusalHolds))
        }
        guard let answer, answer.status == 200, let payload = try? PersonalPayload.decode(answer.body) else {
            return Result(state: cache.stats(account: credential.account) ?? .waiting, nextRefresh: now().addingTimeInterval(Self.retryAfterFailure))
        }
        let wait = min(max(TimeInterval(payload.refreshAfterSeconds ?? 1800), Self.minimumRefresh), Self.maximumRefresh)
        let next = now().addingTimeInterval(wait)
        guard let stats = payload.stats else {
            return Result(state: cache.stats(account: credential.account) ?? .waiting, nextRefresh: next)
        }
        cache.save(payload, account: credential.account, fetchedAt: now())
        return Result(state: .stats(stats, fetchedAt: now()), nextRefresh: next)
    }

    private func signedOut(until: Date) -> Result {
        Result(state: .signedOut, nextRefresh: until)
    }
}
