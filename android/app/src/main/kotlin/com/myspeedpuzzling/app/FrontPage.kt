package com.myspeedpuzzling.app

import dev.hotwire.navigation.activities.HotwireActivity

/**
 * The page the player has in front of them while the app is resumed, else null (R2-10): the push service (its own
 * thread) skips a chat notification about the conversation on screen (PushNotifications.isOnScreen). Updated on the
 * main thread when a visit completes, a tab is selected and the activity resumes; only the selected tab's page counts.
 */
object FrontPage {
    @Volatile
    var location: String? = null
        private set

    fun update(activity: HotwireActivity) {
        location = activity.delegate.currentNavigator?.currentDestination?.location
    }

    fun clear() {
        location = null
    }
}
