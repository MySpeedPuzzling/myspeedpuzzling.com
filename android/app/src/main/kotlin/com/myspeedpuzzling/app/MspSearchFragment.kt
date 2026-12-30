package com.myspeedpuzzling.app

import android.content.Context
import android.content.res.Configuration
import android.os.Bundle
import android.text.Editable
import android.text.InputFilter
import android.text.InputType
import android.text.TextWatcher
import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.view.inputmethod.EditorInfo
import android.view.inputmethod.InputMethodManager
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.ImageButton
import android.widget.ImageView
import android.widget.LinearLayout
import androidx.appcompat.widget.Toolbar
import androidx.core.content.ContextCompat
import androidx.navigation.NavOptions
import dev.hotwire.core.turbo.config.PathConfigurationProperties
import dev.hotwire.core.turbo.errors.VisitError
import dev.hotwire.core.turbo.visit.VisitAction
import dev.hotwire.core.turbo.webview.HotwireWebView
import dev.hotwire.navigation.destinations.HotwireDestinationDeepLink
import dev.hotwire.navigation.fragments.HotwireWebFragment

/**
 * The native search screen (docs/features/site-search.md): the path configuration opens the search page
 * (`/native/{locale}/search`, `uri: hotwire://fragment/search`, context modal = full screen; an older shell falls back to
 * the web fragment by `fallback_uri`) here. ← plus a native field in the top bar - focused natively, so the keyboard is up
 * at once (a script focus in a web view needs a touch first) - and the scan button next to it. The web page below shows
 * the empty state and the results; the bridge component `search` (SearchComponent) connects the two. A tapped result is
 * an ordinary visit: Hotwire closes this screen and shows the page on the tab it was opened from. System Back closes it.
 * The layout is Material 3's search view (← , the bare input, trailing clear and scan icons, a divider), not our own.
 */
@HotwireDestinationDeepLink(uri = "hotwire://fragment/search")
class MspSearchFragment : HotwireWebFragment(), HasPageLook {
    override val pageLook = PageLook(activity = { activity as? MainActivity }, location = { location })

    override fun onCreateView(inflater: android.view.LayoutInflater, container: android.view.ViewGroup?, savedInstanceState: Bundle?): View? {
        (activity as? MainActivity)?.appLook?.screenComes(this, navigator)
        return super.onCreateView(inflater, container, savedInstanceState)
    }

    /** Never open while the choice changes: made anew each time */
    override fun repaint(context: Context) = Unit

    private var field: EditText? = null
    private var scanLock: ImageView? = null
    private var scanButton: ImageButton? = null
    private var clearButton: ImageButton? = null
    private var shownLanguage: String? = null
    private var component: SearchComponent? = null
    // The page's `fill` sets the field: not sent back to it
    private var filling = false

    override fun shouldObserveTitleChanges() = false

    // A full-screen modal: it rises along the vertical shared axis and goes back down (ScreenMotion), not Hotwire's tweens
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        ScreenMotion.arriving(this, { navigator.configuration.name }, location, modal = true, restored = savedInstanceState != null)
    }

    override fun customNavigationOptions(
        newLocation: String,
        newPathProperties: PathConfigurationProperties,
        action: VisitAction
    ): NavOptions = ScreenMotion.leaving(this, navigator.configuration.name, location, pathProperties, newLocation, newPathProperties, action)

    override fun onViewCreated(view: View, savedInstanceState: Bundle?) {
        super.onViewCreated(view, savedInstanceState)
        ScreenMotion.asOneGroup(view)
        val toolbar = toolbarForNavigation() ?: return
        val context = toolbar.context
        toolbar.title = ""
        toolbar.menu.clear()
        toolbar.navigationIcon = ContextCompat.getDrawable(context, R.drawable.ic_search_back)
        toolbar.setNavigationOnClickListener { close() }

        // Material 3's search view: ← and the bare input in the bar (no pill, no leading icon), the trailing clear
        // (while there is text) and scan icons, a divider under the bar
        view.findViewById<View>(dev.hotwire.navigation.R.id.app_bar)?.foreground =
            ContextCompat.getDrawable(context, R.drawable.top_bar_hairline)
        val row = LinearLayout(context).apply {
            orientation = LinearLayout.HORIZONTAL
            gravity = Gravity.CENTER_VERTICAL
        }
        val clear = borderlessIcon(context, R.drawable.ic_search_clear, "").apply {
            visibility = View.GONE
        }
        val input = EditText(context).apply {
            id = R.id.search_field
            setTextSize(TypedValue.COMPLEX_UNIT_SP, 18f)
            setTextColor(Palette.color(context, R.attr.mspInk))
            setHintTextColor(Palette.color(context, R.attr.mspSearchHint))
            background = null
            setPadding(0, 0, dp(context, 4), 0)
            isSingleLine = true
            imeOptions = EditorInfo.IME_ACTION_SEARCH or EditorInfo.IME_FLAG_NO_EXTRACT_UI
            inputType = InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS
            filters = arrayOf(InputFilter.LengthFilter(SearchBridge.MAX_LENGTH))
            addTextChangedListener(object : TextWatcher {
                override fun beforeTextChanged(s: CharSequence?, start: Int, count: Int, after: Int) = Unit
                override fun onTextChanged(s: CharSequence?, start: Int, before: Int, count: Int) = Unit
                override fun afterTextChanged(s: Editable?) {
                    clear.visibility = if (s.isNullOrEmpty()) View.GONE else View.VISIBLE
                    if (!filling) component?.send(SearchBridge.query(s?.toString().orEmpty()))
                }
            })
            setOnEditorActionListener { _, actionId, _ ->
                if (actionId == EditorInfo.IME_ACTION_SEARCH) {
                    component?.send(SearchBridge.submit(text?.toString().orEmpty()))
                    hideKeyboard(this)
                    true
                } else {
                    false
                }
            }
        }
        field = input
        clearButton = clear
        showTexts()
        clear.setOnClickListener {
            input.setText("")
            input.requestFocus()
            showKeyboard(input)
        }
        row.addView(input, LinearLayout.LayoutParams(0, LinearLayout.LayoutParams.MATCH_PARENT, 1f))
        row.addView(clear, LinearLayout.LayoutParams(dp(context, 48), dp(context, 48)))

        val scanFrame = FrameLayout(context)
        val scan = borderlessIcon(context, R.drawable.ic_nav_scan, getString(R.string.search_scan)).apply {
            id = R.id.search_scan
            setOnClickListener {
                hideKeyboard(input)
                component?.send(SearchBridge.scan())
            }
        }
        scanButton = scan
        scanFrame.addView(scan, FrameLayout.LayoutParams(dp(context, 48), dp(context, 48)))
        val lock = ImageView(context).apply {
            setImageResource(R.drawable.ic_search_lock)
            visibility = View.GONE
            importantForAccessibility = View.IMPORTANT_FOR_ACCESSIBILITY_NO
        }
        scanLock = lock
        scanFrame.addView(lock, FrameLayout.LayoutParams(dp(context, 12), dp(context, 12), Gravity.TOP or Gravity.END).apply {
            topMargin = dp(context, 8)
            marginEnd = dp(context, 8)
        })
        row.addView(scanFrame, LinearLayout.LayoutParams(dp(context, 48), dp(context, 48)))
        toolbar.addView(row, Toolbar.LayoutParams(Toolbar.LayoutParams.MATCH_PARENT, dp(context, 48)).apply {
            marginEnd = dp(context, 4)
        })

        // Native focus: the keyboard comes up with the screen, every time
        input.requestFocus()
        input.post { showKeyboard(input) }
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

    // The loading state and the error screen of the app's web screens (MspWebFragment): blank white with the A-sweep
    // logo, our error screen with "Try again" and its beacon
    private var progressView: View? = null
    private var failedLocation: String? = null

    override fun createProgressView(location: String): View =
        PageLoading.progressView(layoutInflater).also { progressView = it }

    override fun createErrorView(error: VisitError): View =
        ErrorScreen.create(layoutInflater, error, failedLocation, errorState.host(this, firstPageLimit) { refresh(displayProgress = true) })

    private val errorState = ErrorScreenState()

    // A first page the server never answers ends in the error screen (FirstPageLimit)
    private val firstPageLimit = FirstPageLimit.Clock(session = { navigator.session }, open = { isResumed })

    override fun onVisitErrorReceived(location: String, error: VisitError) {
        firstPageLimit.stop()
        failedLocation = location
        errorState.failed(error)
        VisitErrorBeacon.send(location, error)
        ShellTrail.visitFailed(navigator.configuration.name, location, ErrorKind.of(error).key, (error as? dev.hotwire.core.turbo.errors.HttpError)?.statusCode)
        HeldBack.releaseFor(this)
        super.onVisitErrorReceived(location, error)
    }

    override fun onVisitRendered(location: String) {
        firstPageLimit.stop()
        progressView?.takeIf { it.parent != null }?.let { PageLoading.reveal(it) }
        super.onVisitRendered(location)
        pageLook.rendered()
        errorState.rendered()
    }

    override fun onVisitStarted(location: String) {
        HeldBack.releaseFor(this)
        super.onVisitStarted(location)
        pageLook.loadStarted()
        errorState.started()
        firstPageLimit.start()
    }

    override fun onColdBootPageStarted(location: String) {
        HeldBack.releaseFor(this)
        super.onColdBootPageStarted(location)
    }

    /** A search left open in a tab takes the language chosen since (the scan icon's name comes from the page) */
    override fun onConfigurationChanged(newConfig: Configuration) {
        super.onConfigurationChanged(newConfig)
        // Only then: the page may have set a hint of its own
        if (resources.configuration.locales[0].language != shownLanguage) showTexts()
    }

    private fun showTexts() {
        shownLanguage = resources.configuration.locales[0].language
        toolbarForNavigation()?.navigationContentDescription = getString(R.string.search_close)
        field?.hint = getString(R.string.search_placeholder)
        clearButton?.contentDescription = getString(R.string.search_clear)
    }

    override fun onDestroyView() {
        firstPageLimit.stop()
        errorState.viewGone()
        field?.let { hideKeyboard(it) }
        field = null
        scanLock = null
        scanButton = null
        clearButton = null
        component = null
        pageLook.gone()
        super.onDestroyView()
    }

    fun connected(component: SearchComponent, data: SearchBridge.ConnectData) {
        this.component = component
        val input = field ?: return
        data.placeholder?.let { input.hint = it }
        data.scanTitle?.let { scanButton?.contentDescription = it }
        scanLock?.visibility = if (data.scanLocked) View.VISIBLE else View.GONE

        when (val next = SearchBridge.onConnect(input.text?.toString().orEmpty(), data.query)) {
            is SearchBridge.OnConnect.ShowInField -> setField(next.text)
            is SearchBridge.OnConnect.SendToPage -> component.send(SearchBridge.query(next.text))
            null -> Unit
        }
    }

    fun fill(query: String) {
        val input = field ?: return
        SearchBridge.fillText(input.text?.toString().orEmpty(), query)?.let { setField(it) }
    }

    private fun setField(text: String) {
        val input = field ?: return
        filling = true
        input.setText(text)
        input.setSelection(text.length)
        filling = false
    }

    private fun close() {
        field?.let { hideKeyboard(it) }
        navigator.pop()
    }

    private fun showKeyboard(view: View) {
        val imm = view.context.getSystemService(Context.INPUT_METHOD_SERVICE) as InputMethodManager
        imm.showSoftInput(view, InputMethodManager.SHOW_IMPLICIT)
    }

    private fun hideKeyboard(view: View) {
        val imm = view.context.getSystemService(Context.INPUT_METHOD_SERVICE) as InputMethodManager
        imm.hideSoftInputFromWindow(view.windowToken, 0)
    }

    /** A borderless icon button with the system's ripple, as in Material's search view */
    private fun borderlessIcon(context: Context, icon: Int, description: String): ImageButton = ImageButton(context).apply {
        setImageResource(icon)
        contentDescription = description
        val ripple = TypedValue()
        context.theme.resolveAttribute(android.R.attr.selectableItemBackgroundBorderless, ripple, true)
        setBackgroundResource(ripple.resourceId)
    }

    private fun dp(context: Context, value: Int): Int = (value * context.resources.displayMetrics.density).toInt()
}
