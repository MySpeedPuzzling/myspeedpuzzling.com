package com.myspeedpuzzling.app.billing

import android.app.Activity
import com.android.billingclient.api.BillingClient.BillingResponseCode
import com.myspeedpuzzling.app.billing.StoreBillingContract.ConnectReply
import com.myspeedpuzzling.app.billing.StoreBillingContract.IntroOffer
import com.myspeedpuzzling.app.billing.StoreBillingContract.Owned
import com.myspeedpuzzling.app.billing.StoreBillingContract.ProductInfo
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseReply
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseRequest
import com.myspeedpuzzling.app.billing.StoreBillingContract.RequestedPlan
import com.myspeedpuzzling.app.billing.StoreBillingContract.RestoreReply

/**
 * The process-wide Play Billing state behind the `store-subscription` component
 * (docs/features/mobile-apps/store-billing-bridge.md): one billing client, the products of the last `connect`, the one
 * running purchase. Bridge components come and go with their screens, so nothing of this lives in a component.
 *
 * The component only executes what the page asks and reports what Play says; it never decides eligibility or
 * ownership, never talks to our server and **never acknowledges** a purchase (the server does, H section 12.6).
 */
class StoreBilling(private val gateway: PlayBillingGateway) {
    private var products: Map<String, StoreProduct> = emptyMap()
    private var owned: List<StorePurchase> = emptyList()
    private var running: Running? = null

    private class Running(val productId: String, val basePlanId: String, val onReply: (PurchaseReply) -> Unit)

    init {
        gateway.purchasesListener = ::onPurchasesUpdated
    }

    val isPurchaseRunning: Boolean get() = running != null

    /** Which of our subscriptions the store account has, as far as this process knows - for the store's manage page. */
    val ownedProductId: String get() = ownedOfOurs(owned).firstOrNull()?.productId ?: StoreBillingContract.PRODUCT_ID

    suspend fun connect(plans: List<RequestedPlan>): ConnectReply {
        // A new paywall: a purchase Play never answered (sheet lost with its activity) must not block every later one
        running = null

        val connected = gateway.connect()
        if (connected != BillingResponseCode.OK) {
            return ConnectReply(false, emptyList(), emptyList(), connectError(connected))
        }
        val canMakePayments = gateway.subscriptionsSupported()

        // One by one: a discounted subscription Play does not sell (yet) must not take the standard one with it
        val answers = plans.map { it.productId }.distinct().associateWith { gateway.queryProduct(it) }
        val loaded = answers.mapNotNull { (productId, answer) -> answer.second?.let { productId to it } }.toMap()
        products = products + loaded
        refreshOwned()

        val sold = plans.mapNotNull { plan -> loaded[plan.productId]?.let { productInfo(it, plan) } }
        val failure = answers.values.firstOrNull { it.first != BillingResponseCode.OK }?.first
        val error = when {
            sold.isNotEmpty() -> null
            failure != null -> connectError(failure)
            else -> "product_unavailable"
        }

        return ConnectReply(canMakePayments, sold, ownedOfOurs(owned), error)
    }

    /**
     * Starts the billing sheet; [onReply] is called once - at once when the sheet cannot open, otherwise from Play's
     * purchases listener. A purchase while one is running is ignored (the page disables its buttons until the reply).
     */
    fun purchase(activity: Activity, request: PurchaseRequest?, onReply: (PurchaseReply) -> Unit) {
        if (running != null) return

        if (request == null) {
            onReply(PurchaseReply.Failed("invalid_request"))
            return
        }

        val offers = products[request.productId]?.offers.orEmpty().filter { it.basePlanId == request.basePlanId }
        val baseOffer = offers.firstOrNull { it.offerId == null }
        if (baseOffer == null) {
            onReply(PurchaseReply.Failed("product_unavailable"))
            return
        }

        // Only a token this app returned for that base plan of that subscription: the base plan itself, or its trial offer
        val trialOffer = trialOffer(offers)
        val offerToken = when (request.offerToken) {
            null, baseOffer.offerToken -> baseOffer.offerToken
            trialOffer?.offerToken -> trialOffer.offerToken
            else -> {
                onReply(PurchaseReply.Failed("invalid_request"))
                return
            }
        }

        running = Running(request.productId, request.basePlanId, onReply)
        val code = gateway.launchBillingFlow(activity, request.productId, offerToken, request.accountToken)
        if (code != BillingResponseCode.OK) {
            finish(replyFor(code))
        }
    }

    fun onPurchasesUpdated(responseCode: Int, purchases: List<StorePurchase>) {
        val ours = purchases.filter { purchase -> purchase.productIds.any(StoreBillingContract::isMembership) }
        if (ours.isNotEmpty()) {
            owned = (ours + owned).distinctBy { it.purchaseToken }
        }

        // An update nobody waits for (a pending purchase completing, a renewal): the server learns it from RTDN
        val current = running ?: return

        if (responseCode != BillingResponseCode.OK) {
            finish(replyFor(responseCode))
            return
        }

        // Another of our subscriptions completing while this sheet is open (a pending one) is not this purchase's answer:
        // the server learns that one from RTDN, the sheet goes on
        val bought = ours.filter { current.productId in it.productIds }
        if (ours.isNotEmpty() && bought.isEmpty()) return

        val purchased = bought.firstOrNull { it.purchased }
        finish(
            when {
                purchased != null -> PurchaseReply.Purchased(current.basePlanId, purchased.purchaseToken, current.productId)
                bought.isNotEmpty() -> PurchaseReply.Pending
                else -> PurchaseReply.Failed("unknown")
            }
        )
    }

    suspend fun restore(): RestoreReply {
        val connected = gateway.connect()
        if (connected != BillingResponseCode.OK) return RestoreReply.Failed(StoreBillingContract.failureCode(connected))

        val (code, purchases) = gateway.queryPurchases()
        if (code != BillingResponseCode.OK) return RestoreReply.Failed(StoreBillingContract.failureCode(code))

        owned = purchases
        return RestoreReply.Ok(ownedOfOurs(purchases))
    }

    /** When the app comes to the foreground (H row G24): fills `owned` for the next `connect`. */
    suspend fun refreshOwned() {
        if (gateway.connect() != BillingResponseCode.OK) return
        val (code, purchases) = gateway.queryPurchases()
        if (code == BillingResponseCode.OK) owned = purchases
    }

    private var inAppMessagesShown = false

    /**
     * Play's fix-your-payment messages for a declined renewal (H row G26), once per process, from a resumed activity
     * (Play needs its window) and only once the billing service is connected.
     */
    suspend fun showInAppMessagesOnce(activity: Activity) {
        if (inAppMessagesShown || gateway.connect() != BillingResponseCode.OK) return
        inAppMessagesShown = true
        gateway.showInAppMessages(activity)
    }

    private fun finish(reply: PurchaseReply) {
        val current = running ?: return
        running = null
        current.onReply(reply)
    }

    private fun replyFor(code: Int): PurchaseReply = when (code) {
        BillingResponseCode.USER_CANCELED -> PurchaseReply.Cancelled
        else -> PurchaseReply.Failed(StoreBillingContract.failureCode(code))
    }

    private fun connectError(code: Int): String = when (val failure = StoreBillingContract.failureCode(code)) {
        "network", "product_unavailable" -> failure
        else -> "store_unavailable"
    }

    private fun trialOffer(offers: List<StoreOffer>): StoreOffer? = offers.firstOrNull { offer ->
        offer.offerId != null &&
            StoreBillingContract.TRIAL_OFFER_TAG in offer.offerTags &&
            offer.phases.firstOrNull()?.priceMicros == 0L
    }

    private fun productInfo(product: StoreProduct, requested: RequestedPlan): ProductInfo? {
        val offers = product.offers.filter { it.basePlanId == requested.basePlanId }
        val base = offers.firstOrNull { it.offerId == null } ?: return null
        // The recurring price is the base plan's last phase
        val price = base.phases.lastOrNull() ?: return null

        return ProductInfo(
            plan = requested.plan,
            basePlanId = requested.basePlanId,
            displayName = product.name,
            displayPrice = price.formattedPrice,
            price = StoreBillingContract.priceFromMicros(price.priceMicros),
            currency = price.currency,
            period = StoreBillingContract.normalisePeriod(price.billingPeriod),
            offerToken = base.offerToken,
            introOffer = trialOffer(offers)?.let {
                IntroOffer(StoreBillingContract.normalisePeriod(it.phases.first().billingPeriod), it.offerToken)
            },
            productId = product.productId,
        )
    }

    private fun ownedOfOurs(purchases: List<StorePurchase>): List<Owned> = purchases.mapNotNull { purchase ->
        purchase.productIds.firstOrNull(StoreBillingContract::isMembership)
            ?.let { Owned(it, purchase.purchaseToken, purchase.purchased) }
    }
}
