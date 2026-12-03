package com.myspeedpuzzling.app

/**
 * Our part of the user agent: `MySpeedPuzzling Android/1.0.0; build/1123;` - Hotwire Native appends
 * "Hotwire Native Android; Turbo Native Android; bridge-components: [...]". The site recognises the app by the first
 * token and reads the version from it (src/Services/PlatformDetector.php; frozen native contract, V1-PLAN.md §5.3) - it
 * never changes. The build number (versionCode) is its own token after it, so the menu can tell builds of one version
 * apart ("app version 1.0.0 (1123)").
 */
object AppUserAgent {
    fun prefix(versionName: String, versionCode: Int): String {
        val base = "MySpeedPuzzling Android/$versionName;"

        return if (versionCode > 0) "$base build/$versionCode;" else base
    }
}
