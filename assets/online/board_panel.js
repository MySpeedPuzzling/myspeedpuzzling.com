/**
 * The live results of the round on the compete page (docs/features/online-competitions/venue-parts.md §2 "Running",
 * "Window after Done", "Live results: what counts") - the first panel on the seam (panels.js).
 *
 * - **What it reads**: `GET /api/compete/{token}/board` (compete_api.js board(), src/Services/OnlineRounds/OnlineBoard.php):
 *   the same answer for everybody in the round, participant ids only - `{status, counts, rows: [{ids, state, place,
 *   seconds, pieces}]}`. Names come from `people` (context.people(), people.js - the page's one directory, shared with
 *   live video): **a row whose ids are not all in it is not drawn** (somebody the viewer blocked, with their pair or
 *   team), and the places around it keep their numbers. The viewer's own row is drawn even before the names came. Ids it
 *   does not know are asked for (people.js missedId(): one read within 10-15 s, at most 3 tries per id - somebody who
 *   joined after the last read of `people` appears then, a blocked person stops asking).
 * - **When**: at once when it mounts; on the data-free signal `online.board` (received()) after a random 0-SPREAD_MS,
 *   never more often than once per MIN_BETWEEN_READS_MS; without a live stream (context.streamLive()) every
 *   WITHOUT_STREAM_MS - only while it is mounted, i.e. on the screen. A failed read keeps the last answer and says "No
 *   connection - your time is saved" (the clock, Done and the undo work without any network).
 * - **The switch** "Live results" (default on, kept on the device - SWITCH_KEY, round_settings.js): off = the panel shows
 *   the switch only, reads nothing and listens to no names. Get ready has the same switch (settings_panel.js); the board
 *   keeps its own Hide / Show for the running screen.
 * - **Its newest answer** is lent to the window after Done (`boardShare`, result_panel.js: "3rd place so far") - the
 *   window never reads the board itself.
 * - **A host entered, corrected or took back the own result** (results desk): no push says so to one person, the board
 *   does - where it differs from what the page shows (boardDiffers()), the state is read at once (context.refresh();
 *   tellOwnResult()). Only that person's page asks. With the switch off nothing is read here: the page's own slow check
 *   does it (compete_flow.js deskPollMs()).
 * - **Where**: the running screen shows the last LAST_FINISHERS finishers (the longest times are the latest finishes -
 *   everybody started together) with place and time, "12 finished, 138 still puzzling" and the own row marked; the screen
 *   after Done (and the one after the round) shows everybody. Below the screen and its Finished button, the rows of the
 *   running screen in a box of fixed height: nothing moves under the puzzler's finger.
 * - Typed text (names) is set as textContent only. No DOM at import; the reading and the timers are injected
 *   (tests/online-board-harness.mjs).
 */

import { personDecision, resultSettled } from './compete_flow.js';
import { register } from './panels.js';
import { formatClock } from './round_state.js';
import { MIN_BETWEEN_READS_MS, PacedReader, SPREAD_MS, WITHOUT_STREAM_MS } from './paced_reader.js';
import { deviceStorage, saveSetting, settingOn, SETTINGS } from './round_settings.js';

// The board's reader is the panels' paced reader (paced_reader.js), its own name kept for its harness
export { PacedReader as BoardReader };

export const BOARD_MESSAGE = 'online.board';
// The "Live results" switch - the same one as on Get ready (round_settings.js)
export const SWITCH_KEY = SETTINGS.liveResults.key;
// The pacing every panel shares (paced_reader.js) - exported here as before
export { MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS };
export const LAST_FINISHERS = 5;
// The board and the page still differ on the own result after a read of the state: read once more this much later
export const LOOK_AGAIN_MS = 1500;
export const SCREENS = Object.freeze(['running', 'finished', 'after']);
// The screens that show everybody - the window after Done (and the one after the round)
const FULL_SCREENS = ['finished', 'after'];

const OFFICIAL = 'official';
const JUST_NOW = 'just_now';
const WAITING = 'waiting';
const UNFINISHED = 'unfinished';
// No row: named in the answer's `didNotStart`
const DID_NOT_START = 'did_not_start';

/**
 * The switch as the device keeps it - on unless it was turned off
 */
export function liveResultsOn(storage) {
    return settingOn(storage, 'liveResults');
}

export function saveLiveResults(storage, on) {
    saveSetting(storage, 'liveResults', on);
}

/**
 * The board's newest answer on this page - for the window after Done ("3rd place so far", result_panel.js), which never
 * reads the board itself. Null while the board does not read (not on its screens, the switch off).
 */
export function createBoardShare() {
    let answer = null;

    return {
        latest: () => answer,
        set: (next) => {
            answer = next;
        },
    };
}

export const boardShare = createBoardShare();

/**
 * The own row's place in a board answer: `{place, state, running}` - place null while it waits for a host (or the own
 * row is not there). Null without an answer or without the own row.
 */
export function ownPlace(answer, self) {
    if (answer === null || typeof answer !== 'object' || !Array.isArray(answer.rows) || typeof self !== 'string') {
        return null;
    }

    const me = self.toLowerCase();
    const row = answer.rows.find((candidate) => Array.isArray(candidate?.ids) && candidate.ids.some((id) => typeof id === 'string' && id.toLowerCase() === me)) ?? null;

    if (row === null) {
        return null;
    }

    return {
        place: Number.isInteger(row.place) && row.state !== WAITING ? row.place : null,
        state: typeof row.state === 'string' ? row.state : 'official',
        // "so far" while anybody may still come in before it: the round runs - or, for a finish IN the extra time, while
        // the extra time does (`counts.stillGoing` only then; extra-time.md). A finish within the limit is settled once
        // the limit passed: whoever finishes in the extra time ranks after it
        running: answer.status === 'running' || (row.inExtraTime === true && Number.isInteger(answer.counts?.stillGoing)),
    };
}

/**
 * What the board says of the own result - null without one (still solving)
 *
 * @returns {{state: string, seconds?: number|null, pieces?: number|null}|null}
 */
export function ownResult(answer, self) {
    const me = typeof self === 'string' ? self.toLowerCase() : null;
    const mine = (ids) => Array.isArray(ids) && ids.some((id) => typeof id === 'string' && id.toLowerCase() === me);

    if (me === null || !Array.isArray(answer?.rows)) {
        return null;
    }

    const row = answer.rows.find((candidate) => mine(candidate?.ids));

    if (row !== undefined) {
        return { state: row.state ?? '', seconds: row.seconds ?? null, pieces: row.pieces ?? null };
    }

    return mine(answer.didNotStart) ? { state: DID_NOT_START } : null;
}

/**
 * Whether the board says another thing of the own result than the page shows - then the page's state is out of date:
 * - the page solves, the board has a result of theirs (a host entered it);
 * - the page shows its own Done (`seconds`, the time on the screen - context.result()), the board an official result that is
 *   not that time, or "did not start" (a host entered it). The own time recorded by itself is no news, and one that still
 *   waits is the page's own word - but a result the page says is recorded (`recorded`) and the board has no row of was
 *   removed by a host;
 * - the page shows a person's decision (`decision`, compete_flow.js personDecision()), the board another one or none
 *   (taken back, corrected).
 */
export function boardDiffers(own, { screen, decision, seconds = null, recorded = false }) {
    if (decision === null) {
        if (screen === 'running') {
            return own !== null;
        }

        if (own === null) {
            return recorded;
        }

        return own.state === DID_NOT_START || (own.state === OFFICIAL && own.seconds !== seconds);
    }

    if (decision.didNotStart === true) {
        return own?.state !== DID_NOT_START;
    }

    return own?.state !== OFFICIAL
        || own.seconds !== (decision.seconds ?? null)
        || own.pieces !== (decision.piecesPlaced ?? null);
}

/**
 * What the board draws from an answer: the rows it may name, in the answer's order (places, then the waiting ones by
 * time, then the pieces).
 *
 * @param {object|null} answer   the board's answer
 * @param {object} options
 * @param {function(string): ({name: string}|null)} options.person   people.js personById()
 * @param {string|null} options.self   the link's participant id
 * @param {boolean} options.full   everybody (after Done) - else the last finishers and the own row
 * @param {number} [options.limit]
 * @returns {{rows: Array<{key: string, own: boolean, names: string[], card: string|null, following: boolean, state: string, place: number|null, seconds: number|null, pieces: number|null}>, counts: object|null, status: string|null, unknownIds: string[]}}
 */
export function boardView(answer, { person, self, full, limit = LAST_FINISHERS }) {
    if (answer === null || typeof answer !== 'object' || !Array.isArray(answer.rows)) {
        return { rows: [], counts: null, status: null, unknownIds: [] };
    }

    const me = typeof self === 'string' ? self.toLowerCase() : null;
    const drawn = [];
    const unknownIds = new Set();

    for (const row of answer.rows) {
        const ids = Array.isArray(row?.ids) ? row.ids.filter((id) => typeof id === 'string').map((id) => id.toLowerCase()) : [];

        if (ids.length === 0) {
            continue;
        }

        const own = me !== null && ids.includes(me);
        const people = ids.map((id) => person(id));
        ids.forEach((id, index) => {
            if (id !== me && (people[index] === null || typeof people[index]?.name !== 'string')) {
                unknownIds.add(id);
            }
        });

        // Somebody this viewer may not see (blocked, with their pair or team): the row is not drawn, the places stay
        if (!own && people.some((found) => found === null || typeof found?.name !== 'string')) {
            continue;
        }

        drawn.push({
            key: ids.join(','),
            own,
            names: people.filter((found) => typeof found?.name === 'string').map((found) => found.name),
            // A solo row of somebody with a card opens it (player_card.js, venue-parts.md §1); a heart for whom the viewer follows
            card: ids.length === 1 && !own && people[0]?.card === true ? ids[0] : null,
            following: !own && people.some((found) => found?.following === true),
            state: typeof row.state === 'string' ? row.state : 'official',
            place: Number.isInteger(row.place) ? row.place : null,
            seconds: Number.isInteger(row.seconds) ? row.seconds : null,
            pieces: Number.isInteger(row.pieces) ? row.pieces : null,
            // In the extra time after the limit (extra-time.md) - the board ranks it already, the row says so
            inExtraTime: row.inExtraTime === true,
            // Recorded before the round and checked by a host (venue-parts.md §7) - official ones only
            solvedOffline: row.solvedOffline === true,
        });
    }

    const counts = answer.counts !== null && typeof answer.counts === 'object' ? answer.counts : null;
    const status = typeof answer.status === 'string' ? answer.status : null;

    if (full) {
        return { rows: drawn, counts, status, unknownIds: [...unknownIds] };
    }

    // The last finishers: the longest times are the latest finishes (everybody started together) - shown in board order
    const timed = drawn.filter((row) => row.seconds !== null);
    const latest = new Set([...timed].sort((a, b) => b.seconds - a.seconds).slice(0, limit).map((row) => row.key));
    const ownRow = drawn.find((row) => row.own) ?? null;

    if (ownRow !== null && !latest.has(ownRow.key)) {
        latest.add(ownRow.key);
    }

    return { rows: drawn.filter((row) => latest.has(row.key)), counts, status, unknownIds: [...unknownIds] };
}

/**
 * One row of live results: place, names (as text), "You" / "just now" / "waiting for the host", the time or the pieces.
 * Shared with the practice's local results (practice_panel.js), so both look alike.
 *
 * @param {Document} doc
 * @param {{own: boolean, names: string[], state: string, place: number|null, seconds: number|null, pieces: number|null}} row   boardView()
 * @param {{t: function, tc: function}} context   the panel's context - its texts need board_you, board_just_now,
 *        board_waiting, board_pieces
 */
export function drawBoardRow(doc, row, context) {
    const item = doc.createElement('li');
    item.className = `compete-board__row${row.own ? ' is-own' : ''}${row.state === WAITING ? ' is-waiting' : ''}`;

    const place = doc.createElement('span');
    place.className = 'compete-board__place';
    place.textContent = row.place === null ? '–' : String(row.place);

    const who = doc.createElement('span');
    who.className = 'compete-board__who';
    const name = doc.createElement('span');
    name.className = 'compete-board__name';
    name.textContent = row.names.length > 0 ? row.names.join(', ') : context.t('board_you');
    who.append(name);

    if (typeof row.card === 'string') {
        name.setAttribute('data-person-card', row.card);
        name.setAttribute('role', 'button');
        name.setAttribute('tabindex', '0');
    }

    if (row.following === true) {
        const heart = doc.createElement('i');
        heart.className = 'bi bi-heart-fill compete-board__following';
        heart.setAttribute('aria-hidden', 'true');
        who.append(heart);
    }

    // The own row says "You" (as its name until the names came), every row what its time still waits for
    const tags = [];

    if (row.own && row.names.length > 0) {
        tags.push(context.t('board_you'));
    }

    if (row.state === JUST_NOW) {
        tags.push(context.t('board_just_now'));
    } else if (row.state === WAITING) {
        tags.push(context.t('board_waiting'));
    }

    if (row.inExtraTime === true) {
        tags.push(context.t('board_extra_time'));
    }

    if (row.solvedOffline === true) {
        tags.push(context.t('board_solved_offline'));
    }

    for (const text of tags) {
        const note = doc.createElement('span');
        note.className = 'compete-board__tag';
        note.textContent = text;
        who.append(note);
    }

    const time = doc.createElement('span');
    time.className = `compete-board__time${row.state === UNFINISHED || (row.seconds === null && row.pieces !== null) ? ' is-pieces' : ''}`;

    if (row.seconds !== null) {
        time.textContent = formatClock(row.seconds * 1000);
    } else {
        time.textContent = row.pieces !== null ? context.tc('board_pieces', row.pieces, { '%count%': row.pieces }) : '';
    }

    item.append(place, who, time);

    return item;
}

/**
 * The panel itself - created per mount
 */
export function createBoardPanel({ storage = deviceStorage(), readerOptions = {}, share = boardShare } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let people = null;
    let offPeople = null;
    let answer = null;
    let failing = false;
    let screen = null;
    let roundId = null;
    // The round that is next, while the page stays with one that is over
    let nextId = null;
    let roundStatus = null;
    let on = true;
    let parts = null;
    let decision = null;
    let recorded = false;
    // What the state was already read for: the board's word against the page's
    let toldFor = null;
    let lookAgain = null;
    const timers = readerOptions.timers ?? { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) };

    const difference = () => {
        const own = ownResult(answer, context?.participantId);

        return boardDiffers(own, { screen, decision, seconds: context?.result?.()?.seconds ?? null, recorded }) ? JSON.stringify([own, decision]) : null;
    };

    // A host entered, corrected or took back this person's result: the state says it all. Read once per difference; one
    // that failed again with the next board (read now), one that was on its way before the change once more a moment later
    const tellOwnResult = async () => {
        const key = difference();

        if (key === null || key === toldFor) {
            toldFor = key;

            return;
        }

        toldFor = key;
        const readIn = reader;
        const stillDiffers = () => reader !== null && reader === readIn && toldFor === key && difference() === key;
        let read = null;

        try {
            read = await context.refresh?.();
        } catch (e) {
            // As one that failed
        }

        if (!stillDiffers()) {
            return;
        }

        if (read !== 'ok') {
            toldFor = null;
            reader.signal();

            return;
        }

        timers.clear(lookAgain);
        lookAgain = timers.set(() => {
            if (stillDiffers()) {
                context.refresh?.()?.catch?.(() => {});
            }
        }, LOOK_AGAIN_MS);
    };

    const build = () => {
        const doc = element.ownerDocument;
        const make = (tag, className) => {
            const node = doc.createElement(tag);
            node.className = className;

            return node;
        };

        const card = make('section', 'compete-board');
        const head = make('div', 'compete-board__head');
        const title = make('h2', 'compete-board__title');
        title.textContent = context.t('board_title');
        const toggle = make('button', 'compete-board__switch');
        toggle.type = 'button';
        toggle.addEventListener('click', () => switchTo(!on));
        head.append(title, toggle);
        const line = make('p', 'compete-board__line');
        line.setAttribute('role', 'status');
        const list = make('ol', 'compete-board__rows');
        card.append(head, line, list);
        element.replaceChildren(card);

        return { card, toggle, line, list };
    };

    const listenToPeople = () => {
        people = typeof context.people === 'function' ? context.people() : null;
        offPeople = people?.onChange?.(() => draw()) ?? null;
    };

    const startReading = () => {
        listenToPeople();
        reader = new PacedReader({
            load: async () => {
                const read = await context.api.board();

                return read?.kind === 'ok' ? read.data : null;
            },
            onAnswer: (read) => {
                // The link is at the next round already, the page goes on in a moment: the results here stay
                if (nextId !== null && String(read?.roundId ?? '').toLowerCase() === nextId) {
                    return;
                }

                if (read !== null && typeof read === 'object' && Array.isArray(read.rows)) {
                    answer = read;
                    failing = false;
                    share.set(read);
                    tellOwnResult();
                } else {
                    failing = true;
                }

                draw();
            },
            streamLive: () => context.streamLive?.() === true,
            ...readerOptions,
        });
        reader.start();
    };

    const stopReading = () => {
        reader?.stop();
        reader = null;
        timers.clear(lookAgain);
        lookAgain = null;
        share.set(null);
        offPeople?.();
        offPeople = null;
        people = null;
    };

    const switchTo = (wanted) => {
        on = wanted;
        saveLiveResults(storage, on);

        if (on) {
            startReading();
        } else {
            stopReading();
        }

        draw();
    };

    const rowElement = (row) => drawBoardRow(element.ownerDocument, row, context);

    const draw = () => {
        if (element === null || parts === null) {
            return;
        }

        const full = FULL_SCREENS.includes(screen);
        parts.card.classList.toggle('is-off', !on);
        parts.card.classList.toggle('is-full', full);
        parts.toggle.textContent = on ? context.t('board_hide') : context.t('board_show');
        parts.toggle.setAttribute('aria-pressed', on ? 'true' : 'false');

        if (!on) {
            parts.line.textContent = context.t('board_off');
            parts.list.replaceChildren();
            parts.list.hidden = true;

            return;
        }

        parts.list.hidden = false;
        const view = boardView(answer, {
            person: (id) => people?.personById?.(id) ?? null,
            self: context.participantId ?? null,
            full,
        });
        const counts = view.counts;
        let line = '';

        if (failing) {
            line = context.t('board_offline');
        } else if (answer === null) {
            line = context.t('board_loading');
        } else if (counts !== null && view.status === 'running') {
            line = `${context.tc('board_finished', counts.finished ?? 0, { '%count%': counts.finished ?? 0 })}, ${context.tc('board_puzzling', counts.puzzling ?? 0, { '%count%': counts.puzzling ?? 0 })}`;
        } else if (counts !== null && Number.isInteger(counts.stillGoing)) {
            // The extra time after the limit runs (extra-time.md): the round is over, not everybody is
            line = `${context.tc('board_finished', counts.finished ?? 0, { '%count%': counts.finished ?? 0 })}, ${context.tc('board_still_going', counts.stillGoing, { '%count%': counts.stillGoing })}`;
        } else if (counts !== null) {
            line = context.tc('board_finished', counts.finished ?? 0, { '%count%': counts.finished ?? 0 });
        }

        parts.line.textContent = line;
        parts.list.replaceChildren(...view.rows.map(rowElement));

        // Somebody the names do not know yet (joined after the last read) - or blocked: asked for a few times, then not
        if (people !== null && typeof people.missedId === 'function' && typeof people.state === 'function' && people.state() !== 'loading') {
            view.unknownIds.forEach((id) => people.missedId(id));
        }
    };

    return {
        name: 'board',
        screens: [...SCREENS],

        mount(mountElement, panelContext) {
            element = mountElement;
            context = panelContext;
            on = liveResultsOn(storage);
            parts = build();

            if (on) {
                startReading();
            }

            draw();
        },

        update(state, { screen: shown }) {
            const changedScreen = shown !== screen;
            const previousScreen = screen;
            screen = shown;
            decision = personDecision(state);
            recorded = resultSettled(state, null);
            const round = state?.round ?? null;
            const nextRoundId = typeof round?.id === 'string' ? round.id.toLowerCase() : null;
            const nextStatus = typeof round?.status === 'string' ? round.status : null;
            nextId = typeof state?.nextRound?.id === 'string' ? state.nextRound.id.toLowerCase() : null;

            // Another round, or the round ended: what the board says moved without a signal
            if (reader !== null && roundId !== null && (nextRoundId !== roundId || nextStatus !== roundStatus)) {
                if (nextRoundId !== roundId) {
                    toldFor = null;
                    answer = null;
                    share.set(null);
                }

                reader.signal();
            }

            roundId = nextRoundId;
            roundStatus = nextStatus;

            if (changedScreen) {
                // Done tapped, or the time-up: what the board says moved, whatever the state passed on knows (spread)
                if (reader !== null && previousScreen !== null) {
                    reader.signal();
                }

                draw();
            }
        },

        // The page is back (shown again, online again - panels.js resumed()): read again, spread
        resumed() {
            reader?.resume();
        },

        received(data) {
            if (data?.type === BOARD_MESSAGE && reader !== null && (roundId === null || String(data.roundId ?? '').toLowerCase() === roundId)) {
                reader.signal();
            }
        },

        unmount() {
            stopReading();
            element?.replaceChildren();
            element = null;
            context = null;
            parts = null;
            answer = null;
            failing = false;
            toldFor = null;
            decision = null;
            screen = null;
            roundId = null;
            roundStatus = null;
        },
    };
}

register(createBoardPanel());
