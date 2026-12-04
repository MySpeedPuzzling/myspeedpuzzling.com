package com.myspeedpuzzling.app

import android.os.SystemClock

/**
 * The launch splash stays until the first page is on screen (R2-3, Night 2026-12-04, native-chrome.md): it used to end
 * at the activity's first frame, followed by an empty screen with a bare top bar while Home cold-booted. Released by
 * the first page any tab loads (its HTML - Turbo reports the render itself only after repaints the held splash may
 * delay), renders or completes, or by a page that failed (its error screen is the answer), and in any case after
 * [MAX_HOLD_MS]. Only on a launch, not on a recreation (MainActivity). Main thread only.
 */
object FirstPaint {
    const val MAX_HOLD_MS = 2_500L

    private var ready = false
    private var deadline = 0L

    /** A new activity holds its splash again (MainActivity.onCreate) */
    fun start(now: Long = SystemClock.uptimeMillis()) {
        ready = false
        deadline = now + MAX_HOLD_MS
    }

    /** A page rendered, completed or failed */
    fun pageShown() {
        ready = true
    }

    /** The SplashScreen's keep-on-screen condition, asked before every frame */
    fun keepSplash(now: Long = SystemClock.uptimeMillis()): Boolean = keep(ready, now, deadline)

    fun keep(ready: Boolean, now: Long, deadline: Long): Boolean = !ready && now < deadline
}
