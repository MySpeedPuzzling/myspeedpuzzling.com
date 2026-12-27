import Sentry
import XCTest
@testable import MySpeedPuzzling

/// Crash reporting's configuration and its last word on every event (CrashReporting.swift, crash-reporting.md)
final class CrashReportingTests: XCTestCase {
    func testTheEnvironmentFollowsTheSiteTheBuildOpens() {
        XCTAssertEqual(CrashReporting.environment(baseURL: URL(string: "https://myspeedpuzzling.com")!), "production")
        XCTAssertEqual(CrashReporting.environment(baseURL: URL(string: "https://sandbox.myspeedpuzzling.com")!), "sandbox")
        XCTAssertEqual(CrashReporting.environment(baseURL: URL(string: "http://localhost:8080")!), "development")
    }

    func testOnlyAnHttpsDsnStartsTheSdk() {
        XCTAssertNil(CrashReporting.dsn(from: nil))
        XCTAssertNil(CrashReporting.dsn(from: ""))
        XCTAssertNil(CrashReporting.dsn(from: "$(MSP_SENTRY_DSN)"))
        XCTAssertEqual(CrashReporting.dsn(from: " https://key@o1.ingest.us.sentry.io/2 "), "https://key@o1.ingest.us.sentry.io/2")
    }

    func testTheDebugBuildUnderTestSendsNothing() {
        // The test host is a Debug build: no DSN, and the SDK is never started while hosting tests
        XCTAssertNil(CrashReporting.dsn(from: Bundle.main.object(forInfoDictionaryKey: CrashReporting.dsnInfoKey)))
        XCTAssertFalse(CrashReporting.isRunning)
    }

    func testOnlyThePageThePlayerLooksAtIsReportedWhenItsProcessEnds() {
        XCTAssertTrue(WebProcessWatch.isInFront(inWindow: true, appState: .active))
        // A hidden tab or a closed sheet
        XCTAssertFalse(WebProcessWatch.isInFront(inWindow: false, appState: .active))
        // Ended while the app was away, told on the way back
        XCTAssertFalse(WebProcessWatch.isInFront(inWindow: true, appState: .background))
        XCTAssertFalse(WebProcessWatch.isInFront(inWindow: true, appState: .inactive))
    }

    /// The page is a tag, not the group: one problem is one issue in Sentry. Android's StuckScreen.fingerprint is the same
    func testStuckScreensAreGroupedByHowFarTheVisitGot() {
        XCTAssertEqual(CrashReporting.stuckFingerprint(path: "/en/puzzle/:id", stage: .started), ["screen-stuck", "started"])
        XCTAssertEqual(CrashReporting.stuckFingerprint(path: "/ja/puzzle/:id", stage: .started), ["screen-stuck", "started"])
        XCTAssertEqual(CrashReporting.stuckFingerprint(path: "/en/puzzle/:id", stage: .proposed), ["screen-stuck", "proposed"])
        XCTAssertEqual(CrashReporting.stuckFingerprint(path: "/native/en/welcome", stage: .started), ["screen-stuck", "/native/en/welcome"])
    }

    func testAnEventLeavesWithoutUrlsAndWithOnlyTheInstallationId() {
        let event = Event(level: .error)
        event.message = SentryMessage(formatted: "failed https://myspeedpuzzling.com/en/player/0191f3a2-7b4c-7d8e-9f01-23456789abcd?return=/x")
        event.exceptions = [Exception(value: "cannot open com.myspeedpuzzling.app:/native-auth?token=abc123def456ghi789 for a@b.cz", type: "NSInvalidArgumentException")]
        event.tags = ["url": "https://myspeedpuzzling.com/native/browser/t/kQ3vX9zR2mT8pW4yL6nB1cD5fG7hJ0aE", "app.build": "1327"]
        let crumb = Breadcrumb(level: .info, category: "visit")
        crumb.message = "visit proposed https://myspeedpuzzling.com/en/puzzle/0191f3a2-7b4c-7d8e-9f01-23456789abcd"
        let http = Breadcrumb(level: .info, category: "http")
        event.breadcrumbs = [crumb, http]
        let user = User(userId: "installation-id")
        user.email = "a@b.cz"
        user.ipAddress = "203.0.113.7"
        user.name = "Someone"
        event.user = user

        let scrubbed = CrashReporting.scrub(event)

        XCTAssertEqual(scrubbed?.message?.formatted, "failed /en/player/:id")
        XCTAssertEqual(scrubbed?.exceptions?.first?.value, "cannot open /native-auth for [email]")
        XCTAssertEqual(scrubbed?.tags?["url"], "/native/browser/t/:id")
        XCTAssertEqual(scrubbed?.tags?["app.build"], "1327")
        XCTAssertEqual(scrubbed?.breadcrumbs?.map(\.message), ["visit proposed /en/puzzle/:id"])
        XCTAssertEqual(scrubbed?.user?.userId, "installation-id")
        XCTAssertNil(scrubbed?.user?.email)
        XCTAssertNil(scrubbed?.user?.ipAddress)
        XCTAssertNil(scrubbed?.user?.name)
        // An empty geo, so Sentry does not look up a city from the connection IP
        let geo = scrubbed?.user?.serialize()["geo"] as? [String: Any]
        XCTAssertNotNil(geo)
        XCTAssertEqual(geo?.isEmpty, true)
    }

    func testEventWithoutUserStillGetsAnEmptyGeo() {
        let scrubbed = CrashReporting.scrub(Event(level: .error))
        XCTAssertNil(scrubbed?.user?.userId)
        XCTAssertEqual((scrubbed?.user?.serialize()["geo"] as? [String: Any])?.isEmpty, true)
    }

    @MainActor
    func testBridgeNamesAreOnlyNames() {
        XCTAssertEqual(BridgeTrail.name("store-subscription"), "store-subscription")
        XCTAssertEqual(BridgeTrail.name("connect"), "connect")
        XCTAssertNil(BridgeTrail.name("https://evil.example/x"))
        XCTAssertNil(BridgeTrail.name("a@b.cz"))
        XCTAssertNil(BridgeTrail.name(42))
    }
}
