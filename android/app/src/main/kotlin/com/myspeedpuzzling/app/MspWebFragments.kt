package com.myspeedpuzzling.app

import android.animation.ValueAnimator
import android.app.Dialog
import android.content.Context
import android.content.res.Configuration
import android.os.Build
import android.os.Bundle
import android.view.Gravity
import android.view.LayoutInflater
import android.view.MotionEvent
import android.view.View
import android.view.ViewConfiguration
import android.view.ViewGroup
import android.window.OnBackInvokedCallback
import android.window.OnBackInvokedDispatcher
import androidx.appcompat.widget.Toolbar
import androidx.core.view.ViewCompat
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.isVisible
import androidx.core.view.updatePadding
import androidx.navigation.NavOptions
import com.google.android.material.bottomsheet.BottomSheetBehavior
import com.google.android.material.bottomsheet.BottomSheetDialog
import com.google.android.material.sidesheet.SideSheetDialog
import dev.hotwire.core.turbo.config.PathConfigurationProperties
import dev.hotwire.core.turbo.config.context
import dev.hotwire.core.turbo.errors.HttpError
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.nav.PresentationContext
import dev.hotwire.core.turbo.visit.VisitAction
import dev.hotwire.core.turbo.webview.HotwireWebChromeClient
import dev.hotwire.core.turbo.webview.HotwireWebView
import dev.hotwire.navigation.destinations.HotwireDestination
import dev.hotwire.navigation.destinations.HotwireDestinationDeepLink
import dev.hotwire.navigation.fragments.HotwireWebBottomSheetFragment
import dev.hotwire.navigation.fragments.HotwireWebFragment

/** A web screen that may show the error screen now (TabPreload waits while the page in front does) */
interface ShowsErrorScreen {
    val showsErrorScreen: Boolean

    /**
     * Back online (ConnectionReturn): tries again as "Try again" would when the error screen shows a failure a
     * connection can fix and no try runs yet - true when it did
     */
    fun retryWhenOnline(online: Boolean): Boolean
}

/** What a web screen's error screen shows and whether a try of its own runs (ConnectionReturn) */
class ErrorScreenState {
    private var kind: ErrorKind? = null
    private var retrying = false
    private var onTry: (() -> Unit)? = null

    fun failed(error: VisitError) {
        kind = ErrorKind.of(error)
        retrying = false
    }

    fun rendered() {
        kind = null
        retrying = false
        onTry = null
    }

    fun retry(showsError: Boolean, online: Boolean, refresh: () -> Unit): Boolean {
        if (!ConnectionReturn.shouldRetry(showsError, kind, retrying, online)) return false
        tryAgain(refresh)
        return true
    }

    /** The error screen's own "Try again" counts as the running try too */
    private fun tryAgain(refresh: () -> Unit) {
        started()
        refresh()
    }

    /** A visit of this screen starts: also one Hotwire starts itself (pulled down, a sheet closed over the screen) */
    fun started() {
        retrying = true
        onTry?.invoke()
    }

    /** The screen's view is gone, and the error view with it */
    fun viewGone() {
        onTry = null
    }

    /** What the error screen needs to know of [page] */
    fun host(page: HotwireDestination, limit: FirstPageLimit.Clock, inSheet: Boolean = false, refresh: () -> Unit): ErrorScreenHost {
        val shown = { page.fragment.isResumed && (page.fragment.activity as? MainActivity)?.isFrontNavigator(page.navigator) == true }
        return ErrorScreenHost(
            isInFront = { shown() && page.navigator.currentDestination === page },
            isShown = shown,
            isTrying = { retrying },
            onTry = { onTry = it },
            isLimited = { limit.isRunning },
            tryIsLost = { retrying = false },
            inSheet = inSheet,
            retry = { tryAgain(refresh) }
        )
    }
}

/**
 * The app's web screens: Hotwire's own, with our error screen (ErrorScreen: localized text and "Try again") and a
 * visit-error beacon. Registered for the two URIs the path configuration serves (MspApplication).
 */
@HotwireDestinationDeepLink(uri = "hotwire://fragment/web")
class MspWebFragment : HotwireWebFragment(), ShowsErrorScreen, HasPageLook {
    override val pageLook = PageLook(activity = { activity as? MainActivity }, location = { location })

    override fun onCreateView(inflater: LayoutInflater, container: ViewGroup?, savedInstanceState: Bundle?): View? {
        (activity as? MainActivity)?.appLook?.screenComes(this, navigator)
        return super.onCreateView(inflater, container, savedInstanceState)
    }

    /** The page's own bar buttons, once it sent them (Hotwire keeps its components private) */
    var navButtons: NavButtonComponent? = null

    /** The page's name in the bar while its heading is out of sight (PageName.kt) */
    val pageName = PageName()

    override fun repaint(context: Context) {
        PageLoading.repaint(progressView)
        val toolbar = toolbarForNavigation() ?: return
        appBar?.let { bar ->
            TopBarLift.rest(bar)
            attachedWebView?.let { TopBarLift.sync(bar, it) }
        }
        if (hasBack) (activity as? MainActivity)?.appLook?.paintWayOut(toolbar)
        val buttons = navButtons
        if (buttons != null) buttons.repaint() else if (NavBarPrefill.isShown(toolbar)) prefillBar(toolbar)
        pageName.place(toolbar)
    }

    override var showsErrorScreen = false
        private set

    // The top bar shows no title text (Jan 2026-12-02 - the page's <h1> is the title): Hotwire would write the page
    // title into the toolbar after every visit, also behind a sheet. NavButtonComponent sets a title itself where a
    // page still asks for one (an older layout).
    override fun shouldObserveTitleChanges() = false

    // The file picker's camera asks for its permission first and `capture` opens the camera at once (PhotoCamera.kt)
    private val photoCamera = WebPhotoCamera(this)

    override fun createWebChromeClient(): HotwireWebChromeClient = MspWebChromeClient(navigator.session, photoCamera)

    // Material's shared axis instead of Hotwire's tweens (ScreenMotion): this screen enters as the screen it came from
    // announced, and leaves by Back along its own axis
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        ScreenMotion.arriving(
            fragment = this,
            // Read only for a screen created fresh: a restored one has no navigator yet here (ScreenMotion.arriving)
            navigatorName = { navigator.configuration.name },
            location = location,
            modal = pathProperties.context == PresentationContext.MODAL,
            restored = savedInstanceState != null,
        )
    }

    // Asked by Hotwire before every visit from this screen: its own exit for that visit, the next screen's entry
    override fun customNavigationOptions(
        newLocation: String,
        newPathProperties: PathConfigurationProperties,
        action: VisitAction
    ): NavOptions = ScreenMotion.leaving(this, navigator.configuration.name, location, pathProperties, newLocation, newPathProperties, action)

    // A restored screen that no longer belongs to the tab may still hold its WebView: Hotwire would then never visit
    // here - a blank tab (WebViewHandOver)
    override fun onStart() {
        WebViewHandOver.takeIfHeldByStoppedScreen(this, navigator.session.webView)
        super.onStart()
        stuck.resume()
    }

    // Back from the background or covered by a pushed screen: its time does not count (StuckScreen)
    override fun onStop() {
        stuck.pause()
        super.onStop()
    }

    // A screen in front without a rendered page for 30 s is reported once (StuckScreen, crash-reporting.md)
    private val stuck = StuckScreen.Ticker(
        name = { "${navigator.configuration.name} ${ReportScrubber.pathTemplate(location)}" },
        inFront = {
            isResumed && (activity as? MainActivity)?.isFrontNavigator(navigator) == true && navigator.currentDestination === this
        },
        report = { watch ->
            val session = navigator.session
            StuckScreen.Report(
                path = ReportScrubber.pathTemplate(location),
                tab = navigator.configuration.name,
                progress = watch.progress,
                secondsWaited = watch.waitedMs / 1000,
                webView = WebViewHandOver.holder(this, session.webView).name.lowercase(),
                sessionReady = session.isReady,
                lastProposal = ShellTrail.lastProposal(navigator.configuration.name),
                pageStage = ShellTrail.lastPageStage(navigator.configuration.name),
            )
        },
    )

    /** For EmptyPage: this screen with its page rendered and nothing of Hotwire's over it, else null */
    fun shownPage(by: String): EmptyPage.Page? {
        if (!isResumed || showsErrorScreen || !pageRendered || isCovered()) return null
        val webView = navigator.session.webView
        return EmptyPage.Page(
            screen = this,
            location = location,
            area = view?.findViewById(dev.hotwire.navigation.R.id.hotwire_webView_container) ?: return null,
            path = ReportScrubber.pathTemplate(location),
            tab = navigator.configuration.name,
            webView = webView,
            holder = WebViewHandOver.holder(this, webView).name.lowercase(),
            shownBy = by,
            loadAgain = { refresh(displayProgress = true) }
        )
    }

    private var pageRendered = false

    private fun isCovered() =
        shows(dev.hotwire.navigation.R.id.hotwire_screenshot) || shows(dev.hotwire.navigation.R.id.hotwire_progress_container)

    // A page taller than the screen that does not move under the finger is reported once (DeadScroll, crash-reporting.md
    // "Page does not scroll"); MainActivity hands it the window's touches while this screen is in front
    val deadScroll = DeadScroll.Tracker(
        webView = { attachedWebView },
        covered = { isCovered() },
        report = { facts ->
            DeadScroll.Report(
                path = ReportScrubber.pathTemplate(location),
                tab = navigator.configuration.name,
                facts = facts,
                screenshotShown = shows(dev.hotwire.navigation.R.id.hotwire_screenshot),
                progressShown = shows(dev.hotwire.navigation.R.id.hotwire_progress_container),
                webView = WebViewHandOver.holder(this, navigator.session.webView).name.lowercase(),
                pageStage = ShellTrail.lastPageStage(navigator.configuration.name),
                appInFront = RenderProcessWatch.appInFront(),
            )
        },
    )

    // Hotwire's screenshot / loading view over this screen's WebView (hotwire_view.xml)
    private fun shows(id: Int): Boolean = view?.findViewById<View>(id)?.isVisible == true

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        ScreenMotion.asOneGroup(view)
        stuck.armed()
        // The top bar at rest: white, no line - it lifts to a light grey once the page scrolls (TopBarLift, F14)
        appBar?.let { TopBarLift.rest(it) }
        // The menu's page has no top bar (SideMenu)
        if (navigator.configuration.name == SideMenu.NAME) appBar?.isVisible = false
        // Once: while a sheet or the drawer is open over it, a tab's first screen does not count as one
        hasBack = !navigator.isAtStartDestination()
        if (hasBack) (activity as? MainActivity)?.appLook?.paintWayOut(toolbarForNavigation())
        nameBack()
        // The tab's last known actions until this page sends its own (R2-2)
        toolbarForNavigation()?.let { toolbar ->
            prefillBar(toolbar)
            pageName.place(toolbar)
        }
    }

    private fun prefillBar(toolbar: Toolbar) = NavBarPrefill.show(
        toolbar,
        navigator.configuration.name,
        navigator.isAtStartDestination(),
        onMenuTap = { (activity as? MainActivity)?.sideMenu?.open() }
    ) { tab ->
        (activity as? MainActivity)?.selectTabNamed(tab)
    }

    private var hasBack = false

    /** Hotwire's ← (or ✕ of a modal screen) has no name for TalkBack. A tab's first screen names its own icon */
    private fun nameBack() {
        if (!hasBack || navigator.isAtStartDestination()) return
        toolbarForNavigation()?.navigationContentDescription = getString(if (isModal) R.string.nav_close else R.string.nav_back)
    }

    override fun onConfigurationChanged(newConfig: Configuration) {
        super.onConfigurationChanged(newConfig)
        // The language may have changed (AppLanguage)
        if (view != null) nameBack()
    }

    override fun onWebViewAttached(webView: HotwireWebView) {
        super.onWebViewAttached(webView)
        pageLook.webView = webView
        KeyboardFocus.attach(webView)
        (activity as? MainActivity)?.appLook?.tell(webView)
        liftBar = appBar?.also { TopBarLift.attach(it, webView) }
        attachedWebView = webView
        PageLoading.settle(webView)
    }

    override fun onWebViewDetached(webView: HotwireWebView) {
        super.onWebViewDetached(webView)
        pageLook.webView = null
        // The bar it attached - the view may be on its way out already
        liftBar?.let { TopBarLift.detach(it, webView) }
        liftBar = null
        attachedWebView = null
        PageLoading.dismiss(progressView)
    }

    // The top bar and the stack's shared WebView while this screen has it (TopBarLift)
    private val appBar: View?
        get() = view?.findViewById(dev.hotwire.navigation.R.id.app_bar)
    private var attachedWebView: HotwireWebView? = null
    private var liftBar: View? = null

    // The loading state (PageLoading): blank white, the A-sweep logo after a moment, the page fading in
    private var progressView: View? = null

    override fun createProgressView(location: String): View =
        PageLoading.progressView(layoutInflater).also { progressView = it }

    // The page that failed: Hotwire builds the error view inside super.onVisitErrorReceived, from the error alone
    private var failedLocation: String? = null

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error, failedLocation, errorState.host(this, firstPageLimit) { refresh(displayProgress = true) })

    private val errorState = ErrorScreenState()

    // A first page the server never answers ends in the error screen (FirstPageLimit)
    private val firstPageLimit = FirstPageLimit.Clock(session = { navigator.session }, open = { isResumed })

    override fun onDestroyView() {
        firstPageLimit.stop()
        errorState.viewGone()
        pageLook.painted = null
        pageLook.gone()
        super.onDestroyView()
    }

    override fun retryWhenOnline(online: Boolean): Boolean =
        errorState.retry(showsErrorScreen, online) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        firstPageLimit.stop()
        failedLocation = location
        showsErrorScreen = true
        errorState.failed(error)
        VisitErrorBeacon.send(location, error)
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? HttpError)?.statusCode)
        stuck.settle("error screen")
        HeldBack.releaseFor(this)
        super.onVisitErrorReceived(location, error)
        (activity as? MainActivity)?.visitSettled(this)
        FirstPaint.pageShown()
        // The error screen answers no action
        toolbarForNavigation()?.let { NavBarPrefill.drop(it) }
    }

    override fun onVisitRendered(location: String) {
        // Hotwire takes the progress view away right after this callback; it is still up only when the page arrives
        // on the blank loading screen (Back shows a screenshot instead and never adds it): it fades away over the page
        // by itself, after the logo's minimum time when the logo is clearly there (PageLoading.reveal)
        firstPageLimit.stop()
        progressView?.takeIf { it.parent != null }?.let { PageLoading.reveal(it) }
        super.onVisitRendered(location)
        pageName.rendered(attachedWebView?.url ?: location, toolbarForNavigation())
        pageLook.rendered()
        showsErrorScreen = false
        errorState.rendered()
        ShellTrail.visitRendered(navigator.configuration.name, location)
        stuck.settle("rendered")
        pageRendered = true
        deadScroll.newPage()
        FirstPaint.pageShown()
        // The first page in front starts the tab preload (TabPreload)
        (activity as? MainActivity)?.pageRendered(navigator)
    }

    override fun onVisitCompleted(location: String, completedOffline: Boolean) {
        super.onVisitCompleted(location, completedOffline)
        ShellTrail.visitCompleted(navigator.configuration.name, location)
        stuck.settle("completed")
        liftBar?.let { bar -> attachedWebView?.let { TopBarLift.sync(bar, it) } }
        FirstPaint.pageShown()
        // A tab starting over in front waits for this visit (MainActivity.startOverInFront)
        (activity as? MainActivity)?.visitSettled(this)
        (activity as? MainActivity)?.takeIf { it.isFrontPageTracked() }?.let { FrontPage.update(it) }
        toolbarForNavigation()?.let { NavBarPrefill.dropIfNotConnected(it) }
    }

    // A new page (or none, on an error) has nothing open over it yet: system Back is not held for the old one. Whether
    // it starts in front decides if its reports count (AuthStateTracker.counts)
    override fun onVisitStarted(location: String) {
        HeldBack.releaseFor(this)
        (activity as? MainActivity)?.visitStarted(navigator)
        (activity as? MainActivity)?.pageVisitStarted(navigator, this)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = false)
        stuck.watch.progressed(StuckScreen.Progress.VISIT_STARTED)
        pageRendered = false
        super.onVisitStarted(location)
        pageLook.loadStarted()
        errorState.started()
        firstPageLimit.start()
    }

    override fun onColdBootPageStarted(location: String) {
        HeldBack.releaseFor(this)
        (activity as? MainActivity)?.visitStarted(navigator)
        (activity as? MainActivity)?.pageVisitStarted(navigator, this)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = true)
        stuck.watch.progressed(StuckScreen.Progress.COLD_BOOT_STARTED)
        super.onColdBootPageStarted(location)
    }

    override fun onVisitRequestFinished(location: String) {
        super.onVisitRequestFinished(location)
        stuck.watch.progressed(StuckScreen.Progress.REQUEST_FINISHED)
    }

    // An error with the page's snapshot still on screen: there is a page
    override fun onVisitErrorReceivedWithCachedSnapshotAvailable(location: String, error: VisitError) {
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? HttpError)?.statusCode)
        stuck.settle("error, snapshot shown")
        super.onVisitErrorReceivedWithCachedSnapshotAvailable(location, error)
    }

    // The page's HTML is in: Turbo reports the render only after the next repaints (requestAnimationFrame), which the
    // held splash may keep from coming - let the app draw from here on
    override fun onColdBootPageCompleted(location: String) {
        super.onColdBootPageCompleted(location)
        stuck.watch.progressed(StuckScreen.Progress.PAGE_LOADED)
        FirstPaint.pageShown()
        // A tab starting over in front waits for this load (MainActivity.startOverInFront)
        (activity as? MainActivity)?.visitSettled(this)
    }

    // Back to a page (its visit may come from the snapshot): it is the one in front for push suppression (FrontPage)
    override fun onResume() {
        super.onResume()
        // Also after a Back gesture that was let go: the page below had come in its own look
        (activity as? MainActivity)?.takeIf { it.isFrontNavigator(navigator) }?.appLook?.follow()
        (activity as? MainActivity)?.takeIf { it.isFrontPageTracked() }?.let { FrontPage.update(it) }
    }

    // Replaced or popped mid-load: its visit's end never comes - no tab start-over waits for it (MainActivity.visitsRunning)
    override fun onDestroy() {
        (activity as? MainActivity)?.visitSettled(this)
        stuck.settle("screen gone")
        super.onDestroy()
    }
}

@HotwireDestinationDeepLink(uri = "hotwire://fragment/web/modal/sheet")
open class MspWebBottomSheetFragment : HotwireWebBottomSheetFragment(), ShowsErrorScreen, HasPageLook {
    final override val pageLook = PageLook(activity = { activity as? MainActivity }, location = { location })

    // The dialog of a sheet is made before its view
    override fun onCreateDialog(savedInstanceState: Bundle?): android.app.Dialog {
        (activity as? MainActivity)?.appLook?.screenComes(this, navigator)
        return super.onCreateDialog(savedInstanceState)
    }

    /** A sheet open while the choice changes keeps its frame until it is closed: only its page turns */
    override fun repaint(context: Context) = Unit

    final override var showsErrorScreen = false
        private set

    // The file picker's camera asks for its permission first and `capture` opens the camera at once (PhotoCamera.kt)
    private val photoCamera = WebPhotoCamera(this)

    override fun createWebChromeClient(): HotwireWebChromeClient = MspWebChromeClient(navigator.session, photoCamera)

    // A dialog has no fragment transition of its own (Material animates its window): only the next screen's entry
    override fun customNavigationOptions(
        newLocation: String,
        newPathProperties: PathConfigurationProperties,
        action: VisitAction
    ): NavOptions = ScreenMotion.leavingDialog(navigator.configuration.name, location, pathProperties, newLocation, newPathProperties, action)

    // Hotwire's layout with our WebView container: the focused field stays above the keyboard (SheetKeyboard)
    override fun onCreateView(inflater: LayoutInflater, container: ViewGroup?, savedInstanceState: Bundle?): View? =
        inflater.inflate(R.layout.msp_fragment_web_bottom_sheet, container, false)

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        ShellTrail.sheet(opened = true, tab = navigator.configuration.name, location = location)
        // Hotwire's ✕ has no name for TalkBack
        toolbarForNavigation()?.navigationContentDescription = getString(R.string.nav_close)
        (activity as? MainActivity)?.appLook?.paintWayOut(toolbarForNavigation())
        // Too little room with the keyboard up (a phone in landscape): the top bar steps aside until it goes down
        val appBar = view.findViewById<View>(dev.hotwire.navigation.R.id.app_bar) ?: return
        val handle = view.findViewById<View>(R.id.msp_sheet_handle)
        val density = resources.displayMetrics.density
        view.findViewById<View>(dev.hotwire.navigation.R.id.hotwire_view)?.addOnLayoutChangeListener { content, _, top, _, bottom, _, _, _, _ ->
            val visible = SheetKeyboard.topBarVisible(
                barVisible = appBar.isVisible,
                keyboardVisible = SheetScrollView.keyboardVisible(content),
                contentHeightDp = (bottom - top) / density
            )
            // The drag handle steps aside with it
            if (visible != appBar.isVisible) content.post {
                appBar.isVisible = visible
                handle?.isVisible = visible
            }
        }
    }

    override fun onDestroyView() {
        windowIsOver = false
        firstPageLimit.stop()
        errorState.viewGone()
        ShellTrail.sheet(opened = false, tab = navigator.configuration.name, location = location)
        pageLook.gone()
        super.onDestroyView()
    }

    // A sheet opens fully instead of its half-height peek (the sign-in form's fields were cut off)
    override fun onStart() {
        super.onStart()
        val sheet = dialog as? BottomSheetDialog ?: return
        sheet.behavior.skipCollapsed = true
        sheet.behavior.state = BottomSheetBehavior.STATE_EXPANDED
        sheet.behavior.isDraggable = !windowIsOver
    }

    private var windowIsOver = false

    /**
     * The page opened a window over itself, or closed it (OverlayComponent). A sheet's page is as tall as its content and
     * the sheet scrolls it, so a window over it was as tall too: its text could not scroll, and every move pulled the
     * sheet. While one is open, the page is as tall as what shows of it and the sheet keeps still
     */
    fun windowOver(open: Boolean) {
        if (windowIsOver == open) return
        windowIsOver = open
        view?.findViewById<SheetScrollView>(dev.hotwire.navigation.R.id.hotwire_webView_container)?.windowIsOver = open
        (dialog as? BottomSheetDialog)?.behavior?.isDraggable = !open
    }

    /** A new page, or none: nothing of the old one is open any more */
    private fun nothingIsOver() {
        HeldBack.releaseFor(this)
        windowOver(false)
    }

    override fun onWebViewAttached(webView: HotwireWebView) {
        super.onWebViewAttached(webView)
        pageLook.webView = webView
        (activity as? MainActivity)?.appLook?.tell(webView)
        KeyboardFocus.attach(webView)
        PageLoading.settle(webView)
    }

    override fun onWebViewDetached(webView: HotwireWebView) {
        super.onWebViewDetached(webView)
        pageLook.webView = null
        PageLoading.dismiss(progressView)
    }

    // The loading state, as on full screens (PageLoading)
    private var progressView: View? = null

    override fun createProgressView(location: String): View =
        PageLoading.progressView(layoutInflater, sheet = true).also { progressView = it }

    // A sign-in / sign-out in a sheet starts in front: its report counts even after a quick switch of tab
    override fun onVisitStarted(location: String) {
        nothingIsOver()
        (activity as? MainActivity)?.visitStarted(navigator)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = false)
        super.onVisitStarted(location)
        pageLook.loadStarted()
        errorState.started()
        firstPageLimit.start()
    }

    override fun onColdBootPageStarted(location: String) {
        nothingIsOver()
        (activity as? MainActivity)?.visitStarted(navigator)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = true)
        super.onColdBootPageStarted(location)
    }

    override fun onVisitRendered(location: String) {
        firstPageLimit.stop()
        progressView?.takeIf { it.parent != null }?.let { PageLoading.reveal(it) }
        super.onVisitRendered(location)
        pageLook.rendered()
        showsErrorScreen = false
        errorState.rendered()
        ShellTrail.visitRendered(navigator.configuration.name, location)
    }

    private var failedLocation: String? = null

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error, failedLocation, errorState.host(this, firstPageLimit, inSheet = true) { refresh(displayProgress = true) })

    private val errorState = ErrorScreenState()

    // A first page the server never answers ends in the error screen (FirstPageLimit)
    private val firstPageLimit = FirstPageLimit.Clock(session = { navigator.session }, open = { isResumed })

    override fun retryWhenOnline(online: Boolean): Boolean =
        errorState.retry(showsErrorScreen, online) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        nothingIsOver()
        firstPageLimit.stop()
        failedLocation = location
        showsErrorScreen = true
        errorState.failed(error)
        VisitErrorBeacon.send(location, error)
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? HttpError)?.statusCode)
        super.onVisitErrorReceived(location, error)
    }
}

/**
 * The navigation drawer of Jan's decision (2026-12-11, native-chrome.md "Navigation drawer"): the menu page as a Material
 * modal side sheet from the start edge (left; right in a right-to-left language) over a scrim - Back (with the
 * predictive animation), a tap on the scrim or a drag towards the edge closes it, no close button and no top bar. The
 * same web destination as the bottom sheet (a tapped link is an ordinary visit: Hotwire closes the drawer and pushes the
 * page on the tab), only its dialog is a SideSheetDialog. Path configuration: `uri` hotwire://fragment/web/modal/drawer
 * with the bottom sheet as `fallback_uri`, so an older build keeps its sheet. Shells with it advertise `nav-drawer`.
 */
@HotwireDestinationDeepLink(uri = "hotwire://fragment/web/modal/drawer")
class MspWebSideSheetFragment : MspWebBottomSheetFragment() {
    override fun onCreateView(inflater: LayoutInflater, container: ViewGroup?, savedInstanceState: Bundle?): View? =
        inflater.inflate(R.layout.msp_fragment_web_side_sheet, container, false)

    // BottomSheetDialogFragment only animates its dismissal for a BottomSheetDialog; any other dialog is dismissed as
    // a plain one - the window's exit animation (Animation.Material3.SideSheetDialog.Left) slides it out
    override fun onCreateDialog(savedInstanceState: Bundle?): Dialog =
        MspSideSheetDialog(requireContext(), theme).apply {
            // The behavior builds the sheet; its edge can be set before the first layout only
            behavior
            setSheetEdge(Gravity.START)
        }

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        // The drawer runs from the top of the screen to the bottom, under the status and navigation bars (Material's
        // modal drawer): its page keeps clear of them
        ViewCompat.setOnApplyWindowInsetsListener(view) { content, insets ->
            val bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() or WindowInsetsCompat.Type.displayCutout())
            content.updatePadding(top = bars.top, bottom = bars.bottom)
            insets
        }
        // TalkBack names the drawer by the page's title (no top bar shows it)
        fragmentViewModel.title.observe(viewLifecycleOwner) { title ->
            ViewCompat.setAccessibilityPaneTitle(view, title)
            dialog?.setTitle(title)
        }
    }

    override fun onStart() {
        super.onStart()
        dialog?.window?.let { window ->
            // The side sheet's own frame fits the system bars (a scrim strip above the sheet): it goes under them instead
            listOf(com.google.android.material.R.id.container, com.google.android.material.R.id.coordinator).forEach { id ->
                window.findViewById<View>(id)?.fitsSystemWindows = false
            }
            WindowCompat.getInsetsController(window, window.decorView).isAppearanceLightStatusBars = Palette.isLight(requireActivity())
            ViewCompat.requestApplyInsets(window.decorView)
        }
        // The sheet holding this view: as wide as the drawer's rule allows on this screen
        val sheet = view?.parent as? View ?: return
        val metrics = resources.displayMetrics
        val widthDp = NavDrawerWidth.of(metrics.widthPixels / metrics.density)
        val width = (widthDp * metrics.density).toInt()
        if (sheet.layoutParams.width != width) {
            sheet.layoutParams = sheet.layoutParams.apply { this.width = width }
        }
    }
}

/**
 * The drawer's dialog, honouring "Remove animations". Opening and a scrim tap or a link (a plain cancel / dismiss) use
 * the window's animations, which the system scales; but Material 1.12 closes the sheet on Back by sliding it with
 * ViewDragHelper's scroller (`SideSheetBehavior.setState(STATE_HIDDEN)` - on API 33, and on 34+ for a Back without a
 * gesture: the 3-button bar), which no animation scale reaches. With animators off, Back cancels the dialog at once.
 */
class MspSideSheetDialog(context: Context, theme: Int) : SideSheetDialog(context, theme) {
    private var closeAtOnce: OnBackInvokedCallback? = null

    // The gesture's direction lock (DrawerDrag): where the finger went down and what the gesture turned out to be
    private val touchSlop = ViewConfiguration.get(context).scaledTouchSlop
    private var downX = 0f
    private var downY = 0f
    private var gesture: DrawerDrag.Intent? = null

    /**
     * Scrolling the menu must never close it (Jan 2026-12-12: a scroll that drifted towards the edge folded the drawer).
     * Material's SideSheetBehavior captures the sheet as soon as the finger has moved a touch slop towards the edge,
     * however far it moved down (ViewDragHelper checks only dx for a sheet with no vertical range), and the WebView never
     * asks its parents to keep out. The window's touches come here before the sheet's behavior sees them: once the
     * finger has moved a slop - never later than the behavior could capture - a gesture that is not clearly sideways
     * turns the sheet's dragging off until the finger lifts, so the page scrolls; a clearly sideways one closes it.
     */
    override fun dispatchTouchEvent(ev: MotionEvent): Boolean {
        when (ev.actionMasked) {
            MotionEvent.ACTION_DOWN -> {
                downX = ev.rawX
                downY = ev.rawY
                gesture = null
                behavior.isDraggable = true
            }
            MotionEvent.ACTION_MOVE -> if (gesture == null) {
                gesture = DrawerDrag.intent(ev.rawX - downX, ev.rawY - downY, touchSlop.toFloat())
                if (gesture == DrawerDrag.Intent.SCROLL) behavior.isDraggable = false
            }
            // Before the behavior sees the lift: draggable again, so it clears its "ignore this gesture" flag
            MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> {
                gesture = null
                behavior.isDraggable = true
            }
        }
        return super.dispatchTouchEvent(ev)
    }

    override fun onAttachedToWindow() {
        super.onAttachedToWindow()
        if (DrawerBack.closesAtOnce(ValueAnimator.areAnimatorsEnabled(), Build.VERSION.SDK_INT) &&
            Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU
        ) {
            val callback = OnBackInvokedCallback { cancel() }
            // Above the sheet's own callback (MaterialBackOrchestrator, PRIORITY_DEFAULT)
            window?.onBackInvokedDispatcher?.registerOnBackInvokedCallback(OnBackInvokedDispatcher.PRIORITY_OVERLAY, callback)
            closeAtOnce = callback
        }
    }

    override fun onDetachedFromWindow() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            closeAtOnce?.let { window?.onBackInvokedDispatcher?.unregisterOnBackInvokedCallback(it) }
        }
        closeAtOnce = null
        super.onDetachedFromWindow()
    }
}

/** What a touch on the drawer is: a scroll of its page or a swipe that closes it (see [MspSideSheetDialog]) */
object DrawerDrag {
    enum class Intent { SCROLL, CLOSE }

    /** A swipe closes only when it runs at most ~30° off the horizontal (|dx| > 1.75 × |dy|): scrolling has priority */
    private const val SIDEWAYS_RATIO = 1.75f

    /**
     * Null while the finger has moved less than a touch slop - too little to tell, and the first few pixels are often
     * sideways jitter of a scroll. The behavior captures only once dx alone passes a slop, and the move that gets the
     * distance past a slop comes no later, so the answer is always there first. Then CLOSE for a clearly sideways move,
     * in either direction (the drawer is on the right in a right-to-left language), and SCROLL for anything else - a
     * scroll that drifts sideways stays a scroll.
     */
    fun intent(dx: Float, dy: Float, touchSlop: Float): Intent? {
        if (dx * dx + dy * dy < touchSlop * touchSlop) return null
        return if (kotlin.math.abs(dx) > SIDEWAYS_RATIO * kotlin.math.abs(dy)) Intent.CLOSE else Intent.SCROLL
    }
}

/** Whether Back closes the drawer without the sheet's slide (see [MspSideSheetDialog]) */
object DrawerBack {
    /**
     * With animators off ("Remove animations", animator duration scale 0) on API 33+, where the sheet's own Back would
     * slide it out with a scroller. Below 33 Back is a plain cancel already (the window's scaled animation).
     */
    fun closesAtOnce(animatorsEnabled: Boolean, sdkInt: Int): Boolean = !animatorsEnabled && sdkInt >= 33
}

/** The drawer's width (Material's modal navigation drawer): the screen minus a 56 dp strip of the page, at most 360 dp */
object NavDrawerWidth {
    private const val STRIP_DP = 56f
    private const val MAX_DP = 360f

    fun of(screenWidthDp: Float): Float = minOf(screenWidthDp - STRIP_DP, MAX_DP).coerceAtLeast(0f)
}
