package com.myspeedpuzzling.app.live

/**
 * What the notification of a card shows at one moment (docs/features/mobile-apps/lock-screen.md "As built on Android").
 * The phone counts by itself, so a face stays right without updates until [goneInMs]: then the system takes the card
 * away, and either that was its end or a countdown reached zero and the card is drawn once more, with "0:00" standing still
 * (Android's own clock would go on to "-0:01"). [redrawInMs] = when the bar should move on, null without one.
 */
data class LiveCardFace(
    val title: String,
    val text: String?,
    /** The running clock: in the chip and in the notification's top line */
    val clock: LiveCardClock?,
    /** In the clock's place when nothing runs: "1:16:44" */
    val still: String?,
    val percent: Int?,
    val goneInMs: Long?,
    val redrawInMs: Long?
) {
    companion object {
        private const val ZERO = "0:00"
        private const val BAR_STEPS = 50
        private const val SHORTEST_STEP_MS = 60_000L

        /** null = the card's time is over */
        fun of(card: LiveCard, now: Long): LiveCardFace? {
            if (card.goneAtMs != null && card.goneAtMs <= now) return null

            // The clock is on the left, but for a round about to start, whose table stands there
            val clock = card.left?.clock ?: card.right?.clock
            val atZero = clock != null && clock.down && clock.atMs <= now
            val running = clock?.takeUnless { atZero }
            val goneAt = listOfNotNull(card.goneAtMs, running?.takeIf { it.down }?.atMs).minOrNull()
            // A bar tells how far a running clock is; beside a stopped one it would go on growing
            val bar = card.progress?.takeIf { running != null }
            val redrawAt = bar?.takeIf { now < it.toMs }?.let { now + maxOf((it.toMs - it.fromMs) / BAR_STEPS, SHORTEST_STEP_MS) }

            return LiveCardFace(
                title = card.line?.title ?: card.title,
                text = card.line?.text,
                clock = running,
                still = when {
                    atZero -> ZERO
                    clock == null -> card.left?.text
                    else -> null
                },
                percent = bar?.let { ((now - it.fromMs) * 100 / (it.toMs - it.fromMs)).coerceIn(0, 100).toInt() },
                goneInMs = goneAt?.let { it - now },
                redrawInMs = redrawAt?.takeIf { goneAt == null || it < goneAt }?.let { it - now }
            )
        }
    }
}
