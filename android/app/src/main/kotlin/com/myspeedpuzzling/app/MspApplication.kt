package com.myspeedpuzzling.app

import android.app.Application
import dev.hotwire.core.config.Hotwire
import dev.hotwire.core.logging.HotwireLogLevel
import dev.hotwire.core.turbo.config.PathConfiguration

class MspApplication : Application() {
    override fun onCreate() {
        super.onCreate()

        // The site recognises the app by this prefix (src/Services/PlatformDetector.php);
        // Hotwire Native adds "Hotwire Native Android; Turbo Native Android; bridge-components: [...]".
        Hotwire.config.applicationUserAgentPrefix = "MySpeedPuzzling Android/${BuildConfig.VERSION_NAME};"
        Hotwire.config.webViewDebuggingEnabled = BuildConfig.DEBUG
        Hotwire.config.logger.logLevel = if (BuildConfig.DEBUG) HotwireLogLevel.DEBUG else HotwireLogLevel.NONE

        // Per-URL behaviour (push/modal/refresh) comes from the server, so it changes without a release.
        // The bundled copy is only the first-launch fallback (CI refreshes it from the server).
        Hotwire.loadPathConfiguration(
            context = this,
            location = PathConfiguration.Location(
                assetFilePath = "json/path-configuration.json",
                remoteFileUrl = "${BuildConfig.BASE_URL}/native/path-configuration/android_v1.json"
            )
        )
    }
}
