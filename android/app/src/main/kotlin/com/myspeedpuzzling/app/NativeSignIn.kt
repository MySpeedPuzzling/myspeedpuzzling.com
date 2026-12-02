package com.myspeedpuzzling.app

import android.content.Intent
import android.net.Uri
import android.os.Handler
import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.browser.auth.AuthTabIntent

/**
 * Runs the provider flow of the apps' social sign-in in Chrome's Auth Tab (docs/features/mobile-apps/social-sign-in.md):
 * the redirect to our custom scheme is returned to THIS activity only, so no other app can catch it. A browser without
 * Auth Tab (Chrome < 137, others) gets a Custom Tab instead; then the redirect arrives as an intent on MainActivity
 * (intent filter in AndroidManifest.xml) and is accepted only while a sign-in is pending.
 *
 * Created by MainActivity at construction: an Activity Result launcher must be registered before the activity starts.
 */
class NativeSignIn(activity: ComponentActivity) {
    private val launcher = AuthTabIntent.registerActivityResultLauncher(activity, ::onAuthResult)
    private val handler = Handler(Looper.getMainLooper())
    private var pending: ((SocialSignInUrls.Reply) -> Unit)? = null

    fun start(url: Uri, onResult: (SocialSignInUrls.Reply) -> Unit) {
        // One sign-in at a time - a second tap while the tab is open is ignored by the page as well
        if (pending != null) return

        pending = onResult
        AuthTabIntent.Builder().build().launch(launcher, url, SocialSignInUrls.CALLBACK_SCHEME)
    }

    /** The Custom Tab fallback's redirect. Returns true when the intent was ours (handled or ignored). */
    fun handleCallbackIntent(intent: Intent?): Boolean {
        val data = intent?.data ?: return false
        if (data.scheme != SocialSignInUrls.CALLBACK_SCHEME) return false

        SocialSignInUrls.replyFor(data.toString())?.let { deliver(it) }
        return true
    }

    private fun onAuthResult(result: AuthTabIntent.AuthResult) {
        when (result.resultCode) {
            AuthTabIntent.RESULT_OK -> {
                val reply = result.resultUri?.let { SocialSignInUrls.replyFor(it.toString()) }
                deliver(reply ?: SocialSignInUrls.Reply(error = "provider_error"))
            }
            // The fallback Custom Tab also ends with "cancelled" when its redirect opened us - give that redirect a
            // moment to arrive through handleCallbackIntent() before calling it a cancel
            else -> handler.postDelayed({ deliver(SocialSignInUrls.Reply(cancelled = true)) }, CANCEL_GRACE_MILLIS)
        }
    }

    private fun deliver(reply: SocialSignInUrls.Reply) {
        val callback = pending ?: return
        pending = null
        callback(reply)
    }

    private companion object {
        const val CANCEL_GRACE_MILLIS = 600L
    }
}
