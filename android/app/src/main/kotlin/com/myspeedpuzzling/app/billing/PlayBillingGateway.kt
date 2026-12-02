package com.myspeedpuzzling.app.billing

import android.app.Activity
import android.content.Context
import android.util.Log
import com.android.billingclient.api.BillingClient
import com.android.billingclient.api.BillingClient.BillingResponseCode
import com.android.billingclient.api.BillingClient.ProductType
import com.android.billingclient.api.BillingClientStateListener
import com.android.billingclient.api.BillingFlowParams
import com.android.billingclient.api.BillingResult
import com.android.billingclient.api.InAppMessageParams
import com.android.billingclient.api.InAppMessageParams.InAppMessageCategoryId
import com.android.billingclient.api.PendingPurchasesParams
import com.android.billingclient.api.ProductDetails
import com.android.billingclient.api.Purchase
import com.android.billingclient.api.QueryProductDetailsParams
import com.android.billingclient.api.QueryPurchasesParams
import com.android.billingclient.api.queryProductDetails
import com.android.billingclient.api.queryPurchasesAsync
import kotlinx.coroutines.CompletableDeferred

/** One pricing phase of an offer, copied out of Play's types (which tests cannot construct). */
data class StorePhase(val formattedPrice: String, val priceMicros: Long, val currency: String, val billingPeriod: String)

data class StoreOffer(
    val basePlanId: String,
    val offerId: String?,
    val offerTags: List<String>,
    val offerToken: String,
    val phases: List<StorePhase>,
)

data class StoreProduct(val productId: String, val name: String, val offers: List<StoreOffer>)

data class StorePurchase(val productIds: List<String>, val purchaseToken: String, val purchased: Boolean)

/**
 * What [StoreBilling] needs from Play Billing. The real one wraps one `BillingClient` per process; tests use a fake.
 * Every call answers with Play's `BillingResponseCode`.
 */
interface PlayBillingGateway {
    /** Called by Play for every purchase update (the running billing flow, a pending purchase that completed, ...). */
    var purchasesListener: ((responseCode: Int, purchases: List<StorePurchase>) -> Unit)?

    suspend fun connect(): Int

    fun subscriptionsSupported(): Boolean

    suspend fun queryProduct(productId: String): Pair<Int, StoreProduct?>

    suspend fun queryPurchases(): Pair<Int, List<StorePurchase>>

    /** Starts the billing sheet for a product returned by the last [queryProduct]. */
    fun launchBillingFlow(activity: Activity, productId: String, offerToken: String, obfuscatedAccountId: String): Int

    fun showInAppMessages(activity: Activity)
}

class PlayBillingClientGateway(context: Context) : PlayBillingGateway {
    override var purchasesListener: ((Int, List<StorePurchase>) -> Unit)? = null

    private val client: BillingClient = BillingClient.newBuilder(context.applicationContext)
        .setListener { result, purchases ->
            purchasesListener?.invoke(result.responseCode, purchases.orEmpty().map { it.toStorePurchase() })
        }
        // Pending purchases (slow cards, H section 15.3) - the builder requires the one-time products switch
        .enablePendingPurchases(PendingPurchasesParams.newBuilder().enableOneTimeProducts().build())
        .enableAutoServiceReconnection()
        .build()

    private val productDetails = mutableMapOf<String, ProductDetails>()
    private var connecting: CompletableDeferred<Int>? = null

    override suspend fun connect(): Int {
        if (client.isReady) return BillingResponseCode.OK
        connecting?.let { if (it.isActive) return it.await() }

        val deferred = CompletableDeferred<Int>()
        connecting = deferred
        client.startConnection(object : BillingClientStateListener {
            override fun onBillingSetupFinished(billingResult: BillingResult) {
                deferred.complete(billingResult.responseCode)
            }

            override fun onBillingServiceDisconnected() {
                // enableAutoServiceReconnection() reconnects on the next call; only a waiting connect needs an answer
                deferred.complete(BillingResponseCode.SERVICE_DISCONNECTED)
            }
        })
        return deferred.await()
    }

    override fun subscriptionsSupported(): Boolean =
        client.isFeatureSupported(BillingClient.FeatureType.SUBSCRIPTIONS).responseCode == BillingResponseCode.OK

    override suspend fun queryProduct(productId: String): Pair<Int, StoreProduct?> {
        val params = QueryProductDetailsParams.newBuilder()
            .setProductList(
                listOf(
                    QueryProductDetailsParams.Product.newBuilder()
                        .setProductId(productId)
                        .setProductType(ProductType.SUBS)
                        .build()
                )
            )
            .build()
        val result = client.queryProductDetails(params)
        val details = result.productDetailsList.orEmpty().firstOrNull { it.productId == productId }
        if (details != null) productDetails[productId] = details

        return result.billingResult.responseCode to details?.toStoreProduct()
    }

    override suspend fun queryPurchases(): Pair<Int, List<StorePurchase>> {
        val result = client.queryPurchasesAsync(QueryPurchasesParams.newBuilder().setProductType(ProductType.SUBS).build())
        return result.billingResult.responseCode to result.purchasesList.map { it.toStorePurchase() }
    }

    override fun launchBillingFlow(activity: Activity, productId: String, offerToken: String, obfuscatedAccountId: String): Int {
        val details = productDetails[productId] ?: return BillingResponseCode.ITEM_UNAVAILABLE
        val params = BillingFlowParams.newBuilder()
            .setProductDetailsParamsList(
                listOf(
                    BillingFlowParams.ProductDetailsParams.newBuilder()
                        .setProductDetails(details)
                        .setOfferToken(offerToken)
                        .build()
                )
            )
            // The player's store account token (H section 10.1) - how the server maps the purchase to the player
            .setObfuscatedAccountId(obfuscatedAccountId)
            .build()

        return client.launchBillingFlow(activity, params).responseCode
    }

    override fun showInAppMessages(activity: Activity) {
        val params = InAppMessageParams.newBuilder()
            .addInAppMessageCategoryToShow(InAppMessageCategoryId.TRANSACTIONAL)
            .build()
        client.showInAppMessages(activity, params) { result ->
            Log.d(TAG, "In-app message result ${result.responseCode}")
        }
    }

    private fun ProductDetails.toStoreProduct() = StoreProduct(
        productId = productId,
        name = name,
        offers = subscriptionOfferDetails.orEmpty().map { offer ->
            StoreOffer(
                basePlanId = offer.basePlanId,
                offerId = offer.offerId,
                offerTags = offer.offerTags,
                offerToken = offer.offerToken,
                phases = offer.pricingPhases.pricingPhaseList.map {
                    StorePhase(it.formattedPrice, it.priceAmountMicros, it.priceCurrencyCode, it.billingPeriod)
                },
            )
        },
    )

    private fun Purchase.toStorePurchase() = StorePurchase(
        productIds = products,
        purchaseToken = purchaseToken,
        purchased = purchaseState == Purchase.PurchaseState.PURCHASED,
    )

    private companion object {
        const val TAG = "StoreBilling"
    }
}
