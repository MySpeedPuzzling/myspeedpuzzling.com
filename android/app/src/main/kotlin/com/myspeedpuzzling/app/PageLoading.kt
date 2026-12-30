package com.myspeedpuzzling.app

import android.animation.ValueAnimator
import android.graphics.ImageDecoder
import android.graphics.drawable.AnimatedImageDrawable
import android.os.SystemClock
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import android.view.animation.DecelerateInterpolator
import android.view.animation.PathInterpolator
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.RelativeLayout
import android.widget.TextView

/**
 * The loading state of a web screen (Jan's F6/F7 and F13, 2026-12-05 - docs/features/mobile-apps/native-chrome.md
 * "Loading state"). iOS: LoadingState.swift, the same numbers.
 *
 * - A new page loads on the page's own white with nothing on it. The loading logo (in the middle of the content area)
 *   starts only after [LOGO_DELAY_MS] and fades in over [LOGO_FADE_IN_MS] on an ease-in curve; a page arriving in its
 *   first [LOGO_COMMIT_MS] (under 10 % opacity) takes it away at once, unseen.
 * - From then on the logo stays at least [LOGO_MIN_VISIBLE_MS]: a page arriving in that time waits under it, then the
 *   loading screen fades away over [FADE_MS] - never a logo that blinks off right after it appeared (F13: "what did
 *   just blip there?").
 * - Only over a blank screen: Hotwire Android never puts the loading screen over its screenshot of a page (Back) and
 *   not on a pull to refresh or a refresh in place - no logo, no fade there.
 * - With animations off in the system settings: the still logo, no fades (the animators run in no time); the minimum
 *   time still holds, measured from the moment it appeared.
 *
 * The page "fades in" by the loading screen (the page's white + the logo) fading out over it: Hotwire takes the
 * loading screen down right after it reports the render, so [reveal] moves it out of Hotwire's progress container first
 * and lets it go itself.
 *
 * The logo is "A-sweep" (Jan's pick, 2026-12-05): the exact logo with its minute hand sweeping one lap a second, a
 * seamless loop - `res/raw/loading_sweep.webp` (animated WebP, 24 frames, 192 px) played by [AnimatedImageDrawable]
 * only while it is on screen; with animations off the still logo (`drawable-nodpi/loading_sweep_static.png`). Our own
 * logo + code-made motion; the source lives in Jan's msp-instagram project (`content/labs/SP1/A-sweep/`).
 */
object PageLoading {
    /** How long a blank screen waits before the logo starts to fade in */
    const val LOGO_DELAY_MS = 800L

    /** The logo's fade-in, on the ease-in curve [logoCurve] */
    const val LOGO_FADE_IN_MS = 250L

    /**
     * Up to here into its fade-in the logo is still under 10 % opacity (the ease-in curve is at ~8.5 %): a page arriving
     * now takes it away at once, unseen. From here on it counts as shown.
     */
    const val LOGO_COMMIT_MS = 60L

    /** From there, the logo stays at least this long */
    const val LOGO_MIN_VISIBLE_MS = 400L

    /** The page's fade-in (the loading screen fading away over it) */
    const val FADE_MS = 150L

    /** A load this long says so under the logo ("This is taking longer than usual"): waiting is never silent */
    const val SLOW_HINT_DELAY_MS = 8_000L

    /** A sheet's content has no fixed height: its logo sits near the top, as Hotwire's sheet progress does */
    private const val SHEET_LOGO_TOP_DP = 150

    /** CSS `ease-in`, the same curve as iOS */
    fun logoCurve() = PathInterpolator(0.42f, 0f, 1f, 1f)

    /**
     * Whether the logo counts as shown, given how long ago it started (null: it never did): past [LOGO_COMMIT_MS] into
     * its fade-in; with animations off (no fade, the still logo at once) from its start
     */
    fun logoShown(sinceLogoStartedMs: Long?, animationsOn: Boolean): Boolean {
        val since = sinceLogoStartedMs ?: return false
        return since >= if (animationsOn) LOGO_COMMIT_MS else 0L
    }

    /**
     * How long a page that has just arrived waits before the loading screen goes. 0 when the logo is not shown yet (it
     * goes at once, unseen); a shown logo stays until it has been there [LOGO_MIN_VISIBLE_MS].
     */
    fun revealHoldMs(sinceLogoStartedMs: Long?, animationsOn: Boolean): Long {
        if (!logoShown(sinceLogoStartedMs, animationsOn)) return 0
        val shownAt = if (animationsOn) LOGO_COMMIT_MS else 0L
        return maxOf(0L, shownAt + LOGO_MIN_VISIBLE_MS - (sinceLogoStartedMs ?: 0L))
    }

    /** One loading screen's state, kept on its view */
    private class Screen(val logo: ImageView) {
        var logoStartedAt: Long? = null
        /** Moved out of Hotwire's progress container to fade away by itself ([reveal]) */
        var revealing = false
        /** Being moved there: its detach for a moment keeps the logo */
        var moving = false
        var show: Runnable? = null
        var hint: Runnable? = null
    }

    fun progressView(inflater: LayoutInflater, sheet: Boolean = false): View {
        val view = inflater.inflate(R.layout.msp_progress, null)
        val logo = view.findViewById<ImageView>(R.id.msp_progress_indicator)
        val screen = Screen(logo)
        view.setTag(R.id.msp_progress_indicator, screen)

        if (sheet) {
            (logo.layoutParams as RelativeLayout.LayoutParams).apply {
                removeRule(RelativeLayout.CENTER_IN_PARENT)
                addRule(RelativeLayout.CENTER_HORIZONTAL)
                topMargin = (SHEET_LOGO_TOP_DP * view.resources.displayMetrics.density).toInt()
            }
        }

        val slow = view.findViewById<View>(R.id.msp_progress_slow)
        val hint = Runnable {
            screen.hint = null
            slow.visibility = View.VISIBLE
        }
        val show = Runnable {
            screen.show = null
            logo.setImageDrawable(logoDrawable(logo))
            (logo.drawable as? AnimatedImageDrawable)?.start()
            screen.logoStartedAt = SystemClock.uptimeMillis()
            logo.alpha = 0f
            logo.visibility = View.VISIBLE
            // With animations off this runs in no time: the still logo is there at once
            logo.animate().alpha(1f).setDuration(LOGO_FADE_IN_MS).setInterpolator(logoCurve()).start()
        }
        view.addOnAttachStateChangeListener(object : View.OnAttachStateChangeListener {
            override fun onViewAttachedToWindow(v: View) {
                if (screen.revealing || screen.logoStartedAt != null) return
                screen.show = show
                v.postDelayed(show, LOGO_DELAY_MS)
                screen.hint = hint
                v.postDelayed(hint, SLOW_HINT_DELAY_MS)
            }

            // Hotwire takes the loading screen away when the page renders (or on an error): no animation left running
            // off screen. Moving it for the reveal detaches it for a moment - that keeps it.
            override fun onViewDetachedFromWindow(v: View) {
                if (screen.moving) return
                v.removeCallbacks(show)
                screen.show = null
                v.removeCallbacks(hint)
                screen.hint = null
                slow.visibility = View.GONE
                logo.animate().cancel()
                (logo.drawable as? AnimatedImageDrawable)?.stop()
                logo.setImageDrawable(null)
            }
        })

        return view
    }

    /** The app's look changed while the loading screen was made or up: its ground, its words and a logo already there follow */
    fun repaint(progressView: View?) {
        val view = progressView ?: return
        val screen = view.getTag(R.id.msp_progress_indicator) as? Screen ?: return
        val context = Palette.host(view.context)
        view.setBackgroundColor(Palette.color(context, R.attr.mspPage))
        view.findViewById<TextView>(R.id.msp_progress_slow).setTextColor(context.getColorStateList(R.color.msp_words_second))
        if (screen.logo.drawable == null) return
        (screen.logo.drawable as? AnimatedImageDrawable)?.stop()
        screen.logo.setImageDrawable(logoDrawable(screen.logo))
        (screen.logo.drawable as? AnimatedImageDrawable)?.start()
    }

    /**
     * The page has rendered under [progressView], which is still up (the screen was blank): before Hotwire takes it
     * down, it moves over Hotwire's view by itself, waits the logo's minimum time when the logo is clearly there, and
     * fades away over the page. Call it right before `super.onVisitRendered`.
     */
    fun reveal(progressView: View) {
        val screen = progressView.getTag(R.id.msp_progress_indicator) as? Screen ?: return
        if (screen.revealing) return
        val container = progressView.parent as? ViewGroup ?: return
        val host = container.parent as? ViewGroup ?: return
        screen.show?.let { progressView.removeCallbacks(it) }
        screen.show = null
        screen.hint?.let { progressView.removeCallbacks(it) }
        screen.hint = null

        val since = screen.logoStartedAt?.let { SystemClock.uptimeMillis() - it }
        val animationsOn = ValueAnimator.areAnimatorsEnabled()
        val hold = revealHoldMs(since, animationsOn)
        // A logo not shown yet (under 10 %) goes at once - it never brightens while the page comes in
        if (since != null && !logoShown(since, animationsOn)) {
            screen.logo.animate().cancel()
            screen.logo.visibility = View.INVISIBLE
        }

        screen.revealing = true
        screen.moving = true
        container.removeView(progressView)
        host.addView(
            progressView,
            host.indexOfChild(container) + 1,
            FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        )
        screen.moving = false
        // While it waits it takes the taps the page below cannot show yet
        progressView.isClickable = true

        val fadeAway = Runnable {
            progressView.isClickable = false
            progressView.animate().alpha(0f).setDuration(FADE_MS).setInterpolator(DecelerateInterpolator())
                .withEndAction { dismiss(progressView) }
                .start()
        }
        if (hold > 0) progressView.postDelayed(fadeAway, hold) else fadeAway.run()
    }

    /** A loading screen still fading away goes at once (its web view leaves the screen) */
    fun dismiss(progressView: View?) {
        val view = progressView ?: return
        val screen = view.getTag(R.id.msp_progress_indicator) as? Screen ?: return
        if (!screen.revealing) return
        screen.revealing = false
        view.animate().cancel()
        (view.parent as? ViewGroup)?.removeView(view)
    }

    /** A-sweep, looping; the still logo with animations off (or should the file not decode) */
    private fun logoDrawable(view: ImageView) =
        if (ValueAnimator.areAnimatorsEnabled()) {
            runCatching {
                val moving = if (Palette.isLight(view.context)) R.raw.loading_sweep else R.raw.loading_sweep_dark
                val source = ImageDecoder.createSource(view.resources, moving)
                (ImageDecoder.decodeDrawable(source) as AnimatedImageDrawable)
                    .apply { repeatCount = AnimatedImageDrawable.REPEAT_INFINITE }
            }.getOrNull()
        } else {
            null
        } ?: view.context.getDrawable(
            if (Palette.isLight(view.context)) R.drawable.loading_sweep_static else R.drawable.loading_sweep_static_dark
        )

    /**
     * The one web view of a tab moves to the next screen (a push, Back): a fade it may not have finished never leaves
     * it see-through there (the shells before F13 faded the web view itself; kept as a guard)
     */
    fun settle(webView: View) {
        webView.animate().cancel()
        webView.alpha = 1f
    }
}
