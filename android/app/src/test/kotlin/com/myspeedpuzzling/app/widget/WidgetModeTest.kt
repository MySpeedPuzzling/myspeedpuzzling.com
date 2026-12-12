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
    fun followingRowsFitTheSize() {
        assertEquals(1, followingRows(wide = false, tall = false))
        assertEquals(2, followingRows(wide = true, tall = false))
        assertEquals(4, followingRows(wide = true, tall = true))
    }

    @Test
    fun myStatsShowsTwoFollowedResultsOnlyWhenTall() {
        assertEquals(1, meLargeFollowed(tall = false))
        assertEquals(2, meLargeFollowed(tall = true))
    }
}
