import XCTest
@testable import MySpeedPuzzling

/// The app's user-agent prefix (src/Services/PlatformDetector.php reads it): the version token never changes shape,
/// the build number follows as its own token.
final class AppUserAgentTests: XCTestCase {
    func testTheBuildFollowsTheUnchangedVersionToken() {
        XCTAssertEqual(AppUserAgent.prefix(version: "1.0.0", build: "1116"), "MySpeedPuzzling iOS/1.0.0; build/1116;")
    }

    func testANonNumericOrMissingBuildIsLeftOut() {
        XCTAssertEqual(AppUserAgent.prefix(version: "1.0.0", build: nil), "MySpeedPuzzling iOS/1.0.0;")
        XCTAssertEqual(AppUserAgent.prefix(version: "1.0.0", build: ""), "MySpeedPuzzling iOS/1.0.0;")
        XCTAssertEqual(AppUserAgent.prefix(version: "1.0.0", build: "1.2"), "MySpeedPuzzling iOS/1.0.0;")
        XCTAssertEqual(AppUserAgent.prefix(version: "1.0.0", build: "12345678901"), "MySpeedPuzzling iOS/1.0.0;")
    }

    func testTheRunningAppSendsItsBuild() {
        XCTAssertTrue(AppUserAgent.current.hasPrefix("MySpeedPuzzling iOS/"))
        XCTAssertTrue(AppUserAgent.current.contains("; build/"))
    }
}
