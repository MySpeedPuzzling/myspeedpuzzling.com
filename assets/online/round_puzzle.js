/**
 * The puzzle at GO (docs/features/online-competitions/join-link.md §3.5) - what the participant's page shows of the
 * round's puzzle, from its state alone. Pure: a state in, a card out. Pinned by tests/online-compete-harness.mjs.
 *
 * The state carries `round.puzzle` (`{name, brand, pieces, imageUrl}` - only once the public sees the round's one
 * puzzle, OnlineRoundState) and `round.puzzleReveal` (`{held: 'name'|'image', atMs, atGo}` - a reveal still keeps
 * something of it back; nothing of the puzzle in it). The page fetches its state again at the reveal (round_state.js:
 * the `online.puzzle` push, the heartbeat's hash, a state check at `atMs`), so the card simply follows the state.
 *
 * Cards:
 * - `none`   - several puzzles, none, or an older server: nothing is shown;
 * - `secret` - hidden entirely: the hatched placeholder, "Secret puzzle" and when it comes out;
 * - `puzzle` - name, brand and pieces; `imageUrl` once the picture is out, `pictureHeld` while a reveal still keeps
 *   the picture back (the hatched placeholder in its place).
 * `reveal` says when the held part comes out: `go` (at the round's start), `at` (a known moment, `atMs`) or `later`
 * (the organiser reveals it - no moment yet).
 */

function text(value) {
    return typeof value === 'string' && value.trim() !== '' ? value : null;
}

/**
 * Only a URL the page may load as a picture - the images proxy's absolute https URL or a path of this site
 */
function imageUrl(value) {
    const url = text(value);

    if (url === null) {
        return null;
    }

    return /^https?:\/\//i.test(url) || (url.startsWith('/') && !url.startsWith('//')) ? url : null;
}

function revealOf(puzzleReveal) {
    if (puzzleReveal === null || typeof puzzleReveal !== 'object') {
        return null;
    }

    const atMs = typeof puzzleReveal.atMs === 'number' && Number.isFinite(puzzleReveal.atMs) ? puzzleReveal.atMs : null;

    return {
        held: puzzleReveal.held === 'image' ? 'image' : 'name',
        atMs,
        when: puzzleReveal.atGo === true ? 'go' : (atMs !== null ? 'at' : 'later'),
    };
}

/**
 * @returns {{kind: 'none'}
 *   | {kind: 'secret', reveal: {when: 'go'|'at'|'later', atMs: number|null}}
 *   | {kind: 'puzzle', name: string, brand: string|null, pieces: number|null, imageUrl: string|null, pictureHeld: boolean, reveal: {when: 'go'|'at'|'later', atMs: number|null}|null}}
 */
export function puzzleCard(state) {
    const round = state !== null && typeof state === 'object' && state.round !== null && typeof state.round === 'object' ? state.round : null;

    if (round === null) {
        return { kind: 'none' };
    }

    const reveal = revealOf(round.puzzleReveal);
    const puzzle = round.puzzle !== null && typeof round.puzzle === 'object' ? round.puzzle : null;
    const name = text(puzzle?.name);

    if (puzzle === null || name === null) {
        return reveal === null ? { kind: 'none' } : { kind: 'secret', reveal: { when: reveal.when, atMs: reveal.atMs } };
    }

    const pictureHeld = reveal?.held === 'image';

    return {
        kind: 'puzzle',
        name,
        brand: text(puzzle.brand),
        pieces: Number.isInteger(puzzle.pieces) && puzzle.pieces > 0 ? puzzle.pieces : null,
        // Never a picture while the state says it is held back
        imageUrl: pictureHeld ? null : imageUrl(puzzle.imageUrl),
        pictureHeld,
        reveal: pictureHeld ? { when: reveal.when, atMs: reveal.atMs } : null,
    };
}
