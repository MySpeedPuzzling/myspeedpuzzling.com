package com.myspeedpuzzling.app

import android.content.Context
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Paint
import android.graphics.drawable.Drawable
import android.graphics.drawable.StateListDrawable
import androidx.core.graphics.createBitmap
import androidx.core.graphics.drawable.toDrawable
import androidx.appcompat.content.res.AppCompatResources
import androidx.core.view.get
import androidx.core.view.size
import com.google.android.material.bottomnavigation.BottomNavigationView

/**
 * The bottom tab bar's look (Jan's pick 2026-12-03, proposal C - docs/features/mobile-apps/native-chrome.md "Tab bar").
 * Hotwire only fills the menu; everything visual is ours: the layout (activity_main.xml - white bar with a hairline,
 * 11 sp labels, 28 dp icon slot, 64 dp tall (the compact bar, 2026-12-09)), the tile behind the selected item (TabTileDrawable) and the drawables (res/drawable/ic_tab_*: Phosphor
 * outline when idle, fill when selected - Puzzles: Lucide's puzzle, outline -> filled, as on the website -, colours from palette.xml;
 * Add = a coral disc; tools/store-assets/tabs).
 */
object TabBarStyle {
    /**
     * What the layout cannot say: the icons keep their own colours, Material's pill (icon only) is off, and the tile
     * behind the selected item fits the item's width (TabTileDrawable)
     */
    fun apply(bottomNav: BottomNavigationView) {
        bottomNav.itemIconTintList = null
        bottomNav.isItemActiveIndicatorEnabled = false
        bottomNav.itemBackground = TabTileDrawable.itemBackground(bottomNav.context)
    }

    /** The app's look changed (AppLook): the bar's ground, words, tile and icons in the colours of now */
    fun repaint(bottomNav: BottomNavigationView, context: Context) {
        bottomNav.background = AppCompatResources.getDrawable(context, R.drawable.tab_bar_background)
        bottomNav.itemTextColor = AppCompatResources.getColorStateList(context, R.color.tab_label)
        bottomNav.itemBackground = TabTileDrawable.itemBackground(context)
        context.mainTabs().forEachIndexed { index, tab ->
            if (index < bottomNav.menu.size) bottomNav.menu[index].icon = AppCompatResources.getDrawable(context, tab.iconResId)
        }
        ProfileTabAvatar.repaint()
    }

    /**
     * The picture's diameter inside the 28 dp icon slot, and the ring around it when the Profile tab is selected. The
     * ring ends on the slot's bottom edge, where the glyphs and the disc end (one icon -> label gap, Jan 2026-12-03)
     */
    const val AVATAR_DP = 22f
    const val RING_GAP_DP = 1.5f
    const val RING_WIDTH_DP = 1.5f
    const val ICON_DP = 28f

    /** The player's picture as the Profile tab's icon: plain when idle, ringed in the selected colour when selected */
    fun profileIcon(context: Context, picture: Drawable): Drawable {
        val density = context.resources.displayMetrics.density
        val ring = Palette.color(context, R.attr.mspTabSelected)
        return StateListDrawable().apply {
            addState(intArrayOf(android.R.attr.state_checked), draw(picture, density, ring).toDrawable(context.resources))
            addState(intArrayOf(), draw(picture, density, null).toDrawable(context.resources))
        }
    }

    private fun draw(picture: Drawable, density: Float, ring: Int?): Bitmap {
        val size = (ICON_DP * density).toInt()
        val bitmap = createBitmap(size, size)
        val canvas = Canvas(bitmap)
        val g = ringGeometry(ICON_DP, AVATAR_DP, RING_GAP_DP, RING_WIDTH_DP)
        val left = (g.avatarLeft * density).toInt()
        val top = (g.avatarTop * density).toInt()
        val side = (AVATAR_DP * density).toInt()
        picture.setBounds(left, top, left + side, top + side)
        picture.draw(canvas)
        if (ring != null) {
            val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
                style = Paint.Style.STROKE
                strokeWidth = RING_WIDTH_DP * density
                color = ring
            }
            canvas.drawCircle(g.centerX * density, g.centerY * density, g.ringRadius * density, paint)
        }
        return bitmap
    }

    data class RingGeometry(val avatarLeft: Float, val avatarTop: Float, val centerX: Float, val centerY: Float, val ringRadius: Float)

    /** Pure (TabBarStyleTest): the picture centred across, its ring's outer edge on the slot's bottom edge */
    fun ringGeometry(iconDp: Float, avatarDp: Float, gapDp: Float, ringWidthDp: Float): RingGeometry {
        val outer = avatarDp / 2f + gapDp + ringWidthDp
        val centerX = iconDp / 2f
        val centerY = iconDp - outer
        return RingGeometry(
            avatarLeft = centerX - avatarDp / 2f,
            avatarTop = centerY - avatarDp / 2f,
            centerX = centerX,
            centerY = centerY,
            ringRadius = outer - ringWidthDp / 2f,
        )
    }
}
