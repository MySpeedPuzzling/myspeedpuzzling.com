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
    // The activity comes to the front once between a failed https verification and the retry's tab: not a cancel
    private var skipNextResume = false

    /** What the page asked for; [httpsHost] set = the claimed https callback. */
    data class Start(val provider: String, val challenge: String, val returnPath: String?, val httpsHost: String?)

    init {
        activity.lifecycle.addObserver(this)
    }

    /** Whether the browser that opens the sign-in has Auth Tab (Chrome 137+) - the only way an https redirect reaches us. */
    fun authTabSupported(): Boolean {
        val browser = CustomTabsClient.getPackageName(activity, null) ?: return false
        return CustomTabsClient.isAuthTabSupported(activity, browser)
    }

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

        // Ours either way; read only while a sign-in is waiting for it - anything else is a stray or crafted link
        if (pending != null) {
            SocialSignInUrls.replyFor(data.toString())?.let { deliver(it) }
        }
        return true
    }

    override fun onResume(owner: LifecycleOwner) {
        if (pending == null) return
        if (skipNextResume) {
            skipNextResume = false
            return
        }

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
            (result.resultCode == AuthTabIntent.RESULT_VERIFICATION_FAILED || result.resultCode == AuthTabIntent.RESULT_VERIFICATION_TIMED_OUT)
        ) {
            // Chrome could not confirm that the site trusts this app: start over with the custom scheme (a new OAuth
            // state; the WebView's verifier cookie still holds)
            Log.w(TAG, "Auth Tab could not verify the https callback (${result.resultCode}), retrying with the custom scheme")
            handler.removeCallbacksAndMessages(null)
            skipNextResume = true
            launch(start.copy(httpsHost = null))
        }
        // Anything else: decided in onResume (see the class comment)
    }

    private fun deliver(reply: SocialSignInUrls.Reply) {
        val callback = pending ?: return
        pending = null
        current = null
        skipNextResume = false
        handler.removeCallbacksAndMessages(null)
        callback(reply)
    }

    private companion object {
        const val CANCEL_GRACE_MILLIS = 600L
        const val TAG = "NativeSignIn"
    }
}
