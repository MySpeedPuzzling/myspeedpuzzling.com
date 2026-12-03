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
