import { isPlayable } from './game.js';

// The game on this phone (docs/features/puzzle-chess.md "On the phone"): one at a time, the running one or the finished one that
// nobody has closed yet. A private window or a full storage never stops a game, it only goes on without being kept.
export const KEY = 'puzzle-chess-game';

/** `game` null and `isBroken`: something is kept there that this page cannot open */
export function readGame(storage) {
    let text = null;

    try {
        text = storage().getItem(KEY);
    } catch {
        // Not allowed here
    }

    if (text === null) {
        return { game: null, isBroken: false };
    }

    try {
        const game = JSON.parse(text);

        return isPlayable(game) ? { game, isBroken: false } : { game: null, isBroken: true };
    } catch {
        return { game: null, isBroken: true };
    }
}

export function keepGame(storage, game) {
    try {
        storage().setItem(KEY, JSON.stringify(game));
    } catch {
        // Full or not allowed: the game on the screen goes on
    }
}

export function forgetGame(storage) {
    try {
        storage().removeItem(KEY);
    } catch {
        // Nothing is kept there either
    }
}
