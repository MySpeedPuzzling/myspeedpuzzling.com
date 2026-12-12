// The push soft ask's "Not now" rule (push/_soft_ask.html.twig, native_push_controller.js `ask` mode): after the sheet
// was shown - whatever the answer, a dismissal included - it waits 30 days on this installation. Granted or denied is
// never stored: the shell's `status` says it each time. Pure, so tests/push-soft-ask-harness.mjs runs it under node.

export const ASK_SNOOZE_KEY = 'msp-push-ask-snoozed-at';
export const ASK_SNOOZE_MS = 30 * 24 * 60 * 60 * 1000;

/**
 * @param {string|null} stored the localStorage value (milliseconds since the epoch as a string) or null
 * @param {number} now Date.now()
 */
export function askAllowed(stored, now) {
    if (stored === null || stored === '') {
        return true;
    }

    const shownAt = Number(stored);

    // Unreadable or from the future (a clock set back): ask again rather than never
    if (!Number.isFinite(shownAt) || shownAt <= 0 || shownAt > now) {
        return true;
    }

    return now - shownAt >= ASK_SNOOZE_MS;
}

// The offer card on the notifications page (push/_card.html.twig, `card` mode): its "Not now" hides it for good on this
// installation - the offer then lives only on Notification settings. A reinstall (new localStorage) offers it once more.
export const OFFER_DISMISSED_KEY = 'msp-push-offer-dismissed';

/**
 * @param {string|null} stored the localStorage value of OFFER_DISMISSED_KEY or null
 */
export function offerAllowed(stored) {
    return stored === null || stored === '';
}
