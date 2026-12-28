package com.myspeedpuzzling.app

import android.content.Context
import android.util.AttributeSet
import android.view.MotionEvent
import android.view.View
import android.view.WindowInsets
import android.webkit.WebView
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.widget.NestedScrollView
import kotlin.math.max

/**
 * The sheet's WebView container (layout msp_fragment_web_bottom_sheet): Hotwire's NestedScrollView, which measures the
 * WebView at its content height - except while the keyboard is up, when the WebView gets exactly the visible height,
 * and KeyboardFocus scrolls the focused field into view inside it (SheetKeyboard). When the keyboard goes down, the reading
 * position inside the WebView moves back to this scroll view. The same while the page has a window open over itself
 * ([windowIsOver]): the page then scrolls the window, this view leaves every finger to it.
 */
class SheetScrollView @JvmOverloads constructor(
    context: Context,
    attrs: AttributeSet? = null,
    defStyleAttr: Int = 0
) : NestedScrollView(context, attrs, defStyleAttr) {
    private var keyboardVisible = false
    private var fitted = false
    private var restoreScrollY = -1

    var windowIsOver = false
        set(value) {
            if (field == value) return
            field = value
            if (value && !fitted) handScrollToPage()
            requestLayout()
        }

    /** The page stays where it was read: this view's scroll becomes the page's own, once the page has its new size */
    private fun handScrollToPage() {
        val y = scrollY / resources.displayMetrics.density
        if (y > 0) (getChildAt(0) as? WebView)?.evaluateJavascript(scrollPageTo(y), null)
    }

    override fun onInterceptTouchEvent(ev: MotionEvent): Boolean = !windowIsOver && super.onInterceptTouchEvent(ev)

    override fun dispatchApplyWindowInsets(insets: WindowInsets): WindowInsets {
        val visible = keyboardVisible(this)
        if (visible != keyboardVisible) {
            keyboardVisible = visible
            requestLayout()
        }
        return super.dispatchApplyWindowInsets(insets)
    }

    override fun measureChildWithMargins(
        child: View,
        parentWidthMeasureSpec: Int,
        widthUsed: Int,
        parentHeightMeasureSpec: Int,
        heightUsed: Int
    ) {
        val lp = child.layoutParams as MarginLayoutParams
        val available = MeasureSpec.getSize(parentHeightMeasureSpec) - paddingTop - paddingBottom - lp.topMargin - lp.bottomMargin
        val fit = SheetKeyboard.fitWebViewToViewport(
            keyboardVisible = keyboardVisible(this),
            windowIsOver = windowIsOver,
            heightBounded = MeasureSpec.getMode(parentHeightMeasureSpec) != MeasureSpec.UNSPECIFIED,
            availableHeightPx = available
        )
        if (fitted && !fit) restoreScrollY = child.scrollY // the WebView's own scroll, lost when it grows back
        fitted = fit

        if (!fit) {
            super.measureChildWithMargins(child, parentWidthMeasureSpec, widthUsed, parentHeightMeasureSpec, heightUsed)
            return
        }
        val widthSpec = getChildMeasureSpec(
            parentWidthMeasureSpec,
            paddingLeft + paddingRight + lp.leftMargin + lp.rightMargin + widthUsed,
            lp.width
        )
        child.measure(widthSpec, MeasureSpec.makeMeasureSpec(max(0, available), MeasureSpec.EXACTLY))
    }

    override fun onLayout(changed: Boolean, l: Int, t: Int, r: Int, b: Int) {
        super.onLayout(changed, l, t, r, b)
        if (restoreScrollY >= 0) {
            val y = restoreScrollY
            restoreScrollY = -1
            scrollTo(scrollX, y)
        }
    }

    companion object {
        /** The page learns its new height a moment after the view: so on that resize, and once more should it come late */
        fun scrollPageTo(y: Float): String =
            "(function(){var w=window;function g(){w.scrollTo({top:$y,left:w.scrollX,behavior:'instant'})}" +
                "w.addEventListener('resize',g,{once:true});g()})()"

        fun keyboardVisible(view: View): Boolean =
            ViewCompat.getRootWindowInsets(view)?.isVisible(WindowInsetsCompat.Type.ime()) == true
    }
}
