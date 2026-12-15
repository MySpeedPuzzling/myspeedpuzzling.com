package com.myspeedpuzzling.app.billing

import com.android.billingclient.api.BillingClient.BillingResponseCode
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import java.math.BigDecimal

/**
 * The web <-> native contract of the `store-subscription` bridge component, Android side
 * (docs/features/mobile-apps/store-billing-bridge.md). Pure: parsing what the page sends, checking it against the
 * allowlist, and the JSON of every reply. No Play or Android types here, so all of it runs in JVM tests.
 */
object StoreBillingContract {
    const val COMPONENT_NAME = "store-subscription"
    const val STORE = "google_play"

    /** Must match GooglePlayProducts on the server - permanent (V1-PLAN section 5.3). */
    const val PRODUCT_ID = "membership"
    const val TRIAL_OFFER_TAG = "trial"

    /** plan -> base plan id, the same in the standard and every discounted subscription */
    val BASE_PLANS: Map<String, String> = linkedMapOf("monthly" to "monthly", "yearly" to "yearly")

    /** `membership` or `membership.d<percent>`, 1-99 without a leading zero: `membership.d20` */
    private val PRODUCT_PATTERN = Regex("membership(\\.d[1-9][0-9]?)?")

    /**
     * Whether a product id is our membership: the standard subscription or a discounted one for players with a percentage
     * voucher. A pattern, so a new percentage needs no new app version. It is an allowlist, not a permission: whether the
     * player may have the discount is checked by the server alone, before it gives any membership for the purchase
     * (Google refunds what the server refuses).
     */
    fun isMembership(productId: String): Boolean = PRODUCT_PATTERN.matches(productId)

    /** One plan of one subscription the page asks for. */
    data class RequestedPlan(val plan: String, val productId: String = PRODUCT_ID) {
        val basePlanId: String get() = BASE_PLANS.getValue(plan)
    }

    private val UUID_PATTERN = Regex("^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$")
    private val DAYS_PATTERN = Regex("^P(\\d+)D$")

    /**
     * The plans the page asks for, reduced to the allowlisted ones, in the page's order; both standard ones when it names
     * none. A plan may come twice: standard and discounted (the page shows the standard price crossed out).
     */
    fun parseConnect(json: String?): List<RequestedPlan> {
        val products = try {
            JSONObject(json ?: "{}").optJSONArray("products")
        } catch (e: JSONException) {
            null
        } ?: return BASE_PLANS.keys.map { RequestedPlan(it) }

        val plans = mutableListOf<RequestedPlan>()
        for (i in 0 until products.length()) {
            val item = products.optJSONObject(i) ?: continue
            val requested = RequestedPlan(item.optString("plan"), item.optString("googleProductId"))
            if (
                isMembership(requested.productId) &&
                BASE_PLANS[requested.plan] != null &&
                item.optString("googleBasePlanId") == BASE_PLANS[requested.plan] &&
                requested !in plans
            ) {
                plans.add(requested)
            }
        }
        return plans
    }

    data class PurchaseRequest(
        val plan: String,
        val basePlanId: String,
        val accountToken: String,
        val offerToken: String?,
        val productId: String = PRODUCT_ID,
    )

    /** null = the page sent something outside the allowlist (`invalid_request`). */
    fun parsePurchase(json: String?): PurchaseRequest? {
        val data = try {
            JSONObject(json ?: "")
        } catch (e: JSONException) {
            return null
        }

        val plan = data.optString("plan")
        val basePlanId = BASE_PLANS[plan] ?: return null
        val productId = data.optString("productId")
        val accountToken = data.optString("accountToken")
        if (!isMembership(productId) || !UUID_PATTERN.matches(accountToken)) return null

        return PurchaseRequest(plan, basePlanId, accountToken, data.optString("offerToken").ifEmpty { null }, productId)
    }

    /** ISO 8601 period as the page gets it: whole weeks given in days become weeks (P7D -> P1W). */
    fun normalisePeriod(period: String): String {
        val days = DAYS_PATTERN.matchEntire(period)?.groupValues?.get(1)?.toIntOrNull() ?: return period
        return if (days > 0 && days % 7 == 0) "P${days / 7}W" else period
    }

    /** Locale-independent decimal string: 6000000 micros -> "6", 5990000 -> "5.99". */
    fun priceFromMicros(micros: Long): String =
        BigDecimal.valueOf(micros).movePointLeft(6).stripTrailingZeros().toPlainString()

    /** Play's response code -> the contract's failure code. */
    fun failureCode(responseCode: Int): String = when (responseCode) {
        BillingResponseCode.BILLING_UNAVAILABLE -> "not_allowed"
        BillingResponseCode.NETWORK_ERROR -> "network"
        BillingResponseCode.SERVICE_DISCONNECTED,
        BillingResponseCode.SERVICE_UNAVAILABLE,
        @Suppress("DEPRECATION") BillingResponseCode.SERVICE_TIMEOUT,
        BillingResponseCode.FEATURE_NOT_SUPPORTED -> "store_unavailable"
        BillingResponseCode.ITEM_UNAVAILABLE -> "product_unavailable"
        BillingResponseCode.ITEM_ALREADY_OWNED -> "already_owned"
        else -> "unknown"
    }

    val FAILURE_CODES = listOf(
        "not_allowed", "network", "store_unavailable", "product_unavailable", "already_owned", "invalid_request", "unknown",
    )

    // ---- Replies ----

    data class IntroOffer(val period: String, val offerToken: String)

    data class ProductInfo(
        val plan: String,
        val basePlanId: String,
        val displayName: String,
        val displayPrice: String,
        val price: String,
        val currency: String,
        val period: String,
        val offerToken: String,
        val introOffer: IntroOffer?,
        val productId: String = PRODUCT_ID,
    )

    data class Owned(val productId: String, val purchaseToken: String, val purchased: Boolean)

    data class ConnectReply(
        val canMakePayments: Boolean,
        val products: List<ProductInfo>,
        val owned: List<Owned>,
        val error: String?,
    ) {
        fun toJson(): String = JSONObject().apply {
            put("store", STORE)
            put("canMakePayments", canMakePayments)
            put("products", JSONArray(products.map { it.toJson() }))
            put("owned", JSONArray(owned.map { it.toJson() }))
            error?.let { put("error", it) }
        }.toString()
    }

    private fun ProductInfo.toJson() = JSONObject().apply {
        put("plan", plan)
        put("productId", productId)
        put("basePlanId", basePlanId)
        put("displayName", displayName)
        put("displayPrice", displayPrice)
        put("price", price)
        put("currency", currency)
        put("period", period)
        put("offerToken", offerToken)
        put("introOffer", introOffer?.let {
            JSONObject().apply {
                put("type", "free_trial")
                put("period", it.period)
                put("eligible", true) // developer-determined: Play does not check, our rule does (H section 13.3)
                put("offerToken", it.offerToken)
            }
        } ?: JSONObject.NULL)
    }

    private fun Owned.toJson() = JSONObject().apply {
        put("productId", productId)
        put("purchaseToken", purchaseToken)
        put("state", if (purchased) "purchased" else "pending")
    }

    sealed interface PurchaseReply {
        data class Purchased(val basePlanId: String, val purchaseToken: String, val productId: String = PRODUCT_ID) : PurchaseReply
        data object Pending : PurchaseReply
        data object Cancelled : PurchaseReply
        data class Failed(val code: String) : PurchaseReply
    }

    sealed interface RestoreReply {
        data class Ok(val purchases: List<Owned>) : RestoreReply
        data class Failed(val code: String) : RestoreReply
    }

    /** `message` is the native text of a failure code in the app's language (a fallback for the page). */
    fun toJson(reply: PurchaseReply, message: (String) -> String): String = when (reply) {
        is PurchaseReply.Purchased -> JSONObject().apply {
            put("status", "purchased")
            put("productId", reply.productId)
            put("basePlanId", reply.basePlanId)
            put("purchaseToken", reply.purchaseToken)
        }
        PurchaseReply.Pending -> JSONObject().put("status", "pending")
        PurchaseReply.Cancelled -> JSONObject().put("status", "cancelled")
        is PurchaseReply.Failed -> failed(reply.code, message)
    }.toString()

    fun toJson(reply: RestoreReply, message: (String) -> String): String = when (reply) {
        is RestoreReply.Ok -> JSONObject().apply {
            put("status", "ok")
            put("purchases", JSONArray(reply.purchases.map { it.toJson() }))
        }
        is RestoreReply.Failed -> failed(reply.code, message)
    }.toString()

    fun manageClosedJson(): String = JSONObject().put("status", "closed").toString()

    private fun failed(code: String, message: (String) -> String) = JSONObject().apply {
        put("status", "failed")
        put("code", code)
        put("message", message(code))
    }

    /** The store's subscription page for the membership the player has (H row G25). */
    fun manageUrl(packageName: String, productId: String = PRODUCT_ID): String =
        "https://play.google.com/store/account/subscriptions?sku=$productId&package=$packageName"
}
