/**
 * The puzzle at GO (docs/features/online-competitions/join-link.md §3.5) - what the participant's page shows of the
 * round's puzzle, from its state alone. puzzleCard() and puzzleCardLines() are pure (a state in, a card and its words
 * out); paintPuzzleCard() puts them into one card's elements - every page that shows the card uses these three, never a
 * copy. No DOM at import. Pinned by tests/online-compete-harness.mjs.
 *
 * The state carries `round.puzzle` (`{name, brand, pieces, imageUrl}` - only once the public sees the round's one
 * puzzle, OnlineRoundState) and `round.puzzleReveal` (`{held: 'name'|'image', atMs, atGo}` - a reveal still keeps
 * something of it back; nothing of the puzzle in it). The page fetches its state again at the reveal (round_state.js:
 * the `online.puzzle` push, the heartbeat's hash, a state check at `atMs`), so the card simply follows the state.
 *
 * Cards:
 * - `none`   - several puzzles, none, or an older server: nothing is shown;
 * - `secret` - hidden entirely: the calm placeholder, "Secret puzzle", its piece count (`puzzleReveal.pieces` - the one
 *   thing of a hidden puzzle the server gives, 2026-12-21) and when it comes out;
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

function pieces(value) {
    return Number.isInteger(value) && value > 0 ? value : null;
}

function revealOf(puzzleReveal) {
    if (puzzleReveal === null || typeof puzzleReveal !== 'object') {
        return null;
    }

    const atMs = typeof puzzleReveal.atMs === 'number' && Number.isFinite(puzzleReveal.atMs) ? puzzleReveal.atMs : null;

    return {
        held: puzzleReveal.held === 'image' ? 'image' : 'name',
        atMs,
        pieces: pieces(puzzleReveal.pieces),
        when: puzzleReveal.atGo === true ? 'go' : (atMs !== null ? 'at' : 'later'),
    };
}

/**
 * @returns {{kind: 'none'}
 *   | {kind: 'secret', pieces: number|null, reveal: {when: 'go'|'at'|'later', atMs: number|null}}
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
        return reveal === null
            ? { kind: 'none' }
            : { kind: 'secret', pieces: reveal.held === 'name' ? reveal.pieces : null, reveal: { when: reveal.when, atMs: reveal.atMs } };
    }

    const pictureHeld = reveal?.held === 'image';

    return {
        kind: 'puzzle',
        name,
        brand: text(puzzle.brand),
        pieces: pieces(puzzle.pieces),
        // Never a picture while the state says it is held back
        imageUrl: pictureHeld ? null : imageUrl(puzzle.imageUrl),
        pictureHeld,
        reveal: pictureHeld ? { when: reveal.when, atMs: reveal.atMs } : null,
    };
}

/**
 * What a card says - the one wording for every page that shows the round's puzzle (the compete page today): `t(key,
 * params)` with the `puzzle_*` texts (compete.puzzle.*), `time(atMs)` the moment in the viewer's zone, `startedAtMs`
 * the round's start (a reveal at that moment is "at GO").
 *
 * @returns {null|{name: string, meta: string, placeholder: boolean, imageUrl: string|null}}
 */
export function puzzleCardLines(card, { t, time, startedAtMs = null }) {
    if (card === null || card.kind === 'none') {
        return null;
    }

    const secret = card.kind === 'secret';
    const reveal = card.reveal;
    let when = null;

    if (reveal !== null) {
        const atGo = reveal.when === 'go' || (reveal.when === 'at' && reveal.atMs === startedAtMs);
        const prefix = secret ? 'puzzle_reveal' : 'puzzle_picture';
        when = atGo ? t(`${prefix}_go`) : (reveal.when === 'at' ? t(`${prefix}_at`, { time: time(reveal.atMs) }) : t(`${prefix}_later`));
    }

    const piecesText = card.pieces !== null ? t('puzzle_pieces', { count: card.pieces }) : null;
    // A hidden puzzle: no brand - nothing stands in for it
    const meta = (secret ? [piecesText, when] : [card.brand, piecesText, when])
        .filter((part) => typeof part === 'string' && part !== '');

    return {
        name: secret ? t('puzzle_secret') : card.name,
        meta: meta.join(' · '),
        placeholder: secret || card.pictureHeld,
        imageUrl: secret ? null : card.imageUrl,
    };
}

/**
 * Paints one card (templates/compete/_round_puzzle.html.twig) from puzzleCardLines() - the one painter of every page that
 * shows the card. Only the elements inside `root` change, texts as text.
 *
 * The picture box holds the calm placeholder with the picture over it: the picture fades in once it has loaded
 * (`is-loaded`; the CSS ends the fade under reduced motion), a picture that fails to load leaves the placeholder - never
 * an empty box. A box is shown while there is a placeholder or a picture to show; a puzzle without a picture is text
 * only. The same URL again changes nothing, so a repaint never blinks.
 */
export function paintPuzzleCard(root, lines) {
    if (!root) {
        return;
    }

    const part = (name) => root.querySelector(`[data-puzzle-card="${name}"]`);
    const box = part('box');
    const image = part('image');
    const name = part('name');
    const meta = part('meta');
    const url = lines?.imageUrl ?? null;

    root.hidden = lines === null || lines === undefined;

    if (root.hidden) {
        return;
    }

    if (name && name.textContent !== (lines.name ?? '')) {
        name.textContent = lines.name ?? '';
    }

    if (meta && meta.textContent !== lines.meta) {
        meta.textContent = lines.meta;
    }

    if (box) {
        box.hidden = !lines.placeholder && url === null;
    }

    if (!image || (image.getAttribute('data-url') ?? null) === url) {
        return;
    }

    image.onload = null;
    image.onerror = null;
    image.classList.remove('is-loaded');

    if (url === null) {
        image.removeAttribute('data-url');
        image.removeAttribute('src');
        image.hidden = true;

        return;
    }

    image.setAttribute('data-url', url);
    image.hidden = false;
    image.onload = () => image.classList.add('is-loaded');
    // Not loaded: the placeholder under it stays
    image.onerror = () => {
        image.hidden = true;
    };
    image.src = url;

    // Already in the cache: no load event to wait for (WebKit may give none)
    if (image.complete && image.naturalWidth > 0) {
        image.classList.add('is-loaded');
    }
}
