package com.myspeedpuzzling.app

import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** R2-10: no notification over the conversation the player is reading */
class PushOnScreenTest {
    private val id = "018d0003-0000-0000-0000-00000000000a"
    private val thread = "conversation-$id"
    private val conversation = "http://localhost:8080/en/messages/$id"

    @Test
    fun aMessageInTheOpenConversationIsNotShown() {
        assertTrue(PushNotifications.isOnScreen("messages", thread, "/en/messages/$id", conversation))
        // The page in another language than the push: the conversation's id decides
        assertTrue(PushNotifications.isOnScreen("messages", thread, "/en/messages/$id", "https://myspeedpuzzling.com/zpravy/${id.uppercase()}?x=1#end"))
    }

    @Test
    fun anotherConversationOrPageIsShown() {
        assertFalse(PushNotifications.isOnScreen("messages", "conversation-018d0003-0000-0000-0000-00000000000b", "/en/messages/018d0003-0000-0000-0000-00000000000b", conversation))
        assertFalse(PushNotifications.isOnScreen("messages", thread, "/en/messages/$id", "http://localhost:8080/en/messages"))
        assertFalse(PushNotifications.isOnScreen("messages", thread, "/en/messages/$id", "http://localhost:8080/en/puzzle/$id-x"))
    }

    @Test
    fun inTheBackgroundEverythingIsShown() {
        assertFalse(PushNotifications.isOnScreen("messages", thread, "/en/messages/$id", null))
    }

    @Test
    fun onlyChatPushesAreSkipped() {
        // A marketplace or events push about the page on screen still says something the page does not show live
        assertFalse(PushNotifications.isOnScreen("marketplace", thread, "/en/messages/$id", conversation))
        assertFalse(PushNotifications.isOnScreen("events", "notification-1", "/en/events", "http://localhost:8080/en/events"))
    }

    @Test
    fun aConversationRequestOnItsOwnPageMatchesByPath() {
        assertTrue(PushNotifications.isOnScreen("messages", "notification-7", "/en/messages/$id", conversation))
        assertFalse(PushNotifications.isOnScreen("messages", "notification-7", "/en/notifications", conversation))
        assertFalse(PushNotifications.isOnScreen("messages", "notification-7", null, conversation))
    }
}
