import UIKit
import XCTest
@testable import MySpeedPuzzling

/// Portrait only (Jan 2026-12-04, native-chrome.md "Portrait only"): Info.plist keeps all four orientations for the App
/// Store's upload validation, the app delegate's answer locks the app to portrait.
final class AppOrientationTests: XCTestCase {
    func testTheAppShowsPortraitOnly() {
        XCTAssertEqual(AppOrientation.supported, .portrait)
        XCTAssertEqual(AppDelegate().application(UIApplication.shared, supportedInterfaceOrientationsFor: nil), .portrait)
    }

    func testInfoPlistStillListsEveryOrientationForTheUploadValidation() {
        let listed = Bundle.main.object(forInfoDictionaryKey: "UISupportedInterfaceOrientations") as? [String]
        XCTAssertEqual(Set(listed ?? []), [
            "UIInterfaceOrientationPortrait",
            "UIInterfaceOrientationPortraitUpsideDown",
            "UIInterfaceOrientationLandscapeLeft",
            "UIInterfaceOrientationLandscapeRight",
        ])
    }
}
