package com.myspeedpuzzling.app

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network
import android.net.NetworkCapabilities
import android.os.Handler
import android.os.Looper

/**
 * "No connection" goes away by itself once the connection is back (docs/features/mobile-apps/native-chrome.md "Back
 * online", Known issue #9): before, every tab that showed the error screen kept it until its own "Try again". Now the
 * page in front tries again when the phone is online again, and a tab showing the error tries again when it is shown
 * (tab selected, the app back in front) while the phone is online - what "Try again" does, at most once per occasion.
 * Only for the failures a connection can fix (no connection, too slow): a missing or refused page, a server error and
 * the site's protection stay until the player acts. Never a loop: a try that fails shows the screen again and waits for
 * the next occasion. Mirrors ios/MySpeedPuzzling/ConnectionReturn.swift.
 */
object ConnectionReturn {
    /** Whether an error screen of [kind] may try again by itself once the phone is online */
    fun retries(kind: ErrorKind?): Boolean = kind == ErrorKind.OFFLINE || kind == ErrorKind.TIMEOUT

    /**
     * Whether a page tries again now: it shows the error screen of a kind a connection can fix, no try of its own runs
     * yet, and the phone is online
     */
    fun shouldRetry(showsError: Boolean, kind: ErrorKind?, retrying: Boolean, online: Boolean): Boolean =
        showsError && retries(kind) && !retrying && online

    /** A network with internet that the system has checked (a captive portal or a dead Wi-Fi is not online) */
    fun isOnline(hasInternet: Boolean, validated: Boolean): Boolean = hasInternet && validated

    /** Wait after the network is back before trying (a fresh Wi-Fi's DNS and routes settle) */
    const val SETTLE_MS = 600L

    /**
     * The phone's last known state: [report] says when it came back - offline before, online now. The first report
     * after [reset] (registering the callback) is the starting point only: the app coming to the foreground has its own
     * occasion.
     */
    class State {
        private var online: Boolean? = null

        fun report(isOnline: Boolean): Boolean {
            val cameBack = online == false && isOnline
            online = isOnline
            return cameBack
        }

        fun reset() {
            online = null
        }
    }
}

/**
 * Watches the default network while the activity is started ([start] in onStart, [stop] in onStop) and runs [onBack]
 * on the main thread once it is online again and stayed so for [ConnectionReturn.SETTLE_MS].
 */
class ConnectionWatch(context: Context, private val onBack: () -> Unit) {
    private val manager = context.getSystemService(ConnectivityManager::class.java)
    private val handler = Handler(Looper.getMainLooper())
    private val state = ConnectionReturn.State()
    private var callback: ConnectivityManager.NetworkCallback? = null
    private val backRunnable = Runnable { onBack() }

    fun start() {
        if (callback != null || manager == null) return
        state.reset()
        val networkCallback = object : ConnectivityManager.NetworkCallback() {
            override fun onCapabilitiesChanged(network: Network, capabilities: NetworkCapabilities) {
                val online = ConnectionReturn.isOnline(
                    hasInternet = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET),
                    validated = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
                )
                handler.post { report(online) }
            }

            override fun onLost(network: Network) {
                handler.post { report(false) }
            }
        }
        try {
            manager.registerDefaultNetworkCallback(networkCallback)
            callback = networkCallback
        } catch (e: RuntimeException) {
            // Too many callbacks registered (a system limit): no retry by itself, "Try again" still works
            android.util.Log.d("MspConnection", "Not watching the network", e)
        }
    }

    fun stop() {
        callback?.let { runCatching { manager?.unregisterNetworkCallback(it) } }
        callback = null
        handler.removeCallbacks(backRunnable)
    }

    /** Whether the phone is online now (the tab shown again, the app back in front) */
    fun isOnline(): Boolean {
        val capabilities = manager?.activeNetwork?.let { manager.getNetworkCapabilities(it) } ?: return false
        return ConnectionReturn.isOnline(
            hasInternet = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET),
            validated = capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED)
        )
    }

    private fun report(online: Boolean) {
        if (callback == null) return
        if (state.report(online)) {
            handler.removeCallbacks(backRunnable)
            handler.postDelayed(backRunnable, ConnectionReturn.SETTLE_MS)
        } else if (!online) {
            // Gone again before it settled
            handler.removeCallbacks(backRunnable)
        }
    }
}
