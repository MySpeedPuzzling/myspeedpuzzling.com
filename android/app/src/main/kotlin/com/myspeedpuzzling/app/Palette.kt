package com.myspeedpuzzling.app

import android.app.Activity
import android.content.Context
import android.content.ContextWrapper
import android.graphics.drawable.Drawable
import android.text.SpannableString
import android.text.Spanned
import android.text.style.ForegroundColorSpan
import androidx.annotation.AttrRes
import androidx.annotation.ColorInt
import androidx.core.content.ContextCompat
import androidx.core.graphics.ColorUtils
import com.google.android.material.color.MaterialColors

/**
 * The app's own colours for code that paints by hand: the names and values are in res/values/palette.xml
 * (docs/features/mobile-apps/dark-mode.md). Needs a context with the app's theme - an activity's, a view's, never the
 * application context.
 */
object Palette {
    @ColorInt
    fun color(context: Context, @AttrRes name: Int): Int = MaterialColors.getColor(host(context), name, "Palette")

    /**
     * The activity behind a view's context: Material wraps the contexts of some views with a copy of the theme, which stays
     * as it was when the app's look changes (AppLook)
     */
    fun host(context: Context): Context {
        var next: Context? = context
        while (next is ContextWrapper) {
            if (next is Activity) return next
            next = next.baseContext
        }
        return context
    }

    /** The logo in the bar: over a dark ground the same drawing with a pale edge (tools/store-assets/icon/build_dark_logo.py) */
    fun barLogo(context: Context): Drawable? =
        ContextCompat.getDrawable(context, if (isLight(context)) R.drawable.bar_logo else R.drawable.bar_logo_dark)

    /**
     * An action of the bar that is a word ("Sign in"): Material gives it the ink of the theme the toolbar was made with, black
     * also over the dark ground
     */
    fun barWords(context: Context, words: CharSequence): CharSequence = if (isLight(context)) words else SpannableString(words).apply {
        setSpan(ForegroundColorSpan(color(context, R.attr.mspInk)), 0, length, Spanned.SPAN_EXCLUSIVE_EXCLUSIVE)
    }

    fun isLight(context: Context): Boolean = ColorUtils.calculateLuminance(color(context, R.attr.mspPage)) > 0.5
}
