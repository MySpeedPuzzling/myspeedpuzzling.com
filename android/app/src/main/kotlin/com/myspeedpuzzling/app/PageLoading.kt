package com.myspeedpuzzling.app

import android.view.Gravity
import android.view.LayoutInflater
import android.view.View
import android.widget.FrameLayout

/**
 * The loading state of a web screen (Jan's F6/F7, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Loading
 * state"): the page's own white with nothing on it while a new page loads; a small brand-coral spinner in the middle of
 * the content area only when it takes longer than [SPINNER_DELAY_MS] (a fast page never flashes it); the page fades in
 * over [FADE_IN_MS] when it arrives on that blank screen. A screen that shows a page already (Back shows the screenshot
 * of the page left, a loaded tab, a pull to refresh) gets no spinner from here and no fade. iOS: LoadingState.swift,
 * the same numbers.
 *
 * Hotwire's own progress screen showed its spinner at once and the page popped in.
 */
object PageLoading {
    const val SPINNER_DELAY_MS = 400L
    const val FADE_IN_MS = 150L

    /** A sheet's content has no fixed height: its spinner sits near the top, as Hotwire's sheet progress does */
    private const val SHEET_SPINNER_TOP_DP = 150

    fun progressView(inflater: LayoutInflater, sheet: Boolean = false): View {
        val view = inflater.inflate(R.layout.msp_progress, null)
        val spinner = view.findViewById<View>(R.id.msp_progress_spinner)

        if (sheet) {
            (spinner.layoutParams as FrameLayout.LayoutParams).apply {
                gravity = Gravity.CENTER_HORIZONTAL or Gravity.TOP
                topMargin = (SHEET_SPINNER_TOP_DP * view.resources.displayMetrics.density).toInt()
            }
        }

        val show = Runnable { spinner.visibility = View.VISIBLE }
        view.addOnAttachStateChangeListener(object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(v: View) {
                v.postDelayed(show, SPINNER_DELAY_MS)
            }

            override fun onViewDetachedFromWindow(v: View) {
                v.removeCallbacks(show)
            }
        })

        return view
    }

    /**
     * The one web view of a tab moves to the next screen (a push, Back): a fade it may not have finished (it starts
     * only on an attached view) never leaves it see-through there
     */
    fun settle(webView: View) {
        webView.animate().cancel()
        webView.alpha = 1f
    }

    /** The page appears over [FADE_IN_MS]; with animations off in the system settings it is there at once */
    fun fadeIn(webView: View) {
        webView.animate().cancel()
        webView.alpha = 0f
        webView.animate().alpha(1f).setDuration(FADE_IN_MS).start()
    }
}
