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
 * - **The switch** "Live results" (default on, kept on the device - SWITCH_KEY): off = the panel shows the switch only,
 *   reads nothing and listens to no names. "Get ready" (§2) is not built yet, so the switch sits on the board itself.
 * - **Where**: the running screen shows the last LAST_FINISHERS finishers (the longest times are the latest finishes -
 *   everybody started together) with place and time, "12 finished, 138 still puzzling" and the own row marked; the screen
 *   after Done (and the one after the round) shows everybody. Below the screen and its Finished button, the rows of the
 *   running screen in a box of fixed height: nothing moves under the puzzler's finger.
 * - Typed text (names) is set as textContent only. No DOM at import; the reading and the timers are injected
 *   (tests/online-board-harness.mjs).
 */

import { register } from './panels.js';
import { formatClock } from './round_state.js';

export const BOARD_MESSAGE = 'online.board';
export const SWITCH_KEY = 'msp:compete:live-results';
export const SPREAD_MS = 2000;
export const MIN_BETWEEN_READS_MS = 3000;
export const WITHOUT_STREAM_MS = 20_000;
export const LAST_FINISHERS = 5;
export const SCREENS = Object.freeze(['running', 'finished', 'after']);
// The screens that show everybody - the window after Done (and the one after the round)
const FULL_SCREENS = ['finished', 'after'];

const JUST_NOW = 'just_now';
const WAITING = 'waiting';
const UNFINISHED = 'unfinished';

/**
 * The switch as the device keeps it - on unless it was turned off
 */
export function liveResultsOn(storage) {
    try {
        return storage?.getItem?.(SWITCH_KEY) !== 'off';
    } catch (e) {
        return true;
    }
}

export function saveLiveResults(storage, on) {
    try {
        storage?.setItem?.(SWITCH_KEY, on ? 'on' : 'off');
    } catch (e) {
        // A private window without storage: the switch holds for this page
    }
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
 * @returns {{rows: Array<{key: string, own: boolean, names: string[], state: string, place: number|null, seconds: number|null, pieces: number|null}>, counts: object|null, status: string|null, unknownIds: string[]}}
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
            state: typeof row.state === 'string' ? row.state : 'official',
            place: Number.isInteger(row.place) ? row.place : null,
            seconds: Number.isInteger(row.seconds) ? row.seconds : null,
            pieces: Number.isInteger(row.pieces) ? row.pieces : null,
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
 * When the board is read: at once, on a signal (spread), never closer than MIN_BETWEEN_READS_MS, and every
 * WITHOUT_STREAM_MS while the page has no live stream. Reads only between start() and stop().
 */
export class BoardReader {
    constructor({
        load,
        onAnswer,
        streamLive = () => false,
        now = () => Date.now(),
        random = Math.random,
        timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) },
    }) {
        this.load = load;
        this.onAnswer = onAnswer;
        this.streamLive = streamLive;
        this.now = now;
        this.random = random;
        this.timers = timers;
        this.running = false;
        this.reading = false;
        this.again = false;
        this.timer = null;
        this.dueAt = null;
        this.pollTimer = null;
        this.startedAt = null;
    }

    start() {
        if (this.running) {
            return;
        }

        this.running = true;
        this.ask(0);
    }

    stop() {
        this.running = false;
        this.timers.clear(this.timer);
        this.timers.clear(this.pollTimer);
        this.timer = null;
        this.pollTimer = null;
        this.dueAt = null;
    }

    /**
     * The `online.board` signal: read within SPREAD_MS, so a hall does not ask at one moment
     */
    signal() {
        if (this.reading) {
            this.again = true;

            return;
        }

        this.ask(this.random() * SPREAD_MS);
    }

    ask(delayMs) {
        if (!this.running) {
            return;
        }

        const earliest = this.startedAt === null ? 0 : this.startedAt + MIN_BETWEEN_READS_MS;
        const dueAt = Math.max(this.now() + delayMs, earliest);

        if (this.dueAt !== null && this.dueAt <= dueAt) {
            return;
        }

        this.timers.clear(this.timer);
        this.dueAt = dueAt;
        this.timer = this.timers.set(() => {
            this.timer = null;
            this.dueAt = null;
            this.read();
        }, dueAt - this.now());
    }

    async read() {
        if (!this.running) {
            return;
        }

        if (this.reading) {
            this.again = true;

            return;
        }

        this.reading = true;
        this.again = false;
        this.startedAt = this.now();
        let answer = null;

        try {
            answer = await this.load();
        } catch (e) {
            answer = null;
        }

        this.reading = false;

        if (!this.running) {
            return;
        }

        try {
            this.onAnswer(answer);
        } catch (e) {
            // Drawing must never stop the reading
        }

        if (this.again) {
            this.ask(0);
        }

        this.poll();
    }

    // Without a live stream nothing tells the page - it asks every WITHOUT_STREAM_MS while it is on the screen
    poll() {
        this.timers.clear(this.pollTimer);
        this.pollTimer = this.timers.set(() => {
            this.pollTimer = null;

            if (!this.running) {
                return;
            }

            if (this.streamLive()) {
                this.poll();
            } else {
                this.ask(0);
            }
        }, WITHOUT_STREAM_MS);
    }
}

/**
 * The panel itself - created per mount
 */
export function createBoardPanel({ storage = globalThis.localStorage ?? null, readerOptions = {} } = {}) {
    let element = null;
    let context = null;
    let reader = null;
    let people = null;
    let offPeople = null;
    let answer = null;
    let failing = false;
    let screen = null;
    let roundId = null;
    let roundStatus = null;
    let on = true;
    let parts = null;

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
        reader = new BoardReader({
            load: async () => {
                const read = await context.api.board();

                return read?.kind === 'ok' ? read.data : null;
            },
            onAnswer: (read) => {
                if (read !== null && typeof read === 'object' && Array.isArray(read.rows)) {
                    answer = read;
                    failing = false;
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

    const timeOf = (row) => {
        if (row.seconds !== null) {
            return formatClock(row.seconds * 1000);
        }

        return row.pieces !== null ? context.tc('board_pieces', row.pieces, { '%count%': row.pieces }) : '';
    };

    const rowElement = (row) => {
        const doc = element.ownerDocument;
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

        for (const text of tags) {
            const note = doc.createElement('span');
            note.className = 'compete-board__tag';
            note.textContent = text;
            who.append(note);
        }

        const time = doc.createElement('span');
        time.className = `compete-board__time${row.state === UNFINISHED || (row.seconds === null && row.pieces !== null) ? ' is-pieces' : ''}`;
        time.textContent = timeOf(row);

        item.append(place, who, time);

        return item;
    };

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
            const round = state?.round ?? null;
            const nextRoundId = typeof round?.id === 'string' ? round.id.toLowerCase() : null;
            const nextStatus = typeof round?.status === 'string' ? round.status : null;

            // Another round, or the round ended: what the board says moved without a signal
            if (reader !== null && roundId !== null && (nextRoundId !== roundId || nextStatus !== roundStatus)) {
                if (nextRoundId !== roundId) {
                    answer = null;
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
            screen = null;
            roundId = null;
            roundStatus = null;
        },
    };
}

register(createBoardPanel());
