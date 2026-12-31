import HotwireNative
import UIKit

/// The addresses our server pushes to: one that starts cards on this phone and one per card. As sensitive as a push token:
/// never logged. The crash trail keeps a bridge message's component and event only (BridgeTrail), a request made here has
/// the token in its body and never in its URL, and Hotwire prints whole messages in a Debug build alone.
@MainActor
final class LiveCardTokens {
    static let shared = LiveCardTokens()

    private var desk = LiveCardTokenDesk()
    private var sending = false
    /// Somebody asked while a token was on its way
    private var askedAgain = false
    /// Goes up with every sign-out or other player
    private var owner = 0

    /// The server gave it to the page when it took the start token; it is this app's word for its own calls
    private let secret = KeychainValue(service: "com.myspeedpuzzling.app.live-card-secret")

    /// - card: the card's id, nil = the token that starts cards
    func arrived(_ token: Data, card: String?) {
        desk.arrived(token.map { String(format: "%02x", $0) }.joined(), card: card)
        handOver()
    }

    func gone(card: String) {
        desk.gone(card: card)
    }

    func keep(secret value: String?) {
        guard let value, !value.isEmpty else { return secret.delete() }
        secret.save(Data(value.utf8))
    }

    func forgetOwner() {
        owner += 1
        secret.delete()
        desk.forgetGiven()
    }

    /// To an open page, which registers it under the player's session. With no page in front the app sends it itself
    func handOver() {
        guard !sending else {
            askedAgain = true
            return
        }
        guard !desk.waiting.isEmpty else { return }
        sending = true
        Task {
            repeat {
                askedAgain = false
                // Read again each time: another token may arrive meanwhile
                while let next = desk.waiting.first {
                    let toldOwner = owner
                    guard await give(next) else { break }
                    // Told for the player before: the next one's page has to hear it too
                    if toldOwner == owner { desk.given(next) } else { break }
                }
            } while askedAgain
            sending = false
        }
    }

    private func give(_ token: LiveCardTokenDesk.Token) async -> Bool {
        let push = PushNotifications.shared
        let message = Message(
            installationId: push.installationId,
            environment: PushNotifications.environment,
            cardId: token.card,
            token: token.value
        )
        if UIApplication.shared.applicationState != .background, await LiveCardComponent.give(message) { return true }
        // A page that comes later asks for it (event `token`)
        guard UIApplication.shared.applicationState != .active, let secret = secret.read().flatMap({ String(data: $0, encoding: .utf8) }) else { return false }
        return await send(message, secret: secret)
    }

    private func send(_ message: Message, secret: String) async -> Bool {
        let background = UIApplication.shared.beginBackgroundTask(withName: "live-card-token")
        defer { UIApplication.shared.endBackgroundTask(background) }
        guard let request = LiveCardTokenRequest.make(message, secret: secret, baseURL: Environment.baseURL, userAgent: Hotwire.config.userAgent) else { return false }
        for wait in [0, 2, 8] {
            try? await Task.sleep(for: .seconds(wait))
            let answer = try? await LiveCardTokenRequest.session.data(for: request).1
            switch LiveCardTokenRequest.outcome(status: (answer as? HTTPURLResponse)?.statusCode) {
            case .taken:
                return true
            case .refused:
                keep(secret: nil)
                return false
            case .later:
                continue
            }
        }
        return false
    }

    struct Message: Encodable, Equatable {
        let installationId: String
        let environment: String
        let cardId: String?
        let token: String

        /// `"cardId": null` is said, not left out
        func encode(to encoder: Encoder) throws {
            var container = encoder.container(keyedBy: CodingKeys.self)
            try container.encode(installationId, forKey: .installationId)
            try container.encode(environment, forKey: .environment)
            try container.encode(cardId, forKey: .cardId)
            try container.encode(token, forKey: .token)
        }

        private enum CodingKeys: String, CodingKey { case installationId, environment, cardId, token }
    }
}

/// Which tokens the server does not have yet, as far as the app can know (LiveCardTokensTests). Not kept over launches: a page
/// does not say whether its request got through, so each launch gives the tokens it finds once more.
struct LiveCardTokenDesk {
    struct Token: Equatable {
        let card: String?
        let value: String
    }

    private var tokens: [Token] = []
    private var given: [Token] = []

    var waiting: [Token] { tokens.filter { !given.contains($0) } }

    mutating func arrived(_ value: String, card: String?) {
        guard !value.isEmpty, !tokens.contains(Token(card: card, value: value)) else { return }
        gone(card: card)
        tokens.append(Token(card: card, value: value))
    }

    mutating func given(_ token: Token) {
        if tokens.contains(token), !given.contains(token) { given.append(token) }
    }

    mutating func gone(card: String?) {
        tokens.removeAll { $0.card == card }
        given.removeAll { $0.card == card }
    }

    /// Another player: the server has to hear all of it again
    mutating func forgetGiven() {
        given = []
    }
}

enum LiveCardTokenRequest {
    enum Outcome: Equatable { case taken, refused, later }

    /// No cookies and nothing on the disk
    static let session: URLSession = {
        let configuration = URLSessionConfiguration.ephemeral
        configuration.httpShouldSetCookies = false
        configuration.httpCookieAcceptPolicy = .never
        configuration.urlCache = nil
        return URLSession(configuration: configuration)
    }()

    static func make(_ message: LiveCardTokens.Message, secret: String, baseURL: URL, userAgent: String) -> URLRequest? {
        guard let body = try? JSONEncoder().encode(message) else { return nil }
        var request = URLRequest(url: baseURL.appendingPathComponent("native/live-card/token"), timeoutInterval: 10)
        request.httpMethod = "POST"
        request.httpShouldHandleCookies = false
        request.setValue("application/json", forHTTPHeaderField: "Content-Type")
        request.setValue("Bearer \(secret)", forHTTPHeaderField: "Authorization")
        request.setValue(userAgent, forHTTPHeaderField: "User-Agent")
        request.httpBody = body
        return request
    }

    static func outcome(status: Int?) -> Outcome {
        switch status {
        case .some(200..<300): .taken
        case 401, 403: .refused
        default: .later
        }
    }
}
