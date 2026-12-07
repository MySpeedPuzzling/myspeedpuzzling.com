package com.myspeedpuzzling.app

import android.content.Context
import dev.hotwire.navigation.navigator.NavigatorConfiguration
import dev.hotwire.navigation.tabs.HotwireBottomTab

// The five places of the site's navigation (docs/features/navigation/README.md D1). The app only knows
// locale-free entry URLs; the server redirects each to the page in the player's language
// (docs/features/mobile-apps/README.md D4). Changing this list needs a store release.
private fun Context.tab(name: String, titleResId: Int, iconResId: Int, hostId: Int) = HotwireBottomTab(
    title = getString(titleResId),
    iconResId = iconResId,
    configuration = NavigatorConfiguration(
        name = name,
        navigatorHostId = hostId,
        startLocation = "${BuildConfig.BASE_URL}/native/tab/$name"
    )
)

/** The tabs' names, in the bar's order (the start URLs `/native/tab/<name>`, TabLinks) */
val MAIN_TAB_NAMES = listOf("home", "puzzles", "add", "community", "profile")

fun Context.mainTabs() = listOf(
    tab("home", R.string.tab_home, R.drawable.ic_tab_home, R.id.home_navigator_host),
    tab("puzzles", R.string.tab_puzzles, R.drawable.ic_tab_puzzles, R.id.puzzles_navigator_host),
    tab("add", R.string.tab_add, R.drawable.ic_tab_add, R.id.add_navigator_host),
    tab("community", R.string.tab_community, R.drawable.ic_tab_community, R.id.community_navigator_host),
    tab("profile", R.string.tab_profile, R.drawable.ic_tab_profile, R.id.profile_navigator_host),
)
