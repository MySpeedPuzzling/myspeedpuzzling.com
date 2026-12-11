package com.myspeedpuzzling.app

import org.json.JSONObject
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** The share sheet's Copy image / Save image (ImageActionsComponent, native-chrome.md "Image actions") */
class ImageActionsTest {
    @Test
    fun aPictureTheAppMayNotDownloadIsRefusedBeforeAnyDownload() {
        assertEquals("failed", ImageActions.refusal("copy", downloadable = false, canSave = true))
        assertEquals("failed", ImageActions.refusal("save", downloadable = false, canSave = true))
        // The same rule as the image menu: a site path or the images host only
        assertNull(SiteImages.sourceOf("https://evil.example.com/card.jpg", "https://myspeedpuzzling.com", "https://img.myspeedpuzzling.com"))
        assertEquals(
            "https://myspeedpuzzling.com/result-image/0193?v=2&e=k",
            SiteImages.sourceOf("/result-image/0193?v=2&e=k", "https://myspeedpuzzling.com", "https://img.myspeedpuzzling.com"),
        )
    }

    @Test
    fun android9CannotSaveButCopies() {
        assertEquals("unsupported", ImageActions.refusal("save", downloadable = true, canSave = false))
        assertNull(ImageActions.refusal("copy", downloadable = true, canSave = false))
        assertNull(ImageActions.refusal("save", downloadable = true, canSave = true))
    }

    @Test
    fun theReplySaysWhetherAndroidConfirmedTheCopyItself() {
        assertTrue(ImageActions.systemConfirmsCopies(33))
        assertFalse(ImageActions.systemConfirmsCopies(32))

        val confirmed = JSONObject(ImageActions.reply("copied", confirmed = true))
        assertEquals("copied", confirmed.getString("result"))
        assertTrue(confirmed.getBoolean("confirmed"))

        val saved = JSONObject(ImageActions.reply("saved"))
        assertEquals("saved", saved.getString("result"))
        assertFalse(saved.has("confirmed"))
    }
}
