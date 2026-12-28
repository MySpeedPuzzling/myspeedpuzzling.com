package com.myspeedpuzzling.app

import java.net.URI
import java.net.URISyntaxException
import kotlin.math.abs

/**
 * The numbers of the menu's movement (docs/features/mobile-apps/native-chrome.md "The menu under the card"): from progress
 * 0 = closed to 1 = open to where the card, the menu and the dimming are, and what a finger means. Pure, JVM-tested
 * (SideMenuMotionTest); SideMenu moves the views. Mirrors ios/MySpeedPuzzling/SideMenuMotion.swift.
 */
data class SideMenuMotion(
    /** How far the card goes, and how wide the menu is: a strip of the page always stays to tap */
    val width: Float
) {
    fun cardOffset(progress: Float): Float = progress * width

    /** The menu comes along slower than the card, from under it */
    fun menuOffset(progress: Float): Float = (progress - 1f) * width * 0.24f
    fun dimming(progress: Float): Float = progress * 0.3f

    /** The card stays under the finger, and goes no further than its two ends */
    fun progress(start: Float, dragged: Float): Float =
        if (width <= 0f) 0f else (start + dragged / width).coerceIn(0f, 1f)

    /** A slide after the finger let go: how long, and the start of its curve (the finger's speed goes on) */
    data class Slide(val durationMs: Long, val firstControlY: Float)

    /** [speed] in px a millisecond towards the end it goes to, 0 when it went the other way */
    fun slide(from: Float, to: Float, speed: Float, density: Float): Slide {
        val way = abs(to - from) * width
        if (way < 1f) return Slide(0, 0f)
        val dp = way / density
        val dpSpeed = maxOf(0f, speed / density)
        val duration = (dp / maxOf(dpSpeed, 0.9f) * 1.9f).coerceIn(140f, TAP_MS.toFloat())
        val start = (dpSpeed * duration / dp).coerceIn(1.2f, 4.8f)
        return Slide(duration.toLong(), 0.2f * start)
    }

    companion object {
        const val TAP_MS = 290L

        fun forScreen(widthPx: Int, density: Float) = SideMenuMotion(minOf(widthPx * 0.8f, 340f * density))

        /** Clearly flatter than high, and to the left: only then a drag closes the open menu - a scroll stays a scroll */
        fun closes(dx: Float, dy: Float, slop: Float): Boolean = dx < -slop && abs(dx) > abs(dy) * 1.4f

        /** With a throw where it was thrown, else to the nearer end. [velocity] in dp a millisecond, to the right positive */
        fun opens(progress: Float, velocity: Float): Boolean = if (abs(velocity) > 0.35f) velocity > 0 else progress > 0.5f

        /** The system's Back gesture shows where it leads: the card comes a part of the way, the rest once it is let go */
        fun duringBack(gesture: Float): Float = 1f - 0.4f * gesture.coerceIn(0f, 1f)
    }
}

/** The menu's addresses (JVM-tested) */
object SideMenuUrls {
    /** Without a language, as the tabs' start addresses. Kept for years: apps already out ask for it */
    const val PATH = "/native/side-menu"

    /** The menu's own page, with or without a language: it stays in the menu (a language was chosen there) */
    fun isMenu(location: String, baseUrl: String): Boolean {
        val uri = own(location, baseUrl) ?: return false
        return Regex("^/native/([a-z]{2}/)?side-menu$").matches(uri.rawPath.orEmpty())
    }

    /** A page of ours opens under the card; a sheet, a file or another site waits until the card is back */
    fun opensUnderTheCard(location: String, baseUrl: String, modal: Boolean, externally: Boolean): Boolean =
        !modal && !externally && own(location, baseUrl) != null

    private fun own(location: String, baseUrl: String): URI? {
        val uri = try { URI(location) } catch (e: URISyntaxException) { return null }
        val base = try { URI(baseUrl) } catch (e: URISyntaxException) { return null }
        return uri.takeIf { it.scheme == base.scheme && it.host != null && it.host == base.host && it.port == base.port }
    }
}
