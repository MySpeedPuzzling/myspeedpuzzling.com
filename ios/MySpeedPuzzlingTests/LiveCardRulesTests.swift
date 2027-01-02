@testable import MySpeedPuzzling
import XCTest

/// When a card shows, changes, goes and stays away; which page gets a tap; which token still has to be told
/// (docs/features/mobile-apps/lock-screen.md)
final class LiveCardRulesTests: XCTestCase {
    private let now = Date(timeIntervalSince1970: 1_798_700_100)

    private func card(_ id: String = "a", rev: Int = 3, _ changes: [String: Any] = [:]) throws -> LiveCard {
        try LiveCardTests.card(changing: ["id": id, "rev": rev].merging(changes) { $1 })
    }

    private func step(_ card: LiveCard, tapped: Bool = false, shown: LiveCard? = nil, gone: Bool = false) -> LiveCardRules.Step {
        LiveCardRules.step(for: card, tapped: tapped, shown: shown.map { (id: $0.id, card: $0) }, gone: gone, now: now)
    }

    func testTheSameCardChangesOnlyForwards() throws {
        let shown = try card(rev: 3)
        XCTAssertEqual(step(try card(rev: 2, ["title": "x"]), shown: shown), .nothing)
        XCTAssertEqual(step(try card(rev: 3, ["title": "x"]), shown: shown), .change, "a new name keeps the rev")
        XCTAssertEqual(step(try card(rev: 4), shown: shown), .change)
        XCTAssertEqual(step(shown, shown: shown), .nothing, "a page opened again changes nothing")
    }

    func testOnlyAStartOrContinueTakesThePlaceOfAnotherCard() throws {
        XCTAssertEqual(step(try card("b"), shown: try card("a")), .nothing)
        XCTAssertEqual(step(try card("b", rev: 0), tapped: true, shown: try card("a", rev: 9)), .start)
        XCTAssertEqual(step(try card("b")), .start, "an empty place is filled")
    }

    func testACardSwipedAwayStaysAwayUntilTheNextTap() throws {
        XCTAssertEqual(step(try card(rev: 8), gone: true), .nothing)
        XCTAssertEqual(step(try card(rev: 8), tapped: true, gone: true), .start)
    }

    func testACardWhoseTimeIsOverIsNotShown() throws {
        XCTAssertEqual(step(try card(["goneAtMs": 1_798_700_099_000]), tapped: true), .nothing)
        XCTAssertEqual(step(try card(["goneAtMs": 1_798_700_101_000]), tapped: true), .start)
    }

    private func card(_ changes: [String: Any]) throws -> LiveCard { try card("a", rev: 3, changes) }

    func testWhatWasUpIsRememberedForAsLongAsACardLives() throws {
        let suite = "live-card-memory-tests"
        let defaults = try XCTUnwrap(UserDefaults(suiteName: suite))
        defer { defaults.removePersistentDomain(forName: suite) }
        let memory = LiveCardMemory(defaults: defaults)
        XCTAssertFalse(memory.isAway("a", now: now))
        memory.shown("a", at: now)
        memory.shown("b", at: now)
        XCTAssertTrue(LiveCardMemory(defaults: defaults).isAway("a", now: now.addingTimeInterval(3600)), "over a new launch too")
        XCTAssertFalse(memory.isAway("a", now: now.addingTimeInterval(8 * 3600)), "iOS took it away itself")
        memory.forget("a")
        XCTAssertFalse(memory.isAway("a", now: now))
        XCTAssertTrue(memory.isAway("b", now: now))
        memory.forgetAll()
        XCTAssertFalse(memory.isAway("b", now: now))
    }

    func testTheCardsBelongToOnePlayer() {
        XCTAssertEqual(LiveCardRules.owner(stored: nil, signedIn: false, account: nil), .same)
        XCTAssertEqual(LiveCardRules.owner(stored: nil, signedIn: true, account: "one"), .new("one"))
        XCTAssertEqual(LiveCardRules.owner(stored: "one", signedIn: true, account: "one"), .same)
        XCTAssertEqual(LiveCardRules.owner(stored: "one", signedIn: true, account: nil), .same, "a page that does not say whose it is")
        XCTAssertEqual(LiveCardRules.owner(stored: "one", signedIn: true, account: "two"), .left("two"))
        XCTAssertEqual(LiveCardRules.owner(stored: "one", signedIn: false, account: ""), .left(nil))
    }

    // MARK: Taps

    func testATapIsGivenOnceAndOnlyWhileItIsFresh() {
        var desk = LiveCardTapDesk()
        let start = LiveCardTap(action: .start, id: nil, atMs: now.milliseconds)
        desk.put(start, page: nil)
        XCTAssertEqual(desk.take(for: URL(string: "https://a.example/en/stopwatch"), now: now), start)
        XCTAssertNil(desk.take(for: URL(string: "https://a.example/en/stopwatch"), now: now))
        desk.put(start, page: nil)
        XCTAssertNil(desk.take(for: nil, now: now.addingTimeInterval(601)))
        XCTAssertNil(desk.take(for: nil, now: now), "a stale one is gone for good")
    }

    func testAStartIsNotForThePageInBetweenOfTheRedirect() {
        var desk = LiveCardTapDesk()
        let start = LiveCardTap(action: .start, id: nil, atMs: now.milliseconds)
        desk.put(start, page: nil)
        XCTAssertNil(desk.take(for: URL(string: "https://a.example/native/shortcut/stopwatch"), now: now))
        XCTAssertNil(desk.take(for: nil, now: now))
        XCTAssertEqual(desk.take(for: URL(string: "https://a.example/en/stopwatch/1"), now: now), start, "it waited for the page that stays")
    }

    func testAContinueIsOnlyForTheCardsOwnPage() throws {
        var desk = LiveCardTapDesk()
        let tap = LiveCardTap(action: .continue, id: "stopwatch-1", atMs: now.milliseconds)
        let page = try XCTUnwrap(URL(string: "https://a.example/en/stopwatch/1"))
        desk.put(tap, page: page)
        XCTAssertNil(desk.take(for: URL(string: "https://a.example/en/stopwatch/2"), now: now))
        XCTAssertNil(desk.take(for: nil, now: now))
        XCTAssertEqual(desk.take(for: URL(string: "https://a.example/en/stopwatch/1/?from=card"), now: now), tap)
    }

    func testATapIsWrittenAsTheContractSaysIt() throws {
        func object(_ value: some Encodable) throws -> NSDictionary {
            try XCTUnwrap(JSONSerialization.jsonObject(with: JSONEncoder().encode(value)) as? NSDictionary)
        }
        let start = LiveCardTap(action: .start, id: nil, atMs: 5)
        XCTAssertEqual(try object(start), ["action": "start", "id": NSNull(), "atMs": 5])
        XCTAssertEqual(try object(LiveCardTap(action: .continue, id: "x", atMs: 5)), ["action": "continue", "id": "x", "atMs": 5])
        XCTAssertEqual(try object(LiveCardComponent.ConnectReply(allowed: true, tap: nil)), ["allowed": true, "tap": NSNull()])
        XCTAssertEqual(try JSONDecoder().decode(LiveCardTap.self, from: JSONEncoder().encode(start)), start)
        XCTAssertEqual(
            try object(LiveCardTokens.Message(installationId: "i", environment: "production", cardId: nil, token: "t")),
            ["installationId": "i", "environment": "production", "cardId": NSNull(), "token": "t"]
        )
    }

    func testWhatThePageSendsIsRead() throws {
        let show: LiveCardComponent.ShowData = try XCTUnwrap(LiveCardComponent.read("{\"card\": \(LiveCardTests.example), \"tapped\": true, \"metadata\": {}}"))
        XCTAssertEqual(show.tapped, true)
        let untapped: LiveCardComponent.ShowData = try XCTUnwrap(LiveCardComponent.read("{\"card\": \(LiveCardTests.example)}"))
        XCTAssertNil(untapped.tapped)
        let secret: LiveCardComponent.SecretData = try XCTUnwrap(LiveCardComponent.read("{\"secret\": null}"))
        XCTAssertNil(secret.secret)
        let broken: LiveCardComponent.ShowData? = LiveCardComponent.read("{}")
        XCTAssertNil(broken)
    }

    // MARK: Tokens

    func testATokenWaitsUntilItWasGivenOnce() {
        var desk = LiveCardTokenDesk()
        desk.arrived("start", card: nil)
        desk.arrived("one", card: "a")
        XCTAssertEqual(desk.waiting.map(\.value), ["start", "one"])
        desk.waiting.forEach { desk.given($0) }
        desk.arrived("one", card: "a")
        XCTAssertTrue(desk.waiting.isEmpty, "the same token is not told on every page")
        desk.arrived("two", card: "a")
        XCTAssertEqual(desk.waiting, [.init(card: "a", value: "two")])
        desk.gone(card: "a")
        XCTAssertTrue(desk.waiting.isEmpty)
        desk.forgetGiven()
        XCTAssertEqual(desk.waiting, [.init(card: nil, value: "start")], "another player: told again")
    }

    func testTheAppsOwnCallCarriesTheSecretAndNoCookies() throws {
        let message = LiveCardTokens.Message(installationId: "i", environment: "sandbox", cardId: "a", token: "t0ken")
        let request = try XCTUnwrap(LiveCardTokenRequest.make(message, secret: "s", baseURL: XCTUnwrap(URL(string: "https://a.example")), userAgent: "MSP"))
        XCTAssertEqual(request.url?.absoluteString, "https://a.example/native/live-card/token", "never a token in an address")
        XCTAssertEqual(request.httpMethod, "POST")
        XCTAssertEqual(request.value(forHTTPHeaderField: "Authorization"), "Bearer s")
        XCTAssertEqual(request.value(forHTTPHeaderField: "User-Agent"), "MSP")
        XCTAssertFalse(request.httpShouldHandleCookies)
        XCTAssertFalse(LiveCardTokenRequest.session.configuration.httpShouldSetCookies)
        XCTAssertEqual(LiveCardTokenRequest.outcome(status: 204), .taken)
        XCTAssertEqual(LiveCardTokenRequest.outcome(status: 401), .refused)
        XCTAssertEqual(LiveCardTokenRequest.outcome(status: 403), .refused)
        XCTAssertEqual(LiveCardTokenRequest.outcome(status: 500), .later)
        XCTAssertEqual(LiveCardTokenRequest.outcome(status: nil), .later)
    }

    func testTheStartsWordsAreInEveryLanguage() throws {
        for (table, keys) in ["Shortcuts": ["Start stopwatch", "Opens your stopwatch and starts it from this moment."],
                              "AppShortcuts": ["Start stopwatch in ${applicationName}", "Start the ${applicationName} stopwatch", "Time my puzzle with ${applicationName}"]] {
            for language in AppLanguage.supported {
                let path = try XCTUnwrap(Bundle.main.path(forResource: table, ofType: "strings", inDirectory: nil, forLocalization: language), "\(table) \(language)")
                let words = try XCTUnwrap(NSDictionary(contentsOfFile: path) as? [String: String])
                XCTAssertEqual(Set(words.keys), Set(keys), "\(table) \(language)")
                if table == "AppShortcuts" {
                    XCTAssertTrue(words.values.allSatisfy { $0.contains("${applicationName}") }, language)
                }
            }
        }
    }
}
