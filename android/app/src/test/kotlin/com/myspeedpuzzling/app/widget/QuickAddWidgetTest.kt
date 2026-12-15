package com.myspeedpuzzling.app.widget

import androidx.compose.ui.unit.dp
import com.myspeedpuzzling.app.IncomingLinks
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertTrue
import org.junit.Test

class QuickAddWidgetTest {
    @Test
    fun theWidgetOnlyTriggersTheAppsOwnQuickActions() {
        assertEquals(listOf("add", "stopwatch", "scan"), QuickAddActions.names)
        QuickAddActions.names.forEach { name ->
            assertTrue(name, name in IncomingLinks.shortcuts)
            assertEquals(
                "https://myspeedpuzzling.com/native/shortcut/$name",
                IncomingLinks.shortcutUrl(name, "https://myspeedpuzzling.com/"),
            )
        }
    }

    @Test
    fun addTimeComesFirstSoTheSmallestWidgetShowsIt() {
        assertEquals("add", QuickAddActions.names.first())
        QuickAddLayout.entries.forEach { assertNotNull(QuickAddActions.all.take(it.actions).firstOrNull()) }
    }

    @Test
    fun theLayoutFollowsTheCellSize() {
        assertEquals(QuickAddLayout.DISC, QuickAddLayout.of(57.dp, 57.dp))
        assertEquals(QuickAddLayout.DISC_LABEL, QuickAddLayout.of(80.dp, 100.dp))
        assertEquals(QuickAddLayout.PILL, QuickAddLayout.of(180.dp, 60.dp))
        assertEquals(QuickAddLayout.PILL, QuickAddLayout.of(180.dp, 110.dp))
        assertEquals(QuickAddLayout.ROW_DISCS, QuickAddLayout.of(300.dp, 60.dp))
        assertEquals(QuickAddLayout.ROW_TILES, QuickAddLayout.of(340.dp, 100.dp))
    }

    @Test
    fun aLongLabelGetsSmallerInsteadOfAnEllipsis() {
        assertEquals(13, QuickAddLayout.labelSize("Stopwatch", 99.dp, max = 13))
        assertEquals(12, QuickAddLayout.labelSize("ストップウォッチ", 99.dp, max = 13))
        assertEquals(QuickAddLayout.MIN_LABEL_SIZE, QuickAddLayout.labelSize("ストップウォッチ", 40.dp, max = 13))
        assertEquals(15, QuickAddLayout.labelSize("", 10.dp, max = 15))
    }
}
