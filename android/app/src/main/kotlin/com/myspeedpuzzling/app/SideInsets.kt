package com.myspeedpuzzling.app

import android.view.View
import android.view.ViewGroup
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.fragment.app.FragmentContainerView

/**
 * Edge-to-edge (Android 15+ always, `enableEdgeToEdge()` below): the side insets in landscape. Hotwire pads the top bar
 * (AppBarLayout `fitsSystemWindows`, top only), the bottom tab bar (system bars) and the root (keyboard), but not the
 * sides - in landscape the 3-button navigation bar (right) and the camera cutout (left) covered the top bar's buttons
 * and the page. Each tab's navigator host is padded by the system bars and the cutout at the sides and passes the rest on
 * (docs/features/mobile-apps/android-quality.md).
 *
 * The bottom one is taken out as well: every host ends on the tab bar, which keeps clear of the system's navigation bar
 * itself. Passed on, newer WebViews report it as `env(safe-area-inset-bottom)` and the site's bottom bars float over an
 * empty strip. The keyboard's inset stays. Bottom sheets (Material's dialog) handle their own insets.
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
            val navigationBar = insets.getInsets(WindowInsetsCompat.Type.navigationBars())
            WindowInsetsCompat.Builder(insets)
                .setInsets(
                    WindowInsetsCompat.Type.navigationBars(),
                    Insets.of(navigationBar.left, navigationBar.top, navigationBar.right, 0)
                )
                .build()
                .inset(sides.left, 0, sides.right, 0)
        }
    }
}
