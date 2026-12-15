import XCTest
@testable import MySpeedPuzzling

/// A page the server never answers fails soon (LoadLimit.swift); the walks: NoEndlessLoadingTests
final class LoadLimitTests: XCTestCase {
    func testAPageLoadWaitsNoLongerThanTheLimit() throws {
        let url = try XCTUnwrap(URL(string: "https://myspeedpuzzling.com/en/hub"))
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url)).timeoutInterval, LoadLimit.silence)
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url)).url, url)
        // A shorter one of its own stays
        XCTAssertEqual(LoadLimit.limited(URLRequest(url: url, timeoutInterval: 5)).timeoutInterval, 5)
    }
}
