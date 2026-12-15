import StoreKit
import XCTest
@testable import MySpeedPuzzling

/// The pure parts of the store-subscription contract (docs/features/mobile-apps/store-billing-bridge.md).
final class StoreSubscriptionContractTests: XCTestCase {
    typealias C = StoreSubscriptionContract

    private let token = "0b5c6a52-3c1e-5f0e-9a7d-2f4b8c1d9e10"

    private func decode<T: Decodable>(_ json: String) -> T? {
        try? JSONDecoder().decode(T.self, from: Data(json.utf8))
    }

    private func json<T: Encodable>(_ value: T) throws -> [String: Any] {
        try XCTUnwrap(JSONSerialization.jsonObject(with: JSONEncoder().encode(value)) as? [String: Any])
    }

    func testConnectKeepsOnlyAllowlistedProductsInThePagesOrder() throws {
        let data: C.ConnectData = try XCTUnwrap(decode("""
        {"products": [
            {"plan": "yearly", "appleProductId": "com.myspeedpuzzling.membership.yearly", "googleProductId": "membership"},
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly"},
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly"},
            {"plan": "weekly", "appleProductId": "com.myspeedpuzzling.membership.weekly"},
            {"plan": "yearly", "appleProductId": "com.example.coins"}
        ]}
        """))
        XCTAssertEqual(data.requested.map(\.plan), ["yearly", "monthly"])

        let empty: C.ConnectData = try XCTUnwrap(decode("{}"))
        XCTAssertEqual(empty.requested, C.standardProducts)
        XCTAssertEqual(empty.requested.map(\.plan), ["monthly", "yearly"])
    }

    func testDiscountedProductsAreAcceptedByPattern() throws {
        XCTAssertEqual(C.plan(of: "com.myspeedpuzzling.membership.monthly.d5"), "monthly")
        XCTAssertEqual(C.plan(of: "com.myspeedpuzzling.membership.yearly.d20"), "yearly")
        // A percentage nobody sells today: adding it later needs no new app version
        XCTAssertEqual(C.plan(of: "com.myspeedpuzzling.membership.monthly.d99"), "monthly")

        for foreign in [
            "com.myspeedpuzzling.membership.monthly.d", "com.myspeedpuzzling.membership.monthly.d0",
            "com.myspeedpuzzling.membership.monthly.d05", "com.myspeedpuzzling.membership.monthly.d100",
            "com.myspeedpuzzling.membership.monthly.d-5", "com.myspeedpuzzling.membership.monthly.d2x",
            "com.myspeedpuzzling.membership.monthly.d20.x", "com.myspeedpuzzling.membership.monthly.d２０",
            "com.myspeedpuzzling.membership.monthlyd20", "com.myspeedpuzzling.membership.lifetime.d20",
            "x.com.myspeedpuzzling.membership.monthly.d20", "",
        ] {
            XCTAssertNil(C.plan(of: foreign), foreign)
        }

        // The standard product and its discounted version together: the page crosses the standard price out
        let data: C.ConnectData = try XCTUnwrap(decode("""
        {"products": [
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly"},
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly.d20"},
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.monthly.d20"},
            {"plan": "monthly", "appleProductId": "com.myspeedpuzzling.membership.yearly.d20"}
        ]}
        """))
        XCTAssertEqual(data.requested.map(\.productId), [
            "com.myspeedpuzzling.membership.monthly", "com.myspeedpuzzling.membership.monthly.d20",
        ])

        XCTAssertEqual(
            C.purchaseRequest(decode("""
            {"plan": "yearly", "productId": "com.myspeedpuzzling.membership.yearly.d20", "accountToken": "\(token)"}
            """))?.productId,
            "com.myspeedpuzzling.membership.yearly.d20"
        )
        XCTAssertNil(C.purchaseRequest(decode("""
        {"plan": "monthly", "productId": "com.myspeedpuzzling.membership.yearly.d20", "accountToken": "\(token)"}
        """)), "discounted product of another plan")
    }

    func testPurchaseIsAcceptedOnlyWithinTheAllowlist() {
        XCTAssertEqual(
            C.purchaseRequest(decode("""
            {"plan": "monthly", "productId": "com.myspeedpuzzling.membership.monthly", "accountToken": "\(token)", "introEligibilityJws": "a.b.c"}
            """)),
            C.PurchaseRequest(plan: "monthly", productId: "com.myspeedpuzzling.membership.monthly", accountToken: UUID(uuidString: token)!, introEligibilityJws: "a.b.c")
        )
        XCTAssertNil(C.purchaseRequest(decode("""
        {"plan": "monthly", "productId": "com.myspeedpuzzling.membership.yearly", "accountToken": "\(token)"}
        """)), "product of another plan")
        XCTAssertNil(C.purchaseRequest(decode("""
        {"plan": "lifetime", "productId": "com.myspeedpuzzling.membership.lifetime", "accountToken": "\(token)"}
        """)))
        XCTAssertNil(C.purchaseRequest(decode("""
        {"plan": "monthly", "productId": "com.myspeedpuzzling.membership.monthly", "accountToken": "player@example.com"}
        """)), "the account token must be a UUID")
        XCTAssertNil(C.purchaseRequest(nil))
        XCTAssertNil(C.purchaseRequest(decode("""
        {"plan": "yearly", "productId": "com.myspeedpuzzling.membership.yearly", "accountToken": "\(token)", "introEligibilityJws": ""}
        """))?.introEligibilityJws, "an empty JWS counts as none")
    }

    func testPeriodsAndPrices() {
        XCTAssertEqual(C.isoPeriod(value: 7, unit: .day), "P1W")
        XCTAssertEqual(C.isoPeriod(value: 14, unit: .day), "P2W")
        XCTAssertEqual(C.isoPeriod(value: 3, unit: .day), "P3D")
        XCTAssertEqual(C.isoPeriod(value: 1, unit: .week), "P1W")
        XCTAssertEqual(C.isoPeriod(value: 1, unit: .month), "P1M")
        XCTAssertEqual(C.isoPeriod(value: 1, unit: .year), "P1Y")
        XCTAssertEqual(C.priceString(Decimal(string: "6.00")!), "6")
        XCTAssertEqual(C.priceString(Decimal(string: "5.99")!), "5.99")
        XCTAssertEqual(C.priceString(Decimal(1500)), "1500")
    }

    func testStoreKitErrorsMapToTheContractsCodes() {
        XCTAssertNil(C.failureCode(for: StoreKitError.userCancelled))
        XCTAssertEqual(C.failureCode(for: StoreKitError.networkError(URLError(.notConnectedToInternet))), "network")
        XCTAssertEqual(C.failureCode(for: StoreKitError.notAvailableInStorefront), "product_unavailable")
        XCTAssertEqual(C.failureCode(for: Product.PurchaseError.purchaseNotAllowed), "not_allowed")
        XCTAssertEqual(C.failureCode(for: Product.PurchaseError.productUnavailable), "product_unavailable")
        XCTAssertEqual(C.failureCode(for: Product.PurchaseError.invalidOfferSignature), "unknown")
        XCTAssertEqual(C.failureCode(for: URLError(.timedOut)), "network")
    }

    func testRepliesMatchTheContract() throws {
        let purchased = try json(C.reply(.purchased(productId: "com.myspeedpuzzling.membership.monthly", jws: "a.b.c")))
        XCTAssertEqual(purchased as NSDictionary, ["status": "purchased", "productId": "com.myspeedpuzzling.membership.monthly", "jws": "a.b.c"])

        XCTAssertEqual(try json(C.reply(C.PurchaseOutcome.pending)) as NSDictionary, ["status": "pending"])
        XCTAssertEqual(try json(C.reply(C.PurchaseOutcome.cancelled)) as NSDictionary, ["status": "cancelled"])
        XCTAssertEqual(try json(C.manageClosed) as NSDictionary, ["status": "closed"])

        let failed = try json(C.reply(C.PurchaseOutcome.failed("network")))
        XCTAssertEqual(failed["status"] as? String, "failed")
        XCTAssertEqual(failed["code"] as? String, "network")
        XCTAssertEqual(failed["message"] as? String, C.message(for: "network"))

        XCTAssertEqual(try json(C.reply(.ok(["x.y.z"]))) as NSDictionary, ["status": "ok", "jws": ["x.y.z"]])

        let product = C.ProductInfo(plan: "monthly", productId: "p", displayName: "M", displayPrice: "$6.00", price: "6", currency: "USD", period: "P1M", introOffer: nil)
        let connect = try json(C.ConnectReply(canMakePayments: true, products: [product], appTransactionId: nil, owned: [], error: nil))
        XCTAssertEqual(connect["store"] as? String, "app_store")
        XCTAssertNil(connect["appTransactionId"], "left out when unknown")
        XCTAssertNil(connect["error"])
        let first = try XCTUnwrap((connect["products"] as? [[String: Any]])?.first)
        XCTAssertTrue(first["introOffer"] is NSNull, "introOffer is always present, null without an offer")
    }

    func testEveryFailureCodeHasATextInAllSixLocales() throws {
        for locale in ["en", "cs", "de", "es", "fr", "ja"] {
            let path = try XCTUnwrap(Bundle.main.path(forResource: "Localizable", ofType: "strings", inDirectory: nil, forLocalization: locale), locale)
            let strings = try XCTUnwrap(NSDictionary(contentsOfFile: path) as? [String: String])
            for code in C.failureCodes {
                XCTAssertNotNil(strings["store_billing.error.\(code)"], "\(locale): \(code)")
            }
        }
        XCTAssertNotEqual(C.message(for: "network"), "store_billing.error.network")
        XCTAssertEqual(C.message(for: "made-up"), C.message(for: "unknown"))
    }

    /// The component's name in the user agent - the server's contract (NativeContractTest::BRIDGE_COMPONENTS); it is
    /// registered in AppDelegate's one list only when MSP_STORE_BILLING is on.
    func testTheComponentKeepsItsContractName() {
        XCTAssertEqual(StoreSubscriptionComponent.name, "store-subscription")
    }

    func testTheBuildSettingIsRead() {
        XCTAssertTrue(Environment.isEnabled("YES"))
        XCTAssertTrue(Environment.isEnabled(true))
        XCTAssertFalse(Environment.isEnabled("NO"))
        XCTAssertFalse(Environment.isEnabled(""))
        XCTAssertFalse(Environment.isEnabled(nil))
        // This branch builds with billing on (ios/Config/*.xcconfig)
        XCTAssertTrue(Environment.storeBillingEnabled)
    }
}
