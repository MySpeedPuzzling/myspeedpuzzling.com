package com.myspeedpuzzling.app

import android.content.Intent
import android.os.Bundle
import android.view.View
import androidx.activity.enableEdgeToEdge
import androidx.core.splashscreen.SplashScreen.Companion.installSplashScreen
import com.google.android.material.bottomnavigation.BottomNavigationView
import dev.hotwire.core.turbo.webview.WebViewInfo
import dev.hotwire.core.turbo.webview.WebViewVersionCompatibility
import dev.hotwire.navigation.activities.HotwireActivity
import dev.hotwire.navigation.tabs.HotwireBottomNavigationController
import dev.hotwire.navigation.tabs.navigatorConfigurations
import dev.hotwire.navigation.util.applyDefaultImeWindowInsets

class MainActivity : HotwireActivity() {
    private lateinit var bottomNavigationController: HotwireBottomNavigationController
    private val tabs by lazy { mainTabs() }

    // Social sign-in in the Auth Tab; its result launcher must exist before the activity starts
    val nativeSignIn = NativeSignIn(this)

    override fun onCreate(savedInstanceState: Bundle?) {
        installSplashScreen() // before super.onCreate: switches MspTheme.Starting -> MspTheme
        enableEdgeToEdge()
        super.onCreate(savedInstanceState)

        setContentView(R.layout.activity_main)
        findViewById<View>(R.id.root).applyDefaultImeWindowInsets()

        bottomNavigationController = HotwireBottomNavigationController(
            activity = this,
            view = findViewById<BottomNavigationView>(R.id.bottom_nav),
            lazyLoadTabs = true
        )
        bottomNavigationController.load(tabs, savedInstanceState?.getInt(SELECTED_TAB) ?: 0)

        WebViewVersionCompatibility.displayUpdateDialogIfOutdated(
            activity = this,
            requiredVersion = WebViewInfo.REQUIRED_WEBVIEW_VERSION
        )
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        // The Custom Tab fallback of social sign-in comes back through the app's custom scheme
        nativeSignIn.handleCallbackIntent(intent)
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        outState.putInt(SELECTED_TAB, tabs.indexOf(bottomNavigationController.currentTab))
    }

    override fun navigatorConfigurations() = tabs.navigatorConfigurations

    private companion object {
        const val SELECTED_TAB = "selected_tab"
    }
}
