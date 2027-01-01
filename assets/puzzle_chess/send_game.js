// A finished game on its way to the server (docs/features/puzzle-chess.md "The saved game"). It stays on the phone until the server
// has said `ok: true`; the status alone says nothing, a session that is over ends with the sign-in page and 200.

const DAYS_KEPT = 30;
// Nobody waits longer at the table. Sent again, the server gives the same answer
const PATIENCE_MS = 15000;

/** Older than the server takes. Such a game can only be thrown away */
export const isTooOld = (game, now) => game.startedAtMs !== null && now - game.startedAtMs > DAYS_KEPT * 24 * 60 * 60 * 1000;

/**
 * One try, never a second one by itself. `kept`, with `puzzleLeftOut` when the server could not keep which puzzle it was; `signIn`;
 * `refused`: this game can never be kept as it is; `later`: no signal, too many, a server in trouble.
 *
 * @returns {Promise<{state: 'kept'|'signIn'|'refused'|'later', puzzleLeftOut?: boolean}>}
 */
export async function sendGame(fetch, address, { v, id, startedAtMs, puzzleId, sides, entries }) {
    let response = null;

    try {
        response = await fetch(address, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({ v, id, startedAtMs, puzzleId, sides, entries }),
            // The way to the sign-in is an answer of its own, not a page to read
            redirect: 'manual',
            signal: AbortSignal.timeout(PATIENCE_MS),
        });
    } catch {
        return { state: 'later' };
    }

    if (response.type === 'opaqueredirect' || response.status === 401) {
        return { state: 'signIn' };
    }

    if (response.status === 409 || response.status === 422) {
        return { state: 'refused' };
    }

    const answer = response.ok ? await response.json().catch(() => null) : null;

    return answer?.ok === true ? { state: 'kept', puzzleLeftOut: answer.puzzleLeftOut === true } : { state: 'later' };
}
