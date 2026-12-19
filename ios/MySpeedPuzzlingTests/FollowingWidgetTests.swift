import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The Puzzlers I follow widget (docs/features/mobile-apps/widget.md "Puzzlers I follow on iOS"): the rows it reads from
/// `following[]`, that it shares My puzzling's answer and token rules, and its tap (Shared/*.swift, WidgetLink)
final class FollowingWidgetTests: XCTestCase {
    private final class Store: WidgetCredentialStore {
        var stored: WidgetCredentialRead = .none

        func read() -> WidgetCredentialRead { stored }
        func save(_ credential: WidgetCredential) -> Bool { stored = .found(credential); return true }
        func delete() -> Bool { stored = .none; return true }
    }

    private let anna = WidgetCredential(token: "token-anna-1", account: "anna")
    private let ben = WidgetCredential(token: "token-ben-1", account: "ben")
    private var defaults: UserDefaults!

    override func setUp() {
        defaults = UserDefaults(suiteName: "FollowingWidgetTests")
        defaults.removePersistentDomain(forName: "FollowingWidgetTests")
    }

    override func tearDown() {
        defaults.removePersistentDomain(forName: "FollowingWidgetTests")
    }

    private let stats = """
    "stats":{"today":"2026-12-19","month":{"key":"2026-12","solved":3,"pieces":1500,"seconds":9000,"activeDays":null},
    "year":{"key":"2026","solved":40,"pieces":20000,"seconds":120000,"perMonth":null},"streak":null}
    """

    /// What NativeWidgetPersonal::followingRow() sends: a solo result, a pair with one member not named, an unfinished one
    private let rows = """
    [{"players":["Wiktor K"],"groupSize":1,"country":"pl","puzzle":"Evening Walk","brand":"Ravensburger","pieces":500,
      "seconds":1843,"piecesPlaced":null,"firstTry":true,"at":"2026-12-19T09:12:00+00:00"},
     {"players":["Tereza K."],"groupSize":2,"country":null,"puzzle":"Puppy Love","brand":null,"pieces":1000,
      "seconds":4210,"piecesPlaced":null,"firstTry":false,"at":"2026-12-18T20:00:00+00:00"},
     {"players":["Anna","Ben","Clara"],"groupSize":4,"country":null,"puzzle":"Old Town","brand":"Pintoo","pieces":1000,
      "seconds":null,"piecesPlaced":640,"firstTry":false,"at":"2026-12-18T18:00:00+00:00"}]
    """

    private func body(following: String? = nil, withStats: Bool = true) -> Data {
        var parts = [#""version":1"#, #""refreshAfterSeconds":1800"#]
        if let following { parts.append(#""following":"# + following) }
        if withStats { parts.append(stats) }
        return Data(("{" + parts.joined(separator: ",") + "}").utf8)
    }

    private func loader(_ store: Store, now: Date = Date(), fetch: @escaping (String) async throws -> PuzzlingStatsLoader.Answer) -> PuzzlingStatsLoader {
        PuzzlingStatsLoader(credentials: store, cache: PuzzlingStatsCache(defaults: defaults), fetch: fetch, now: { now })
    }

    // MARK: The rows

    func testTheRowsAreReadAsTheServerSendsThem() throws {
        let following = try XCTUnwrap(PersonalPayload.decode(body(following: rows)).following)
        XCTAssertEqual(following.count, 3)
        XCTAssertEqual(following[0].names, "Wiktor K")
        XCTAssertEqual(following[0].country, "pl")
        XCTAssertEqual(following[0].seconds, 1843)
        XCTAssertEqual(following[0].addedAt, ISO8601DateFormatter().date(from: "2026-12-19T09:12:00Z"))
        // The member the player may not see is only counted
        XCTAssertEqual(following[1].names, "Tereza K. +1")
        XCTAssertEqual(following[2].names, "Anna & Ben +2")
    }

    func testOneOddRowCostsOnlyItself() throws {
        let odd = #"[{"players":["Wiktor K"],"groupSize":1,"puzzle":"Evening Walk","pieces":500,"seconds":1843},{"players":"nobody"},{"puzzle":"no players"}]"#
        let payload = try PersonalPayload.decode(body(following: odd))
        XCTAssertEqual(payload.following?.map(\.puzzle), ["Evening Walk"])
        // ...and My puzzling's numbers stay readable
        XCTAssertEqual(payload.stats?.month.solved, 3)
    }

    func testAServerWithoutTheRowsSaysNothingAboutThem() throws {
        XCTAssertNil(try PersonalPayload.decode(body()).following)
        XCTAssertEqual(try PersonalPayload.decode(body(following: "[]")).following, [])
        XCTAssertNil(try PersonalPayload.decode(body(following: #""many""#)).following)
    }

    // MARK: Whose rows

    func testTheRowsComeWithTheAnswerAndStayOffline() async {
        let store = Store()
        store.stored = .found(anna)
        let fresh = await loader(store) { _ in .init(status: 200, body: self.body(following: self.rows)) }.load()
        XCTAssertEqual(FollowingContent.of(fresh), .results(fresh.payload?.following ?? []))
        XCTAssertEqual(fresh.payload?.following?.count, 3)

        let offline = await loader(store) { _ in throw URLError(.notConnectedToInternet) }.load()
        XCTAssertEqual(offline.payload?.following?.count, 3)
    }

    func testSignedOutOrAnotherPlayerNeverShowsTheRows() async {
        let store = Store()
        store.stored = .found(anna)
        _ = await loader(store) { _ in .init(status: 200, body: self.body(following: self.rows)) }.load()

        store.stored = .found(ben)
        let other = await loader(store) { _ in throw URLError(.notConnectedToInternet) }.load()
        XCTAssertNil(other.payload)
        XCTAssertEqual(FollowingContent.of(other), .waiting)
        XCTAssertNil(loader(store) { _ in throw URLError(.unknown) }.rememberedPayload())

        store.stored = .none
        let signedOut = await loader(store) { _ in XCTFail("no token, no request"); throw URLError(.unknown) }.load()
        XCTAssertEqual(FollowingContent.of(signedOut), .signedOut)

        store.stored = .found(anna)
        let refused = await loader(store) { _ in .init(status: 401, body: Data()) }.load()
        XCTAssertNil(refused.payload)
        XCTAssertEqual(FollowingContent.of(refused), .signedOut)
    }

    /// My puzzling and this widget are reloaded together: the second asks nobody within the minute, then asks again
    func testTwoWidgetsReloadedTogetherAskOnce() async {
        let store = Store()
        store.stored = .found(anna)
        let now = Date()
        _ = await loader(store, now: now) { _ in .init(status: 200, body: self.body(following: self.rows)) }.load()

        let reused = await loader(store, now: now.addingTimeInterval(20)) { _ in XCTFail("asked twice"); throw URLError(.unknown) }.load(reusingFresh: 60)
        XCTAssertEqual(reused.payload?.following?.count, 3)
        XCTAssertEqual(reused.nextRefresh, now.addingTimeInterval(1800))

        var asked = false
        _ = await loader(store, now: now.addingTimeInterval(61)) { _ in asked = true; return .init(status: 200, body: self.body(following: "[]")) }.load(reusingFresh: 60)
        XCTAssertTrue(asked)
        // My puzzling never reuses: it always asks
        var statsAsked = false
        _ = await loader(store, now: now.addingTimeInterval(62)) { _ in statsAsked = true; return .init(status: 200, body: self.body(following: "[]")) }.load()
        XCTAssertTrue(statsAsked)
    }

    func testAnAnswerWithoutNumbersStillBringsTheRows() async {
        let store = Store()
        store.stored = .found(anna)
        let result = await loader(store) { _ in .init(status: 200, body: self.body(following: self.rows, withStats: false)) }.load()
        XCTAssertEqual(result.state, .waiting)
        XCTAssertEqual(result.payload?.following?.count, 3)
    }

    // MARK: The tap

    func testATapOpensTheFeedOrTheSignIn() {
        let site = URL(string: "https://myspeedpuzzling.com")!
        XCTAssertEqual(WidgetLink.following(for: URL(string: "com.myspeedpuzzling.app:/widget/following/feed")!), .feed)
        XCTAssertEqual(WidgetLink.following(for: URL(string: "com.myspeedpuzzling.app:/widget/following/sign-in")!), .signIn)
        XCTAssertEqual(WidgetLink.followingURL(baseURL: site), URL(string: "https://myspeedpuzzling.com/native/widget/open?show=following"))
        XCTAssertTrue(HotwireTab.all.contains { $0.url.lastPathComponent == WidgetLink.followingTab })
        XCTAssertEqual(FollowingContent.results([]).link, URL(string: "com.myspeedpuzzling.app:/widget/following/feed"))
        XCTAssertEqual(FollowingContent.signedOut.link, URL(string: "com.myspeedpuzzling.app:/widget/following/sign-in"))

        for link in [
            "com.myspeedpuzzling.app:/widget/following/me",
            "com.myspeedpuzzling.app:/widget/following/feed/extra",
            "com.myspeedpuzzling.app://widget/following/feed",
            "com.example.app:/widget/following/feed",
            "https://myspeedpuzzling.com/widget/following/feed",
        ] {
            XCTAssertNil(WidgetLink.following(for: URL(string: link)!), link)
        }
        XCTAssertNil(WidgetLink.stats(for: URL(string: "com.myspeedpuzzling.app:/widget/following/feed")!))
        XCTAssertNil(WidgetLink.following(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/month")!))
    }
}
