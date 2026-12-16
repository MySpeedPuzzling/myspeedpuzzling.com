package com.myspeedpuzzling.app

import android.app.Activity
import android.content.Context
import android.content.res.Configuration
import android.os.Build
import android.webkit.CookieManager
import androidx.appcompat.app.AppCompatDelegate
import androidx.core.app.LocaleManagerCompat
import androidx.core.os.LocaleListCompat
import java.util.Locale

/**
 * The language of the app's own texts: the one chosen in the app's menu, not the phone's (Jan 2026-12-15,
 * docs/features/mobile-apps/native-chrome.md "Choosing the language"). Android's per-app language: from Android 13 on the
 * system keeps it for the whole process; before that AppCompat keeps it (autoStoreLocales, AndroidManifest.xml) and only
 * the activity follows by itself - everything else asks [context].
 */
object AppLanguage {
    val SUPPORTED = listOf("en", "cs", "de", "es", "fr", "ja")

    /**
     * Takes over what a page reported. "Never chosen" (null - a page right after signing out, where only the account knew
     * the language) changes nothing: the app stays in the language it is in. MainActivity is told by onConfigurationChanged -
     * it is never recreated for it, the tabs' WebViews live in it.
     */
    fun accept(language: String?) {
        val next = next(language, AppCompatDelegate.getApplicationLocales()[0]?.language, phoneRegion()) ?: return
        // The website keeps the choice in a cookie: on disk now, or an app killed right after would come back in the old
        // language. flush() writes to disk: off the main thread
        Thread { CookieManager.getInstance().flush() }.start()
        AppCompatDelegate.setApplicationLocales(LocaleListCompat.forLanguageTags(next))
    }

    /** The language tag to set, null = nothing to change. With the phone's region: dates and the week's first day */
    fun next(reported: String?, current: String?, region: String): String? = when {
        reported == null || reported == current || reported !in SUPPORTED -> null
        else -> Locale.Builder().setLanguage(reported).apply { runCatching { setRegion(region) } }.build().toLanguageTag()
    }

    /** A context whose texts are in the chosen language, for everything outside the activity (widgets, channels, shortcuts) */
    fun context(base: Context): Context {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) return base
        // What AppCompat holds comes first: it writes the stored one later, in the background. Only the stored one is there
        // when a widget started the process
        val chosen = AppCompatDelegate.getApplicationLocales().takeUnless { it.isEmpty } ?: LocaleManagerCompat.getApplicationLocales(base)
        val locale = chosen[0] ?: return base
        // Names of months and numbers come from the process's default, which Android 13+ sets by itself
        Locale.setDefault(locale)
        return base.createConfigurationContext(Configuration(base.resources.configuration).apply { setLocale(locale) })
    }

    /**
     * Before Android 13 the choice is only written into the activity's resources, and the next change of the system's
     * configuration (dark mode, folding, split screen) writes the phone's language over it. AppCompat puts it back only
     * when it creates the activity, and MainActivity is not created again for those.
     */
    @Suppress("DEPRECATION")
    fun keep(activity: Activity) {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) return
        val chosen = AppCompatDelegate.getApplicationLocales()[0] ?: return
        val resources = activity.resources
        if (resources.configuration.locales[0].language == chosen.language) return
        Locale.setDefault(chosen)
        resources.updateConfiguration(Configuration(resources.configuration).apply { setLocale(chosen) }, resources.displayMetrics)
    }

    private fun phoneRegion(): String = android.content.res.Resources.getSystem().configuration.locales[0].country
}
