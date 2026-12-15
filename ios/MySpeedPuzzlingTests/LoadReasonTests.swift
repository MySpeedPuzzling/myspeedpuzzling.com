import XCTest
@testable import MySpeedPuzzling

/// The error screen says only what its checks show (LoadReason.swift); the walks: NoEndlessLoadingTests
@MainActor
final class LoadReasonTests: XCTestCase {
    func testTheReasonFollowsFromTheAnswers() {
        XCTAssertEqual(LoadReason.decide(online: false, server: .none, internet: false), .offline)
        XCTAssertEqual(LoadReason.decide(online: true, server: .none, internet: false), .connection)
        XCTAssertEqual(LoadReason.decide(online: true, server: .none, internet: true), .server)
        XCTAssertEqual(LoadReason.decide(online: true, server: .broken, internet: true), .server)
        XCTAssertEqual(LoadReason.decide(online: true, server: .works, internet: false), .page)
        // iOS says offline (a VPN, a late update) and something answers all the same: never "offline"
        XCTAssertEqual(LoadReason.decide(online: false, server: .works, internet: false), .page)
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

    func testAPageLoadsAgainByItselfOnlyOnce() throws {
        LoadAutoRetry.forget()
        let url = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        let now = Date()
        XCTAssertTrue(LoadAutoRetry.allows(url, now: now))
        XCTAssertFalse(LoadAutoRetry.allows(url, now: now.addingTimeInterval(60)))
        XCTAssertTrue(LoadAutoRetry.allows(url, now: now.addingTimeInterval(LoadAutoRetry.window + 1)))
        XCTAssertFalse(LoadAutoRetry.allows(nil, now: now))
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
