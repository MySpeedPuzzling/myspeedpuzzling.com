package com.myspeedpuzzling.app.billing

import android.app.Activity
import com.android.billingclient.api.BillingClient.BillingResponseCode
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseReply
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseRequest
import com.myspeedpuzzling.app.billing.StoreBillingContract.RequestedPlan
import com.myspeedpuzzling.app.billing.StoreBillingContract.RestoreReply
import kotlinx.coroutines.test.runTest
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class StoreBillingTest {
    private val token = "0b5c6a52-3c1e-5f0e-9a7d-2f4b8c1d9e10"
    private val activity = Activity()

    private class Launch(val productId: String, val offerToken: String, val accountId: String)

    private class FakeGateway : PlayBillingGateway {
        override var purchasesListener: ((Int, List<StorePurchase>) -> Unit)? = null
        var connectCode = BillingResponseCode.OK
        var productCode = BillingResponseCode.OK
        var product: StoreProduct? = membership()
        var purchases: List<StorePurchase> = emptyList()
        var launchCode = BillingResponseCode.OK
        val launches = mutableListOf<Launch>()
        var inAppMessages = 0

        override suspend fun connect() = connectCode
        override fun subscriptionsSupported() = true
        override suspend fun queryProduct(productId: String) = when (productId) {
            "membership" -> productCode to product
            "membership.d20" -> BillingResponseCode.OK to membershipAt20PercentOff()
            else -> BillingResponseCode.OK to null
        }
        override suspend fun queryPurchases() = BillingResponseCode.OK to purchases
        override fun launchBillingFlow(activity: Activity, productId: String, offerToken: String, obfuscatedAccountId: String): Int {
            launches.add(Launch(productId, offerToken, obfuscatedAccountId))
            return launchCode
        }
        override fun showInAppMessages(activity: Activity) {
            inAppMessages++
        }
    }

    private fun plans(vararg plans: String) = plans.map { RequestedPlan(it) }

    private fun request(plan: String = "monthly", offerToken: String? = null) = PurchaseRequest(plan, plan, token, offerToken)

    @Test
    fun connectSendsLocalizedPricesAndTheTrialOffer() = runTest {
        val gateway = FakeGateway()
        val reply = StoreBilling(gateway).connect(plans("yearly", "monthly"))

        assertTrue(reply.canMakePayments)
        assertNull(reply.error)
        assertEquals(listOf("yearly", "monthly"), reply.products.map { it.plan })

        val monthly = reply.products[1]
        assertEquals("150,00 Kč", monthly.displayPrice)
        assertEquals("150", monthly.price)
        assertEquals("CZK", monthly.currency)
        assertEquals("P1M", monthly.period)
        assertEquals("monthly-base", monthly.offerToken)
        assertEquals("P1W", monthly.introOffer?.period)
        assertEquals("monthly-trial", monthly.introOffer?.offerToken)
        assertNull("the yearly plan has no trial offer", reply.products[0].introOffer)

        val json = JSONObject(reply.toJson())
        assertEquals("google_play", json.getString("store"))
        assertEquals(JSONObject.NULL, json.getJSONArray("products").getJSONObject(0).get("introOffer"))
        assertTrue(json.getJSONArray("products").getJSONObject(1).getJSONObject("introOffer").getBoolean("eligible"))
    }

    @Test
    fun connectReportsWhatTheAccountAlreadyOwns() = runTest {
        val gateway = FakeGateway()
        gateway.purchases = listOf(
            StorePurchase(listOf("membership"), "pt-owned", purchased = true),
            StorePurchase(listOf("something-else"), "pt-other", purchased = true),
        )

        val reply = StoreBilling(gateway).connect(plans("monthly"))

        assertEquals(listOf("pt-owned"), reply.owned.map { it.purchaseToken })
    }

    @Test
    fun connectWithoutTheStoreSaysSo() = runTest {
        val disconnected = FakeGateway().apply { connectCode = BillingResponseCode.SERVICE_DISCONNECTED }
        val reply = StoreBilling(disconnected).connect(plans("monthly"))
        assertFalse(reply.canMakePayments)
        assertEquals("store_unavailable", reply.error)

        val noProduct = FakeGateway().apply { product = null }
        assertEquals("product_unavailable", StoreBilling(noProduct).connect(plans("monthly")).error)

        val offline = FakeGateway().apply { product = null; productCode = BillingResponseCode.NETWORK_ERROR }
        assertEquals("network", StoreBilling(offline).connect(plans("monthly")).error)
    }

    @Test
    fun purchaseLaunchesWithTheAccountTokenAndTheBasePlansOffer() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway).apply { connect(plans("monthly", "yearly")) }
        val replies = mutableListOf<PurchaseReply>()

        billing.purchase(activity, request("yearly")) { replies.add(it) }

        assertEquals(1, gateway.launches.size)
        assertEquals("membership", gateway.launches[0].productId)
        assertEquals("yearly-base", gateway.launches[0].offerToken)
        assertEquals(token, gateway.launches[0].accountId)
        assertTrue(replies.isEmpty())

        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-1", purchased = true)))

        assertEquals(listOf<PurchaseReply>(PurchaseReply.Purchased("yearly", "pt-1")), replies)
        assertFalse(billing.isPurchaseRunning)
    }

    @Test
    fun aDiscountedSubscriptionIsSoldNextToTheStandardOne() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway)

        // Its yearly plan and the whole 5 % subscription are not sold (yet): left out of the reply, the rest still comes
        val reply = billing.connect(
            listOf(
                RequestedPlan("monthly"), RequestedPlan("monthly", "membership.d20"),
                RequestedPlan("yearly", "membership.d20"), RequestedPlan("monthly", "membership.d5"),
            )
        )
        assertNull(reply.error)
        assertEquals(listOf("membership", "membership.d20"), reply.products.map { it.productId })
        assertEquals(listOf("monthly", "monthly"), reply.products.map { it.basePlanId })
        assertEquals(listOf("150", "120"), reply.products.map { it.price })
        assertNull("a discounted subscription carries no trial", reply.products[1].introOffer)
        assertEquals("membership.d20", JSONObject(reply.toJson()).getJSONArray("products").getJSONObject(1).getString("productId"))

        val replies = mutableListOf<PurchaseReply>()
        // The discounted plan's token does not buy as the standard plan, nor the other way round
        billing.purchase(activity, request("monthly", "d20-monthly-base")) { replies.add(it) }
        billing.purchase(activity, PurchaseRequest("monthly", "monthly", token, "monthly-base", "membership.d20")) { replies.add(it) }
        assertEquals(List(2) { PurchaseReply.Failed("invalid_request") }, replies)
        assertTrue(gateway.launches.isEmpty())

        billing.purchase(activity, PurchaseRequest("monthly", "monthly", token, "d20-monthly-base", "membership.d20")) { replies.add(it) }
        assertEquals("membership.d20", gateway.launches.single().productId)
        assertEquals("d20-monthly-base", gateway.launches.single().offerToken)
        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership.d20"), "pt-3", purchased = true)))
        assertEquals(PurchaseReply.Purchased("monthly", "pt-3", "membership.d20"), replies.last())
        assertEquals("membership.d20", billing.ownedProductId)
    }

    @Test
    fun anotherSubscriptionCompletingDoesNotAnswerTheOpenSheet() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway)
        billing.connect(listOf(RequestedPlan("monthly"), RequestedPlan("monthly", "membership.d20")))
        val replies = mutableListOf<PurchaseReply>()

        billing.purchase(activity, PurchaseRequest("monthly", "monthly", token, null, "membership.d20")) { replies.add(it) }
        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-old", purchased = true)))
        assertTrue(replies.isEmpty())

        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership.d20"), "pt-new", purchased = true)))
        assertEquals(listOf<PurchaseReply>(PurchaseReply.Purchased("monthly", "pt-new", "membership.d20")), replies)
    }

    @Test
    fun aDiscountedSubscriptionIsRestoredUnderItsOwnId() = runTest {
        val gateway = FakeGateway()
        gateway.purchases = listOf(StorePurchase(listOf("membership.d20"), "pt-d", purchased = true))

        val reply = StoreBilling(gateway).restore()

        assertEquals(RestoreReply.Ok(listOf(StoreBillingContract.Owned("membership.d20", "pt-d", true))), reply)
    }

    @Test
    fun theTrialOfferIsBoughtOnlyByItsOwnToken() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway).apply { connect(plans("monthly")) }
        val replies = mutableListOf<PurchaseReply>()

        billing.purchase(activity, request("monthly", "monthly-trial")) { replies.add(it) }
        assertEquals("monthly-trial", gateway.launches.single().offerToken)

        gateway.purchasesListener!!(BillingResponseCode.USER_CANCELED, emptyList())
        billing.purchase(activity, request("monthly", "made-up-token")) { replies.add(it) }
        // The yearly plan's token is not an offer of the monthly plan
        billing.purchase(activity, request("monthly", "yearly-base")) { replies.add(it) }

        assertEquals(1, gateway.launches.size)
        assertEquals(
            listOf(PurchaseReply.Cancelled, PurchaseReply.Failed("invalid_request"), PurchaseReply.Failed("invalid_request")),
            replies
        )
    }

    @Test
    fun aPendingPurchaseAnswersPending() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway).apply { connect(plans("monthly")) }
        val replies = mutableListOf<PurchaseReply>()

        billing.purchase(activity, request()) { replies.add(it) }
        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-p", purchased = false)))
        // Completing later reaches nobody (RTDN tells the server), but is kept for the next connect
        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-p", purchased = true)))

        assertEquals(listOf<PurchaseReply>(PurchaseReply.Pending), replies)
    }

    @Test
    fun alreadyOwnedAndOtherFailuresAnswerWithTheirCode() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway).apply { connect(plans("monthly")) }
        val replies = mutableListOf<PurchaseReply>()

        billing.purchase(activity, request()) { replies.add(it) }
        gateway.purchasesListener!!(BillingResponseCode.ITEM_ALREADY_OWNED, emptyList())

        gateway.launchCode = BillingResponseCode.BILLING_UNAVAILABLE
        billing.purchase(activity, request()) { replies.add(it) }

        gateway.launchCode = BillingResponseCode.SERVICE_DISCONNECTED
        billing.purchase(activity, request()) { replies.add(it) }

        assertEquals(
            listOf(PurchaseReply.Failed("already_owned"), PurchaseReply.Failed("not_allowed"), PurchaseReply.Failed("store_unavailable")),
            replies
        )
        assertFalse(billing.isPurchaseRunning)
    }

    @Test
    fun oneSheetAtATimeAndNothingWithoutValidInput() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway)
        val replies = mutableListOf<PurchaseReply>()

        // Before connect there is no product to buy
        billing.purchase(activity, request()) { replies.add(it) }
        billing.purchase(activity, null) { replies.add(it) }
        assertEquals(listOf(PurchaseReply.Failed("product_unavailable"), PurchaseReply.Failed("invalid_request")), replies)

        billing.connect(plans("monthly"))
        billing.purchase(activity, request()) { replies.add(it) }
        billing.purchase(activity, request("yearly")) { replies.add(it) }
        assertEquals(1, gateway.launches.size)
        assertTrue(billing.isPurchaseRunning)
    }

    @Test
    fun updatesNobodyWaitsForChangeNothingButOwned() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway)

        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-renewed", purchased = true)))

        assertFalse(billing.isPurchaseRunning)
        gateway.purchases = emptyList()
        // connect re-queries; Play's own list wins
        assertTrue(billing.connect(plans("monthly")).owned.isEmpty())
    }

    @Test
    fun restoreListsOurPurchasesWithTheirState() = runTest {
        val gateway = FakeGateway()
        gateway.purchases = listOf(
            StorePurchase(listOf("membership"), "pt-1", purchased = true),
            StorePurchase(listOf("membership"), "pt-2", purchased = false),
            StorePurchase(listOf("coins"), "pt-3", purchased = true),
        )

        val reply = StoreBilling(gateway).restore()

        assertTrue(reply is RestoreReply.Ok)
        val json = JSONObject(StoreBillingContract.toJson(reply) { it })
        assertEquals("ok", json.getString("status"))
        val purchases = json.getJSONArray("purchases")
        assertEquals(2, purchases.length())
        assertEquals("pt-1", purchases.getJSONObject(0).getString("purchaseToken"))
        assertEquals("purchased", purchases.getJSONObject(0).getString("state"))
        assertEquals("pending", purchases.getJSONObject(1).getString("state"))
    }

    @Test
    fun aPurchasePlayNeverAnsweredDoesNotBlockTheNextPaywall() = runTest {
        val gateway = FakeGateway()
        val billing = StoreBilling(gateway).apply { connect(plans("monthly")) }
        billing.purchase(activity, request()) { }
        assertTrue(billing.isPurchaseRunning)

        billing.connect(plans("monthly"))
        val replies = mutableListOf<PurchaseReply>()
        billing.purchase(activity, request("yearly")) { replies.add(it) }
        gateway.purchasesListener!!(BillingResponseCode.OK, listOf(StorePurchase(listOf("membership"), "pt-2", purchased = true)))

        assertEquals(listOf<PurchaseReply>(PurchaseReply.Purchased("yearly", "pt-2")), replies)
    }

    @Test
    fun inAppMessagesOncePerProcessAndOnlyWhenConnected() = runTest {
        val gateway = FakeGateway().apply { connectCode = BillingResponseCode.SERVICE_DISCONNECTED }
        val billing = StoreBilling(gateway)

        billing.showInAppMessagesOnce(activity)
        assertEquals(0, gateway.inAppMessages)

        gateway.connectCode = BillingResponseCode.OK
        billing.showInAppMessagesOnce(activity)
        billing.showInAppMessagesOnce(activity)
        assertEquals(1, gateway.inAppMessages)
    }

    @Test
    fun restoreWithoutTheStoreFails() = runTest {
        val gateway = FakeGateway().apply { connectCode = BillingResponseCode.NETWORK_ERROR }
        assertEquals(RestoreReply.Failed("network"), StoreBilling(gateway).restore())
    }

    private companion object {
        fun phase(price: String, micros: Long, period: String) = StorePhase(price, micros, "CZK", period)

        fun membership() = StoreProduct(
            productId = "membership",
            name = "Membership",
            offers = listOf(
                StoreOffer("monthly", null, emptyList(), "monthly-base", listOf(phase("150,00 Kč", 150_000_000, "P1M"))),
                StoreOffer("monthly", "trial-1w", listOf("trial"), "monthly-trial", listOf(phase("Free", 0, "P7D"), phase("150,00 Kč", 150_000_000, "P1M"))),
                // A promo offer without the trial tag is never offered
                StoreOffer("monthly", "promo", listOf("promo"), "monthly-promo", listOf(phase("Free", 0, "P1M"), phase("150,00 Kč", 150_000_000, "P1M"))),
                StoreOffer("yearly", null, emptyList(), "yearly-base", listOf(phase("1 500,00 Kč", 1_500_000_000, "P1Y"))),
            ),
        )

        fun membershipAt20PercentOff() = StoreProduct(
            productId = "membership.d20",
            name = "Membership",
            offers = listOf(StoreOffer("monthly", null, emptyList(), "d20-monthly-base", listOf(phase("120,00 Kč", 120_000_000, "P1M")))),
        )
    }
}
