package com.myspeedpuzzling.app.live

import android.content.Context

/** Where a card is drawn: the phone's notifications (LiveCardNotifications), a list in the tests */
interface LiveCardScreen {
    /** The person lets the app show cards of [kind]; null = of any */
    fun allowed(kind: LiveCardKind? = null): Boolean
    fun draw(card: LiveCard, face: LiveCardFace)
    fun remove(kind: LiveCardKind)
}

/**
 * Which card is on the lock screen (docs/features/mobile-apps/lock-screen.md "The contract"): one of each kind, a lower
 * `rev` ignored, one the person swiped away gone until they start or continue again, and nothing left of an account that
 * signed out. Decides nothing about the words or about privacy.
 *
 * Called from the main thread (bridge, receiver) and from Firebase's own: one lock for all, across every instance.
 */
class LiveCards(
    private val store: LiveCardStore,
    private val screen: LiveCardScreen,
    private val now: () -> Long = System::currentTimeMillis
) {
    fun allowed(): Boolean = screen.allowed()

    /**
     * From the page. [tapped] = it follows a start or continue on this phone: always shown, in place of another of its
     * kind and also when it was swiped away. Else (a page that was opened, a new name) it changes its own card or takes an
     * empty place.
     */
    fun show(card: LiveCard, tapped: Boolean) = synchronized(LOCK) {
        val shown = shown(card.kind)
        val past = store.past(card.kind, card.id)
        val taken = when {
            tapped -> true
            shown != null -> shown.id == card.id && card.rev >= shown.rev
            past != null -> !past.swiped && card.rev >= past.rev
            else -> true
        }
        if (taken) draw(card)
    }

    /** From the server, also with the app closed. It changes the card that is here; only a round's may start this way */
    fun push(push: LiveCardPush) = synchronized(LOCK) {
        if (store.signedOut()) return@synchronized
        when (push) {
            is LiveCardPush.Show -> {
                val card = push.card
                val shown = shown(card.kind)
                val taken = when {
                    shown?.id == card.id -> card.rev >= shown.rev
                    !push.start || card.kind == LiveCardKind.STOPWATCH -> false
                    // Swiped away or ended: a count on its way must not bring it back
                    else -> store.past(card.kind, card.id) == null
                }
                if (taken) draw(card)
            }
            is LiveCardPush.End -> end(push.id, push.rev)
        }
    }

    /**
     * Finished, reset, deleted, switched off. With a [rev] (a push) only when nothing newer is shown - and remembered with it,
     * also when no card is here: its start may still be on its way, and a page kept from before knows only the older rev
     */
    fun end(id: String, rev: Long? = null) = synchronized(LOCK) {
        LiveCardKind.entries.forEach { kind ->
            val card = store.card(kind)?.takeIf { it.id == id }
            if (card == null && rev == null) return@forEach
            if (card != null && rev != null && rev < card.rev) return@forEach
            val past = store.past(kind, id)
            val last = listOfNotNull(card?.rev, rev, past?.rev).max()
            store.remember(kind, LiveCardStore.Past(id, last, swiped = past?.swiped == true))
            if (card != null) {
                store.drop(kind)
                screen.remove(kind)
            }
        }
    }

    /**
     * The notification of [id] is gone and the app did not take it away: the person swiped it, or its time was over -
     * the system tells both the same way, so the clock tells them apart.
     */
    fun taken(id: String) = synchronized(LOCK) {
        val card = LiveCardKind.entries.firstNotNullOfOrNull { kind -> store.card(kind)?.takeIf { it.id == id } } ?: return@synchronized
        val until = store.until(card.kind)
        if (until != null && now() >= until - TIMER_SLACK_MS) {
            // A countdown at zero stays, standing still; a card at its end goes
            draw(card, maxOf(now(), until))
        } else {
            store.drop(card.kind)
            store.remember(card.kind, LiveCardStore.Past(id, card.rev, swiped = true))
            // An update may have come in between and be on the screen
            screen.remove(card.kind)
        }
    }

    /** The bar moves on */
    fun redraw(kind: LiveCardKind) = synchronized(LOCK) { store.card(kind)?.let { draw(it) } ?: Unit }

    /** The system forgot the notifications: the phone or the app was restarted. The clocks count from a moment, so they are right */
    fun restore() = synchronized(LOCK) { LiveCardKind.entries.forEach { redraw(it) } }

    /** What a page said about who is signed in (AuthStateComponent). Kept on disk: the first page after a restart counts too */
    fun account(signedIn: Boolean, account: String?) = synchronized(LOCK) {
        val before = store.account()
        when {
            !signedIn -> if (!store.signedOut()) startOver(null, signedOut = true)
            account != null && before != null && account != before -> startOver(account, signedOut = false)
            store.signedOut() || (account != null && account != before) -> store.signedInAs(account)
        }
    }

    private fun startOver(account: String?, signedOut: Boolean) {
        store.startOver(account, signedOut)
        LiveCardKind.entries.forEach { screen.remove(it) }
    }

    /** The card in the place of [kind], unless its time is over (the system may not have told yet) */
    private fun shown(kind: LiveCardKind): LiveCard? = store.card(kind)?.takeIf { LiveCardFace.of(it, now()) != null }

    private fun draw(card: LiveCard, at: Long = now()) {
        // Without the permission nothing is kept either: it must not turn up on the day the person allows it
        val face = if (screen.allowed(card.kind)) LiveCardFace.of(card, at) else null
        if (face == null) {
            if (store.card(card.kind)?.id == card.id) {
                store.drop(card.kind)
                screen.remove(card.kind)
            }
            return
        }
        store.keep(card, until = face.goneInMs?.let { at + it })
        screen.draw(card, face)
    }

    companion object {
        private val LOCK = Any()

        /** The system's timer runs on another clock than the card's moments */
        private const val TIMER_SLACK_MS = 2_000L

        fun of(context: Context): LiveCards = LiveCards(LiveCardStore(context), LiveCardNotifications(context.applicationContext))
    }
}
