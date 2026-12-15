import StoreKit
import StoreKitTest
import XCTest
@testable import MySpeedPuzzling

/// The StoreKit side of the component against ios/StoreKit/MySpeedPuzzling.storekit (H section 18.2). Xcode-signed
/// transactions test the app only - our server refuses them (H row A32).
@MainActor
final class StoreKitBillingTests: XCTestCase {
    typealias C = StoreSubscriptionContract

    private var session: SKTestSession!
    private var billing: StoreKitBilling!
    private let token = UUID(uuidString: "0b5c6a52-3c1e-5f0e-9a7d-2f4b8c1d9e10")!

    /// The bundled configuration, optionally without the intro offers: Xcode's StoreKit environment verifies an
    /// eligibility JWS against a key we cannot sign with here, so purchase flows run on products without a trial.
    /// Whether our server's `allowIntroductoryOffer` wins is the sandbox spike of H section 13.3 (WP8).
    private static func configuration(withTrial: Bool) throws -> URL {
        let bundled = try XCTUnwrap(Bundle(for: StoreKitBillingTests.self).url(forResource: "MySpeedPuzzling", withExtension: "storekit"))
        guard !withTrial else { return bundled }

        var json = try XCTUnwrap(JSONSerialization.jsonObject(with: Data(contentsOf: bundled)) as? [String: Any])
        var groups = try XCTUnwrap(json["subscriptionGroups"] as? [[String: Any]])
        for index in groups.indices {
            var subscriptions = try XCTUnwrap(groups[index]["subscriptions"] as? [[String: Any]])
            for item in subscriptions.indices {
                subscriptions[item]["introductoryOffer"] = nil
            }
            groups[index]["subscriptions"] = subscriptions
        }
        json["subscriptionGroups"] = groups
        let url = FileManager.default.temporaryDirectory.appendingPathComponent("MySpeedPuzzlingNoTrial.storekit")
        try JSONSerialization.data(withJSONObject: json).write(to: url)
        return url
    }

    override func setUp() async throws {
        try startSession(withTrial: false)
        billing = StoreKitBilling()
        billing.sync = {}
    }

    private func startSession(withTrial: Bool) throws {
        session = try SKTestSession(contentsOf: Self.configuration(withTrial: withTrial))
        session.resetToDefaultState()
        session.clearTransactions()
        session.disableDialogs = true
    }

    override func tearDown() async throws {
        session.clearTransactions()
    }

    private let monthlyOnly = [C.RequestedProduct(plan: "monthly", productId: "com.myspeedpuzzling.membership.monthly")]

    private func request(_ plan: String) -> C.PurchaseRequest {
        C.PurchaseRequest(plan: plan, productId: C.products[plan]!, accountToken: token, introEligibilityJws: nil)
    }

    private func request(_ plan: String, jws: String?) -> C.PurchaseRequest {
        C.PurchaseRequest(plan: plan, productId: C.products[plan]!, accountToken: token, introEligibilityJws: jws)
    }

    /// The payload of a compact JWS.
    private func payload(_ jws: String) throws -> [String: Any] {
        let parts = jws.split(separator: ".")
        XCTAssertEqual(parts.count, 3)
        var base64 = String(parts[1]).replacingOccurrences(of: "-", with: "+").replacingOccurrences(of: "_", with: "/")
        base64 += String(repeating: "=", count: (4 - base64.count % 4) % 4)
        let data = try XCTUnwrap(Data(base64Encoded: base64))
        return try XCTUnwrap(JSONSerialization.jsonObject(with: data) as? [String: Any])
    }

    func testConnectLoadsBothPlansWithLocalizedPricesAndTheTrial() async throws {
        try startSession(withTrial: true)
        let reply = await billing.connect(requested: C.standardProducts.reversed())

        XCTAssertNil(reply.error)
        XCTAssertTrue(reply.canMakePayments)
        XCTAssertEqual(reply.products.map(\.plan), ["yearly", "monthly"])
        guard reply.products.count == 2 else { return }
        let monthly = reply.products[1]
        XCTAssertEqual(monthly.productId, "com.myspeedpuzzling.membership.monthly")
        XCTAssertEqual(monthly.price, "6")
        XCTAssertEqual(monthly.currency, "USD")
        XCTAssertEqual(monthly.period, "P1M")
        XCTAssertTrue(monthly.displayPrice.contains("6.00"), monthly.displayPrice)
        XCTAssertEqual(monthly.introOffer, C.IntroOffer(period: "P1W", eligible: true))
        XCTAssertEqual(reply.products[0].period, "P1Y")
        XCTAssertTrue(reply.owned.isEmpty)
        print("connect appTransactionId: \(reply.appTransactionId ?? "nil")")
    }

    func testAProductWithATrialIsNeverBoughtWithoutOurEligibilityJws() async throws {
        try startSession(withTrial: true)
        let outcome = await billing.purchase(request("monthly", jws: nil), confirmIn: nil)
        XCTAssertEqual(outcome, .failed("eligibility_required"))
        XCTAssertTrue(session.allTransactions().isEmpty)
    }

    func testPurchaseRepliesWithTheSignedTransactionCarryingTheAccountToken() async throws {
        var finished: [String] = []
        billing.onFinish = { finished.append($0.productID) }
        let outcome = await billing.purchase(request("monthly"), confirmIn: nil)

        guard case let .purchased(productId, jws) = outcome else {
            return XCTFail("expected purchased, got \(String(describing: outcome))")
        }
        XCTAssertEqual(productId, "com.myspeedpuzzling.membership.monthly")
        let transaction = try payload(jws)
        XCTAssertEqual(transaction["productId"] as? String, productId)
        XCTAssertEqual((transaction["appAccountToken"] as? String)?.lowercased(), token.uuidString.lowercased())

        // Finished at once (H section 15.3) and still an entitlement, so `owned` and restore return it
        XCTAssertEqual(finished, [productId])
        let connect = await billing.connect(requested: monthlyOnly)
        XCTAssertEqual(connect.owned.map(\.productId), [productId])
    }

    func testADiscountedProductIsLoadedBoughtAndRestored() async throws {
        let discounted = "com.myspeedpuzzling.membership.monthly.d20"
        let requested = monthlyOnly + [
            C.RequestedProduct(plan: "monthly", productId: discounted),
            // Not sold (yet): left out of the reply, the rest still comes
            C.RequestedProduct(plan: "monthly", productId: "com.myspeedpuzzling.membership.monthly.d7"),
        ]
        let reply = await billing.connect(requested: requested)
        XCTAssertNil(reply.error)
        XCTAssertEqual(reply.products.map(\.productId), [monthlyOnly[0].productId, discounted])
        XCTAssertEqual(reply.products.map(\.plan), ["monthly", "monthly"])
        XCTAssertEqual(reply.products.map(\.price), ["6", "4.8"])
        XCTAssertNil(reply.products.last?.introOffer, "a discounted product carries no trial")

        let request = C.PurchaseRequest(plan: "monthly", productId: discounted, accountToken: token, introEligibilityJws: nil)
        guard case let .purchased(productId, _) = await billing.purchase(request, confirmIn: nil) else {
            return XCTFail("the discounted product was not bought")
        }
        XCTAssertEqual(productId, discounted)

        guard case let .ok(jws) = await billing.restore() else { return XCTFail("restore failed") }
        XCTAssertEqual(try jws.map { try payload($0)["productId"] as? String }, [discounted])
    }

    func testAForgedEligibilityJwsBuysNoTrial() async throws {
        // Xcode 27.2's local StoreKit never answers this purchase (it waits for ever, 2026-12-02) - the real check is the
        // Apple sandbox spike of H section 13.3 (billing-runbook.md)
        guard ProcessInfo.processInfo.environment["MSP_STOREKIT_FORGED_JWS_TEST"] == "1" else {
            throw XCTSkip("Xcode 27.2's StoreKit test environment never answers a purchase with a forged eligibility JWS")
        }
        try startSession(withTrial: true)
        let outcome = await billing.purchase(request("monthly", jws: "forged.eligibility.jws"), confirmIn: nil)
        XCTAssertEqual(outcome, .failed("unknown"))
    }

    func testRestoreReturnsTheEntitlementsAfterSync() async throws {
        var synced = false
        billing.sync = { synced = true }
        let result1 = await billing.restore()
        XCTAssertEqual(result1, .ok([]))

        _ = await billing.purchase(request("yearly"), confirmIn: nil)
        let restored = await billing.restore()
        guard case let .ok(jws) = restored else { return XCTFail("restore failed") }

        XCTAssertTrue(synced)
        XCTAssertEqual(jws.count, 1)
        XCTAssertEqual(try payload(jws[0])["productId"] as? String, "com.myspeedpuzzling.membership.yearly")
    }

    func testRestoreCancelledByTheUser() async throws {
        billing.sync = { throw StoreKitError.userCancelled }
        let result2 = await billing.restore()
        XCTAssertEqual(result2, .cancelled)
    }

    func testRestoreWhenSyncFailsStillReturnsWhatIsOnTheDevice() async throws {
        _ = await billing.purchase(request("monthly"), confirmIn: nil)
        billing.sync = { throw StoreKitError.networkError(URLError(.notConnectedToInternet)) }
        let restored = await billing.restore()
        guard case let .ok(jws) = restored else { return XCTFail("restore failed") }
        XCTAssertEqual(jws.count, 1)
    }

    func testCancelAndFailures() async throws {
        try await session.setSimulatedError(.generic(.userCancelled), forAPI: StoreKitPurchaseAPI())
        let result3 = await billing.purchase(request("monthly"), confirmIn: nil)
        XCTAssertEqual(result3, .cancelled)

        try await session.setSimulatedError(.purchase(.purchaseNotAllowed), forAPI: StoreKitPurchaseAPI())
        let result4 = await billing.purchase(request("monthly"), confirmIn: nil)
        XCTAssertEqual(result4, .failed("not_allowed"))

        try await session.setSimulatedError(.generic(.networkError(URLError(.notConnectedToInternet))), forAPI: StoreKitPurchaseAPI())
        let result5 = await billing.purchase(request("monthly"), confirmIn: nil)
        XCTAssertEqual(result5, .failed("network"))

        try await session.setSimulatedError(nil, forAPI: StoreKitPurchaseAPI())
        try await session.setSimulatedError(.generic(.networkError(URLError(.notConnectedToInternet))), forAPI: StoreKitLoadProductsAPI())
        let connect = await billing.connect(requested: monthlyOnly)
        // The test environment reports a simulated load failure as a system error
        XCTAssertNotNil(connect.error)
        XCTAssertTrue(connect.products.isEmpty)
        try await session.setSimulatedError(nil, forAPI: StoreKitLoadProductsAPI())
    }

    func testInvalidRequestBuysNothing() async throws {
        let result6 = await billing.purchase(nil, confirmIn: nil)
        XCTAssertEqual(result6, .failed("invalid_request"))
        XCTAssertTrue(session.allTransactions().isEmpty)
    }

    func testAskToBuyIsPendingAndTheApprovalIsFinishedByTheLaunchListener() async throws {
        session.askToBuyEnabled = true
        let finished = expectation(description: "approved transaction finished")
        finished.assertForOverFulfill = false
        billing.onFinish = { transaction in
            if transaction.productID == "com.myspeedpuzzling.membership.monthly" { finished.fulfill() }
        }
        billing.startObservingTransactions()

        let result7 = await billing.purchase(request("monthly"), confirmIn: nil)

        XCTAssertEqual(result7, .pending)

        let pending = try XCTUnwrap(session.allTransactions().first)
        XCTAssertTrue(pending.pendingAskToBuyConfirmation)
        try session.approveAskToBuyTransaction(identifier: pending.identifier)

        await fulfillment(of: [finished], timeout: 20)
    }

    func testTheLaunchListenerFinishesRenewals() async throws {
        _ = await billing.purchase(request("monthly"), confirmIn: nil)

        let renewed = expectation(description: "renewal finished")
        renewed.assertForOverFulfill = false
        billing.onFinish = { _ in renewed.fulfill() }
        billing.startObservingTransactions()

        try session.forceRenewalOfSubscription(productIdentifier: "com.myspeedpuzzling.membership.monthly")

        await fulfillment(of: [renewed], timeout: 20)
    }
}
