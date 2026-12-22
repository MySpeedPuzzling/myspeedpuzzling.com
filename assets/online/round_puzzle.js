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

import { dateLocale, visitorTime } from '../events_index.js';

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
 * A reveal's moment as a card says it ("Revealed at 17:34") - in the viewer's own zone, the page's language, English
 * as the site writes it: 24 hours (en-GB, EventsPageDates::dateLocale() - the planned start above it reads the same).
 * `roundZone`: the zone the page names for the round (the watch page's "Planned start … Central European Time") - when
 * the viewer's own clock reads otherwise at that moment, the line names the viewer's zone the way an event's "your time"
 * does ("20:21 (Eastern Time)", events_index.js visitorTime()); the same wall clock = the time alone. `inZone`: the
 * locale's way of writing it (`compete.puzzle.time_in_zone`, ja with full-width brackets) - a string, or zoneWords()
 * with the next / previous day's ("04:00 next day (Japan Time)": the viewer's calendar day is another than the round's,
 * events_index.js visitorTime() `dayShift`). `viewerZone`: for tests, else this device's.
 */
export function revealClock(atMs, locale = undefined, roundZone = null, viewerZone = null, inZone = '%time% (%zone%)') {
    const written = dateLocale(locale);
    let text;

    try {
        // Two-digit hours like every time of the site ("06:22", events_index.js formatTime(), EventsPageDates::time())
        text = new Intl.DateTimeFormat(written, { hour: '2-digit', minute: '2-digit', ...(viewerZone ? { timeZone: viewerZone } : {}) }).format(new Date(atMs));
    } catch (e) {
        return '';
    }

    if (!roundZone) {
        return text;
    }

    let zone = viewerZone;

    try {
        zone ??= Intl.DateTimeFormat().resolvedOptions().timeZone;
    } catch (e) {
        return text;
    }

    const own = visitorTime(new Date(atMs).toISOString(), roundZone, written, zone);

    if (own === null) {
        return text;
    }

    // Another calendar day for the viewer than the round's: said, as an event's "your time" does ("04:00 next day")
    const words = typeof inZone === 'string' || inZone === null ? { same: inZone } : inZone;
    const pattern = (own.dayShift > 0 ? words.nextDay : (own.dayShift < 0 ? words.previousDay : null)) || words.same || '%time% (%zone%)';

    return String(pattern).replace('%time%', text).replace('%zone%', own.zone);
}

/**
 * The words revealClock() names a viewer's zone with, from a page's texts (`puzzle_time_in_zone*`,
 * `compete.puzzle.time_in_zone*`): the same day, the next day, the previous day
 */
export function zoneWords(texts) {
    return { same: texts?.puzzle_time_in_zone, nextDay: texts?.puzzle_time_in_zone_next_day, previousDay: texts?.puzzle_time_in_zone_previous_day };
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
