package com.myspeedpuzzling.app

import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.util.Log
import androidx.activity.ComponentActivity
import androidx.browser.auth.AuthTabIntent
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
 * Created by MainActivity at construction: an Activity Result launcher must be registered before the activity starts.
 */
class NativeSignIn(activity: ComponentActivity) : DefaultLifecycleObserver {
    private val launcher = AuthTabIntent.registerActivityResultLauncher(activity, ::onAuthResult)
    private val handler = Handler(Looper.getMainLooper())
    private var pending: ((SocialSignInUrls.Reply) -> Unit)? = null

    init {
        activity.lifecycle.addObserver(this)
    }

    fun start(url: Uri, onResult: (SocialSignInUrls.Reply) -> Unit) {
        // One sign-in at a time - a second tap while the tab is open is ignored by the page as well
        if (pending != null) return

        pending = onResult
        try {
            AuthTabIntent.Builder().build().launch(launcher, url, SocialSignInUrls.CALLBACK_SCHEME)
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

        // Back in front: a redirect delivers through onNewIntent / the result right before this; give it a moment,
        // then the tab was closed without signing in
        handler.postDelayed({ deliver(SocialSignInUrls.Reply(cancelled = true)) }, CANCEL_GRACE_MILLIS)
    }

    private fun onAuthResult(result: AuthTabIntent.AuthResult) {
        Log.d(TAG, "Auth Tab result ${result.resultCode}")
        if (result.resultCode == AuthTabIntent.RESULT_OK) {
            val reply = result.resultUri?.let { SocialSignInUrls.replyFor(it.toString()) }
            deliver(reply ?: SocialSignInUrls.Reply(error = "provider_error"))
        }
        // Anything else: decided in onResume (see the class comment)
    }

    private fun deliver(reply: SocialSignInUrls.Reply) {
        val callback = pending ?: return
        pending = null
        handler.removeCallbacksAndMessages(null)
        callback(reply)
    }

    private companion object {
        const val CANCEL_GRACE_MILLIS = 600L
        const val TAG = "NativeSignIn"
    }
}
