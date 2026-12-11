import Photos
import XCTest
@testable import MySpeedPuzzling

/// The share sheet's Copy image / Save image (ImageActionsComponent.swift, SiteImageDownload.swift; Android ImageActionsTest)
final class ImageActionsTests: XCTestCase {
    private let base = URL(string: "https://myspeedpuzzling.com")!

    func testOnlyAPathOfTheAppsOwnSiteIsDownloaded() {
        XCTAssertEqual(
            SiteImageDownload.siteURL(path: "/result-image/0193?v=2&e=k", baseURL: base)?.absoluteString,
            "https://myspeedpuzzling.com/result-image/0193?v=2&e=k"
        )
        XCTAssertNotNil(SiteImageDownload.siteURL(path: "/en/result/0193/story/abc.jpg?l=en", baseURL: base))
        XCTAssertNil(SiteImageDownload.siteURL(path: "https://evil.example.com/x.jpg", baseURL: base))
        XCTAssertNil(SiteImageDownload.siteURL(path: "//evil.example.com/x.jpg", baseURL: base))
        XCTAssertNil(SiteImageDownload.siteURL(path: "/\\evil.example.com/x.jpg", baseURL: base))
        XCTAssertNil(SiteImageDownload.siteURL(path: "", baseURL: base))
    }

    func testThePictureKeepsTheTypeTheServerAnswered() {
        XCTAssertEqual(SiteImageDownload.type(of: "image/png"), .png)
        XCTAssertEqual(SiteImageDownload.type(of: "image/jpeg"), .jpeg)
        XCTAssertEqual(SiteImageDownload.type(of: nil), .jpeg)
    }

    func testSavingNeedsAddAccessFullOrLimited() {
        XCTAssertTrue(ImageActions.maySave(.authorized))
        XCTAssertTrue(ImageActions.maySave(.limited))
        XCTAssertFalse(ImageActions.maySave(.denied))
        XCTAssertFalse(ImageActions.maySave(.restricted))
        XCTAssertFalse(ImageActions.maySave(.notDetermined))
    }
}
