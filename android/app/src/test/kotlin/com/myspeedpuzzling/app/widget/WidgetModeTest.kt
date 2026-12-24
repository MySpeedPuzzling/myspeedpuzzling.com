package com.myspeedpuzzling.app.widget

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class WidgetModeTest {
    @Test
    fun aWidgetWithoutAChoiceOrAnUnknownOneShowsTheCommunity() {
        assertEquals(WidgetMode.COMMUNITY, WidgetMode.fromKey(null))
        assertEquals(WidgetMode.COMMUNITY, WidgetMode.fromKey("something-from-a-later-version"))
        assertEquals(WidgetMode.ME, WidgetMode.fromKey("me"))
        assertEquals(WidgetMode.FOLLOWING, WidgetMode.fromKey("following"))
    }

    @Test
    fun onlyThePersonalModesNeedTheToken() {
        assertFalse(WidgetMode.COMMUNITY.personal)
        assertTrue(WidgetMode.ME.personal)
        assertTrue(WidgetMode.FOLLOWING.personal)
    }

    @Test
    fun aTapOpensTheTabAndPageOfWhatTheWidgetShowed() {
        assertEquals(CommunityWidgetIntents.COMMUNITY, WidgetMode.COMMUNITY.tab)
        assertEquals(CommunityWidgetIntents.PROFILE, WidgetMode.ME.tab)
        assertEquals(CommunityWidgetIntents.HOME, WidgetMode.FOLLOWING.tab)
        // The community widget keeps the path every installed app opens
        assertEquals("/native/widget/open", CommunityWidgetIntents.openPath(null))
        assertEquals("/native/widget/open", CommunityWidgetIntents.openPath("community"))
        assertEquals("/native/widget/open?show=me", CommunityWidgetIntents.openPath("me"))
        assertEquals("/native/widget/open?show=following", CommunityWidgetIntents.openPath("following"))
    }

    @Test
    fun followingShowsAsManyRowsAsFitUpToTheFiveTheServerSends() {
        assertEquals(1, FollowingLayout.of(height = 120f, results = 5).rows)
        assertEquals(2, FollowingLayout.of(height = 150f, results = 5).rows)
        assertEquals(3, FollowingLayout.of(height = 200f, results = 5).rows)
        assertEquals(4, FollowingLayout.of(height = 280f, results = 5).rows)
        assertEquals(5, FollowingLayout.of(height = 340f, results = 5).rows)
        assertEquals(5, FollowingLayout.of(height = 530f, results = 5).rows)
    }

    @Test
    fun followingRowsFillTheHeight() {
        // Padding and header (48 dp), then every row with the gap above it
        for (height in 120..530) {
            val layout = FollowingLayout.of(height.toFloat(), results = 5)
            assertEquals(height.toFloat(), 48f + layout.rows * (layout.rowHeight + FollowingLayout.GAP), 0.01f)
        }
    }

    @Test
    fun aShortFollowingListStaysCards() {
        val layout = FollowingLayout.of(height = 400f, results = 2)
        assertEquals(2, layout.rows)
        assertEquals(64f, layout.rowHeight, 0.01f)
    }

    @Test
    fun aLargeFontMeansFewerFollowingRowsNotCutOnes() {
        assertEquals(4, FollowingLayout.of(height = 340f, results = 5, fontScale = 1.5f).rows)
        assertEquals(3, FollowingLayout.of(height = 340f, results = 5, fontScale = 2f).rows)
    }

    @Test
    fun myStatsShowsTwoFollowedResultsOnlyWhenTall() {
        assertEquals(1, meLargeFollowed(tall = false))
        assertEquals(2, meLargeFollowed(tall = true))
    }
}
