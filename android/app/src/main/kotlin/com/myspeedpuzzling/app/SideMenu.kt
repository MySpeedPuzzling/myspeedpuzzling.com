package com.myspeedpuzzling.app

import android.animation.Animator
import android.animation.AnimatorListenerAdapter
import android.animation.ValueAnimator
import android.annotation.SuppressLint
import android.content.Context
import android.graphics.Canvas
import android.graphics.ColorFilter
import android.graphics.Outline
import android.graphics.Paint
import android.graphics.PixelFormat
import android.graphics.drawable.Drawable
import android.graphics.drawable.GradientDrawable
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import android.view.Gravity
import android.view.MotionEvent
import android.view.VelocityTracker
import android.view.View
import android.view.ViewConfiguration
import android.view.ViewGroup
import android.view.ViewOutlineProvider
import android.view.WindowInsets
import android.view.accessibility.AccessibilityEvent
import android.view.animation.PathInterpolator
import android.view.inputmethod.InputMethodManager
import android.widget.FrameLayout
import androidx.activity.BackEventCompat
import androidx.activity.OnBackPressedCallback
import androidx.core.graphics.drawable.toDrawable
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.updatePadding
import androidx.fragment.app.FragmentContainerView
import dev.hotwire.core.bridge.BridgeComponent
import dev.hotwire.core.bridge.BridgeDelegate
import dev.hotwire.core.bridge.Message
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.turbo.visit.VisitProposal
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.navigator.NavigatorHost
import dev.hotwire.navigation.routing.Router

/**
 * The menu "the page slides aside" (docs/features/mobile-apps/native-chrome.md "The menu under the card"): the whole app
 * lies on one card (`R.id.card`), the ☰ moves it to the right and the menu's page lies under it. Exists only in a build
 * with `-Pmsp.sideMenu=true`, and works only on a page whose bar shows the ☰ of the style `side-menu`: the site decides
 * with each page whether it sends that one or the ☰ of before (the drawer).
 *
 * The card is only ever moved (`translationX`), never laid out anew. Corners, shadow and dimming are there only while it
 * is aside. A finger closes the menu, it never opens it: the left edge is Android's Back.
 *
 * The menu's page is a sixth navigator host that is never the current one: Hotwire loads a host outside its lazy list as
 * soon as it is added, and ends its WebView when it is removed.
 */
class SideMenu(private val activity: MainActivity, private val root: FrameLayout, private val card: ViewGroup) {
    private val density = root.resources.displayMetrics.density
    private val handler = Handler(Looper.getMainLooper())
    private val layer = SideMenuLayer(root.context)
    private val dimming = View(root.context)
    private val edge = CardEdge(CORNERS_DP * density, density)
    private val drag = Drag()

    private var progress = 0f
    private var isAside = false
    private var animator: ValueAnimator? = null
    private var afterClose: (() -> Unit)? = null
    private var firstLoadAsked = false
    private var loadedAt = 0L

    /** While something moves: where it goes */
    var isOpen = false
        private set

    private val motion get() = SideMenuMotion.forScreen(root.width, density)

    private val back = object : OnBackPressedCallback(false) {
        override fun handleOnBackStarted(backEvent: BackEventCompat) = halt()
        override fun handleOnBackProgressed(backEvent: BackEventCompat) = place(SideMenuMotion.duringBack(backEvent.progress))
        override fun handleOnBackCancelled() = move(open = true)
        override fun handleOnBackPressed() = close()
    }

    init {
        layer.setBackgroundColor(Palette.color(root.context, R.attr.mspMenuGround))
        layer.addView(FragmentContainerView(root.context).apply { id = R.id.side_menu_navigator_host }, match())
        layer.visibility = View.INVISIBLE
        layer.drag = drag
        // The app keeps the menu clear of the status and navigation bars, and its page hears of none: newer web views would
        // answer env(safe-area-inset-*) with them, and the room would be left twice (on the iPhone the page leaves it)
        ViewCompat.setOnApplyWindowInsetsListener(layer) { view, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            view.updatePadding(left = bars.left, top = bars.top, bottom = bars.bottom)
            insets.inset(bars.left, bars.top, 0, bars.bottom)
        }
        root.addView(layer, 0, match())

        dimming.background = GradientDrawable().apply {
            setColor(Palette.color(root.context, R.attr.mspDimming))
            cornerRadius = CORNERS_DP * density
        }
        edge.setColour(Palette.color(root.context, R.attr.mspCardEdge))
        dimming.foreground = edge
        dimming.visibility = View.GONE
        dimming.setOnClickListener { close() }
        dimming.setOnTouchListener { view, event -> drag.onStripTouch(view, event) }
        root.addView(dimming, match())

        // As wide as it will be shown before its page is laid out, so nothing in it moves at the first opening
        root.addOnLayoutChangeListener { _, left, _, right, _, oldLeft, _, oldRight, _ ->
            if (right - left != oldRight - oldLeft) root.post { fitWidth() }
        }
    }

    private fun match() = FrameLayout.LayoutParams(FrameLayout.LayoutParams.MATCH_PARENT, FrameLayout.LayoutParams.MATCH_PARENT)

    private fun fitWidth() {
        val width = motion.width.toInt()
        if (width <= 0 || layer.layoutParams.width == width) return
        layer.layoutParams = FrameLayout.LayoutParams(width, FrameLayout.LayoutParams.MATCH_PARENT, Gravity.START)
        if (isAside) place(progress)
    }

    /** The app's look changed (AppLook) */
    fun repaint() {
        layer.setBackgroundColor(Palette.color(activity, R.attr.mspMenuGround))
        if (isAside) root.background = Palette.color(activity, R.attr.mspMenuGround).toDrawable()
        (dimming.background as? GradientDrawable)?.setColor(Palette.color(activity, R.attr.mspDimming))
        edge.setColour(Palette.color(activity, R.attr.mspCardEdge))
        host?.takeIf { it.isReady() }?.navigator?.session?.webView?.let { activity.appLook?.tell(it) }
    }

    // The page

    private val host: NavigatorHost?
        get() = activity.supportFragmentManager.findFragmentById(R.id.side_menu_navigator_host) as? NavigatorHost

    private val showsError: Boolean
        get() = (host?.takeIf { it.isReady() }?.navigator?.currentDestination as? ShowsErrorScreen)?.showsErrorScreen == true

    /** A page's bar shows the menu's ☰ (NavButtonComponent): the first one loads the menu behind the player's back, after the tabs */
    fun signShown() {
        if (firstLoadAsked) return
        firstLoadAsked = true
        handler.postDelayed({ if (host == null) load() }, FIRST_LOAD_MS)
    }

    /** From the start, with a WebView of its own: also after a sign-in, another language, minutes later */
    private fun load() {
        val manager = activity.supportFragmentManager
        if (manager.isStateSaved || activity.isFinishing) return
        fitWidth()
        loadedAt = SystemClock.elapsedRealtime()
        manager.beginTransaction().replace(R.id.side_menu_navigator_host, NavigatorHost()).commitNow()
    }

    /** Short of memory: the menu goes first, the next opening loads it again */
    fun letGo() {
        val manager = activity.supportFragmentManager
        val host = host ?: return
        if (isAside || manager.isStateSaved) return
        manager.beginTransaction().remove(host).commitNow()
    }

    /** Signed in or out, another account, another language: the menu's lines differ. Never while it is looked at */
    fun contentsChanged() {
        if (isAside) {
            loadedAt = 0L
            return
        }
        if (host != null) load()
    }

    /** The language was chosen in the menu, which has loaded in it by now: back to the page, which loads in it too */
    fun languageChanged() {
        if (!isAside) return contentsChanged()
        (activity.delegate.currentNavigator?.currentDestination as? dev.hotwire.navigation.fragments.HotwireWebFragment)?.refresh(displayProgress = false)
        close()
    }

    /** Back in the app, or the menu just closed: old numbers and a failed page are renewed while nobody looks */
    fun refreshUnseen() {
        handler.postDelayed({
            if (isAside || host == null) return@postDelayed
            if (showsError || SystemClock.elapsedRealtime() - loadedAt > STALE_MS) load()
        }, 1_000)
    }

    // Opening and closing

    fun open() {
        if (isOpen) return
        if (host == null || showsError) load()
        move(open = true)
    }

    /** Also for whatever opens from outside while the menu is open - a push, a link, a quick action, a tab */
    fun close(then: (() -> Unit)? = null) {
        if (!isAside) {
            then?.invoke()
            return
        }
        if (then != null) afterClose = then
        if (!isOpen && animator != null) return
        move(open = false)
    }

    /**
     * A tapped line. A page of ours opens under the card on the tab in front, at once and without its own animation, and
     * the card slides back over it. What comes over the page - a sheet, the browser - waits for the closed card
     */
    fun open(proposal: VisitProposal) {
        val properties = Hotwire.config.pathConfiguration.properties(proposal.location)
        val underTheCard = SideMenuUrls.opensUnderTheCard(
            location = proposal.location,
            baseUrl = BuildConfig.BASE_URL,
            modal = properties["context"] == "modal",
            externally = properties["open_externally"] == true
        )
        if (!underTheCard) {
            close { activity.delegate.currentNavigator?.route(proposal.location, proposal.options) }
            return
        }
        activity.delegate.currentNavigator?.let { navigator ->
            ScreenMotion.standStill(navigator.configuration.name)
            navigator.route(proposal.location, proposal.options)
        }
        close()
    }

    /** The activity's start adds Hotwire's Back again, which would then be asked before the menu's */
    fun onStart() {
        handler.post { if (isOpen) listenToBack() }
    }

    fun onDestroy() {
        handler.removeCallbacksAndMessages(null)
        animator?.cancel()
    }

    private fun listenToBack() {
        back.remove()
        back.isEnabled = true
        activity.onBackPressedDispatcher.addCallback(back)
    }

    // Moving

    private fun move(open: Boolean, speed: Float = 0f, fromFinger: Boolean = false) {
        halt()
        isOpen = open
        if (open) afterClose = null
        setAside(true)
        // At once, not when the card has arrived: what lies under the finger answers already
        dimming.isClickable = open
        dimming.importantForAccessibility = if (open) View.IMPORTANT_FOR_ACCESSIBILITY_YES else View.IMPORTANT_FOR_ACCESSIBILITY_NO
        dimming.contentDescription = activity.getString(R.string.side_menu_close)
        card.importantForAccessibility =
            if (open) View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS else View.IMPORTANT_FOR_ACCESSIBILITY_AUTO
        layer.importantForAccessibility =
            if (open) View.IMPORTANT_FOR_ACCESSIBILITY_AUTO else View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS
        if (open) listenToBack() else back.isEnabled = false

        val target = if (open) 1f else 0f
        val slide = if (fromFinger) motion.slide(progress, target, speed, density) else SideMenuMotion.Slide(SideMenuMotion.TAP_MS, 0.72f)
        // "Remove animations": in place at once
        if (!ValueAnimator.areAnimatorsEnabled() || slide.durationMs == 0L || progress == target) {
            place(target)
            arrived()
            return
        }
        animator = ValueAnimator.ofFloat(progress, target).apply {
            duration = slide.durationMs
            interpolator = if (fromFinger) PathInterpolator(0.2f, slide.firstControlY, 0.24f, 1f) else PathInterpolator(0.12f, 0.72f, 0.12f, 1f)
            addUpdateListener { place(it.animatedValue as Float) }
            addListener(object : AnimatorListenerAdapter() {
                private var cancelled = false

                override fun onAnimationCancel(animation: Animator) {
                    cancelled = true
                }

                override fun onAnimationEnd(animation: Animator) {
                    if (cancelled) return
                    animator = null
                    arrived()
                }
            })
            start()
        }
    }

    /** Stops where it is on the way */
    private fun halt() {
        animator?.cancel()
        animator = null
    }

    private fun place(progress: Float) {
        this.progress = progress
        val motion = motion
        card.translationX = motion.cardOffset(progress)
        dimming.translationX = card.translationX
        // How dark it gets is the colour's own (palette.xml)
        dimming.alpha = progress
        layer.translationX = motion.menuOffset(progress)
        layer.alpha = progress
    }

    private fun arrived() {
        if (isOpen) {
            layer.sendAccessibilityEvent(AccessibilityEvent.TYPE_VIEW_FOCUSED)
            return
        }
        setAside(false)
        host?.takeIf { it.isReady() }?.navigator?.session?.webView?.scrollTo(0, 0)
        val work = afterClose
        afterClose = null
        work?.invoke()
        refreshUnseen()
    }

    private fun setAside(aside: Boolean) {
        if (isAside == aside) return
        isAside = aside
        if (aside) {
            fitWidth()
            activity.currentFocus?.let { focused ->
                (activity.getSystemService(Context.INPUT_METHOD_SERVICE) as? InputMethodManager)?.hideSoftInputFromWindow(focused.windowToken, 0)
                focused.clearFocus()
            }
            // The page stays loaded and visible to itself: what can have changed since (the chosen look's word) it reads again now
            host?.takeIf { it.isReady() }?.navigator?.session?.webView
                ?.evaluateJavascript("document.dispatchEvent(new Event('msp:menu-opened'))", null)
        }
        // No ground of its own while the card covers it
        root.background = if (aside) Palette.color(root.context, R.attr.mspMenuGround).toDrawable() else null
        layer.visibility = if (aside) View.VISIBLE else View.INVISIBLE
        dimming.visibility = if (aside) View.VISIBLE else View.GONE
        card.outlineProvider = if (aside) roundedCard else ViewOutlineProvider.BACKGROUND
        card.clipToOutline = aside
        card.elevation = if (aside) ELEVATION_DP * density else 0f
        // Over the card: the same height, and it comes later
        dimming.outlineProvider = null
        dimming.elevation = card.elevation
    }

    private val roundedCard = object : ViewOutlineProvider() {
        override fun getOutline(view: View, outline: Outline) =
            outline.setRoundRect(0, 0, view.width, view.height, CORNERS_DP * density)
    }

    /** The finger that closes: on the strip of the page or anywhere on the menu, always measured on the screen (the card moves) */
    inner class Drag {
        private val slop = ViewConfiguration.get(root.context).scaledTouchSlop
        private var downX = 0f
        private var downY = 0f
        private var startX = 0f
        private var startProgress: Float? = null
        private var velocity: VelocityTracker? = null

        val isRunning get() = startProgress != null

        /** True once this finger moves the card (the menu's page then hears no more of it) */
        fun follow(event: MotionEvent): Boolean {
            when (event.actionMasked) {
                MotionEvent.ACTION_DOWN -> {
                    downX = event.rawX
                    downY = event.rawY
                    startProgress = null
                    velocity?.recycle()
                    velocity = VelocityTracker.obtain()
                    track(event)
                }
                MotionEvent.ACTION_MOVE -> {
                    track(event)
                    if (!isRunning && isAside && SideMenuMotion.closes(event.rawX - downX, event.rawY - downY, slop.toFloat())) {
                        halt()
                        // From here, not from where the finger touched down: no jump by the way it took to be sure
                        startX = event.rawX
                        startProgress = progress
                    }
                    startProgress?.let { place(motion.progress(it, event.rawX - startX)) }
                }
                MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> {
                    val wasRunning = isRunning
                    startProgress = null
                    val speed = velocity?.let {
                        it.computeCurrentVelocity(1)
                        it.xVelocity
                    } ?: 0f
                    velocity?.recycle()
                    velocity = null
                    if (wasRunning) {
                        val thrown = if (event.actionMasked == MotionEvent.ACTION_UP) speed else 0f
                        val open = SideMenuMotion.opens(progress, thrown / density)
                        move(open, speed = if (open) maxOf(0f, thrown) else maxOf(0f, -thrown), fromFinger = true)
                    }
                    return wasRunning
                }
            }
            return isRunning
        }

        /** The views move under the finger: their own coordinates would halve its speed */
        private fun track(event: MotionEvent) {
            val onScreen = MotionEvent.obtain(event)
            onScreen.setLocation(event.rawX, event.rawY)
            velocity?.addMovement(onScreen)
            onScreen.recycle()
        }

        /** The strip: a drag moves the card, anything else stays a tap ("Close the menu") */
        @SuppressLint("ClickableViewAccessibility") // A tap goes on to the view's own click
        fun onStripTouch(view: View, event: MotionEvent): Boolean {
            val moves = follow(event)
            if (moves) view.isPressed = false
            return moves
        }
    }

    companion object {
        const val NAME = "side-menu"
        private const val CORNERS_DP = 28f
        private const val ELEVATION_DP = 12f
        private const val FIRST_LOAD_MS = 4_000L
        private const val STALE_MS = 10 * 60 * 1_000L

        val configuration = NavigatorConfiguration(
            name = NAME,
            startLocation = BuildConfig.BASE_URL + SideMenuUrls.PATH,
            navigatorHostId = R.id.side_menu_navigator_host
        )
    }
}

/**
 * The fine line along the card's left side and its two round corners. The other sides lie on the screen's rim, where a line
 * would only be seen as a stripe
 */
private class CardEdge(private val corners: Float, private val width: Float) : Drawable() {
    private val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
        style = Paint.Style.STROKE
        strokeWidth = width
    }

    fun setColour(colour: Int) {
        paint.color = colour
        invalidateSelf()
    }

    override fun draw(canvas: Canvas) {
        val half = width / 2
        val left = bounds.left.toFloat()
        canvas.save()
        canvas.clipRect(left, bounds.top.toFloat(), left + corners, bounds.bottom.toFloat())
        canvas.drawRoundRect(left + half, bounds.top + half, bounds.right - half, bounds.bottom - half, corners - half, corners - half, paint)
        canvas.restore()
    }

    override fun setAlpha(alpha: Int) = Unit

    override fun setColorFilter(filter: ColorFilter?) = Unit

    @Deprecated("Asked by old Android versions only")
    override fun getOpacity(): Int = PixelFormat.TRANSLUCENT
}

/** The place of the menu under the card: hands the finger that closes to the card, whatever the page would do with it */
class SideMenuLayer(context: Context) : FrameLayout(context) {
    var drag: SideMenu.Drag? = null

    override fun onInterceptTouchEvent(event: MotionEvent): Boolean = drag?.follow(event) == true

    @SuppressLint("ClickableViewAccessibility") // Not a control: it only follows a drag
    override fun onTouchEvent(event: MotionEvent): Boolean {
        drag?.follow(event)
        return true
    }

    /**
     * Before Android 11 an inset one view uses up never reaches the views after it - here the card with every page of the
     * app. What happens to the insets in the menu stays in the menu.
     */
    override fun dispatchApplyWindowInsets(insets: WindowInsets): WindowInsets {
        super.dispatchApplyWindowInsets(insets)
        return insets
    }
}

/** A visit from the menu's page opens on the tab in front; only the menu's own address stays (a language was chosen) */
class SideMenuRouteDecisionHandler : Router.RouteDecisionHandler {
    override val name = SideMenu.NAME

    override fun matches(proposal: VisitProposal, configuration: NavigatorConfiguration): Boolean =
        configuration.name == SideMenu.NAME && !SideMenuUrls.isMenu(proposal.location, BuildConfig.BASE_URL)

    override fun handle(proposal: VisitProposal, configuration: NavigatorConfiguration, activity: HotwireActivity): Router.Decision {
        (activity as? MainActivity)?.sideMenu?.open(proposal)
        return Router.Decision.CANCEL
    }
}

/** Bridge component "side-menu": only a name - the site then sends the menu's own ☰ (style `side-menu`) */
class SideMenuCapability(
    name: String,
    delegate: BridgeDelegate<HotwireDestination>
) : BridgeComponent<HotwireDestination>(name, delegate) {
    override fun onReceive(message: Message) {}
}
