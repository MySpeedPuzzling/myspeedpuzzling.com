/**
 * The review of an online round, the parts that are arithmetic (docs/features/online-competitions/README.md §5.9) -
 * pure, no DOM, pinned by tests/online-review-harness.mjs:
 *
 * - a finish burst is ONE object, the frames one after another; its manifest `[{offset, length, captureMs}]` says
 *   where each JPEG lies and when it was captured on the synced clock (frame_buffer.js). frameSlices() turns it into
 *   the frames the scrubber shows - in capture order, only those that lie inside the object;
 * - the moment the reviewer settles on is a frame's capture time rounded to the millisecond (the server accepts only
 *   moments the phone recorded - GetOnlineEntryRecordedMoments); its source is `button` when it is a tap's own moment,
 *   `detection` when it is a finish candidate's (Phase 2), `reviewer` when the reviewer moved it; finishMoments() /
 *   nextMoment() = the taps and candidates in time, the `G` key's step;
 * - the official time of a moment: floor((moment − start) / 1000) s (round_state.js resultSeconds());
 * - summarize(): count, median, quartiles and IQR by linear interpolation between the closest ranks - the same numbers
 *   as the accuracy report's AccuracySummary (PHP), pinned by the same cases on both sides;
 * - reviewKey(): ↑/↓ participants, ←/→ frames, C confirm, G gap (next moment), U unfinished - never while the reviewer
 *   types.
 */

import { formatClock, resultSeconds } from './round_state.js';

export { resultSeconds };

/**
 * The frames of a burst object of `totalBytes` bytes (null: not known yet - every frame is taken), sorted by capture
 * time; a frame whose bytes lie outside the object, or without a usable capture time, is left out.
 *
 * @param {Array<{offset: number, length: number, captureMs: number}>} manifest
 * @param {number|null} totalBytes
 * @returns {Array<{index: number, offset: number, length: number, captureMs: number, momentMs: number}>}
 */
export function frameSlices(manifest, totalBytes = null) {
    if (!Array.isArray(manifest)) {
        return [];
    }

    const limit = Number.isFinite(totalBytes) && totalBytes >= 0 ? totalBytes : Infinity;
    const frames = manifest
        .filter((frame) => frame !== null && typeof frame === 'object'
            && Number.isInteger(frame.offset) && frame.offset >= 0
            && Number.isInteger(frame.length) && frame.length > 0
            && frame.offset + frame.length <= limit
            && Number.isFinite(frame.captureMs))
        .map((frame) => ({
            offset: frame.offset,
            length: frame.length,
            captureMs: frame.captureMs,
            momentMs: Math.round(frame.captureMs),
        }))
        .sort((a, b) => a.captureMs - b.captureMs || a.offset - b.offset);

    return frames.map((frame, index) => ({ index, ...frame }));
}

/**
 * The frame closest to a moment (the tap's moment when the burst opens) - the earlier one on a tie; -1 without frames.
 */
export function nearestFrame(frames, momentMs) {
    if (!Array.isArray(frames) || frames.length === 0 || !Number.isFinite(momentMs)) {
        return -1;
    }

    let best = 0;

    for (let index = 1; index < frames.length; index++) {
        if (Math.abs(frames[index].captureMs - momentMs) < Math.abs(frames[best].captureMs - momentMs)) {
            best = index;
        }
    }

    return best;
}

/**
 * One step through a list (frames, participants), clamped to it - never wrapping round.
 */
export function stepIndex(index, delta, count) {
    if (!Number.isInteger(count) || count <= 0) {
        return -1;
    }

    const from = Number.isInteger(index) && index >= 0 ? index : (delta >= 0 ? -1 : count);

    return Math.min(count - 1, Math.max(0, from + delta));
}

/**
 * What a confirmation sends for a moment: the moment in whole milliseconds and where it came from - `detection` when it
 * is the moment of one of the phone's finish candidates (raised hands it detected - Phase 2), `button` when it is the
 * moment of one of the participant's taps, else `reviewer` (a frame the reviewer picked). A moment that is both (a tap
 * and a candidate in the same millisecond) is the detection's: the review stood on the candidate.
 *
 * @param {number} momentMs
 * @param {Array<{momentMs: number}>} taps
 * @param {Array<{momentMs: number}>} [candidates]
 * @returns {{momentMs: number, source: 'button'|'detection'|'reviewer', pieces: null}|null}
 */
export function momentConfirmation(momentMs, taps = [], candidates = []) {
    if (!Number.isFinite(momentMs)) {
        return null;
    }

    const moment = Math.round(momentMs);
    const isAt = (list) => Array.isArray(list) && list.some((item) => item && item.momentMs === moment);
    let source = 'reviewer';

    if (isAt(candidates)) {
        source = 'detection';
    } else if (isAt(taps)) {
        source = 'button';
    }

    return { momentMs: moment, source, pieces: null };
}

/**
 * The finish moments of a participant the review steps through (README §5.9: the candidates with their photos, the
 * taps): every tap and every finish candidate, in time - `{kind: 'tap'|'candidate', id, momentMs, item}`, each kind
 * numbered from 1 in its own order (`number`); on the same millisecond the candidate first.
 *
 * @param {Array<{eventId: string, momentMs: number}>} taps
 * @param {Array<{eventId: string, momentMs: number}>} candidates
 */
export function finishMoments(taps = [], candidates = []) {
    const list = [];
    const add = (items, kind) => (Array.isArray(items) ? items : [])
        .filter((item) => item && typeof item.eventId === 'string' && Number.isFinite(item.momentMs))
        .forEach((item, index) => list.push({ kind, id: item.eventId, momentMs: item.momentMs, number: index + 1, item }));

    add(candidates, 'candidate');
    add(taps, 'tap');

    return list.sort((a, b) => a.momentMs - b.momentMs || (a.kind === b.kind ? 0 : (a.kind === 'candidate' ? -1 : 1)));
}

/**
 * The moment the review opens a participant on (the one above the green Confirm):
 * - the one it stood on (`keep`, a refresh in the background) - unless the participant went on from that tap meanwhile;
 * - what was confirmed - its tap or candidate (a candidate's own moment wins a tie), at the confirmed moment;
 * - what is suggested (with detection on the first candidate - its photo decides, G moves on);
 * - else the last one - never a tap the participant went on from ("Keep puzzling"): they puzzle still, nothing is offered
 *   to confirm.
 *
 * @param {object} input
 * @param {{confirmed?: object|null, suggestion?: object|null}} input.entry
 * @param {ReturnType<typeof finishMoments>} input.moments
 * @param {{tapId: string|null, momentMs: number|null, continued?: boolean}|null} [input.keep]
 * @returns {{id: string|null, momentMs: number|null}}  momentMs null: the moment's own
 */
export function openingMoment({ entry, moments, keep = null }) {
    const known = (id) => typeof id === 'string' && moments.some((moment) => moment.id === id);
    const wentOn = keep?.continued !== true && moments.some((moment) => moment.id === keep?.tapId && moment.item.continued === true);

    if (keep && known(keep.tapId) && !wentOn) {
        return { id: keep.tapId, momentMs: keep.momentMs };
    }

    const confirmedMs = entry?.confirmed?.momentMs;

    if (Number.isFinite(confirmedMs) && moments.length > 0) {
        return {
            id: moments.reduce((best, moment) => (Math.abs(moment.momentMs - confirmedMs) < Math.abs(best.momentMs - confirmedMs) ? moment : best)).id,
            momentMs: confirmedMs,
        };
    }

    for (const id of [entry?.suggestion?.candidateEventId, entry?.suggestion?.tapEventId]) {
        if (known(id)) {
            return { id, momentMs: null };
        }
    }

    const left = moments.filter((moment) => moment.item.continued !== true);

    return { id: left.length === 0 ? null : left[left.length - 1].id, momentMs: null };
}

/**
 * The moment after `id` among finishMoments() - the reviewer's `G` (the photo shows a gap: on to the next raise or tap).
 * Null at the last one, or when `id` is not among them.
 */
export function nextMoment(moments, id) {
    const index = (Array.isArray(moments) ? moments : []).findIndex((moment) => moment.id === id);

    return index === -1 || index + 1 >= moments.length ? null : moments[index + 1];
}

/**
 * What a confirmation sends for an unfinished puzzle: the pieces placed - a whole number from 1, below the puzzle's
 * piece count when it is known. Null when the text is no such number.
 *
 * @returns {{momentMs: null, source: 'reviewer', pieces: number}|null}
 */
export function piecesConfirmation(text, piecesTotal = null) {
    const value = String(text ?? '').trim();

    if (!/^\d{1,6}$/.test(value)) {
        return null;
    }

    const pieces = parseInt(value, 10);

    if (pieces < 1 || (Number.isInteger(piecesTotal) && piecesTotal > 0 && pieces >= piecesTotal)) {
        return null;
    }

    return { momentMs: null, source: 'reviewer', pieces };
}

/**
 * Pieces placed from a time-up report: as reported in "placed", the puzzle's pieces minus the report in "left" - null
 * when the measure or the piece count is not known (OnlineReviewAssessment::piecesPlaced(), PHP).
 */
export function piecesPlaced(measure, pieces, piecesTotal = null) {
    if (!Number.isInteger(pieces)) {
        return null;
    }

    if (measure === 'placed') {
        return pieces;
    }

    if (measure === 'left') {
        return Number.isInteger(piecesTotal) ? Math.max(0, piecesTotal - pieces) : null;
    }

    return null;
}

/**
 * A moment on the round's clock: HH:MM:SS.t (tenths, rounded down - the official time never rounds up). Before the
 * start: -HH:MM:SS.t.
 */
export function formatElapsed(ms) {
    if (!Number.isFinite(ms)) {
        return '';
    }

    const negative = ms < 0;
    const absolute = Math.abs(ms);
    const tenths = Math.floor(absolute / 100) % 10;

    return `${negative ? '-' : ''}${formatClock(absolute)}.${tenths}`;
}

/**
 * How much later something came - MM:SS, with hours only from an hour on
 */
export function formatDelay(ms) {
    const text = formatClock(ms);

    return text.startsWith('00:') ? text.slice(3) : text;
}

/**
 * An entry's events or photos split by run: this run's, and those of earlier runs (before a Reset or a countdown called
 * off - the server marks them `earlierRun`, OnlineEarlierRuns). The timeline shows the earlier ones apart, never mixed
 * into this run's moments.
 *
 * @template T
 * @param {Array<T>|null|undefined} items
 * @returns {{current: Array<T>, earlier: Array<T>}}
 */
export function splitByRun(items) {
    const current = [];
    const earlier = [];

    for (const item of items ?? []) {
        (item?.earlierRun === true ? earlier : current).push(item);
    }

    return { current, earlier };
}

/**
 * The round's own moments on an entry's timeline: the start, and once the round has ended the end - in a round with extra
 * time after the limit (docs/features/online-competitions/extra-time.md, the server's `round.extraEndsAtMs`) that end
 * is the limit, and the extra time's end follows once it has passed (a host's "End now" inside it included: the server
 * moves the end there). Text keys of review_texts.html.twig.
 *
 * @param {{status?: string, startedAtMs?: number|null, endsAtMs?: number|null, extraEndsAtMs?: number}|null} round
 * @param {number|null} asOfMs  when the server read the entry
 * @returns {Array<{atMs: number, key: string}>}
 */
export function roundMarks(round, asOfMs) {
    const marks = [];

    if (Number.isFinite(round?.startedAtMs)) {
        marks.push({ atMs: round.startedAtMs, key: 'timeline_start' });
    }

    if (round?.status !== 'ended' || !Number.isFinite(round?.endsAtMs)) {
        return marks;
    }

    if (!Number.isFinite(round.extraEndsAtMs)) {
        marks.push({ atMs: round.endsAtMs, key: 'timeline_end' });

        return marks;
    }

    marks.push({ atMs: round.endsAtMs, key: 'timeline_limit' });

    if (Number.isFinite(asOfMs) && asOfMs >= round.extraEndsAtMs) {
        marks.push({ atMs: round.extraEndsAtMs, key: 'timeline_extra_end' });
    }

    return marks;
}

/**
 * A `page.reloaded` event's line in the timeline (stream RP): "Page reloaded - gone for 00:00:02.3" (with tenths, like
 * the timeline's moments) when the phone knew how long the page was gone (`goneMs`), else "Page reloaded" - the text's
 * key and its parameters.
 *
 * @param {object|null} data   the event's data
 * @returns {{key: string, params: object}}
 */
export function reloadedLine(data) {
    const goneMs = data?.goneMs;

    return Number.isFinite(goneMs) && goneMs >= 0
        ? { key: 'event_page_reloaded_gone', params: { time: formatElapsed(goneMs) } }
        : { key: 'event_page_reloaded', params: {} };
}

/**
 * The reviewer's adjustment (confirmed − tap) in seconds with a sign and a tenth: "+0.4 s", "−1.2 s", "0.0 s".
 */
export function formatAdjustment(ms) {
    if (!Number.isFinite(ms)) {
        return '';
    }

    const tenths = Math.round(Math.abs(ms) / 100);
    const sign = tenths === 0 ? '' : (ms < 0 ? '−' : '+');

    return `${sign}${(tenths / 10).toFixed(1)} s`;
}

/**
 * A distribution in a few numbers - linear interpolation between the closest ranks ("type 7"), like AccuracySummary.
 *
 * @param {number[]} values
 * @returns {{count: number, median: number|null, q1: number|null, q3: number|null, iqr: number|null}}
 */
export function summarize(values) {
    const sorted = (Array.isArray(values) ? values : []).filter(Number.isFinite).sort((a, b) => a - b);

    if (sorted.length === 0) {
        return { count: 0, median: null, q1: null, q3: null, iqr: null };
    }

    const quantile = (p) => {
        const position = (sorted.length - 1) * p;
        const lower = Math.floor(position);
        const upper = Math.ceil(position);

        return sorted[lower] + (position - lower) * (sorted[upper] - sorted[lower]);
    };
    const q1 = quantile(0.25);
    const q3 = quantile(0.75);

    return { count: sorted.length, median: quantile(0.5), q1, q3, iqr: q3 - q1 };
}

/**
 * The review's keys: ↑/↓ the participants, ←/→ the frames, C confirm, G gap (the photo shows a gap - on to the next
 * moment), U unfinished. Nothing while the reviewer types (an input - but the frame slider, which takes ←/→ itself -, a
 * select, a text area, an editable element) or holds a modifier - the browser's own shortcuts stay.
 *
 * @param {{key: string, target?: {tagName?: string, isContentEditable?: boolean, type?: string}, ctrlKey?: boolean, metaKey?: boolean, altKey?: boolean}} event
 * @returns {'up'|'down'|'left'|'right'|'confirm'|'gap'|'unfinished'|null}
 */
export function reviewKey(event) {
    if (!event || event.ctrlKey || event.metaKey || event.altKey) {
        return null;
    }

    const target = event.target ?? null;
    const tag = typeof target?.tagName === 'string' ? target.tagName.toUpperCase() : '';

    if (target?.isContentEditable === true || tag === 'TEXTAREA' || tag === 'SELECT') {
        return null;
    }

    if (tag === 'INPUT') {
        // The frame slider steps through the frames with ←/→ itself; ↑/↓ and the letters stay the review's
        if (String(target.type ?? '').toLowerCase() !== 'range' || event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
            return null;
        }
    }

    switch (event.key) {
        case 'ArrowUp':
            return 'up';
        case 'ArrowDown':
            return 'down';
        case 'ArrowLeft':
            return 'left';
        case 'ArrowRight':
            return 'right';
        case 'c':
        case 'C':
            return 'confirm';
        case 'g':
        case 'G':
            return 'gap';
        case 'u':
        case 'U':
            return 'unfinished';
        default:
            return null;
    }
}

/**
 * The next row to look at after one is confirmed: the first one after `index` (wrapping round) that still needs a
 * look, else -1.
 *
 * @param {Array<{status: string}>} rows
 */
export function nextToReview(rows, index) {
    if (!Array.isArray(rows) || rows.length === 0) {
        return -1;
    }

    for (let step = 1; step <= rows.length; step++) {
        const candidate = ((Number.isInteger(index) ? index : -1) + step + rows.length) % rows.length;

        if (rows[candidate] && rows[candidate].status !== 'confirmed' && rows[candidate].status !== 'no_finish') {
            return candidate;
        }
    }

    return -1;
}

/**
 * The photos around a moment of this run - the last one taken before it and the first one from it on (null each:
 * none): what the camera saw before and after it moved to the other device (docs/features/online-competitions/venue.md
 * §4). Bursts are no single photo.
 *
 * @param {{kind: string, takenMs: number, earlierRun?: boolean}[]} media   the detail's evidence
 * @param {number} atMs
 * @returns {{before: object|null, after: object|null}}
 */
export function photosAround(media, atMs) {
    let before = null;
    let after = null;

    for (const item of Array.isArray(media) ? media : []) {
        if (item.kind === 'burst' || item.earlierRun === true || !Number.isFinite(item.takenMs)) {
            continue;
        }

        if (item.takenMs < atMs) {
            before = before === null || item.takenMs > before.takenMs ? item : before;
        } else {
            after = after === null || item.takenMs < after.takenMs ? item : after;
        }
    }

    return { before, after };
}

/**
 * Confirmed (by itself or by a person), and the official result removed at the results desk since: "Result removed", never
 * "Confirmed" or "Recorded automatically"
 */
export function resultRemoved(entry) {
    return entry?.status === 'confirmed' && (entry.official ?? null) === null;
}

/**
 * The line under the name: the official result now - or that there is none any more, without how it was confirmed
 *
 * @param {{status: string, official?: object|null, confirmed?: {source?: string}|null}} entry
 * @returns {{key: 'result_removed'|'no_result'|'official_now', source: string|null}}
 */
export function officialLine(entry) {
    if (resultRemoved(entry)) {
        return { key: 'result_removed', source: null };
    }

    return { key: (entry.official ?? null) === null ? 'no_result' : 'official_now', source: entry.confirmed?.source ?? null };
}

/**
 * Still to look at: a row nobody confirmed that has something to confirm (what nextToReview() stops at)
 *
 * @param {{status: string}} row
 */
export function isOpen(row) {
    return row !== null && typeof row === 'object' && row.status !== 'confirmed' && row.status !== 'no_finish';
}

/**
 * Something to check, not only to confirm: a flag, a result that came late and waits for a host, or no pictures
 * around the finish (those are flags too)
 *
 * @param {{status: string, flags?: Array, late?: {waiting?: boolean}|null}} row
 */
export function hasSomethingToCheck(row) {
    return isOpen(row) && ((Array.isArray(row.flags) && row.flags.length > 0) || row.late?.waiting === true);
}

/**
 * The review's order after reviewOrder() (the completeness check's): whoever has something to check first, then the
 * others still to confirm ("Needs a look", "Unfinished"), then the rest (no finish, confirmed) - each as they were; the
 * same order for the list, Previous / Next and the next one after Confirm. The order and the badges agree: a "Needs a
 * look" is never below a "No finish".
 *
 * @template T
 * @param {T[]} rows
 * @returns {T[]}
 */
export function checkFirst(rows) {
    const list = Array.isArray(rows) ? rows : [];
    const rank = (row) => (hasSomethingToCheck(row) ? 0 : (isOpen(row) ? 1 : 2));

    return list.map((row, index) => ({ row, index })).sort((a, b) => rank(a.row) - rank(b.row) || a.index - b.index).map(({ row }) => row);
}

/**
 * The filter the review opens on: "Needs a look" while somebody's finish waits for a look ("1 of 3", Next stays among
 * them), else everybody - one tap away either way. Everybody also when somebody outside "Needs a look" has something
 * to check (a late result waiting, a flag on an unfinished one): the filter would hide the one the order puts first.
 *
 * @param {Array<{status: string}>} entries
 * @returns {'needs_look'|'all'}
 */
export function initialFilter(entries) {
    const list = Array.isArray(entries) ? entries : [];

    if (list.some((entry) => entry?.status !== 'needs_look' && hasSomethingToCheck(entry))) {
        return 'all';
    }

    return list.some((entry) => entry?.status === 'needs_look') ? 'needs_look' : 'all';
}

/**
 * "1 with something to check, 8 to confirm" - of the rows still to look at
 *
 * @param {Array<{status: string}>} rows
 * @returns {{check: number, confirm: number, open: number}}
 */
export function lookAtCounts(rows) {
    const open = (Array.isArray(rows) ? rows : []).filter((row) => isOpen(row));
    const check = open.filter((row) => hasSomethingToCheck(row)).length;

    return { check, confirm: open.length - check, open: open.length };
}

/**
 * "1 of 2 confirmed": without a result a host removed since
 */
export function confirmedCount(rows) {
    return (Array.isArray(rows) ? rows : []).filter((row) => row.status === 'confirmed' && !resultRemoved(row)).length;
}

/**
 * The line over the list: what is left to look at - or that nothing is, and how many of the confirmed results a host
 * removed since ("Everything is confirmed" would not be true of those)
 *
 * @param {Array<{status: string, official?: object|null}>} rows
 * @returns {null|{key: string, parameters: object, removed: number}} null for an empty list
 */
export function lookLine(rows) {
    const list = Array.isArray(rows) ? rows : [];
    const counts = lookAtCounts(list);
    const removed = list.filter((row) => resultRemoved(row)).length;

    if (counts.open > 0) {
        return counts.check > 0
            ? { key: 'look_examine_confirm', parameters: { check: counts.check, confirm: counts.confirm }, removed }
            : { key: 'look_confirm', parameters: { confirm: counts.confirm }, removed };
    }

    if (list.length === 0) {
        return null;
    }

    return removed > 0 ? { key: 'look_done_removed', parameters: { count: removed }, removed } : { key: 'look_done', parameters: {}, removed };
}

/**
 * Which of the two confirmations is the one to press: the pieces once time was up without a finish, else the finish
 *
 * @param {{suggestion?: {kind?: string}|null, official?: object|null}} entry
 * @returns {'finish'|'unfinished'}
 */
export function mainConfirmation(entry) {
    if (Number.isInteger(entry?.official?.piecesPlaced)) {
        return 'unfinished';
    }

    return entry?.suggestion?.kind === 'unfinished' ? 'unfinished' : 'finish';
}
