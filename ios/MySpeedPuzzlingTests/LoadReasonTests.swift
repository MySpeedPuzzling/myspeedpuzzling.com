import XCTest
@testable import MySpeedPuzzling

/// The error screen says only what its checks show (LoadReason.swift); the walks: NoEndlessLoadingTests
@MainActor
final class LoadReasonTests: XCTestCase {
    func testTheReasonFollowsFromTheAnswers() {
        func reason(_ online: Bool, _ server: LoadReason.Answer, edge: Bool, apple: Bool) -> LoadReason {
            LoadReason.decide(online: online, server: server, edge: edge, apple: apple)
        }
        XCTAssertEqual(reason(false, .none, edge: false, apple: false), .offline)
        XCTAssertEqual(reason(true, .none, edge: false, apple: false), .connection)
        XCTAssertEqual(reason(true, .none, edge: true, apple: true), .server)
        XCTAssertEqual(reason(true, .none, edge: true, apple: false), .server)
        XCTAssertEqual(reason(true, .broken, edge: false, apple: false), .trouble)
        XCTAssertEqual(reason(true, .works, edge: false, apple: false), .page)
        // A filter that blocks only us, a Wi-Fi that lets Apple's test through before its sign-in: not "our side"
        XCTAssertEqual(reason(true, .none, edge: false, apple: true), .unclear)
        // iOS says offline (a VPN, a late update) and something answers all the same: never "offline"
        XCTAssertEqual(reason(false, .works, edge: false, apple: false), .page)
        XCTAssertEqual(reason(false, .none, edge: true, apple: true), .server)
    }

    func testOnlyCloudflaresOwnAnswerCounts() {
        XCTAssertTrue(LoadReason.isCloudflares(status: 200, body: "fl=1\nh=img.myspeedpuzzling.com\n"))
        XCTAssertFalse(LoadReason.isCloudflares(status: 404, body: "nginx"))
        XCTAssertFalse(LoadReason.isCloudflares(status: 200, body: "<html>Sign in</html>"))
    }

    func testAnAnswerOfOurs() {
        XCTAssertEqual(LoadReason.answer(status: nil), .none)
        XCTAssertEqual(LoadReason.answer(status: 200), .works)
        XCTAssertEqual(LoadReason.answer(status: 403), .works)
        XCTAssertEqual(LoadReason.answer(status: 503), .broken)
    }

    /// A hotel Wi-Fi answers with its own page: that is no internet, and never "on our side"
    func testASignInPageIsNotApplesAnswer() {
        XCTAssertTrue(LoadReason.isApplesSuccess(status: 200, body: "<HTML><HEAD><TITLE>Success</TITLE></HEAD><BODY>Success</BODY></HTML>"))
        XCTAssertFalse(LoadReason.isApplesSuccess(status: 200, body: "<html><title>Hotel Wi-Fi</title>Sign in for Success</html>"))
        XCTAssertFalse(LoadReason.isApplesSuccess(status: 302, body: ""))
    }

    func testTheChecksSlowDownAndSpread() {
        XCTAssertEqual([0, 1, 2, 3, 50].map { LoadRecheck.pause(attempt: $0, spread: 1) }, [15, 30, 60, 60, 60])
        XCTAssertGreaterThan(Set((0..<20).map { _ in LoadRecheck.pause(attempt: 0) }).count, 1)
    }

    func testAPageLoadsAgainByItselfNeverInALoop() throws {
        LoadAutoRetry.forget()
        defer { LoadAutoRetry.forget() }
        let url = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        let now = Date()
        func wait(_ seconds: TimeInterval, afterOutage: Bool) -> TimeInterval? {
            LoadAutoRetry.wait(url, afterOutage: afterOutage, now: now.addingTimeInterval(seconds))
        }
        XCTAssertEqual(wait(0, afterOutage: false), 0)
        LoadAutoRetry.tried(url, now: now)
        // Failed again although the server answered all the time: the player decides
        XCTAssertNil(wait(20, afterOutage: false))
        XCTAssertEqual(wait(121, afterOutage: false), 0)
        // The server was away meanwhile: once more, not at once
        XCTAssertEqual(wait(20, afterOutage: true), 40)
        XCTAssertEqual(wait(61, afterOutage: true), 0)
        LoadAutoRetry.tried(url, now: now.addingTimeInterval(61))
        LoadAutoRetry.tried(url, now: now.addingTimeInterval(125))
        XCTAssertNil(wait(400, afterOutage: true), "three in ten minutes")
        XCTAssertEqual(wait(800, afterOutage: true), 0)
    }

    /// "Try again" after a 599: the server was there, no second load by itself. Every other error screen keeps its rescue
    func testTryAgainWithASlowServerIsTheOnlyTry() throws {
        defer { LoadAutoRetry.forget() }
        let url = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        let now = Date()
        for kind: ErrorKind in [.offline, .timeout, .notFound, .forbidden, .server, .generic, .ended, .slow] {
            LoadAutoRetry.forget()
            LoadAutoRetry.triedByHand(url, kind: kind, now: now)
            func wait(_ seconds: TimeInterval, afterOutage: Bool) -> TimeInterval? {
                LoadAutoRetry.wait(url, afterOutage: afterOutage, now: now.addingTimeInterval(seconds))
            }
            XCTAssertEqual(wait(16, afterOutage: false), kind == .slow ? nil : 0, kind.rawValue)
            // The server away meanwhile: it still comes back by itself
            XCTAssertEqual(wait(16, afterOutage: true), kind == .slow ? 44 : 0, kind.rawValue)
            XCTAssertEqual(wait(121, afterOutage: false), 0, kind.rawValue)
        }
    }

    func testEveryTextExistsInEveryLanguage() {
        let keys = LoadReason.allCases.flatMap { [$0.titleKey, $0.messageKey] }
            + ["error.reason.finding.title", "error.reason.finding.message", "loading.slow", "error.mail.subject", "error.mail.intro"]
        for key in keys {
            let english = AppLanguage.text(key, language: "en")
            for language in AppLanguage.supported {
                let text = AppLanguage.text(key, language: language)
                XCTAssertNotEqual(text, key, "\(language): \(key)")
                if language != "en" { XCTAssertNotEqual(text, english, "\(language): \(key)") }
            }
        }
    }
}
