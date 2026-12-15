package com.myspeedpuzzling.app.billing

import android.content.ActivityNotFoundException
import android.content.Intent
import android.util.Log
import com.myspeedpuzzling.app.ShellTrail
import androidx.core.net.toUri
import androidx.fragment.app.FragmentActivity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.LifecycleEventObserver
import com.myspeedpuzzling.app.MspApplication
import com.myspeedpuzzling.app.R
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.navigation.destinations.HotwireDestination
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.launch

/**
 * Bridge component `store-subscription` (docs/features/mobile-apps/store-billing-bridge.md): the paywall page asks for
 * prices (`connect`), a purchase, a restore or the store's subscription page (`manage`); this runs it against Play
 * Billing and replies. Registered only in builds with `BuildConfig.STORE_BILLING` (see BridgeComponents).
 */
class StoreSubscriptionComponent(
    name: String,
    private val delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {

    private val activity: FragmentActivity? get() = delegate.destination.fragment.activity

    private val billing: StoreBilling?
        get() = (activity?.application as? MspApplication)?.storeBilling

    override fun onReceive(message: Message) {
        ShellTrail.bridge(message)
        val billing = billing
        if (billing == null) {
            Log.w(TAG, "store-subscription message without store billing: ${message.event}")
            return
        }

        when (message.event) {
            "connect" -> scope.launch {
                val reply = billing.connect(StoreBillingContract.parseConnect(message.jsonData))
                replyTo("connect", reply.toJson())
            }
            "purchase" -> purchase(billing, message)
            "restore" -> scope.launch {
                replyTo("restore", StoreBillingContract.toJson(billing.restore(), ::messageFor))
            }
            "manage" -> manage(billing)
            else -> Log.w(TAG, "Unknown event ${message.event}")
        }
    }

    private fun purchase(billing: StoreBilling, message: Message) {
        val activity = activity
        // One at a time: the running purchase answers its own message
        if (activity == null || billing.isPurchaseRunning) return

        billing.purchase(activity, StoreBillingContract.parsePurchase(message.jsonData)) { reply ->
            replyTo("purchase", StoreBillingContract.toJson(reply, ::messageFor))
        }
    }

    /** Opens Play's subscription page; answers "closed" when the app is in front again. */
    private fun manage(billing: StoreBilling) {
        val activity = activity ?: return
        val intent = Intent(Intent.ACTION_VIEW, StoreBillingContract.manageUrl(activity.packageName, billing.ownedProductId).toUri())

        try {
            activity.startActivity(intent)
        } catch (e: ActivityNotFoundException) {
            Log.w(TAG, "Nothing can open the Play subscriptions page", e)
            replyTo("manage", StoreBillingContract.manageClosedJson())
            return
        }

        var left = false
        activity.lifecycle.addObserver(object : LifecycleEventObserver {
            override fun onStateChanged(source: androidx.lifecycle.LifecycleOwner, event: Lifecycle.Event) {
                when (event) {
                    Lifecycle.Event.ON_PAUSE -> left = true
                    Lifecycle.Event.ON_RESUME -> if (left) {
                        source.lifecycle.removeObserver(this)
                        replyTo("manage", StoreBillingContract.manageClosedJson())
                    }
                    Lifecycle.Event.ON_DESTROY -> source.lifecycle.removeObserver(this)
                    else -> Unit
                }
            }
        })
    }

    private fun messageFor(code: String): String {
        val context = activity ?: return code
        val id = when (code) {
            "not_allowed" -> R.string.store_billing_error_not_allowed
            "network" -> R.string.store_billing_error_network
            "store_unavailable" -> R.string.store_billing_error_store_unavailable
            "product_unavailable" -> R.string.store_billing_error_product_unavailable
            "already_owned" -> R.string.store_billing_error_already_owned
            "invalid_request" -> R.string.store_billing_error_invalid_request
            else -> R.string.store_billing_error_unknown
        }
        return context.getString(id)
    }

    private companion object {
        const val TAG = "StoreSubscription"

        /** Replies outlive a screen change; a reply to a gone page is dropped by the bridge. */
        val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    }
}
