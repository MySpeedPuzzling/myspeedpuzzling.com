package com.myspeedpuzzling.app.live

import com.myspeedpuzzling.app.widget.MemoryPreferences
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which card is on the lock screen (docs/features/mobile-apps/lock-screen.md "The contract") */
class LiveCardsTest {
    private val screen = FakeScreen()
    private val preferences = MemoryPreferences()
    private var now = NOW
    private val cards get() = LiveCards(LiveCardStore(preferences), screen) { now }

    @Test
    fun aNewerOrEqualRevIsTakenALowerOneIgnored() {
        cards.show(card("a", rev = 4), tapped = true)
        cards.show(card("a", rev = 4, title = "New name"), tapped = false)
        assertEquals("New name", shown()?.title)
        cards.show(card("a", rev = 3), tapped = false)
        assertEquals(4L, shown()?.rev)
        cards.push(push(card("a", rev = 3)))
        assertEquals(4L, shown()?.rev)
        cards.push(push(card("a", rev = 5)))
        assertEquals(5L, shown()?.rev)
    }

    @Test
    fun onlyAStartReplacesAnotherStopwatch() {
        cards.show(card("a"), tapped = true)
        cards.show(card("b"), tapped = false)
        assertEquals("a", shown()?.id)
        cards.show(card("b"), tapped = true)
        assertEquals("b", shown()?.id)
    }

    @Test
    fun aPageThatWasOpenedTakesAnEmptyPlace() {
        cards.show(card("a"), tapped = false)
        assertEquals("a", shown()?.id)
    }

    @Test
    fun eachKindHasItsOwnPlace() {
        cards.show(card("a"), tapped = true)
        cards.push(push(card("r", ROUND)))
        assertEquals("a", shown()?.id)
        assertEquals("r", shown(ROUND)?.id)
        cards.end("r")
        assertEquals("a", shown()?.id)
        assertNull(shown(ROUND))
    }

    @Test
    fun oneSwipedAwayComesBackOnlyWithAStartOrContinue() {
        cards.show(card("a", rev = 2), tapped = true)
        cards.taken("a")
        assertNull(shown())
        cards.show(card("a", rev = 2), tapped = false)
        cards.show(card("a", rev = 3), tapped = false)
        cards.push(push(card("a", rev = 4)))
        cards.restore()
        assertNull("stopped, pushed and the phone restarted meanwhile", shown())
        cards.show(card("a", rev = 4), tapped = true)
        assertEquals("a", shown()?.id)
    }

    @Test
    fun aRoundSwipedAwayIsNotBroughtBackByTheNextCount() {
        cards.push(push(card("r", ROUND, rev = 1)))
        cards.taken("r")
        cards.push(push(card("r", ROUND, rev = 9)))
        assertNull(shown(ROUND))
        cards.push(push(card("r2", ROUND, rev = 1)))
        assertEquals("the next round is another card", "r2", shown(ROUND)?.id)
    }

    @Test
    fun aPushForAStopwatchWithoutACardShowsNothing() {
        cards.push(push(card("a")))
        assertNull(shown())
        cards.show(card("b"), tapped = true)
        cards.push(push(card("a", rev = 99)))
        assertEquals("b", shown()?.id)
    }

    @Test
    fun anEndedCardStaysAway() {
        cards.show(card("r", ROUND, rev = 5), tapped = false)
        cards.push(LiveCardPush.End("r", 4))
        assertEquals("an end older than what is shown", "r", shown(ROUND)?.id)
        cards.push(LiveCardPush.End("r", 5))
        assertNull(shown(ROUND))
        cards.push(push(card("r", ROUND, rev = 6)))
        assertNull("a count that was on its way", shown(ROUND))
        cards.show(card("r", ROUND, rev = 4), tapped = false)
        assertNull("an old copy of the page", shown(ROUND))
        cards.show(card("r", ROUND, rev = 6), tapped = false)
        assertEquals("switched on again", "r", shown(ROUND)?.id)
    }

    @Test
    fun aPageFromBeforeTheEndDoesNotBringTheCardBack() {
        cards.show(card("a", rev = 12), tapped = true)
        cards.push(LiveCardPush.End("a", 13))
        cards.show(card("a", rev = 12), tapped = false)
        assertNull(shown())
        cards.show(card("a", rev = 13), tapped = false)
        assertEquals("a", shown()?.id)
    }

    @Test
    fun anEndThatOvertookItsStartIsRemembered() {
        cards.push(LiveCardPush.End("r", 5))
        cards.push(push(card("r", ROUND, rev = 4)))
        assertNull(shown(ROUND))
    }

    @Test
    fun anEndDoesNotUndoASwipe() {
        cards.show(card("a", rev = 2), tapped = true)
        cards.taken("a")
        cards.push(LiveCardPush.End("a", 3))
        cards.show(card("a", rev = 4), tapped = false)
        assertNull(shown())
    }

    @Test
    fun theEndOfAnotherCardChangesNothing() {
        cards.show(card("a"), tapped = true)
        cards.end("b")
        assertEquals("a", shown()?.id)
    }

    @Test
    fun aStopwatchResetStartsFromALowRevAgain() {
        cards.show(card("a", rev = 8), tapped = true)
        cards.end("a")
        cards.show(card("a", rev = 2), tapped = true)
        assertEquals(2L, shown()?.rev)
    }

    @Test
    fun atItsEndTheCardIsGoneNotSwiped() {
        cards.show(card("a", gone = NOW + 7_200_000), tapped = true)
        now += 7_200_000 - 500 // the system's timer, a little early by our clock
        cards.taken("a")
        assertNull(shown())
        cards.show(card("a", rev = 3), tapped = false)
        assertEquals("nobody swiped it away", "a", shown()?.id)
    }

    @Test
    fun aCountdownAtZeroIsDrawnOnceMoreAndCanThenBeSwiped() {
        cards.push(push(card("r", ROUND, left = """{"clock":{"mode":"down","atMs":${NOW + 60_000}}}""", gone = NOW + 600_000)))
        now += 60_000
        screen.shown.remove(ROUND)
        cards.taken("r")
        assertEquals("0:00", screen.shown[ROUND]?.second?.still)
        now += 60_000
        cards.taken("r")
        assertNull(shown(ROUND))
        cards.push(push(card("r", ROUND, rev = 9)))
        assertNull("swiped away", shown(ROUND))
    }

    @Test
    fun aCardWhoseTimeIsOverHoldsNoPlace() {
        cards.show(card("a", gone = NOW + 1000), tapped = true)
        now += 60_000 // the system has not told
        cards.show(card("b"), tapped = false)
        assertEquals("b", shown()?.id)
    }

    @Test
    fun anUpdateWithItsEndInThePastTakesTheCardAway() {
        cards.show(card("a"), tapped = true)
        cards.push(push(card("a", rev = 3, gone = NOW - 1)))
        assertNull(shown())
    }

    @Test
    fun afterARestartTheCardsComeBackButNotThoseThatEndedMeanwhile() {
        cards.show(card("a"), tapped = true)
        cards.push(push(card("r", ROUND, gone = NOW + 1000)))
        screen.shown.clear()
        now += 60_000
        cards.restore()
        assertEquals("a", shown()?.id)
        assertNull(shown(ROUND))
    }

    @Test
    fun signingOutTakesEveryCardAndLatePushesShowNothing() {
        cards.account(signedIn = true, account = "A")
        cards.show(card("a"), tapped = true)
        cards.push(push(card("r", ROUND)))
        cards.account(signedIn = false, account = null)
        assertTrue(screen.shown.isEmpty())
        cards.push(push(card("r2", ROUND)))
        cards.restore()
        assertTrue(screen.shown.isEmpty())
        cards.account(signedIn = true, account = "A")
        cards.push(push(card("r2", ROUND)))
        assertEquals("r2", shown(ROUND)?.id)
    }

    @Test
    fun anotherAccountTakesEveryCardAlsoAfterTheAppWasClosed() {
        cards.account(signedIn = true, account = "A")
        cards.show(card("a"), tapped = true)
        // `cards` is a new object over the same storage each time: nothing here relies on the process
        cards.account(signedIn = true, account = "A")
        assertEquals("a", shown()?.id)
        cards.account(signedIn = true, account = "B")
        assertNull(shown())
    }

    @Test
    fun aCardShownBeforeThePageSaidWhoIsSignedInStays() {
        cards.account(signedIn = false, account = null)
        cards.show(card("a"), tapped = true)
        cards.account(signedIn = true, account = "A")
        assertEquals("a", shown()?.id)
    }

    @Test
    fun withoutThePermissionNothingIsShownOrKept() {
        screen.allowed = false
        cards.show(card("a"), tapped = true)
        screen.allowed = true
        cards.restore()
        assertNull(shown())
    }

    @Test
    fun aCardWhoseOwnChannelIsOffIsNotKeptForLater() {
        screen.blocked = LiveCardKind.STOPWATCH
        assertTrue("rounds may still be shown", cards.allowed())
        cards.show(card("a"), tapped = true)
        cards.push(push(card("r", ROUND)))
        screen.blocked = null
        cards.restore()
        assertNull(shown())
        assertEquals("r", shown(ROUND)?.id)
    }

    @Test
    fun onlyAStartBringsARoundsCard() {
        cards.push(LiveCardPush.Show(card("r", ROUND), start = false))
        assertNull(shown(ROUND))
        cards.push(LiveCardPush.Show(card("r", ROUND), start = true))
        cards.push(LiveCardPush.Show(card("r2", ROUND, rev = 9), start = false))
        assertEquals("a count of another round", "r", shown(ROUND)?.id)
        cards.push(LiveCardPush.Show(card("r", ROUND, rev = 9), start = false))
        assertEquals(9L, shown(ROUND)?.rev)
        cards.push(LiveCardPush.Show(card("a"), start = true))
        assertNull("never a stopwatch's", shown())
    }

    /** The harder case for everything that must stay away: a start */
    private fun push(card: LiveCard) = LiveCardPush.Show(card, start = true)

    private fun shown(kind: LiveCardKind = LiveCardKind.STOPWATCH): LiveCard? = screen.shown[kind]?.first

    private fun card(
        id: String, kind: LiveCardKind = LiveCardKind.STOPWATCH, rev: Long = 2, title: String = "T", gone: Long? = null,
        left: String = """{"clock":{"mode":"up","atMs":${NOW - 1000}}}"""
    ): LiveCard = LiveCard.parse(
        """{"v":1,"id":"$id","kind":"${kind.wire}","rev":$rev,"title":"$title","left":$left,"goneAtMs":$gone}"""
    )!!

    private class FakeScreen : LiveCardScreen {
        var allowed = true
        val shown = mutableMapOf<LiveCardKind, Pair<LiveCard, LiveCardFace>>()
        var blocked: LiveCardKind? = null
        override fun allowed(kind: LiveCardKind?) = allowed && (kind == null || kind != blocked)
        override fun draw(card: LiveCard, face: LiveCardFace) { shown[card.kind] = card to face }
        override fun remove(kind: LiveCardKind) { shown.remove(kind) }
    }

    private companion object {
        const val NOW = 1_798_700_000_000L
        val ROUND = LiveCardKind.ROUND
    }
}
