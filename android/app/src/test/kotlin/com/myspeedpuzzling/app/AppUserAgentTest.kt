package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Test

/** The app's user-agent prefix (src/Services/PlatformDetector.php reads it). */
class AppUserAgentTest {
    @Test
    fun theBuildFollowsTheUnchangedVersionToken() {
        assertEquals("MySpeedPuzzling Android/1.0.0; build/1123;", AppUserAgent.prefix("1.0.0", 1123))
    }

    @Test
    fun noBuildWithoutAVersionCode() {
        assertEquals("MySpeedPuzzling Android/1.0.0;", AppUserAgent.prefix("1.0.0", 0))
    }
}
