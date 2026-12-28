package com.myspeedpuzzling.app

import android.content.Context
import androidx.annotation.AttrRes
import androidx.annotation.ColorInt
import com.google.android.material.color.MaterialColors

/**
 * The app's own colours for code that paints by hand: the names and values are in res/values/palette.xml
 * (docs/features/mobile-apps/dark-mode.md). Needs a context with the app's theme - an activity's, a view's, never the
 * application context.
 */
object Palette {
    @ColorInt
    fun color(context: Context, @AttrRes name: Int): Int = MaterialColors.getColor(context, name, "Palette")
}
