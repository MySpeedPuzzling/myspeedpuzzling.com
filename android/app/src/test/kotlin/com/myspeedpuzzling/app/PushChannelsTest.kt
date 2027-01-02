package com.myspeedpuzzling.app

import android.app.NotificationManager
import com.myspeedpuzzling.app.live.LiveCardKind
import com.myspeedpuzzling.app.live.LiveCardNotifications
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class PushChannelsTest {
    @Test
    fun onlyWhatAPersonSendsThePlayerPopsUp() {
        assertEquals(NotificationManager.IMPORTANCE_HIGH, PushNotifications.importance("messages"))
        assertEquals(NotificationManager.IMPORTANCE_HIGH, PushNotifications.importance("together"))
    }

    @Test
    fun marketplaceAndEventsSoundWithoutAHeadsUp() {
        assertEquals(NotificationManager.IMPORTANCE_DEFAULT, PushNotifications.importance("marketplace"))
        assertEquals(NotificationManager.IMPORTANCE_DEFAULT, PushNotifications.importance("events"))
    }

    @Test
    fun catalogueAndFollowedArriveSilently() {
        assertEquals(NotificationManager.IMPORTANCE_LOW, PushNotifications.importance("catalogue"))
        assertEquals(NotificationManager.IMPORTANCE_LOW, PushNotifications.importance("followed"))
    }

    @Test
    fun commentsSoundWithoutAHeadsUpApplauseAndFasterArriveSilently() {
        assertEquals(NotificationManager.IMPORTANCE_DEFAULT, PushNotifications.importance("comments"))
        assertEquals(NotificationManager.IMPORTANCE_LOW, PushNotifications.importance("reactions"))
        assertEquals(NotificationManager.IMPORTANCE_LOW, PushNotifications.importance("faster"))
    }

    @Test
    fun puzzleQuestionsSoundWithoutAHeadsUpLikeComments() {
        assertEquals(NotificationManager.IMPORTANCE_DEFAULT, PushNotifications.importance("questions"))
    }

    @Test
    fun theChannelIdsStayTheServersCategoryNames() {
        // FcmClient names the channel by PushCategory's value: a renamed id would put background pushes into the
        // manifest's default channel
        assertEquals(
            listOf("messages", "marketplace", "together", "events", "catalogue", "followed", "reactions", "comments", "faster", "questions"),
            PushNotifications.categories
        )
    }

    @Test
    fun theLockScreenCardsHaveQuietChannelsOfTheirOwn() {
        // Never a category of the server's pushes; DEFAULT keeps them on the lock screen, the channel has no sound
        assertEquals(listOf("live-stopwatch", "live-round"), LiveCardKind.entries.map { it.channel })
        assertTrue(LiveCardKind.entries.none { it.channel in PushNotifications.categories })
        assertEquals(NotificationManager.IMPORTANCE_DEFAULT, LiveCardNotifications.IMPORTANCE)
    }
}
