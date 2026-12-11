package com.myspeedpuzzling.app

import android.os.Bundle
import android.view.LayoutInflater
import android.view.View
import android.view.ViewGroup
import androidx.core.view.isVisible
import com.google.android.material.bottomsheet.BottomSheetBehavior
import com.google.android.material.bottomsheet.BottomSheetDialog
import dev.hotwire.core.turbo.errors.HttpError
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.webview.HotwireWebView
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
private class ErrorScreenState {
    private var kind: ErrorKind? = null
    private var retrying = false

    fun failed(error: VisitError) {
        kind = ErrorKind.of(error)
        retrying = false
    }

    fun rendered() {
        kind = null
        retrying = false
    }

    fun retry(showsError: Boolean, online: Boolean, refresh: () -> Unit): Boolean {
        if (!ConnectionReturn.shouldRetry(showsError, kind, retrying, online)) return false
        tryAgain(refresh)
        return true
    }

    /** The error screen's own "Try again" counts as the running try too */
    fun tryAgain(refresh: () -> Unit) {
        retrying = true
        refresh()
    }
}

/**
 * The app's web screens: Hotwire's own, with our error screen (ErrorScreen: localized text and "Try again") and a
 * visit-error beacon. Registered for the two URIs the path configuration serves (MspApplication).
 */
@HotwireDestinationDeepLink(uri = "hotwire://fragment/web")
class MspWebFragment : HotwireWebFragment(), ShowsErrorScreen {
    override var showsErrorScreen = false
        private set

    // The top bar shows no title text (Jan 2026-12-02 - the page's <h1> is the title): Hotwire would write the page
    // title into the toolbar after every visit, also behind a sheet. NavButtonComponent sets a title itself where a
    // page still asks for one (an older layout).
    override fun shouldObserveTitleChanges() = false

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

    // A screen in front without a rendered page for 15 s is reported once (StuckScreen, crash-reporting.md)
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

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        stuck.armed()
        // The top bar at rest: white, no line - it lifts to a light grey once the page scrolls (TopBarLift, F14)
        appBar?.let { TopBarLift.rest(it) }
        // The tab's last known actions until this page sends its own (R2-2)
        toolbarForNavigation()?.let { toolbar ->
            NavBarPrefill.show(toolbar, navigator.configuration.name, navigator.isAtStartDestination()) { tab ->
                (activity as? MainActivity)?.selectTabNamed(tab)
            }
        }
    }

    override fun onWebViewAttached(webView: HotwireWebView) {
        super.onWebViewAttached(webView)
        KeyboardFocus.attach(webView)
        liftBar = appBar?.also { TopBarLift.attach(it, webView) }
        attachedWebView = webView
        PageLoading.settle(webView)
    }

    override fun onWebViewDetached(webView: HotwireWebView) {
        super.onWebViewDetached(webView)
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
        ErrorScreen.create(layoutInflater, error, failedLocation) { errorState.tryAgain { refresh(displayProgress = true) } }

    private val errorState = ErrorScreenState()

    override fun retryWhenOnline(online: Boolean): Boolean =
        errorState.retry(showsErrorScreen, online) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        failedLocation = location
        showsErrorScreen = true
        errorState.failed(error)
        VisitErrorBeacon.send(location, error)
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? HttpError)?.statusCode)
        stuck.settle("error screen")
        OverlayComponent.releaseFor(this)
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
        progressView?.takeIf { it.parent != null }?.let { PageLoading.reveal(it) }
        super.onVisitRendered(location)
        showsErrorScreen = false
        errorState.rendered()
        ShellTrail.visitRendered(navigator.configuration.name, location)
        stuck.settle("rendered")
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
        OverlayComponent.releaseFor(this)
        (activity as? MainActivity)?.visitStarted(navigator)
        (activity as? MainActivity)?.pageVisitStarted(navigator, this)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = false)
        stuck.watch.progressed(StuckScreen.Progress.VISIT_STARTED)
        super.onVisitStarted(location)
    }

    override fun onColdBootPageStarted(location: String) {
        OverlayComponent.releaseFor(this)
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
class MspWebBottomSheetFragment : HotwireWebBottomSheetFragment(), ShowsErrorScreen {
    override var showsErrorScreen = false
        private set

    // Hotwire's layout with our WebView container: the focused field stays above the keyboard (SheetKeyboard)
    override fun onCreateView(inflater: LayoutInflater, container: ViewGroup?, savedInstanceState: Bundle?): View? =
        inflater.inflate(R.layout.msp_fragment_web_bottom_sheet, container, false)

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        ShellTrail.sheet(opened = true, tab = navigator.configuration.name, location = location)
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
        ShellTrail.sheet(opened = false, tab = navigator.configuration.name, location = location)
        super.onDestroyView()
    }

    // A sheet opens fully instead of its half-height peek (the sign-in form's fields were cut off)
    override fun onStart() {
        super.onStart()
        val sheet = dialog as? BottomSheetDialog ?: return
        sheet.behavior.skipCollapsed = true
        sheet.behavior.state = BottomSheetBehavior.STATE_EXPANDED
    }

    override fun onWebViewAttached(webView: HotwireWebView) {
        super.onWebViewAttached(webView)
        KeyboardFocus.attach(webView)
        PageLoading.settle(webView)
    }

    override fun onWebViewDetached(webView: HotwireWebView) {
        super.onWebViewDetached(webView)
        PageLoading.dismiss(progressView)
    }

    // The loading state, as on full screens (PageLoading)
    private var progressView: View? = null

    override fun createProgressView(location: String): View =
        PageLoading.progressView(layoutInflater, sheet = true).also { progressView = it }

    // A sign-in / sign-out in a sheet starts in front: its report counts even after a quick switch of tab
    override fun onVisitStarted(location: String) {
        (activity as? MainActivity)?.visitStarted(navigator)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = false)
        super.onVisitStarted(location)
    }

    override fun onColdBootPageStarted(location: String) {
        (activity as? MainActivity)?.visitStarted(navigator)
        ShellTrail.visitStarted(navigator.configuration.name, location, coldBoot = true)
        super.onColdBootPageStarted(location)
    }

    override fun onVisitRendered(location: String) {
        progressView?.takeIf { it.parent != null }?.let { PageLoading.reveal(it) }
        super.onVisitRendered(location)
        showsErrorScreen = false
        errorState.rendered()
        ShellTrail.visitRendered(navigator.configuration.name, location)
    }

    private var failedLocation: String? = null

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error, failedLocation) { errorState.tryAgain { refresh(displayProgress = true) } }

    private val errorState = ErrorScreenState()

    override fun retryWhenOnline(online: Boolean): Boolean =
        errorState.retry(showsErrorScreen, online) { refresh(displayProgress = true) }

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        failedLocation = location
        showsErrorScreen = true
        errorState.failed(error)
        VisitErrorBeacon.send(location, error)
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? HttpError)?.statusCode)
        super.onVisitErrorReceived(location, error)
    }
}
