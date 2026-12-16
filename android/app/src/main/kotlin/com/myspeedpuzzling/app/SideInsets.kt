package com.myspeedpuzzling.app

import android.view.View
import android.view.ViewGroup
import androidx.core.graphics.Insets
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.isVisible
import androidx.fragment.app.FragmentContainerView

/**
 * Edge-to-edge (Android 15+ always, `enableEdgeToEdge()` below): the side insets in landscape. Hotwire pads the top bar
 * (AppBarLayout `fitsSystemWindows`, top only), the bottom tab bar (system bars) and the root (keyboard), but not the
 * sides - in landscape the 3-button navigation bar (right) and the camera cutout (left) covered the top bar's buttons
 * and the page. Each tab's navigator host is padded by the system bars and the cutout at the sides and passes the rest on
 * (docs/features/mobile-apps/android-quality.md).
 *
 * The bottom one is taken out while nothing of the host is under the system's navigation bar: it ends on the tab bar, or on
 * the keyboard. Passed on, newer WebViews report it as `env(safe-area-inset-bottom)` and the site's bottom bars float over
 * an empty strip. A modal screen (the Puzzled story, search) has no tab bar (Hotwire hides it) and reaches the bottom of
 * the phone: it gets the inset. Bottom sheets (Material's dialog) handle their own insets.
 */
object SideInsets {
    fun applyToNavigatorHosts(root: ViewGroup, tabBar: View) {
        for (index in 0 until root.childCount) {
            val child = root.getChildAt(index)
            if (child is FragmentContainerView) apply(child, tabBar)
        }
        // Hiding or showing the tab bar alone sends no new insets
        var tabBarShown = tabBar.isVisible
        root.viewTreeObserver.addOnGlobalLayoutListener {
            if (tabBar.isVisible != tabBarShown) {
                tabBarShown = tabBar.isVisible
                ViewCompat.requestApplyInsets(root)
            }
        }
    }

    /** What a host passes on for the navigation bar's bottom inset */
    fun bottomPassedOn(navigationBar: Int, tabBarShown: Boolean, keyboardShown: Boolean): Int =
        if (tabBarShown || keyboardShown) 0 else navigationBar

    private fun apply(view: View, tabBar: View) {
        ViewCompat.setOnApplyWindowInsetsListener(view) { v, insets ->
            val sides = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            v.setPadding(sides.left, 0, sides.right, 0)
            val navigationBar = insets.getInsets(WindowInsetsCompat.Type.navigationBars())
            val bottom = bottomPassedOn(
                navigationBar = navigationBar.bottom,
                tabBarShown = tabBar.isVisible,
                keyboardShown = insets.isVisible(WindowInsetsCompat.Type.ime())
            )
            WindowInsetsCompat.Builder(insets)
                .setInsets(
                    WindowInsetsCompat.Type.navigationBars(),
                    Insets.of(navigationBar.left, navigationBar.top, navigationBar.right, bottom)
                )
                .build()
                .inset(sides.left, 0, sides.right, 0)
        }
    }
}
