import OSLog
import StoreKit
import UIKit

/// StoreKit 2 behind the `store-subscription` component (docs/features/mobile-apps/store-billing-bridge.md). One per
/// process: bridge components come and go with their screens, the `Transaction.updates` listener must not.
///
/// It only executes what the page asks and reports what the App Store says. It never decides eligibility or ownership
/// and never talks to our server: the page posts the signed transaction to the attach route, and the server learns
/// everything else from App Store Server Notifications.
@MainActor
final class StoreKitBilling {
    static let shared = StoreKitBilling()

    typealias C = StoreSubscriptionContract

    /// `AppStore.sync()` in the app; tests replace it (it asks for the Apple Account outside a test session).
    var sync: () async throws -> Void = { try await AppStore.sync() }

    /// Called after a transaction was finished (tests watch the launch listener with it).
    var onFinish: ((Transaction) -> Void)?

    /// An App Store-initiated purchase (`PurchaseIntent`): only routed to the paywall, never bought here - a purchase
    /// needs the signed-in player's appAccountToken, which only the page has (PurchaseIntentRouter).
    var onPurchaseIntent: (String) -> Void = { PurchaseIntentRouter.shared.open(productId: $0) }

    private let logger = Logger(subsystem: "com.myspeedpuzzling.app", category: "StoreBilling")
    private var products: [String: Product] = [:]
    private var purchaseRunning = false
    private var listeners: [Task<Void, Never>] = []

    var isPurchaseRunning: Bool { purchaseRunning }

    // MARK: Outside the page

    /// From app launch (H section 15.3 "Updates outside the page"): renewals, Ask to Buy approvals, offer codes and
    /// purchases interrupted by a kill are finished here; the server learns of them from App Store notifications.
    /// App Store-initiated purchases (promoted subscriptions, `PurchaseIntent`) arrive here too and open the paywall.
    func startObservingTransactions() {
        guard listeners.isEmpty else { return }

        listeners = [
            Task { [weak self] in
                for await result in Transaction.updates {
                    await self?.finishIfVerified(result)
                }
            },
            Task { [weak self] in
                for await result in Transaction.unfinished {
                    await self?.finishIfVerified(result)
                }
            },
            Task { [weak self] in
                for await intent in PurchaseIntent.intents {
                    self?.onPurchaseIntent(intent.product.id)
                }
            },
        ]
    }

    private func finishIfVerified(_ result: VerificationResult<Transaction>) async {
        // An unverified transaction is left unfinished: StoreKit offers it again, and our server would refuse it
        guard case let .verified(transaction) = result else { return }
        await transaction.finish()
        onFinish?(transaction)
    }

    // MARK: connect

    func connect(requested: [C.RequestedProduct]) async -> C.ConnectReply {
        let canMakePayments = AppStore.canMakePayments
        let appTransactionId = await Self.appTransactionId()
        let owned = await ownedEntitlements().map { C.Owned(productId: $0.productId, jws: $0.jws) }

        let ids = requested.map(\.productId)
        let loaded: [Product]
        do {
            loaded = try await Product.products(for: ids)
        } catch {
            logger.info("Loading products failed: \(String(describing: error), privacy: .public)")
            let code = C.failureCode(for: error) == "network" ? "network" : "store_unavailable"
            return C.ConnectReply(canMakePayments: canMakePayments, products: [], appTransactionId: appTransactionId, owned: owned, error: code)
        }
        for product in loaded {
            products[product.id] = product
        }

        var infos: [C.ProductInfo] = []
        for item in requested {
            // Only what the store returned just now - a product it stopped selling must not come from the cache
            guard let product = loaded.first(where: { $0.id == item.productId }),
                  let info = await Self.info(plan: item.plan, product: product) else { continue }
            infos.append(info)
        }

        return C.ConnectReply(
            canMakePayments: canMakePayments,
            products: infos,
            appTransactionId: appTransactionId,
            owned: owned,
            error: infos.isEmpty ? "product_unavailable" : nil
        )
    }

    private static func info(plan: String, product: Product) async -> C.ProductInfo? {
        guard let subscription = product.subscription else { return nil }

        var introOffer: C.IntroOffer?
        if let offer = subscription.introductoryOffer, offer.paymentMode == .freeTrial {
            introOffer = C.IntroOffer(
                period: C.isoPeriod(value: offer.period.value * max(offer.periodCount, 1), unit: offer.period.unit),
                eligible: await subscription.isEligibleForIntroOffer
            )
        }

        return C.ProductInfo(
            plan: plan,
            productId: product.id,
            displayName: product.displayName,
            displayPrice: product.displayPrice,
            price: C.priceString(product.price),
            currency: product.priceFormatStyle.currencyCode,
            period: C.isoPeriod(value: subscription.subscriptionPeriod.value, unit: subscription.subscriptionPeriod.unit),
            introOffer: introOffer
        )
    }

    /// What the server's intro-eligibility JWS names as `transactionId` (H section 13.3); nil when StoreKit cannot
    /// produce a verified app transaction (offline first launch).
    private static func appTransactionId() async -> String? {
        guard let result = try? await AppTransaction.shared, case let .verified(transaction) = result else { return nil }
        return transaction.appTransactionID
    }

    private func ownedEntitlements() async -> [(productId: String, jws: String)] {
        var owned: [(String, String)] = []
        for await result in Transaction.currentEntitlements {
            guard case let .verified(transaction) = result, C.plan(of: transaction.productID) != nil else { continue }
            owned.append((transaction.productID, result.jwsRepresentation))
        }
        return owned
    }

    // MARK: purchase

    /// nil = ignored, because a purchase is already running (the page disables its buttons until the reply).
    func purchase(_ request: C.PurchaseRequest?, confirmIn scene: UIScene?) async -> C.PurchaseOutcome? {
        guard !purchaseRunning else { return nil }
        guard let request else { return .failed("invalid_request") }

        purchaseRunning = true
        defer { purchaseRunning = false }

        let product: Product
        if let cached = products[request.productId] {
            product = cached
        } else {
            do {
                guard let loaded = try await Product.products(for: [request.productId]).first else { return .failed("product_unavailable") }
                products[loaded.id] = loaded
                product = loaded
            } catch {
                return .failed(C.failureCode(for: error) ?? "unknown")
            }
        }

        var options: Set<Product.PurchaseOption> = [.appAccountToken(request.accountToken)]
        if product.subscription?.introductoryOffer != nil {
            // Our one trial rule decides, not Apple's one-offer-per-group alone (H section 13.3) - fail closed
            guard let jws = request.introEligibilityJws else { return .failed("eligibility_required") }
            options.insert(.introductoryOfferEligibility(compactJWS: jws))
        }

        let result: Product.PurchaseResult
        do {
            if let scene {
                result = try await product.purchase(confirmIn: scene, options: options)
            } else {
                result = try await product.purchase(options: options)
            }
        } catch {
            logger.info("Purchase failed: \(String(describing: error), privacy: .public)")
            guard let code = C.failureCode(for: error) else { return .cancelled }
            return .failed(code)
        }

        switch result {
        case let .success(verification):
            guard case let .verified(transaction) = verification else {
                // Only the error - the unverified result carries the transaction's fields (review N10)
                if case let .unverified(_, error) = verification {
                    logger.info("Purchase not verified by StoreKit: \(String(describing: error), privacy: .public)")
                }
                return .failed("unknown")
            }
            // H section 15.3 step 3: finish at once - the notification path delivers even if the page's attach fails,
            // and a finished transaction stays in currentEntitlements for restore
            await transaction.finish()
            onFinish?(transaction)
            return .purchased(productId: transaction.productID, jws: verification.jwsRepresentation)
        case .pending:
            return .pending
        case .userCancelled:
            return .cancelled
        @unknown default:
            return .failed("unknown")
        }
    }

    // MARK: restore

    /// Only on an explicit tap (AppStore.sync may ask for the Apple Account, H row A8).
    func restore() async -> C.RestoreOutcome {
        do {
            try await sync()
        } catch {
            if C.failureCode(for: error) == nil { return .cancelled }
            // Whatever is on the device is still worth restoring
        }
        return .ok(await ownedEntitlements().map(\.jws))
    }

    // MARK: manage

    func manage(in scene: UIWindowScene?) async {
        if let scene {
            do {
                try await AppStore.showManageSubscriptions(in: scene)
                return
            } catch {
                // Falls through to the App Store's own page
            }
        }
        if let url = URL(string: "https://apps.apple.com/account/subscriptions") {
            await UIApplication.shared.open(url)
        }
    }
}
