@testable import MySpeedPuzzling
import XCTest

/// The website's rule for numbers (tests/Value/PlainNumberTest.php). Android's PlainNumberTest has the same rows
final class PlainNumberTests: XCTestCase {
    func testNeverACommaBetweenTheThousands() {
        let rows: [(Int, String)] = [
            (0, "0"), (1_000, "1000"), (18_380, "18380"), (99_999, "99999"), (100_000, "100\u{00A0}000"),
            (610_000, "610\u{00A0}000"), (1_234_567, "1\u{00A0}234\u{00A0}567"), (-1_000, "-1000"), (-100_000, "-100\u{00A0}000"),
        ]
        for (value, text) in rows { XCTAssertEqual(PlainNumber.text(value), text) }
    }
}
