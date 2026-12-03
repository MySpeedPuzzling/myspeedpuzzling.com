import HotwireNative
import XCTest
@testable import MySpeedPuzzling

/// App Store-initiated purchases (PurchaseIntentRouter, store-billing-bridge.md "Outside the page"): an intent only
/// opens the server's locale-free membership entry, with the plan of one of our products - never a purchase.
final class PurchaseIntentRouterTests: XCTestCase {
    private let production = URL(string: "https://myspeedpuzzling.com")!

    func testAnIntentForOurProductsOpensTheMembershipPageWithItsPlan() {
        XCTAssertEqual(
            PurchaseIntentRouter.url(productId: "com.myspeedpuzzling.membership.monthly", baseURL: production),
            URL(string: "https://myspeedpuzzling.com/native/membership/open?plan=monthly")
        )
        XCTAssertEqual(
            PurchaseIntentRouter.url(productId: "com.myspeedpuzzling.membership.yearly", baseURL: URL(string: "http://localhost:8080")!),
            URL(string: "http://localhost:8080/native/membership/open?plan=yearly")
        )
    }

    func testAnUnknownProductOpensTheMembershipPageWithoutAPlan() {
        for productId in ["com.example.other", "", "monthly", "com.myspeedpuzzling.membership.monthly?x=1"] {
            XCTAssertEqual(
                PurchaseIntentRouter.url(productId: productId, baseURL: production),
                URL(string: "https://myspeedpuzzling.com/native/membership/open"),
                productId
            )
        }
    }

    /// The Profile tab: a fallback, so the bundled path configuration needs no rule for the URL
    func testItOpensInTheProfileTab() {
        XCTAssertEqual(PurchaseIntentRouter.tab, "profile")
        XCTAssertTrue(HotwireTab.all.contains { $0.url.lastPathComponent == PurchaseIntentRouter.tab })
    }
}
