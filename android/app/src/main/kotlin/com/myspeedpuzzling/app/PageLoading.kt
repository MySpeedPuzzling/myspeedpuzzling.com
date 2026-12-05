package com.myspeedpuzzling.app

import android.animation.ValueAnimator
import android.graphics.ImageDecoder
import android.graphics.drawable.AnimatedImageDrawable
import android.view.Gravity
import android.view.LayoutInflater
import android.view.View
import android.widget.FrameLayout
import android.widget.ImageView

/**
 * The loading state of a web screen (Jan's F6/F7, 2026-12-05 - docs/features/mobile-apps/native-chrome.md "Loading
 * state"): the page's own white with nothing on it while a new page loads; the loading logo in the middle of the content
 * area only when it takes longer than [SPINNER_DELAY_MS] (a fast page never flashes it); the page fades in over
 * [FADE_IN_MS] when it arrives on that blank screen. A screen that shows a page already (Back shows the screenshot of the
 * page left, a loaded tab, a pull to refresh) gets no logo from here and no fade. iOS: LoadingState.swift, the same
 * numbers.
 *
 * The logo is "A-sweep" (Jan's pick, 2026-12-05): the exact logo with its minute hand sweeping one lap a second, a
 * seamless loop - `res/raw/loading_sweep.webp` (animated WebP, 24 frames, 192 px) played by [AnimatedImageDrawable]
 * only while it is on screen; with animations off in the system settings the still logo
 * (`drawable-nodpi/loading_sweep_static.png`). Our own logo + code-made motion; the source lives in Jan's msp-instagram
 * project (`content/labs/SP1/A-sweep/`).
 *
 * Hotwire's own progress screen showed its spinner at once and the page popped in.
 */
object PageLoading {
    const val SPINNER_DELAY_MS = 400L
    const val FADE_IN_MS = 150L

    /** A sheet's content has no fixed height: its logo sits near the top, as Hotwire's sheet progress does */
    private const val SHEET_LOGO_TOP_DP = 150

    fun progressView(inflater: LayoutInflater, sheet: Boolean = false): View {
        val view = inflater.inflate(R.layout.msp_progress, null)
        val logo = view.findViewById<ImageView>(R.id.msp_progress_indicator)

        if (sheet) {
            (logo.layoutParams as FrameLayout.LayoutParams).apply {
                gravity = Gravity.CENTER_HORIZONTAL or Gravity.TOP
                topMargin = (SHEET_LOGO_TOP_DP * view.resources.displayMetrics.density).toInt()
            }
        }

        val show = Runnable {
            logo.setImageDrawable(logoDrawable(logo))
            (logo.drawable as? AnimatedImageDrawable)?.start()
            logo.visibility = View.VISIBLE
        }
        view.addOnAttachStateChangeListener(object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(v: View) {
                v.postDelayed(show, SPINNER_DELAY_MS)
            }

            // Hotwire takes the loading screen away when the page renders: no animation left running off screen
            override fun onViewDetachedFromWindow(v: View) {
                v.removeCallbacks(show)
                (logo.drawable as? AnimatedImageDrawable)?.stop()
                logo.setImageDrawable(null)
            }
        })

        return view
    }

    /** A-sweep, looping; the still logo with animations off (or should the file not decode) */
    private fun logoDrawable(view: ImageView) =
        if (ValueAnimator.areAnimatorsEnabled()) {
            runCatching {
                val source = ImageDecoder.createSource(view.resources, R.raw.loading_sweep)
                (ImageDecoder.decodeDrawable(source) as AnimatedImageDrawable)
                    .apply { repeatCount = AnimatedImageDrawable.REPEAT_INFINITE }
            }.getOrNull()
        } else {
            null
        } ?: view.context.getDrawable(R.drawable.loading_sweep_static)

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
