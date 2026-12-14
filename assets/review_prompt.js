// When the apps' page may ask the shell for the store's own rating window (bridge component `review-prompt`,
// docs/features/mobile-apps/review-prompt.md). The server renders the ask only after a fresh saved result of a player
// with enough results; here is what only this installation knows. Never depends on how the result went: both stores
// forbid asking only the happy ones. Pure, so tests/review-prompt-harness.mjs runs it under node.

export const FIRST_SAVE_KEY = 'msp-review-first-save-at';
export const ASKED_KEY = 'msp-review-asked-at';
const DAY = 24 * 60 * 60 * 1000;
export const SETTLED_MS = 3 * DAY;
export const ASK_AGAIN_MS = 120 * DAY;
export const AFTER_PUSH_ASK_MS = DAY;

// Milliseconds since a stored moment; null when there is none, it is unreadable or in the future (a clock set back)
function age(stored, now) {
    const at = Number(stored);

    return stored === null || stored === '' || !Number.isFinite(at) || at <= 0 || at > now ? null : now - at;
}

/**
 * @param {{firstSave: string|null, asked: string|null, pushAsked: string|null}} stored localStorage values (ms since the epoch)
 * @param {number} now Date.now()
 * @returns {'remember'|'wait'|'ask'} `remember` = the first result saved in this app: store the moment, ask another day
 */
export function reviewStep(stored, now) {
    const sinceFirstSave = age(stored.firstSave, now);

    if (sinceFirstSave === null) {
        return 'remember';
    }

    const sinceAsked = age(stored.asked, now);
    const sincePushAsked = age(stored.pushAsked, now);

    if (
        sinceFirstSave < SETTLED_MS
        || (sinceAsked !== null && sinceAsked < ASK_AGAIN_MS)
        || (sincePushAsked !== null && sincePushAsked < AFTER_PUSH_ASK_MS)
    ) {
        return 'wait';
    }

    return 'ask';
}
