package com.myspeedpuzzling.app

import android.content.Context
import android.content.res.ColorStateList
import android.graphics.Canvas
import android.graphics.ColorFilter
import android.graphics.Outline
import android.graphics.Paint
import android.graphics.PixelFormat
import android.graphics.Rect
import android.graphics.RectF
import android.graphics.drawable.Drawable
import android.graphics.drawable.RippleDrawable
import androidx.core.content.ContextCompat

/**
 * The selected tab's tile (docs/features/mobile-apps/native-chrome.md "Tab bar"): behind icon and label, 71 x 52 dp
 * with 20 dp corners, but never wider than its item - on a phone narrower than ~355 dp the item is narrower than
 * 72 dp and a fixed tile was clipped. Drawn only when the item is checked (or always, as the ripple's mask).
 * A Drawable with a ConstantState: the bar copies its item background for every item.
 */
class TabTileDrawable private constructor(private val state: TileState) : Drawable() {
    private val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = state.color }
    private val rect = RectF()
    private var checked = false

    override fun draw(canvas: Canvas) {
        if (!state.always && !checked) return
        val radius = state.radiusPx
        canvas.drawRoundRect(rect, radius, radius, paint)
    }

    override fun onBoundsChange(bounds: Rect) {
        val (width, height) = tileSize(bounds.width().toFloat(), bounds.height().toFloat(), state.density)
        rect.set(
            bounds.exactCenterX() - width / 2f,
            bounds.exactCenterY() - height / 2f,
            bounds.exactCenterX() + width / 2f,
            bounds.exactCenterY() + height / 2f,
        )
    }

    override fun isStateful() = !state.always

    override fun onStateChange(stateSet: IntArray): Boolean {
        val now = stateSet.contains(android.R.attr.state_checked)
        if (now == checked) return false
        checked = now
        invalidateSelf()
        return true
    }

    override fun getOutline(outline: Outline) {
        outline.setRoundRect(
            rect.left.toInt(), rect.top.toInt(), rect.right.toInt(), rect.bottom.toInt(), state.radiusPx,
        )
    }

    override fun setAlpha(alpha: Int) {
        paint.alpha = alpha
    }

    override fun setColorFilter(colorFilter: ColorFilter?) {
        paint.colorFilter = colorFilter
    }

    @Deprecated("Deprecated in Java")
    override fun getOpacity() = PixelFormat.TRANSLUCENT

    override fun getConstantState(): ConstantState = state

    private class TileState(val color: Int, val density: Float, val always: Boolean) : ConstantState() {
        val radiusPx get() = RADIUS_DP * density

        override fun newDrawable() = TabTileDrawable(this)

        override fun getChangingConfigurations() = 0
    }

    companion object {
        const val WIDTH_DP = 71f
        const val HEIGHT_DP = 52f
        const val RADIUS_DP = 20f
        /** At least this much air to the item's edges */
        const val SIDE_GAP_DP = 0.5f
        const val TOP_GAP_DP = 6f

        /** Pure (TabBarStyleTest): the tile's size in px inside an item of this size - 71 x 52 dp at most */
        fun tileSize(itemWidthPx: Float, itemHeightPx: Float, density: Float): Pair<Float, Float> = Pair(
            minOf(WIDTH_DP * density, itemWidthPx - 2 * SIDE_GAP_DP * density).coerceAtLeast(0f),
            minOf(HEIGHT_DP * density, itemHeightPx - 2 * TOP_GAP_DP * density).coerceAtLeast(0f),
        )

        /** The items' background: the tile when checked, inside a ripple of the same shape */
        fun itemBackground(context: Context): Drawable {
            val density = context.resources.displayMetrics.density
            val tile = TileState(ContextCompat.getColor(context, R.color.msp_tab_tile), density, always = false)
            val mask = TileState(0xFFFFFFFF.toInt(), density, always = true)
            return RippleDrawable(
                ColorStateList.valueOf(ContextCompat.getColor(context, R.color.msp_tab_ripple)),
                tile.newDrawable(),
                mask.newDrawable(),
            )
        }
    }
}
