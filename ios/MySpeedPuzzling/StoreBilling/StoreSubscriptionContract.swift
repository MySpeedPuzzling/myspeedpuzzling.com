import Foundation
import StoreKit

/// The web <-> native contract of the `store-subscription` bridge component, iOS side
/// (docs/features/mobile-apps/store-billing-bridge.md). The message shapes, the allowlist and the small conversions;
/// everything here is pure and unit-tested.
enum StoreSubscriptionContract {
    static let componentName = "store-subscription"
    static let store = "app_store"

    /// plan -> App Store product id. Must match AppStoreProducts on the server - permanent (V1-PLAN section 5.3).
    static let products: [String: String] = [
        "monthly": "com.myspeedpuzzling.membership.monthly",
        "yearly": "com.myspeedpuzzling.membership.yearly",
    ]

    /// The plan a product id sells, nil for anything that is not ours. Next to the two products above: their discounted
    /// versions for players with a percentage voucher, `<product id>.d<percent>` with 1-99 and no leading zero
    /// (`com.myspeedpuzzling.membership.monthly.d20`). A pattern, so a new percentage needs no new app version. It is
    /// an allowlist, not a permission: whether the player may have the discount is checked by the server alone, before
    /// it gives any membership for the purchase.
    static func plan(of productId: String) -> String? {
        for (plan, id) in products {
            if productId == id { return plan }
            guard productId.hasPrefix(id + ".d") else { continue }
            let percent = productId.dropFirst(id.count + 2)
            if (1...2).contains(percent.count), percent.first != "0", percent.allSatisfy({ ("0"..."9").contains($0) }) {
                return plan
            }
        }
        return nil
    }

    /// One product the page asks for.
    struct RequestedProduct: Equatable {
        let plan: String
        let productId: String
    }

    static let standardProducts = ["monthly", "yearly"].compactMap { plan in
        products[plan].map { RequestedProduct(plan: plan, productId: $0) }
    }

    // MARK: Requests (web -> native)

    struct ConnectData: Decodable {
        struct Item: Decodable {
            let plan: String?
            let appleProductId: String?
        }

        let products: [Item]?

        /// The allowlisted products the page asks for, in its order; both standard ones when it names none. A plan may
        /// come twice: the standard product and its discounted version (the page shows the standard price crossed out).
        var requested: [RequestedProduct] {
            guard let products else { return StoreSubscriptionContract.standardProducts }
            var requested: [RequestedProduct] = []
            for item in products {
                guard let plan = item.plan, let id = item.appleProductId,
                      StoreSubscriptionContract.plan(of: id) == plan,
                      !requested.contains(where: { $0.productId == id }) else { continue }
                requested.append(RequestedProduct(plan: plan, productId: id))
            }
            return requested
        }
    }

    struct PurchaseData: Decodable {
        let plan: String?
        let productId: String?
        let accountToken: String?
        let introEligibilityJws: String?
    }

    struct PurchaseRequest: Equatable {
        let plan: String
        let productId: String
        let accountToken: UUID
        let introEligibilityJws: String?
    }

    /// nil = something outside the allowlist (`invalid_request`).
    static func purchaseRequest(_ data: PurchaseData?) -> PurchaseRequest? {
        guard let data, let plan = data.plan, let productId = data.productId, self.plan(of: productId) == plan,
              let token = data.accountToken.flatMap(UUID.init(uuidString:)) else {
            return nil
        }
        let jws = data.introEligibilityJws.flatMap { $0.isEmpty ? nil : $0 }
        return PurchaseRequest(plan: plan, productId: productId, accountToken: token, introEligibilityJws: jws)
    }

    // MARK: Replies (native -> web)

    struct IntroOffer: Encodable, Equatable {
        var type = "free_trial"
        let period: String
        let eligible: Bool
    }

    struct ProductInfo: Encodable, Equatable {
        let plan: String
        let productId: String
        let displayName: String
        let displayPrice: String
        let price: String
        let currency: String
        let period: String
        let introOffer: IntroOffer?

        enum CodingKeys: CodingKey {
            case plan, productId, displayName, displayPrice, price, currency, period, introOffer
        }

        // `introOffer` is always present: an object or null (the contract)
        func encode(to encoder: Encoder) throws {
            var container = encoder.container(keyedBy: CodingKeys.self)
            try container.encode(plan, forKey: .plan)
            try container.encode(productId, forKey: .productId)
            try container.encode(displayName, forKey: .displayName)
            try container.encode(displayPrice, forKey: .displayPrice)
            try container.encode(price, forKey: .price)
            try container.encode(currency, forKey: .currency)
            try container.encode(period, forKey: .period)
            try container.encode(introOffer, forKey: .introOffer)
        }
    }

    struct Owned: Encodable, Equatable {
        let productId: String
        let jws: String
    }

    struct ConnectReply: Encodable, Equatable {
        var store = StoreSubscriptionContract.store
        let canMakePayments: Bool
        let products: [ProductInfo]
        let appTransactionId: String?
        let owned: [Owned]
        let error: String?
    }

    enum PurchaseOutcome: Equatable {
        case purchased(productId: String, jws: String)
        case pending
        case cancelled
        case failed(String)
    }

    enum RestoreOutcome: Equatable {
        case ok([String])
        case cancelled
        case failed(String)
    }

    struct StatusReply: Encodable, Equatable {
        let status: String
        var productId: String?
        var jws: String?
        var code: String?
        var message: String?
    }

    struct RestoreReply: Encodable, Equatable {
        let status: String
        var jws: [String]?
        var code: String?
        var message: String?
    }

    static func reply(_ outcome: PurchaseOutcome) -> StatusReply {
        switch outcome {
        case let .purchased(productId, jws): StatusReply(status: "purchased", productId: productId, jws: jws)
        case .pending: StatusReply(status: "pending")
        case .cancelled: StatusReply(status: "cancelled")
        case let .failed(code): StatusReply(status: "failed", code: code, message: message(for: code))
        }
    }

    static func reply(_ outcome: RestoreOutcome) -> RestoreReply {
        switch outcome {
        case let .ok(jws): RestoreReply(status: "ok", jws: jws)
        case .cancelled: RestoreReply(status: "cancelled")
        case let .failed(code): RestoreReply(status: "failed", code: code, message: message(for: code))
        }
    }

    static let manageClosed = StatusReply(status: "closed")

    // MARK: Conversions

    static let failureCodes = [
        "not_allowed", "network", "store_unavailable", "product_unavailable", "already_owned",
        "eligibility_required", "invalid_request", "unknown",
    ]

    /// The native text of a failure code in the app's language; the page prefers its own by code.
    static func message(for code: String) -> String {
        let key = failureCodes.contains(code) ? code : "unknown"
        return NSLocalizedString("store_billing.error.\(key)", comment: "Store billing failure (store-subscription)")
    }

    /// ISO 8601 duration; whole weeks given in days become weeks (StoreKit may report a week as 7 days).
    static func isoPeriod(value: Int, unit: Product.SubscriptionPeriod.Unit) -> String {
        switch unit {
        case .day: value > 0 && value % 7 == 0 ? "P\(value / 7)W" : "P\(value)D"
        case .week: "P\(value)W"
        case .month: "P\(value)M"
        case .year: "P\(value)Y"
        @unknown default: "P\(value)D"
        }
    }

    /// Locale-independent decimal string: 6 -> "6", 5.99 -> "5.99", 1500 -> "1500".
    static func priceString(_ price: Decimal) -> String {
        NSDecimalNumber(decimal: price).stringValue
    }

    /// StoreKit's errors -> the contract's failure codes; nil = the user cancelled.
    static func failureCode(for error: Error) -> String? {
        if let error = error as? StoreKitError {
            switch error {
            case .userCancelled: return nil
            case .networkError: return "network"
            case .notAvailableInStorefront: return "product_unavailable"
            case .notEntitled: return "not_allowed"
            case .systemError: return "store_unavailable"
            default: return "unknown"
            }
        }
        if let error = error as? Product.PurchaseError {
            switch error {
            case .purchaseNotAllowed: return "not_allowed"
            case .productUnavailable: return "product_unavailable"
            default: return "unknown"
            }
        }
        if (error as NSError).domain == NSURLErrorDomain {
            return "network"
        }
        return "unknown"
    }
}
