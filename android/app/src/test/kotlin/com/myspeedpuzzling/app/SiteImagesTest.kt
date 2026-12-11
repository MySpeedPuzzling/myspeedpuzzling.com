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
        assertEquals("image/webp", SiteImages.mimeType(File("a.webp")))
        // The images host answers WebP for a ".png" URL: the bytes decide, never the URL
        assertEquals("webp", SiteImages.extensionOf("image/webp"))
        assertEquals("png", SiteImages.extensionOf("image/png; charset=binary"))
        assertEquals("jpg", SiteImages.extensionOf("image/jpeg"))
        assertEquals("jpg", SiteImages.extensionOf(null))
    }

    @Test
    fun picturesComeOnlyFromTheSiteAndTheImagesHost() {
        val site = "https://myspeedpuzzling.com"
        val images = "https://img.myspeedpuzzling.com"
        assertEquals("$site/en/result-image/1?v=2", SiteImages.sourceOf("/en/result-image/1?v=2", site, images))
        assertEquals("$images/preset/puzzle_large/a.jpg", SiteImages.sourceOf("$images/preset/puzzle_large/a.jpg", site, images))
        // Another host, a look-alike host, userinfo tricks, a protocol-relative path, the bare host: never
        for (refused in listOf(
            "https://elsewhere.test/a.jpg",
            "https://img.myspeedpuzzling.com.evil.test/a.jpg",
            "https://img.myspeedpuzzling.com@evil.test/a.jpg",
            "http://img.myspeedpuzzling.com/a.jpg",
            "//evil.test/a.jpg",
            "$images/",
            "data:image/gif;base64,R0lGOD",
        )) {
            assertEquals(refused, null, SiteImages.sourceOf(refused, site, images))
        }
    }
}
