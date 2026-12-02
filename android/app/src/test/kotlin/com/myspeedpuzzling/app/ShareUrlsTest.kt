package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class ShareUrlsTest {
    @Test
    fun onlyAPathOfTheAppsOwnSiteIsDownloaded() {
        assertTrue(ShareUrls.isSitePath("/result-image/018d0000-0000"))
        assertFalse(ShareUrls.isSitePath("//evil.example.com/x.jpg"))
        assertFalse(ShareUrls.isSitePath("https://evil.example.com/x.jpg"))
        assertFalse(ShareUrls.isSitePath("/\\evil.example.com"))
    }

    @Test
    fun onlyWebLinksAreShared() {
        assertTrue(ShareUrls.isWebLink("https://myspeedpuzzling.com/en/puzzle/1"))
        assertFalse(ShareUrls.isWebLink("javascript:alert(1)"))
        assertFalse(ShareUrls.isWebLink("intent://x"))
    }
}
