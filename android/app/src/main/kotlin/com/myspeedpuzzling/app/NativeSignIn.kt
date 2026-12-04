package com.myspeedpuzzling.app

import android.content.ActivityNotFoundException
import android.content.Intent
import android.os.Handler
import android.os.Looper
import android.util.Log
import androidx.activity.ComponentActivity
import androidx.browser.auth.AuthTabIntent
import androidx.browser.customtabs.CustomTabsClient
import androidx.core.net.toUri
import androidx.lifecycle.DefaultLifecycleObserver
import androidx.lifecycle.LifecycleOwner

/**
 * Runs the provider flow of the apps' social sign-in in Chrome's Auth Tab (docs/features/mobile-apps/social-sign-in.md):
 * the redirect to our custom scheme is returned to THIS activity only, so no other app can catch it. A browser without
 * Auth Tab (Chrome < 137, others) gets a Custom Tab instead; then the redirect arrives as an intent on MainActivity
 * (intent filter in AndroidManifest.xml) and is accepted only while a sign-in is pending.
 *
 * "Cancelled" is decided when the activity is back in front with nothing delivered, not from the result code: the
 * Custom Tab fallback reports RESULT_CANCELED even when its redirect opened us. MainActivity is `singleTask`, not
 * `singleInstance`: a singleInstance activity cannot receive activity results (the tab would run in another task and the
 * result would be RESULT_CANCELED at once), and the Auth Tab answers only through that result.
 *
 * The verified https callback (social-sign-in.md, "Verified https callback"): when the page asks for it and the browser
 * has Auth Tab, the redirect is `https://<site>/native/auth/callback?…`, which Chrome hands to the Auth Tab only after
 * checking /.well-known/assetlinks.json names this app - no other app can receive it. If that check fails (the Play App
 * Signing fingerprint not yet in the file, no network), the sign-in starts over at once with the custom scheme, so it
 * never gets lost.
 *
 * Created by MainActivity at construction: an Activity Result launcher must be registered before the activity starts.
 */
class NativeSignIn(private val activity: ComponentActivity) : DefaultLifecycleObserver {
    private val launcher = AuthTabIntent.registerActivityResultLauncher(activity, ::onAuthResult)
    private val handler = Handler(Looper.getMainLooper())
    private var pending: ((SocialSignInUrls.Reply) -> Unit)? = null
    private var current: Start? = null
    // The activity comes to the front once between a failed https verification and the retry's tab: a resume this
    // soon after the retry is not a cancel (a timestamp, not a flag: never depends on the order of result and resume)
    private var relaunchedAt = 0L
    // The browser the Auth Tab was checked for - launched with exactly that package (review S3)
    private var authTabBrowser: String? = null

    // After an https attempt that ended as cancelled (a real cancel, or our "did not reach the app" page): the custom
    // scheme for the rest of this app run - only while the server still accepts it (Start.schemeFallback, R3-2)
    var httpsUnavailableThisRun = false
        private set

    /**
     * What the page asked for; [httpsHost] set = the claimed https callback; [schemeFallback] = the server's `begin`
     * answer (null = a page from before the field: the fallback as before).
     */
    data class Start(
        val provider: String,
        val challenge: String,
        val returnPath: String?,
        val httpsHost: String?,
        val schemeFallback: Boolean? = null
    )

    init {
        activity.lifecycle.addObserver(this)
    }

    /** Whether the browser that opens the sign-in has Auth Tab (Chrome 137+) - the only way an https redirect reaches us. */
    fun authTabSupported(): Boolean = authTabBrowser(activity) != null

    fun start(start: Start, onResult: (SocialSignInUrls.Reply) -> Unit) {
        // One sign-in at a time - a second tap while the tab is open is ignored by the page as well
        if (pending != null) return

        pending = onResult
        launch(start)
    }

    private fun launch(start: Start) {
        current = start
        val url = SocialSignInUrls.startUrl(BuildConfig.BASE_URL, start.provider, start.challenge, start.returnPath, httpsCallback = start.httpsHost != null)

        if (url == null) {
            deliver(SocialSignInUrls.Reply(error = "provider_error"))
            return
        }

        try {
            val intent = AuthTabIntent.Builder().build()
            // The https callback only in the browser checked for Auth Tab: another browser would open a plain Custom
            // Tab, which does not catch the redirect
            val browser = if (start.httpsHost != null) authTabBrowser(activity) else null
            if (start.httpsHost != null && browser == null) {
                launch(start.copy(httpsHost = null))
                return
            }
            browser?.let { intent.intent.setPackage(it) }
            if (start.httpsHost != null) {
                intent.launch(launcher, url.toUri(), start.httpsHost, SocialSignInUrls.HTTPS_CALLBACK_PATH)
            } else {
                intent.launch(launcher, url.toUri(), SocialSignInUrls.CALLBACK_SCHEME)
            }
        } catch (e: ActivityNotFoundException) {
            deliver(SocialSignInUrls.Reply(error = "provider_error"))
        }
    }

    /** The Custom Tab fallback's redirect. Returns true when the intent was ours (handled or ignored). */
    fun handleCallbackIntent(intent: Intent?): Boolean {
        val data = intent?.data ?: return false
        if (data.scheme != SocialSignInUrls.CALLBACK_SCHEME) return false

        // Ours either way; read only while a custom-scheme sign-in is waiting for it - anything else (no sign-in, or an
        // https one, which never comes back this way) is a stray or crafted link
        if (pending != null && current?.httpsHost == null) {
            SocialSignInUrls.replyFor(data.toString())?.let { deliver(it) }
        }
        return true
    }

    override fun onResume(owner: LifecycleOwner) {
        if (pending == null) return
        if (System.currentTimeMillis() - relaunchedAt < RELAUNCH_GRACE_MILLIS) return

        // Back in front: a redirect delivers through onNewIntent / the result right before this; give it a moment,
        // then the tab was closed without signing in
        handler.postDelayed({ deliver(SocialSignInUrls.Reply(cancelled = true)) }, CANCEL_GRACE_MILLIS)
    }

    private fun onAuthResult(result: AuthTabIntent.AuthResult) {
        Log.d(TAG, "Auth Tab result ${result.resultCode}")
        val start = current
        if (result.resultCode == AuthTabIntent.RESULT_OK) {
            val reply = result.resultUri?.let { SocialSignInUrls.replyFor(it.toString(), start?.httpsHost) }
            deliver(reply ?: SocialSignInUrls.Reply(error = "provider_error"))
        } else if (
            start?.httpsHost != null && pending != null &&
            (result.resultCode == AuthTabIntent.RESULT_VERIFICATION_FAILED || result.resultCode == AuthTabIntent.RESULT_VERIFICATION_TIMED_OUT) &&
            !SocialSignInUrls.schemeFallbackAllowed(start.schemeFallback)
        ) {
            // The server takes no custom scheme any more: a retry would only show its "update the app" page. The page
            // shows its own failure, and the next tap tries https again (no latch)
            Log.w(TAG, "Auth Tab could not verify the https callback (${result.resultCode}), no custom scheme fallback")
            deliver(SocialSignInUrls.Reply(error = "provider_error"))
        } else if (
            start?.httpsHost != null && pending != null &&
            (result.resultCode == AuthTabIntent.RESULT_VERIFICATION_FAILED || result.resultCode == AuthTabIntent.RESULT_VERIFICATION_TIMED_OUT)
        ) {
            // Chrome could not confirm that the site trusts this app: start over with the custom scheme (a new OAuth
            // state; the WebView's verifier cookie still holds)
            Log.w(TAG, "Auth Tab could not verify the https callback (${result.resultCode}), retrying with the custom scheme")
            handler.removeCallbacksAndMessages(null)
            relaunchedAt = System.currentTimeMillis()
            httpsUnavailableThisRun = true
            launch(start.copy(httpsHost = null))
        }
        // Anything else: decided in onResume (see the class comment)
    }

    private fun deliver(reply: SocialSignInUrls.Reply) {
        val callback = pending ?: return
        val start = current
        if (SocialSignInUrls.latchesScheme(reply, wasHttps = start?.httpsHost != null, schemeFallback = start?.schemeFallback)) {
            httpsUnavailableThisRun = true
        }
        pending = null
        current = null
        relaunchedAt = 0L
        handler.removeCallbacksAndMessages(null)
        callback(reply)
    }

    companion object {
        private const val CANCEL_GRACE_MILLIS = 600L
        private const val RELAUNCH_GRACE_MILLIS = 1500L
        private const val TAG = "NativeSignIn"

        /** The browser that would open the sign-in, when it has Auth Tab (Chrome 137+) - else null. */
        fun authTabBrowser(context: android.content.Context): String? {
            val browser = CustomTabsClient.getPackageName(context, null) ?: return null
            return if (CustomTabsClient.isAuthTabSupported(context, browser)) browser else null
        }
    }
}
