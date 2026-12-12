package com.myspeedpuzzling.app.widget

/**
 * What one widget on the home screen shows (docs/features/mobile-apps/widget.md "Personal widget"), chosen in
 * CommunityWidgetConfigActivity and kept in that widget's Glance state. A widget placed before the choice existed,
 * or holding an unknown value, shows the community.
 */
enum class WidgetMode(val key: String, val personal: Boolean) {
    /** The whole community's last 24 hours - public, the same for everybody (`community_v1.json`) */
    COMMUNITY("community", personal = false),

    /** The player's own month, level and MSP Rating (`me_v1.json`, needs the widget token) */
    ME("me", personal = true),

    /** The newest results of the puzzlers the player follows (`me_v1.json`, needs the widget token) */
    FOLLOWING("following", personal = true);

    /** The tab a tap opens and the page `/native/widget/open?show=` sends it to */
    val tab: String
        get() = when (this) {
            COMMUNITY -> CommunityWidgetIntents.COMMUNITY
            ME -> CommunityWidgetIntents.PROFILE
            FOLLOWING -> CommunityWidgetIntents.HOME
        }

    companion object {
        fun fromKey(key: String?): WidgetMode = entries.firstOrNull { it.key == key } ?: COMMUNITY
    }
}
