import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// The My puzzling widget (docs/features/mobile-apps/widget.md "My puzzling on iOS"): whose token is kept, whose numbers are
/// shown, and what the saved numbers say on a later day (Shared/*.swift, compiled into the app and the widget)
final class MyPuzzlingWidgetTests: XCTestCase {
    private final class Store: WidgetCredentialStore {
        var stored: WidgetCredentialRead = .none
        var works = true

        func read() -> WidgetCredentialRead { stored }

        func save(_ credential: WidgetCredential) -> Bool {
            if works { stored = .found(credential) }
            return works
        }

        func delete() -> Bool {
            stored = .none
            return true
        }
    }

    private let anna = WidgetCredential(token: "token-anna-1", account: "anna")
    private let annaNextDay = WidgetCredential(token: "token-anna-2", account: "anna")
    private let ben = WidgetCredential(token: "token-ben-1", account: "ben")
    private let utc = TimeZone(identifier: "UTC")!
    private var defaults: UserDefaults!

    override func setUp() {
        defaults = UserDefaults(suiteName: "MyPuzzlingWidgetTests")
        defaults.removePersistentDomain(forName: "MyPuzzlingWidgetTests")
    }

    override func tearDown() {
        defaults.removePersistentDomain(forName: "MyPuzzlingWidgetTests")
    }

    // MARK: The token

    func testAPageKeepsRefreshesOrDropsTheToken() {
        let store = Store()
        let auth = WidgetAuth(store: store)

        XCTAssertEqual(auth.accept(nil), .none)
        XCTAssertEqual(auth.accept(anna), .newAccount)
        XCTAssertEqual(auth.accept(anna), .none)
        XCTAssertEqual(auth.accept(annaNextDay), .refreshed)
        XCTAssertEqual(store.stored, .found(annaNextDay))
        XCTAssertEqual(auth.accept(ben), .newAccount)
        XCTAssertEqual(store.stored, .found(ben))
        XCTAssertEqual(auth.accept(nil), .signedOut)
        XCTAssertEqual(store.stored, .none)
        XCTAssertEqual(auth.accept(nil), .none)
    }

    func testAGuestsPageNamesNoCredential() {
        XCTAssertNil(WidgetAuth.credential(token: nil, account: nil))
        XCTAssertNil(WidgetAuth.credential(token: "", account: "anna"))
        XCTAssertNil(WidgetAuth.credential(token: "token", account: ""))
        XCTAssertEqual(WidgetAuth.credential(token: "token-anna-1", account: "anna"), anna)
    }

    /// The Keychain refuses (a build without the entitlement): the first player's token never stays for the second
    func testATokenThatCannotBeStoredLeavesNobodyElses() {
        let store = Store()
        store.stored = .found(anna)
        store.works = false
        XCTAssertEqual(WidgetAuth(store: store).accept(ben), .none)
        XCTAssertEqual(store.stored, .none)
    }

    func testAnUnreadableKeychainIsReplacedByWhatThePageSays() {
        XCTAssertEqual(WidgetTokenChange.of(stored: .failed, reported: anna), .newAccount)
        XCTAssertEqual(WidgetTokenChange.of(stored: .failed, reported: nil), .signedOut)
    }

    /// The real Keychain, in the group both targets name. Skipped in a build without signing (CI): no entitlements there
    func testTheSharedKeychainGroupHoldsTheToken() throws {
        var keychain = KeychainWidgetCredentialStore()
        XCTAssertNotNil(keychain.accessGroup)
        XCTAssertTrue(keychain.accessGroup?.hasSuffix(".com.myspeedpuzzling.app.shared") ?? false)
        keychain.service = "com.myspeedpuzzling.app.widget-token.tests"
        try XCTSkipIf(keychain.read() == .failed, "no Keychain entitlement in an unsigned build")
        defer { _ = keychain.delete() }

        XCTAssertEqual(keychain.read(), .none)
        XCTAssertTrue(keychain.save(anna))
        XCTAssertTrue(keychain.save(annaNextDay))
        XCTAssertEqual(keychain.read(), .found(annaNextDay))
        XCTAssertTrue(keychain.delete())
        XCTAssertEqual(keychain.read(), .none)
    }

    /// An item saved without a group (the push installation id) still goes to the app's own group, as before the
    /// entitlement - the shared one is not first in it - and the widget's group does not hold it
    func testItemsSavedWithoutAGroupStayTheAppsOwn() throws {
        let item: [CFString: Any] = [kSecClass: kSecClassGenericPassword, kSecAttrService: "com.myspeedpuzzling.app.group-test", kSecAttrAccount: "test"]
        var add = item
        add[kSecValueData] = Data("id".utf8)
        let status = SecItemAdd(add as CFDictionary, nil)
        try XCTSkipIf(status == errSecMissingEntitlement, "no Keychain entitlement in an unsigned build")
        defer { SecItemDelete(item as CFDictionary) }
        XCTAssertEqual(status, errSecSuccess)

        var query = item
        query[kSecReturnAttributes] = true
        var result: AnyObject?
        XCTAssertEqual(SecItemCopyMatching(query as CFDictionary, &result), errSecSuccess)
        let group = (result as? [CFString: Any])?[kSecAttrAccessGroup] as? String
        XCTAssertTrue(group?.hasSuffix(".com.myspeedpuzzling.app") ?? false, group ?? "no group")
    }

    // MARK: Whose numbers

    private func body(solved: Int, stats: Bool = true) -> Data {
        let numbers = """
        ,"stats":{"today":"2026-12-15","month":{"key":"2026-12","solved":\(solved),"pieces":7500,"seconds":61234,"activeDays":[1,2,5]},
        "year":{"key":"2026","solved":188,"pieces":94000,"seconds":812345,"perMonth":[1,2,3,4,5,6,7,8,9,10,11,12]},
        "streak":{"current":5,"longest":12,"lastDay":"2026-12-14"}}
        """
        return Data("""
        {"version":1,"generatedAt":"2026-12-15T09:00:00+00:00","refreshAfterSeconds":1800,"player":{"name":"A","country":null},
        "month":{"month":"2026-12","solved":\(solved)},"progress":null,"rating":null,"following":[]\(stats ? numbers : "")}
        """.utf8)
    }

    private func loader(_ store: Store, now: Date = Date(), fetch: @escaping (String) async throws -> PuzzlingStatsLoader.Answer) -> PuzzlingStatsLoader {
        PuzzlingStatsLoader(credentials: store, cache: PuzzlingStatsCache(defaults: defaults), fetch: fetch, now: { now })
    }

    private func solved(_ state: PuzzlingState) -> Int? {
        if case .stats(let stats, _) = state { stats.month.solved } else { nil }
    }

    func testTheNumbersAreFetchedAndRememberedOffline() async {
        let store = Store()
        store.stored = .found(anna)
        let now = Date()
        let fresh = await loader(store, now: now) { token in
            XCTAssertEqual(token, "token-anna-1")
            return .init(status: 200, body: self.body(solved: 14))
        }.load()
        XCTAssertEqual(solved(fresh.state), 14)
        XCTAssertEqual(fresh.nextRefresh, now.addingTimeInterval(1800))

        let offline = await loader(store, now: now) { _ in throw URLError(.notConnectedToInternet) }.load()
        XCTAssertEqual(solved(offline.state), 14)
        XCTAssertEqual(offline.nextRefresh, now.addingTimeInterval(PuzzlingStatsLoader.retryAfterFailure))

        // An error page or another payload version changes nothing either
        for answer in [PuzzlingStatsLoader.Answer(status: 503, body: Data()), .init(status: 200, body: Data("<html>".utf8)), .init(status: 200, body: Data(#"{"version":2}"#.utf8))] {
            let failed = await loader(store) { _ in answer }.load()
            XCTAssertEqual(solved(failed.state), 14)
        }
    }

    func testSignedOutAsksNobodyAndForgets() async {
        let store = Store()
        store.stored = .found(anna)
        _ = await loader(store) { _ in .init(status: 200, body: self.body(solved: 14)) }.load()

        store.stored = .none
        let result = await loader(store) { _ in XCTFail("no token, no request"); throw URLError(.unknown) }.load()
        XCTAssertEqual(result.state, .signedOut)
        XCTAssertNil(PuzzlingStatsCache(defaults: defaults).stats(account: "anna"))
    }

    func testAnotherPlayerNeverSeesTheFirstOnesNumbers() async {
        let store = Store()
        store.stored = .found(anna)
        _ = await loader(store) { _ in .init(status: 200, body: self.body(solved: 14)) }.load()

        store.stored = .found(ben)
        XCTAssertEqual(loader(store) { _ in throw URLError(.unknown) }.remembered(), .waiting)
        let offline = await loader(store) { _ in throw URLError(.notConnectedToInternet) }.load()
        XCTAssertEqual(offline.state, .waiting)
        XCTAssertNil(PuzzlingStatsCache(defaults: defaults).stats(account: "anna"))
    }

    func testAnAnswerThatArrivesAfterASwitchIsDropped() async {
        let store = Store()
        store.stored = .found(anna)
        let result = await loader(store) { token in
            if token == "token-anna-1" {
                store.stored = .found(self.ben)
                return .init(status: 200, body: self.body(solved: 14))
            }
            return .init(status: 200, body: self.body(solved: 3))
        }.load()
        XCTAssertEqual(solved(result.state), 3)
        XCTAssertNil(PuzzlingStatsCache(defaults: defaults).stats(account: "anna"))

        store.stored = .found(anna)
        let signedOut = await loader(store) { _ in
            store.stored = .none
            return .init(status: 200, body: self.body(solved: 14))
        }.load()
        XCTAssertEqual(signedOut.state, .signedOut)
        XCTAssertNil(PuzzlingStatsCache(defaults: defaults).stats(account: "anna"))
    }

    func testARefusedTokenSignsOutAndARefusalOfAnOldOneDoesNot() async {
        let store = Store()
        store.stored = .found(anna)
        let now = Date()
        let late = await loader(store, now: now) { token in
            if token == "token-anna-1" {
                store.stored = .found(self.annaNextDay)
                return .init(status: 401, body: Data())
            }
            return .init(status: 200, body: self.body(solved: 14))
        }.load()
        XCTAssertEqual(solved(late.state), 14)

        let refused = await loader(store, now: now) { _ in .init(status: 401, body: Data()) }.load()
        XCTAssertEqual(refused.state, .signedOut)
        XCTAssertNil(PuzzlingStatsCache(defaults: defaults).stats(account: "anna"))

        // Not asked again at once; a new token is, and the old one after a while
        let again = await loader(store, now: now.addingTimeInterval(60)) { _ in XCTFail("refused a minute ago"); throw URLError(.unknown) }.load()
        XCTAssertEqual(again.state, .signedOut)
        let later = await loader(store, now: now.addingTimeInterval(PuzzlingStatsCache.refusalHolds + 1)) { _ in .init(status: 200, body: self.body(solved: 15)) }.load()
        XCTAssertEqual(solved(later.state), 15)
        store.stored = .found(ben)
        let other = await loader(store, now: now.addingTimeInterval(60)) { _ in .init(status: 200, body: self.body(solved: 2)) }.load()
        XCTAssertEqual(solved(other.state), 2)
    }

    func testALockedKeychainOrAnOlderServerWaits() async {
        let store = Store()
        store.stored = .failed
        let locked = await loader(store) { _ in XCTFail("no token, no request"); throw URLError(.unknown) }.load()
        XCTAssertEqual(locked.state, .waiting)

        store.stored = .found(anna)
        let older = await loader(store) { _ in .init(status: 200, body: self.body(solved: 14, stats: false)) }.load()
        XCTAssertEqual(older.state, .waiting)
    }

    // MARK: The payload

    func testMembersPartsAreOptional() throws {
        let json = """
        {"version":1,"stats":{"today":"2026-12-15","month":{"key":"2026-12","solved":2,"pieces":1000,"seconds":0,"activeDays":null},
        "year":{"key":"2026","solved":2,"pieces":1000,"seconds":0},"streak":null},"something_new":[1]}
        """
        let stats = try XCTUnwrap(PersonalPayload.decode(Data(json.utf8)).stats)
        let moment = PuzzlingMoment.at(noon("2026-12-15"), stats: stats, fetchedAt: noon("2026-12-15"), period: .month, timeZone: utc)
        XCTAssertNil(moment.activeDays)
        XCTAssertNil(moment.perMonth)
        XCTAssertNil(moment.streak)
        XCTAssertNil(moment.longestStreak)
        XCTAssertEqual(moment.totals?.solved, 2)
        XCTAssertThrowsError(try PersonalPayload.decode(Data(#"{"version":2}"#.utf8)))
    }

    // MARK: Later days without a connection

    private func noon(_ day: String) -> Date {
        ISO8601DateFormatter().date(from: "\(day)T12:00:00Z")!
    }

    private func stats(today: String, lastDay: String?, current: Int = 5) -> PuzzlingStats {
        PuzzlingStats(
            today: today,
            month: .init(key: String(today.prefix(7)), solved: 14, pieces: 7500, seconds: 61_234, activeDays: [1, 2, 5]),
            year: .init(key: String(today.prefix(4)), solved: 188, pieces: 94_000, seconds: 812_345, perMonth: Array(1 ... 12)),
            streak: .init(current: current, longest: 12, lastDay: lastDay)
        )
    }

    private func moment(_ stats: PuzzlingStats, fetched: String, on day: String, _ period: StatsPeriod = .month) -> PuzzlingMoment {
        .at(noon(day), stats: stats, fetchedAt: noon(fetched), period: period, timeZone: utc)
    }

    func testAStreakLivesThroughTodayAndYesterday() {
        let solvedToday = stats(today: "2026-12-15", lastDay: "2026-12-15")
        XCTAssertEqual(moment(solvedToday, fetched: "2026-12-15", on: "2026-12-15").streak, 5)
        XCTAssertEqual(moment(solvedToday, fetched: "2026-12-15", on: "2026-12-16").streak, 5)
        XCTAssertNil(moment(solvedToday, fetched: "2026-12-15", on: "2026-12-17").streak)
        // The longest one stays: nothing was lost
        XCTAssertEqual(moment(solvedToday, fetched: "2026-12-15", on: "2026-12-17").longestStreak, 12)

        XCTAssertNil(moment(stats(today: "2026-12-15", lastDay: "2026-12-13"), fetched: "2026-12-15", on: "2026-12-15").streak)
        XCTAssertNil(moment(stats(today: "2026-12-15", lastDay: "2026-12-15", current: 0), fetched: "2026-12-15", on: "2026-12-15").streak)
        XCTAssertNil(moment(stats(today: "2026-12-15", lastDay: nil), fetched: "2026-12-15", on: "2026-12-15").streak)
        // West of Greenwich an evening's result may already be on UTC's "tomorrow"
        let ahead = stats(today: "2026-12-15", lastDay: "2026-12-16")
        XCTAssertEqual(moment(ahead, fetched: "2026-12-15", on: "2026-12-15").streak, 5)
        XCTAssertEqual(moment(ahead, fetched: "2026-12-15", on: "2026-12-17").streak, 5)
        XCTAssertNil(moment(ahead, fetched: "2026-12-15", on: "2026-12-18").streak)
        // Across a month's end
        XCTAssertEqual(moment(stats(today: "2026-11-30", lastDay: "2026-11-30"), fetched: "2026-11-30", on: "2026-12-01").streak, 5)
    }

    func testAnEarlierMonthIsNeverShownAsThisOne() {
        let november = stats(today: "2026-11-30", lastDay: "2026-11-30")
        XCTAssertEqual(moment(november, fetched: "2026-11-30", on: "2026-11-30").totals?.solved, 14)

        let december = moment(november, fetched: "2026-11-30", on: "2026-12-01")
        XCTAssertNil(december.totals)
        XCTAssertTrue(december.isFresh)
        XCTAssertEqual(december.today.monthKey, "2026-12")
        XCTAssertEqual(december.activeDays, [])
        XCTAssertEqual(december.otherTotals?.solved, 188)
        XCTAssertEqual(moment(november, fetched: "2026-11-30", on: "2026-12-01", .year).totals?.solved, 188)
    }

    func testAPeriodWithOnlyUnfinishedPuzzlesIsNotAFreshOne() {
        var numbers = stats(today: "2026-12-15", lastDay: "2026-12-15")
        XCTAssertEqual(moment(numbers, fetched: "2026-12-15", on: "2026-12-15").lead, .solved(14))
        numbers.month.solved = 0
        XCTAssertEqual(moment(numbers, fetched: "2026-12-15", on: "2026-12-15").lead, .pieces(7500))
        numbers.month.pieces = 0
        XCTAssertEqual(moment(numbers, fetched: "2026-12-15", on: "2026-12-15").lead, .time(61_234))
        XCTAssertFalse(moment(numbers, fetched: "2026-12-15", on: "2026-12-15").isFresh)
        numbers.month.seconds = 0
        XCTAssertTrue(moment(numbers, fetched: "2026-12-15", on: "2026-12-15").isFresh)
    }

    func testAnEarlierYearIsNeverShownAsThisOne() {
        let old = moment(stats(today: "2026-12-31", lastDay: "2026-12-31"), fetched: "2026-12-31", on: "2027-01-01", .year)
        XCTAssertNil(old.totals)
        XCTAssertNil(old.otherTotals)
        XCTAssertEqual(old.perMonth, Array(repeating: 0, count: 12))
        XCTAssertEqual(old.streak, 5)
    }

    /// The player's time zone on the site is ahead of the phone's: the server's date is the one that counts, and the
    /// days go on from it
    func testTheServersDateIsTheAnchor() {
        let ahead = stats(today: "2026-12-01", lastDay: "2026-11-30")
        let now = moment(ahead, fetched: "2026-11-30", on: "2026-11-30")
        XCTAssertEqual(now.today, PuzzlingDay(year: 2026, month: 12, day: 1))
        XCTAssertEqual(now.totals?.solved, 14)
        XCTAssertEqual(now.streak, 5)
        XCTAssertNil(moment(ahead, fetched: "2026-11-30", on: "2026-12-01").streak)
    }

    func testTheTimelineHasTheNextTwoMidnights() {
        let prague = TimeZone(identifier: "Europe/Prague")!
        let moments = PuzzlingMoment.moments(from: ISO8601DateFormatter().date(from: "2026-12-31T21:15:00Z")!, timeZone: prague)
        XCTAssertEqual(moments.map { ISO8601DateFormatter().string(from: $0) }, ["2026-12-31T21:15:00Z", "2026-12-31T23:00:00Z", "2027-01-01T23:00:00Z"])
    }

    func testDaysOfTheCalendar() {
        XCTAssertEqual(PuzzlingDay("2028-02-29")?.daysInMonth, 29)
        XCTAssertEqual(PuzzlingDay("2028-02-29")?.adding(days: 1), PuzzlingDay("2028-03-01"))
        // 1 December 2026 is a Tuesday
        XCTAssertEqual(PuzzlingDay("2026-12-01")?.weekday, 3)
        for text in ["", "2026-12", "2026-13-01", "2026-12-00", "today", "2026-12-15T00:00:00"] {
            XCTAssertNil(PuzzlingDay(text), text)
        }
    }

    // MARK: The tap

    func testATapOpensOnlyStatisticsOrTheSignIn() {
        let site = URL(string: "https://myspeedpuzzling.com")!
        XCTAssertEqual(WidgetLink.stats(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/month")!), .period(.month))
        XCTAssertEqual(WidgetLink.stats(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/year")!), .period(.year))
        XCTAssertEqual(WidgetLink.stats(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/sign-in")!), .signIn)
        XCTAssertEqual(WidgetLink.statsURL(.month, baseURL: site), URL(string: "https://myspeedpuzzling.com/native/widget/open?show=me&period=month"))
        XCTAssertEqual(WidgetLink.statsURL(.year, baseURL: site), URL(string: "https://myspeedpuzzling.com/native/widget/open?show=me&period=year"))
        XCTAssertTrue(HotwireTab.all.contains { $0.url.lastPathComponent == WidgetLink.statsTab })

        for link in [
            "com.myspeedpuzzling.app:/widget/stats/week",
            "com.myspeedpuzzling.app:/widget/stats/month/extra",
            "com.myspeedpuzzling.app:/widget/stats/month%2F..%2Fmembership",
            "com.myspeedpuzzling.app:/widget/stats",
            "com.myspeedpuzzling.app:/widget/stats/",
            "com.myspeedpuzzling.app://widget/stats/month",
            "com.example.app:/widget/stats/month",
            "https://myspeedpuzzling.com/widget/stats/month",
        ] {
            XCTAssertNil(WidgetLink.stats(for: URL(string: link)!), link)
        }
        // The other widgets' links are no statistics, and this one is none of theirs
        XCTAssertNil(WidgetLink.stats(for: URL(string: "com.myspeedpuzzling.app:/widget/shortcut/add")!))
        XCTAssertNil(WidgetLink.shortcut(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/month")!))
        XCTAssertNil(WidgetLink.tab(for: URL(string: "com.myspeedpuzzling.app:/widget/stats/month")!))
    }
}
