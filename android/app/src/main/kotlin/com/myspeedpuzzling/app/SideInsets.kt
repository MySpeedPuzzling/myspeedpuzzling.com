package com.myspeedpuzzling.app

import android.view.View
import android.view.ViewGroup
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.fragment.app.FragmentContainerView

/**
 * Edge-to-edge (Android 15+ always, `enableEdgeToEdge()` below): the side insets in landscape. Hotwire pads the top bar
 * (AppBarLayout `fitsSystemWindows`, top only), the bottom tab bar (system bars) and the root (keyboard), but not the
 * sides - in landscape the 3-button navigation bar (right) and the camera cutout (left) covered the top bar's buttons
 * and the page. Each tab's navigator host is padded by the system bars and the cutout at the sides and passes the rest on
 * (docs/features/mobile-apps/android-quality.md). Bottom sheets (Material's dialog) handle their own insets.
 */
object SideInsets {
    fun applyToNavigatorHosts(root: ViewGroup) {
        for (index in 0 until root.childCount) {
            val child = root.getChildAt(index)
            if (child is FragmentContainerView) apply(child)
        }
    }

    private fun apply(view: View) {
        ViewCompat.setOnApplyWindowInsetsListener(view) { v, insets ->
            val sides = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            v.setPadding(sides.left, 0, sides.right, 0)
            insets.inset(sides.left, 0, sides.right, 0)
        }
    }
}
