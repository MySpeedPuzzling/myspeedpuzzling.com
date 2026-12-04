package com.myspeedpuzzling.app

import android.annotation.SuppressLint
import android.app.Dialog
import android.content.ActivityNotFoundException
import android.content.Intent
import android.net.Uri
import android.view.View
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.LinearLayout
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import com.google.android.material.appbar.MaterialToolbar
import dev.hotwire.core.config.Hotwire

/**
 * Verify (docs/features/mobile-apps/native-chrome.md "Blocked by the site's protection"): the check page, opened in a
 * plain WebView of the app - not a Hotwire screen (it would fail on the missing Turbo again) and not a Custom Tab. The
 * plain WebView shares the app's cookie store (one CookieManager per app) and network path, so a pass the check gives -
 * bound to the network's address, or a cookie - is one the app's own WebViews use at once. It loads only the URL the
 * shell built (the failed page on our site), stays on our host (the check's own frames excepted) and closes by itself
 * as soon as it shows a page of the site; then the app tries the page again. Mirrors ios/.../VerifyScreen.swift.
 */
object VerifyDialog {
    @SuppressLint("SetJavaScriptEnabled")
    /**
     * [owner] is the error screen that opened it: when that view leaves its window (a configuration change, the screen
     * destroyed) the dialog goes with it, without trying the page again - nothing is left to retry, and no window leaks.
     */
    fun show(owner: View, url: String, onClose: () -> Unit) {
        val context = owner.context
        val dialog = Dialog(context, R.style.MspVerifyDialog)
        var closed = false
        var ownerGone = false
        lateinit var webView: WebView

        fun finish() {
            if (closed) return
            closed = true
            CookieManager.getInstance().flush()
            BlockProbe.forget()
            webView.destroy()
            if (!ownerGone) onClose()
        }

        val ownerListener = object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(view: View) = Unit

            override fun onViewDetachedFromWindow(view: View) {
                ownerGone = true
                view.removeOnAttachStateChangeListener(this)
                if (dialog.isShowing) dialog.dismiss()
            }
        }
        owner.addOnAttachStateChangeListener(ownerListener)

        val toolbar = MaterialToolbar(context).apply {
            title = context.getString(R.string.msp_blocked_verify_title)
            setNavigationIcon(R.drawable.ic_verify_close)
            navigationContentDescription = context.getString(R.string.msp_blocked_verify_close)
            setNavigationOnClickListener { dialog.dismiss() }
        }

        webView = WebView(context).apply {
            // What Turnstile needs in a WebView (Cloudflare's mobile implementation guide); the same user agent as the
            // app's Hotwire WebViews, so the check sees the app it will let through
            settings.javaScriptEnabled = true
            settings.domStorageEnabled = true
            settings.userAgentString = Hotwire.config.userAgentWithWebViewDefault(context)
            CookieManager.getInstance().setAcceptCookie(true)
            CookieManager.getInstance().setAcceptThirdPartyCookies(this, true)
            webViewClient = object : WebViewClient() {
                override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
                    if (!request.isForMainFrame) return false
                    val target = request.url.toString()
                    if (VerifyPolicy.staysInside(target, BuildConfig.BASE_URL)) return false
                    // The page's support link and anything else leave the check
                    if (request.url.scheme in listOf("mailto", "https")) {
                        try {
                            context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(target)))
                        } catch (_: ActivityNotFoundException) {
                            // nothing to open it with: the check stays
                        }
                    }
                    return true
                }

                override fun onPageFinished(view: WebView, url: String?) {
                    view.evaluateJavascript(VerifyPolicy.SITE_PAGE_SCRIPT) { result ->
                        if (result == "true" && !closed) dialog.dismiss()
                    }
                }
            }
        }

        val content = LinearLayout(context).apply {
            orientation = LinearLayout.VERTICAL
            addView(toolbar, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
            addView(webView, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f))
        }

        // The dialog's window draws behind the status and navigation bars (edge to edge): keep the bar and the page clear
        ViewCompat.setOnApplyWindowInsetsListener(content) { view, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.ime())
            view.setPadding(bars.left, bars.top, bars.right, bars.bottom)
            WindowInsetsCompat.CONSUMED
        }

        dialog.setContentView(content)
        // Closed, backed out of or let through: the page is tried again either way
        dialog.setOnDismissListener {
            owner.removeOnAttachStateChangeListener(ownerListener)
            finish()
        }
        dialog.show()
        dialog.window?.setLayout(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        webView.loadUrl(url)
    }
}
