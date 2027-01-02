package com.myspeedpuzzling.app

import android.content.Context
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import android.os.SystemClock
import android.util.Log
import dev.hotwire.core.config.Hotwire
import java.net.HttpURLConnection
import java.net.URL
import java.util.concurrent.Executors
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.delay
import kotlinx.coroutines.withTimeoutOrNull

/**
 * Why a page did not load, in words a player can act on (docs/features/mobile-apps/native-chrome.md "The reason on the
 * error screen"): when nothing answered, the error screen asks three things - is the phone on a network, does our server
 * answer a tiny request, does any other address on the internet. It says only what these answers show. Mirrors
 * ios/MySpeedPuzzling/LoadReason.swift.
 */
enum class LoadReason(val key: String, val icon: Int, val title: Int, val message: Int) {
    /** The phone is on no network */
    OFFLINE("offline", R.drawable.ic_error_offline, R.string.msp_reason_offline_title, R.string.msp_reason_offline_message),

    /** A network, but nothing answers through it */
    CONNECTION("connection", R.drawable.ic_error_offline, R.string.msp_reason_connection_title, R.string.msp_reason_connection_message),

    /** Cloudflare answers for our pictures' address, our server does not */
    SERVER("server", R.drawable.ic_error_wait, R.string.msp_reason_server_title, R.string.msp_reason_server_message),

    /** Our server answers the tiny request with an error */
    TROUBLE("trouble", R.drawable.ic_error_wait, R.string.msp_reason_trouble_title, R.string.msp_reason_trouble_message),

    /**
     * Our server answers, the page did not come: a fault of the page, the app, or a network that lets only small
     * answers through - the app cannot tell which, so it names none
     */
    PAGE("page", R.drawable.ic_error_warning, R.string.msp_reason_page_title, R.string.msp_reason_page_message),

    /** Only Android's own check address answers: our server, or a network that keeps us out */
    UNCLEAR("unclear", R.drawable.ic_error_warning, R.string.msp_reason_unclear_title, R.string.msp_reason_unclear_message);

    enum class Answer { WORKS, BROKEN, NONE }

    companion object {
        fun decide(online: Boolean, server: Answer, edge: Boolean, internet: Boolean): LoadReason = when (server) {
            Answer.WORKS -> PAGE
            Answer.BROKEN -> TROUBLE
            Answer.NONE -> when {
                edge -> SERVER
                internet -> UNCLEAR
                online -> CONNECTION
                else -> OFFLINE
            }
        }

        /** Any answer our own site gives below 500 shows it is up (the edge's refusals have a screen of their own) */
        fun answer(status: Int?): Answer = when {
            status == null -> Answer.NONE
            status < 500 -> Answer.WORKS
            else -> Answer.BROKEN
        }

        /** Cloudflare's own answer for our pictures' address, never passed on to our server */
        fun isCloudflares(status: Int, body: String): Boolean = status == 200 && body.contains("h=img.myspeedpuzzling.com")
    }
}

/** The error screen's quiet checks: growing pauses, spread so that not every phone asks at once when the server is back */
object LoadRecheck {
    private val pauses = listOf(15_000L, 30_000L, 60_000L)

    /** Without a network the requests fail at once, on the phone */
    const val OFFLINE_PAUSE_MS = 5_000L

    fun pauseMs(attempt: Int, spread: Double = 0.8 + Math.random() * 0.4): Long =
        (pauses[attempt.coerceIn(0, pauses.size - 1)] * spread).toLong()
}

/**
 * A page whose server answers is loaded again by itself - never in a visible loop of logo and error screen, also when the
 * server or the connection comes and goes: the tries of one address are counted across its error screens
 */
object LoadAutoRetry {
    private const val WINDOW_MS = 600_000L
    private const val MOST = 3
    private val tries = mutableMapOf<String, List<Long>>()

    /**
     * Milliseconds until the page may be tried again by itself, 0 = now, null = the player decides. [afterOutage]: the
     * server was away while this error screen was shown, so a try makes sense sooner
     */
    fun waitMs(location: String, afterOutage: Boolean, now: Long = SystemClock.elapsedRealtime()): Long? {
        val recent = tries[location].orEmpty().filter { now - it < WINDOW_MS }
        val last = recent.lastOrNull() ?: return 0
        if (recent.size >= MOST) return null
        val left = maxOf(0L, (if (afterOutage) 60_000L else 120_000L) - (now - last))
        return if (left > 0 && !afterOutage) null else left
    }

    fun tried(location: String, now: Long = SystemClock.elapsedRealtime()) {
        val kept = tries.mapValues { (_, times) -> times.filter { now - it < WINDOW_MS } }.filterValues { it.isNotEmpty() }
        tries.clear()
        tries.putAll(kept)
        tries[location] = tries[location].orEmpty() + now
    }

    /**
     * "Try again" on an error screen. A slow server has just answered the page itself, so there is no dead connection to
     * rescue: this try counts as the automatic one, and the person hears after one request. Every other kind keeps its rescue
     */
    fun triedByHand(location: String, kind: ErrorKind, now: Long = SystemClock.elapsedRealtime()) {
        if (kind == ErrorKind.SLOW) tried(location, now)
    }

    fun forget() = tries.clear()
}

/** The three questions. Nothing about the player is sent: no cookies, no page, no account. */
object LoadReasonCheck {
    /** Slow networks answer late: too short a wait would name the wrong reason */
    private const val TIMEOUT_MS = 10_000

    /** Answers without touching the database, never cached (HealthCheckLivenessController) */
    private val serverUrl = "${BuildConfig.BASE_URL}/-/health-check/liveness"

    /** Cloudflare answers this itself, our server is not asked (any other path of this address goes to it) */
    private const val EDGE_URL = "https://img.myspeedpuzzling.com/cdn-cgi/trace"

    /** What Android itself asks to find out whether a network reaches the internet: an empty 204, over https */
    private const val INTERNET_URL = "https://connectivitycheck.gstatic.com/generate_204"

    private class Response(val status: Int, val body: String)

    private val executor = Executors.newCachedThreadPool()

    suspend fun run(context: Context): LoadReason {
        val online = isOnNetwork(context)
        val server = ask(serverUrl)
        val edge = ask(EDGE_URL)
        val internet = ask(INTERNET_URL)

        return withTimeoutOrNull(TIMEOUT_MS.toLong()) {
            // Our server answered: the rest of the internet does not matter
            val answer = LoadReason.answer(server.await()?.status)
            if (answer != LoadReason.Answer.NONE) return@withTimeoutOrNull LoadReason.decide(online, answer, edge = false, internet = false)
            edge.await()
            internet.await()
            null
        } ?: LoadReason.decide(
            online = online,
            server = LoadReason.answer(server.now()?.status),
            edge = edge.now()?.let { LoadReason.isCloudflares(it.status, it.body) } ?: false,
            internet = internet.now()?.status == 204
        )
    }

    private fun isOnNetwork(context: Context): Boolean {
        val manager = context.getSystemService(ConnectivityManager::class.java) ?: return true
        val capabilities = manager.activeNetwork?.let { manager.getNetworkCapabilities(it) } ?: return false
        return capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_INTERNET)
    }

    @OptIn(kotlinx.coroutines.ExperimentalCoroutinesApi::class)
    private fun CompletableDeferred<Response?>.now(): Response? = if (isCompleted) getCompleted() else null

    /** On a thread of its own: a name lookup cannot be interrupted, so the deadline only stops waiting for it */
    private fun ask(url: String): CompletableDeferred<Response?> {
        val answer = CompletableDeferred<Response?>()
        executor.execute {
            answer.complete(
                try {
                    get(url)
                } catch (e: Exception) {
                    Log.d("MspLoadReason", "$url: ${e.javaClass.simpleName}")
                    null
                }
            )
        }
        return answer
    }

    private fun get(url: String): Response {
        val connection = URL(url).openConnection() as HttpURLConnection
        try {
            // A redirect is an answer, and a Wi-Fi's sign-in page is not followed
            connection.instanceFollowRedirects = false
            connection.useCaches = false
            connection.connectTimeout = TIMEOUT_MS
            connection.readTimeout = TIMEOUT_MS
            // A connection kept from before may be the dead one
            connection.setRequestProperty("Connection", "close")
            connection.setRequestProperty("User-Agent", if (url == serverUrl) Hotwire.config.userAgent else "MySpeedPuzzling Android")
            val status = connection.responseCode
            val stream = if (status >= 400) connection.errorStream else connection.inputStream
            val body = stream?.use { input ->
                val bytes = ByteArray(1024)
                val read = input.read(bytes)
                if (read > 0) String(bytes, 0, read, Charsets.UTF_8) else ""
            } ?: ""
            return Response(status, body)
        } finally {
            connection.disconnect()
        }
    }
}

/**
 * A try that never reports back. FirstPageLimit ends a load from the start, native_visit_limit.js and Hotwire's redirect
 * check a visit after about 42 s; only a try neither of them ends gets this far. Seconds the player saw.
 */
class LostTry {
    private var seconds = 0

    /** Once a second */
    fun tick(shown: Boolean, limited: Boolean): Boolean {
        if (limited) seconds = 0 else if (shown) seconds++
        return seconds >= LIMIT_SECONDS
    }

    companion object {
        const val LIMIT_SECONDS = 60
    }
}

/** The screen an error view belongs to (MspWebFragments.kt, MspSearchFragment.kt) */
class ErrorScreenHost(
    /** This page is what the player sees: the open app, the tab in front, no sheet over it */
    val isInFront: () -> Boolean,
    /** The app open and this page's tab in front, a sheet over it or not */
    val isShown: () -> Boolean,
    /** A try already runs, whoever started it (ErrorScreenState.started) */
    val isTrying: () -> Boolean,
    /** Sets what happens when a try starts, whoever starts it */
    val onTry: (() -> Unit) -> Unit,
    /** The running try still has a limit that ends it (FirstPageLimit) */
    val isLimited: () -> Boolean,
    /** The running try never reported back: it counts no more */
    val tryIsLost: () -> Unit,
    /** The loading logo's place (PageLoading) */
    val inSheet: Boolean,
    val retry: () -> Unit
)

/**
 * Runs while the error screen is shown: finds the reason, then keeps checking quietly and loads the page once the server
 * answers. [show] gets null for "Finding out why…".
 */
class LoadReasonWatch(
    private val context: Context,
    private val location: String,
    private val host: ErrorScreenHost,
    private val show: (LoadReason?) -> Unit
) {
    private enum class ByItself { LOADS, REFUSED, WAITED }

    private var shown: LoadReason? = null

    suspend fun run() {
        var attempt = 0
        var wasDown = false
        while (!host.isTrying()) {
            // The app in the background, another tab, a system prompt over the app: later
            if (!host.isShown()) {
                delay(1_000)
                continue
            }
            val reason = LoadReasonCheck.run(context)
            if (host.isTrying()) return
            if (reason == LoadReason.PAGE) {
                when (loadByItself(wasDown)) {
                    ByItself.LOADS -> return
                    // It had to wait: the answer is old, ask again before trying
                    ByItself.WAITED -> continue
                    // The server answers and the page still fails: the player decides from here
                    ByItself.REFUSED -> return tell(reason)
                }
            }
            tell(reason)
            wasDown = true
            delay(if (reason == LoadReason.OFFLINE) LoadRecheck.OFFLINE_PAUSE_MS else LoadRecheck.pauseMs(attempt))
            if (reason != LoadReason.OFFLINE) attempt++
        }
    }

    /** Tries the page again by itself when it may: in front (not under a sheet), in the open app, not too soon */
    private suspend fun loadByItself(afterOutage: Boolean): ByItself {
        var waited = 0
        while (!host.isTrying()) {
            val wait = LoadAutoRetry.waitMs(location, afterOutage) ?: return ByItself.REFUSED
            if (wait == 0L && host.isInFront()) {
                if (waited > 5) return ByItself.WAITED
                LoadAutoRetry.tried(location)
                host.retry()
                return ByItself.LOADS
            }
            delay(1_000)
            waited++
            // Never left on "Finding out why…"
            if (waited > 5 && shown == null) tell(LoadReason.PAGE)
        }
        return ByItself.LOADS
    }

    private fun tell(reason: LoadReason) {
        if (shown == reason) return
        shown = reason
        ShellTrail.loadReason(reason.key)
        show(reason)
    }
}
