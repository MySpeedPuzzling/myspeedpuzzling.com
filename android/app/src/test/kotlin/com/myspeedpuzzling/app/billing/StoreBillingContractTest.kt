package com.myspeedpuzzling.app.billing

import com.android.billingclient.api.BillingClient.BillingResponseCode
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseReply
import com.myspeedpuzzling.app.billing.StoreBillingContract.PurchaseRequest
import com.myspeedpuzzling.app.billing.StoreBillingContract.RequestedPlan
import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Test

class StoreBillingContractTest {
    private val token = "0b5c6a52-3c1e-5f0e-9a7d-2f4b8c1d9e10"

    @Test
    fun connectKeepsOnlyAllowlistedProductsInThePagesOrder() {
        val json = """{"products": [
            {"plan": "yearly", "appleProductId": "com.myspeedpuzzling.membership.yearly", "googleProductId": "membership", "googleBasePlanId": "yearly", "googleTrialOfferTag": "trial"},
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "monthly"},
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "monthly"},
            {"plan": "weekly", "googleProductId": "membership", "googleBasePlanId": "weekly"},
            {"plan": "monthly", "googleProductId": "coins", "googleBasePlanId": "monthly"},
            {"plan": "yearly", "googleProductId": "membership", "googleBasePlanId": "monthly"}
        ]}"""

        assertEquals(listOf(RequestedPlan("yearly", "yearly"), RequestedPlan("monthly", "monthly")), StoreBillingContract.parseConnect(json))
    }

    @Test
    fun connectWithoutProductsAsksForBothPlans() {
        val both = listOf(RequestedPlan("monthly", "monthly"), RequestedPlan("yearly", "yearly"))
        assertEquals(both, StoreBillingContract.parseConnect("{}"))
        assertEquals(both, StoreBillingContract.parseConnect("not json"))
    }

    @Test
    fun discountedBasePlansAreAcceptedByPattern() {
        assertEquals("monthly", StoreBillingContract.planOf("monthly-d5"))
        assertEquals("yearly", StoreBillingContract.planOf("yearly-d20"))
        // A percentage nobody sells today: adding it later needs no new app version
        assertEquals("monthly", StoreBillingContract.planOf("monthly-d99"))

        listOf(
            "monthly-d", "monthly-d0", "monthly-d05", "monthly-d100", "monthly-d2x", "monthly-d20-x", "monthlyd20",
            "monthly-trial", "x-monthly-d20", "lifetime-d20", "monthly-d20\n", "",
        ).forEach { assertNull(it, StoreBillingContract.planOf(it)) }

        val json = """{"products": [
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "monthly"},
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "monthly-d20"},
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "monthly-d20"},
            {"plan": "monthly", "googleProductId": "membership", "googleBasePlanId": "yearly-d20"}
        ]}"""
        assertEquals(listOf(RequestedPlan("monthly", "monthly"), RequestedPlan("monthly", "monthly-d20")), StoreBillingContract.parseConnect(json))

        assertEquals(
            PurchaseRequest("monthly", "monthly-d20", token, "tok-1"),
            StoreBillingContract.parsePurchase("""{"plan": "monthly", "basePlanId": "monthly-d20", "productId": "membership", "accountToken": "$token", "offerToken": "tok-1"}""")
        )
        assertNull(StoreBillingContract.parsePurchase("""{"plan": "monthly", "basePlanId": "yearly-d20", "productId": "membership", "accountToken": "$token"}"""))
    }

    @Test
    fun purchaseIsParsedOnlyWithinTheAllowlist() {
        assertEquals(
            PurchaseRequest("monthly", "monthly", token, "tok-1"),
            StoreBillingContract.parsePurchase("""{"plan": "monthly", "productId": "membership", "accountToken": "$token", "offerToken": "tok-1"}""")
        )
        assertEquals(
            PurchaseRequest("yearly", "yearly", token, null),
            StoreBillingContract.parsePurchase("""{"plan": "yearly", "productId": "membership", "accountToken": "$token"}""")
        )
        assertNull(StoreBillingContract.parsePurchase("""{"plan": "monthly", "productId": "coins", "accountToken": "$token"}"""))
        assertNull(StoreBillingContract.parsePurchase("""{"plan": "lifetime", "productId": "membership", "accountToken": "$token"}"""))
        assertNull(StoreBillingContract.parsePurchase("""{"plan": "monthly", "productId": "membership", "accountToken": "player@example.com"}"""))
        assertNull(StoreBillingContract.parsePurchase("""{"plan": "monthly", "productId": "membership"}"""))
        assertNull(StoreBillingContract.parsePurchase("garbage"))
    }

    @Test
    fun periodsAndPrices() {
        assertEquals("P1W", StoreBillingContract.normalisePeriod("P7D"))
        assertEquals("P2W", StoreBillingContract.normalisePeriod("P14D"))
        assertEquals("P3D", StoreBillingContract.normalisePeriod("P3D"))
        assertEquals("P1M", StoreBillingContract.normalisePeriod("P1M"))
        assertEquals("6", StoreBillingContract.priceFromMicros(6_000_000))
        assertEquals("5.99", StoreBillingContract.priceFromMicros(5_990_000))
        assertEquals("1500", StoreBillingContract.priceFromMicros(1_500_000_000))
        assertEquals("0", StoreBillingContract.priceFromMicros(0))
    }

    @Test
    fun responseCodesMapToTheContractsFailureCodes() {
        assertEquals("not_allowed", StoreBillingContract.failureCode(BillingResponseCode.BILLING_UNAVAILABLE))
        assertEquals("network", StoreBillingContract.failureCode(BillingResponseCode.NETWORK_ERROR))
        assertEquals("store_unavailable", StoreBillingContract.failureCode(BillingResponseCode.SERVICE_DISCONNECTED))
        assertEquals("store_unavailable", StoreBillingContract.failureCode(BillingResponseCode.SERVICE_UNAVAILABLE))
        assertEquals("product_unavailable", StoreBillingContract.failureCode(BillingResponseCode.ITEM_UNAVAILABLE))
        assertEquals("already_owned", StoreBillingContract.failureCode(BillingResponseCode.ITEM_ALREADY_OWNED))
        assertEquals("unknown", StoreBillingContract.failureCode(BillingResponseCode.DEVELOPER_ERROR))
        assertEquals("unknown", StoreBillingContract.failureCode(BillingResponseCode.ERROR))
    }

    @Test
    fun replyJsonMatchesTheContract() {
        val purchased = JSONObject(StoreBillingContract.toJson(PurchaseReply.Purchased("yearly", "pt-1")) { it })
        assertEquals("purchased", purchased.getString("status"))
        assertEquals("membership", purchased.getString("productId"))
        assertEquals("yearly", purchased.getString("basePlanId"))
        assertEquals("pt-1", purchased.getString("purchaseToken"))

        val failed = JSONObject(StoreBillingContract.toJson(PurchaseReply.Failed("network")) { "text for $it" })
        assertEquals("failed", failed.getString("status"))
        assertEquals("network", failed.getString("code"))
        assertEquals("text for network", failed.getString("message"))

        assertEquals("""{"status":"pending"}""", StoreBillingContract.toJson(PurchaseReply.Pending) { it })
        assertEquals("""{"status":"cancelled"}""", StoreBillingContract.toJson(PurchaseReply.Cancelled) { it })
        assertEquals("""{"status":"closed"}""", StoreBillingContract.manageClosedJson())
        assertFalse(failed.has("purchaseToken"))
    }

    @Test
    fun manageLinkNamesOurProductAndThePackage() {
        assertEquals(
            "https://play.google.com/store/account/subscriptions?sku=membership&package=com.myspeedpuzzling.app",
            StoreBillingContract.manageUrl("com.myspeedpuzzling.app")
        )
    }
}
