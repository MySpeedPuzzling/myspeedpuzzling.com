package com.myspeedpuzzling.app

import java.io.File
import org.junit.Assert.assertEquals
import org.junit.Test

class SiteImagesTest {
    @Test
    fun aSavedPictureIsNamedAfterWhatItIs() {
        assertEquals("Costco, the Treasure Hunt 1765400000000.jpg", SiteImages.savedName("Costco, the Treasure Hunt", "jpg", 1765400000000))
        // Characters a file name cannot hold go, runs of spaces become one
        assertEquals("AB C 1.png", SiteImages.savedName(" A/B:\n  C? ", "png", 1))
        // Nothing to name it after: the app's name
        assertEquals("MySpeedPuzzling 1.jpg", SiteImages.savedName(null, "jpg", 1))
        assertEquals("MySpeedPuzzling 1.jpg", SiteImages.savedName("<>|", "jpg", 1))
        assertEquals(60 + " 1.jpg".length, SiteImages.savedName("x".repeat(200), "jpg", 1).length)
    }

    @Test
    fun theTypeFollowsTheFile() {
        assertEquals("image/png", SiteImages.mimeType(File("a.png")))
        assertEquals("image/jpeg", SiteImages.mimeType(File("a.jpg")))
    }
}
