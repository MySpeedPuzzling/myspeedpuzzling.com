// Runs the live board panel (assets/online/board_panel.js, venue-parts.md §2) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineBoardPanelScriptTest.php asserts every one is "ok": the order of the
// rows, a row whose person is missing (not drawn, the places keep their numbers), the own row, the running screen's
// last finishers, when the board is read (at once, a signal spread over 0-2 s, never closer than 3 s, every 20 s only
// without a live stream), the switch (off = no reads) and the names of somebody who joined after the last read of
// `people` (asked for within 10-15 s, a blocked person at most UNKNOWN_TRIES times). Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import {
    BoardReader,
    boardView,
    createBoardPanel,
    liveResultsOn,
    LOOK_AGAIN_MS,
    MIN_BETWEEN_READS_MS,
    SPREAD_MS,
    SWITCH_KEY,
    WITHOUT_STREAM_MS,
} from '../assets/online/board_panel.js';
import { registeredPanels } from '../assets/online/panels.js';
import { NET_MS, PeopleDirectory, UNKNOWN_TRIES, UNSEEN_DELAY_MS, UNSEEN_SPREAD_MS } from '../assets/online/people.js';

// ---- fakes

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            const id = next++;
            tasks.set(id, { at: now + Math.max(0, ms), task });

            return id;
        },
        clear: (id) => tasks.delete(id),
        pending: () => tasks.size,
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (due === undefined) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
                await flush();
            }

            now = until;
            await flush();
        },
    };
}

async function flush() {
    for (let i = 0; i < 5; i++) {
        await Promise.resolve();
    }
}

function fakeElement(doc, tag) {
    const listeners = {};
    const attributes = {};
    const classes = new Set();
    const element = {
        tagName: tag,
        ownerDocument: doc,
        children: [],
        hidden: false,
        type: '',
        _text: '',
        get textContent() {
            return this._text + this.children.map((child) => child.textContent).join('|');
        },
        set textContent(value) {
            this._text = String(value);
            this.children = [];
        },
        get className() {
            return [...classes].join(' ');
        },
        set className(value) {
            classes.clear();
            String(value).split(/\s+/).filter(Boolean).forEach((name) => classes.add(name));
        },
        classList: {
            toggle: (name, on) => (on ? classes.add(name) : classes.delete(name)),
            contains: (name) => classes.has(name),
        },
        setAttribute: (name, value) => { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        click: () => listeners.click?.(),
        append(...nodes) {
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this._text = '';
            this.children = [...nodes];
        },
        find(predicate) {
            if (predicate(this)) {
                return this;
            }

            for (const child of this.children) {
                const found = child.find?.(predicate);

                if (found) {
                    return found;
                }
            }

            return null;
        },
        findAll(predicate, out = []) {
            if (predicate(this)) {
                out.push(this);
            }

            this.children.forEach((child) => child.findAll?.(predicate, out));

            return out;
        },
    };

    return element;
}

function fakeDocument() {
    const doc = { createElement: (tag) => fakeElement(doc, tag) };

    return doc;
}

function memoryStorage(values = {}) {
    const data = new Map(Object.entries(values));

    return {
        getItem: (key) => data.get(key) ?? null,
        setItem: (key, value) => data.set(key, String(value)),
        data,
    };
}

const TEXTS = {
    board_title: 'Live results',
    board_hide: 'Hide',
    board_show: 'Show live results',
    board_off: 'Live results are off.',
    board_offline: 'No connection - your time is saved.',
    board_loading: 'Loading…',
    board_you: 'You',
    board_just_now: 'just now',
    board_waiting: 'waiting for the host',
};

const ME = '0190a000-0000-7000-8000-00000000000a';
const ID = (n) => `0190a000-0000-7000-8000-${String(n).padStart(12, '0')}`;

function directory(names) {
    const listeners = new Set();

    return {
        personById: (id) => (names[id] === undefined ? null : { id, name: names[id] }),
        onChange: (fn) => {
            listeners.add(fn);

            return () => listeners.delete(fn);
        },
        listeners,
    };
}

const ANSWER = {
    roundId: 'r1',
    status: 'running',
    counts: { total: 8, ready: 8, finished: 4, unfinished: 0, puzzling: 4 },
    rows: [
        { ids: [ID(1)], state: 'official', place: 1, seconds: 600, pieces: null },
        { ids: [ID(2)], state: 'official', place: 2, seconds: 640, pieces: null },
        { ids: [ID(3)], state: 'just_now', place: 3, seconds: 700, pieces: null },
        { ids: [ME], state: 'just_now', place: 4, seconds: 760, pieces: null },
        { ids: [ID(5)], state: 'waiting', place: null, seconds: 720, pieces: null },
    ],
};

function setUpPanel({ refresh = async () => 'ok', storage = memoryStorage(), names = { [ID(1)]: 'Anna', [ID(2)]: 'Ben', [ID(3)]: 'Cleo', [ME]: 'Me Myself', [ID(5)]: 'Eve' }, answers = [ANSWER], streamLive = true, timers = fakeTimers(), people = directory(names), result = () => null } = {}) {
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    const reads = [];
    const queue = [...answers];
    const panel = createBoardPanel({
        storage,
        readerOptions: { now: timers.now, random: () => 0.5, timers },
    });
    const context = {
        api: {
            board: async () => {
                reads.push(timers.now());
                const next = queue.length > 1 ? queue.shift() : queue[0];

                return next === 'offline' ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
        },
        t: (key) => TEXTS[key] ?? key,
        tc: (key, count) => `${count} ${key.replace('board_', '')}`,
        participantId: ME,
        refresh,
        result,
        people: () => people,
        streamLive: () => streamLive,
    };

    return { panel, element, context, timers, reads, people, storage };
}

const rowsOf = (element) => element.findAll((node) => node.tagName === 'li');
const textOf = (row) => row.children.map((child) => child.textContent).join(' / ');

// ---- scenarios

const scenarios = {
    'the module registers the board panel on the running screen and the screens after Done': () => {
        const board = registeredPanels().list().find((panel) => panel.name === 'board');
        assert.ok(board);
        assert.deepEqual([...board.screens].sort(), ['after', 'finished', 'running']);
    },

    'the rows keep the answer\'s order and places, a missing person is not drawn and the places around stay': () => {
        const names = { [ID(1)]: 'Anna', [ID(3)]: 'Cleo', [ME]: 'Me' };
        const view = boardView(ANSWER, { person: (id) => (names[id] ? { name: names[id] } : null), self: ME, full: true });
        assert.deepEqual(view.rows.map((row) => [row.names.join(), row.place]), [['Anna', 1], ['Cleo', 3], ['Me', 4]]);
        assert.equal(view.rows.find((row) => row.own).key, ME);
    },

    'a pair or team is one row, drawn only when every member may be named': () => {
        const answer = { ...ANSWER, rows: [{ ids: [ID(1), ID(2)], state: 'official', place: 1, seconds: 500, pieces: null }, { ids: [ID(3), ID(4)], state: 'official', place: 2, seconds: 600, pieces: null }] };
        const names = { [ID(1)]: 'Anna', [ID(2)]: 'Ben', [ID(3)]: 'Cleo' };
        const view = boardView(answer, { person: (id) => (names[id] ? { name: names[id] } : null), self: null, full: true });
        assert.deepEqual(view.rows.map((row) => row.names), [['Anna', 'Ben']]);
    },

    'the own row is drawn before the names came, without a name': () => {
        const view = boardView(ANSWER, { person: () => null, self: ME.toUpperCase(), full: true });
        assert.equal(view.rows.length, 1);
        assert.equal(view.rows[0].own, true);
        assert.deepEqual(view.rows[0].names, []);
        assert.equal(view.rows[0].place, 4);
    },

    'the running screen shows the last finishers and always the own row': () => {
        const rows = Array.from({ length: 9 }, (_, i) => ({ ids: [ID(i + 1)], state: 'official', place: i + 1, seconds: 100 + i * 10, pieces: null }));
        rows.push({ ids: [ME], state: 'official', place: 10, seconds: 50, pieces: null });
        const view = boardView({ ...ANSWER, rows }, { person: (id) => ({ name: id.slice(-2) }), self: ME, full: false, limit: 3 });
        assert.deepEqual(view.rows.map((row) => row.place), [7, 8, 9, 10]);
        assert.equal(view.rows.at(-1).own, true);
    },

    // Recorded before the round and accepted by a host (venue-parts.md §7): said only of an official result
    'an official result solved offline says so': async () => {
        const answer = {
            roundId: 'r1',
            status: 'ended',
            counts: { total: 2, ready: 1, finished: 2, unfinished: 0, puzzling: 0 },
            rows: [
                { ids: [ID(1)], state: 'official', place: 1, seconds: 600, pieces: null, solvedOffline: true },
                { ids: [ID(2)], state: 'official', place: 2, seconds: 700, pieces: null },
            ],
        };
        const { panel, element, context, timers } = setUpPanel({ answers: [answer] });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'ended' } }, { screen: 'finished' });
        await timers.advance(0);
        const rows = rowsOf(element);
        assert.match(textOf(rows[0]), /board_solved_offline/);
        assert.doesNotMatch(textOf(rows[1]), /board_solved_offline/);
    },

    // The extra time after the limit (docs/features/online-competitions/extra-time.md): the server ranks, the row says so
    'a result in the extra time is tagged, and while it runs the line counts who is still going': async () => {
        const answer = {
            roundId: 'r1',
            status: 'ended',
            counts: { total: 4, ready: 4, finished: 2, unfinished: 1, puzzling: 1, stillGoing: 1 },
            rows: [
                { ids: [ID(1)], state: 'official', place: 1, seconds: 600, pieces: null },
                { ids: [ID(2)], state: 'just_now', place: 2, seconds: 3700, pieces: null, inExtraTime: true },
                { ids: [ID(3)], state: 'unfinished', place: 3, seconds: null, pieces: 820 },
            ],
        };
        const view = boardView(answer, { person: (id) => ({ name: id.slice(-2) }), self: null, full: true });
        assert.deepEqual(view.rows.map((row) => row.inExtraTime), [false, true, false]);

        const { panel, element, context, timers } = setUpPanel({ answers: [answer] });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'ended' } }, { screen: 'finished' });
        await timers.advance(0);
        const rows = rowsOf(element);
        assert.match(textOf(rows[1]), /^2 \/ Ben\|just now\|board_extra_time \/ 01:01:40$/);
        assert.doesNotMatch(textOf(rows[0]), /board_extra_time/);
        assert.match(element.textContent, /2 finished, 1 still_going/);

        // After the extra time: no count of who is going any more
        const after = setUpPanel({ answers: [{ ...answer, counts: { total: 4, ready: 4, finished: 2, unfinished: 1, puzzling: 1 } }] });
        after.panel.mount(after.element, after.context);
        after.panel.update({ round: { id: 'r1', status: 'ended' } }, { screen: 'finished' });
        await after.timers.advance(0);
        assert.doesNotMatch(after.element.textContent, /still_going/);
        panel.unmount();
        after.panel.unmount();
    },

    'nothing to draw from an answer that is not one': () => {
        assert.deepEqual(boardView(null, { person: () => null, self: ME, full: true }).rows, []);
        assert.deepEqual(boardView({ rows: 'x' }, { person: () => null, self: ME, full: true }).rows, []);
    },

    'the panel reads at once, draws names as text, marks the own row and keeps the places': async () => {
        const names = { [ID(1)]: '<img src=x onerror=alert(1)>', [ID(3)]: 'Cleo', [ME]: 'Me Myself', [ID(5)]: 'Eve' };
        const { panel, element, context, timers, reads } = setUpPanel({ names });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'finished' });
        await timers.advance(0);
        assert.deepEqual(reads, [0]);
        const rows = rowsOf(element);
        assert.equal(rows.length, 4);
        assert.match(textOf(rows[0]), /^1 \/ <img src=x onerror=alert\(1\)> \/ 00:10:00$/);
        assert.match(textOf(rows[1]), /^3 \/ Cleo\|just now/);
        assert.ok(rows[2].classList.contains('is-own'));
        assert.match(textOf(rows[2]), /^4 \/ Me Myself\|You\|just now \/ 00:12:40$/);
        assert.match(textOf(rows[3]), /^– \/ Eve\|waiting for the host/);
        assert.match(element.textContent, /4 finished, 4 puzzling/);
        panel.unmount();
    },

    'a signal is read after a random wait within 2 s, never closer than 3 s to the last read': async () => {
        const { panel, element, context, timers, reads } = setUpPanel();
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(0);
        panel.received({ type: 'online.board', roundId: 'R1' });
        await timers.advance(SPREAD_MS);
        assert.deepEqual(reads, [0], 'within 3 s of the last read nothing is read');
        await timers.advance(MIN_BETWEEN_READS_MS - SPREAD_MS);
        assert.deepEqual(reads, [0, MIN_BETWEEN_READS_MS]);
        await timers.advance(10_000);
        panel.received({ type: 'online.board', roundId: 'r1' });
        await timers.advance(SPREAD_MS);
        assert.equal(reads.length, 3);
        assert.ok(reads[2] > 13_000 && reads[2] <= 13_000 + SPREAD_MS, `read at ${reads[2]}`);
        panel.received({ type: 'online.board', roundId: 'another' });
        panel.received({ type: 'online.people' });
        await timers.advance(5000);
        assert.equal(reads.length, 3, 'another round\'s signal or another message reads nothing');
        panel.unmount();
    },

    'many signals in a burst make one read': async () => {
        const { panel, element, context, timers, reads } = setUpPanel();
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(5000);

        for (let i = 0; i < 20; i++) {
            panel.received({ type: 'online.board', roundId: 'r1' });
        }

        await timers.advance(SPREAD_MS);
        assert.equal(reads.length, 2);
        panel.unmount();
    },

    'without a live stream the board is read every 20 s, with one never by itself': async () => {
        const without = setUpPanel({ streamLive: false });
        without.panel.mount(without.element, without.context);
        await without.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.deepEqual(without.reads, [0, WITHOUT_STREAM_MS, WITHOUT_STREAM_MS * 2, WITHOUT_STREAM_MS * 3]);
        without.panel.unmount();
        await without.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.equal(without.reads.length, 4, 'nothing after the board left the screen');
        assert.equal(without.timers.pending(), 0);

        const live = setUpPanel({ streamLive: true });
        live.panel.mount(live.element, live.context);
        await live.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.deepEqual(live.reads, [0]);
        live.panel.unmount();
    },

    'the switch is on by default, off = no panel rows, no reads and no names; on again reads': async () => {
        assert.equal(liveResultsOn(memoryStorage()), true);
        assert.equal(liveResultsOn(null), true);
        assert.equal(liveResultsOn({ getItem: () => { throw new Error('denied'); } }), true);

        const storage = memoryStorage({ [SWITCH_KEY]: 'off' });
        const { panel, element, context, timers, reads, people } = setUpPanel({ storage, streamLive: false });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        panel.received({ type: 'online.board', roundId: 'r1' });
        await timers.advance(WITHOUT_STREAM_MS * 2);
        assert.deepEqual(reads, []);
        assert.equal(people.listeners.size, 0);
        assert.equal(rowsOf(element).length, 0);
        assert.match(element.textContent, /Live results are off\./);

        const toggle = element.find((node) => node.tagName === 'button');
        assert.equal(toggle.getAttribute('aria-pressed'), 'false');
        toggle.click();
        await timers.advance(0);
        assert.equal(storage.data.get(SWITCH_KEY), 'on');
        assert.equal(reads.length, 1);
        assert.equal(rowsOf(element).length, 5);

        toggle.click();
        assert.equal(storage.data.get(SWITCH_KEY), 'off');
        await timers.advance(WITHOUT_STREAM_MS * 2);
        assert.equal(reads.length, 1);
        assert.equal(people.listeners.size, 0);
        panel.unmount();
    },

    'the own result entered by a host while the page still solves: the state is read at once - only by that page': async () => {
        const others = { ...ANSWER, rows: ANSWER.rows.filter((row) => !row.ids.includes(ME)) };
        const mine = { ...ANSWER, rows: ANSWER.rows.map((row) => (row.ids.includes(ME) ? { ...row, state: 'official' } : row)) };
        const ownSeconds = mine.rows.find((row) => row.ids.includes(ME)).seconds;
        const run = async (answers, kinds, screen = 'running') => {
            const timers = fakeTimers();
            const asked = [];
            const { panel, element, context, reads } = setUpPanel({
                answers,
                timers,
                result: () => ({ seconds: ownSeconds }),
                refresh: async () => {
                    asked.push(timers.now());
                    const kind = kinds.length > 1 ? kinds.shift() : kinds[0];

                    if (kind === 'finished') {
                        panel.update({ round: { id: 'r-1', status: 'running' } }, { screen: 'finished' });

                        return 'ok';
                    }

                    return kind;
                },
            });
            panel.mount(element, context);
            panel.update({ round: { id: 'r-1', status: 'running' } }, { screen });
            await timers.advance(0);
            const before = asked.length;
            panel.received({ type: 'online.board', roundId: 'r-1' });

            for (let i = 0; i < 40; i++) {
                await timers.advance(1000);
            }

            panel.unmount();

            return [before, asked, reads.length];
        };

        // Read with the board that shows it: 3 s is the board's own pace after its first read
        assert.deepEqual((await run([others, mine], ['finished'])).slice(0, 2), [0, [3000]]);
        assert.deepEqual((await run([others], ['ok']))[1], [], 'everybody else\'s page asks nothing');
        assert.deepEqual((await run([mine], ['ok'], 'finished'))[1], [], 'after Done their own time, recorded by itself, is no news');
        // A read that failed: again with the board, read now; one on its way before the result: once more a moment later -
        // the board itself read no more often by it
        assert.equal((await run([others, mine], ['offline', 'offline', 'offline', 'finished']))[1].length, 4, 'until it is read');
        assert.deepEqual((await run([others, mine], ['ok', 'finished']))[1], [3000, 3000 + LOOK_AGAIN_MS]);
        assert.deepEqual((await run([others, mine], ['ok'])).slice(1), [[3000, 3000 + LOOK_AGAIN_MS], 2]);
    },

    'a host corrects, takes back or changes the own result: the page reads the state where the board says another thing than it shows': async () => {
        const row = (state, seconds, pieces = null) => ({ ids: [ID(7), ME.toUpperCase()], state, place: null, seconds, pieces });
        const board = (own, didNotStart = []) => ({ ...ANSWER, rows: [...ANSWER.rows.filter((r) => !r.ids.includes(ME)), ...(own === null ? [] : [own])], didNotStart });
        // The server, a host's change after the first board: `now` = {board, decided, screen} - the page knows it only by reading
        const run = async ({ shown, now, lateReads = 0, streamLive = true, ended = false }) => {
            const timers = fakeTimers();
            const asked = [];
            let seconds = shown.own ?? null;
            let late = lateReads;
            const status = ended ? 'finished' : 'running';
            const adopt = (panel, { decided, screen, entry = {} }) => panel.update({ round: { id: 'r-1', status }, entry: decided === null ? entry : { decidedByPerson: decided } }, { screen });
            const page = setUpPanel({
                answers: [shown.board, now.board],
                timers,
                streamLive,
                result: () => (seconds === null ? null : { seconds }),
                refresh: async () => {
                    asked.push(timers.now());

                    if (late > 0) {
                        late -= 1;
                    } else {
                        seconds = now.own ?? null;
                        adopt(page.panel, now);
                    }

                    return 'ok';
                },
            });
            page.panel.mount(page.element, page.context);
            adopt(page.panel, shown);
            await timers.advance(0);
            assert.deepEqual(asked, [], 'the page shows what the board says');
            await timers.advance(9999);

            if (streamLive) {
                page.panel.received({ type: 'online.board', roundId: 'r-1' });
            }

            await timers.advance(60_000);
            page.panel.unmount();

            return asked;
        };
        const final = { board: board(row('official', 160)), decided: { seconds: 160 }, screen: 'finished' };
        const solving = { board: board(null), decided: null, screen: 'running' };
        const at = 9999 + SPREAD_MS * 0.5;

        assert.deepEqual(await run({ shown: final, now: solving }), [at], 'taken back: at once with the signal, once');
        assert.deepEqual(await run({ shown: final, now: solving, streamLive: false }), [WITHOUT_STREAM_MS], 'without a stream: with the ordinary read');
        assert.deepEqual(await run({ shown: final, now: solving, lateReads: 1 }), [at, at + LOOK_AGAIN_MS], 'a read that was too early: once more');
        assert.deepEqual(await run({ shown: final, now: { board: board(row('just_now', 150)), decided: null, screen: 'finished' } }), [at], 'taken back, their own Done stands');
        assert.deepEqual(await run({ shown: final, now: { board: board(row('just_now', 160)), decided: null, screen: 'finished' } }), [at], '...of the very same time');
        assert.deepEqual(await run({ shown: { ...final, screen: 'after' }, now: { ...solving, screen: 'timeup' }, ended: true }), [at], 'after the end: the server says what is shown');

        const states = {
            corrected: { board: board(row('official', 175)), decided: { seconds: 175 }, screen: 'finished' },
            unfinished: { board: board(row('official', null, 412)), decided: { piecesPlaced: 412 }, screen: 'finished' },
            'more pieces': { board: board(row('official', null, 430)), decided: { piecesPlaced: 430 }, screen: 'finished' },
            'did not start': { board: board(null, [ME]), decided: { didNotStart: true }, screen: 'finished' },
            solving,
            final,
            'own Done': { board: board(row('just_now', 150)), decided: null, screen: 'finished', own: 150 },
        };

        for (const [from, shown] of Object.entries(states)) {
            for (const [to, now] of Object.entries(states)) {
                // A Done is the page's own word, never the board's
                if (!(from === 'solving' && to === 'own Done')) {
                    assert.deepEqual(await run({ shown, now }), from === to || (from === 'own Done' && to === 'solving') ? [] : [at], `${from} -> ${to}`);
                }
            }
        }

        const done = states['own Done'];
        assert.deepEqual(await run({ shown: done, now: { ...done, board: board(row('official', 150)) } }), [], 'recorded by itself: the page asks for that on its own');
        assert.deepEqual(await run({ shown: done, now: { ...done, board: board(row('waiting', 148)) } }), [], 'nobody decided: the page says its own');
        assert.deepEqual(await run({ shown: done, now: final, streamLive: false }), [WITHOUT_STREAM_MS]);
        const unfinished = { board: board(row('unfinished', null, 412)), decided: null, screen: 'after' };
        assert.deepEqual(await run({ shown: unfinished, now: { ...unfinished, board: board(row('official', null, 412)) }, ended: true }), [], 'the pieces at time-up, recorded by itself: everybody\'s page at once otherwise');
        assert.deepEqual(await run({ shown: unfinished, now: { ...final, screen: 'after' }, ended: true }), [at], 'a host entered a time');

        // Recorded by itself and removed by a host: no row of theirs any more - asked once, not again once the page says so
        const recorded = { board: board(row('official', 150)), decided: null, screen: 'finished', own: 150, entry: { review: 'confirmed' } };
        const removed = { board: board(null), decided: null, screen: 'finished', entry: { review: 'confirmed', noResult: true } };
        assert.deepEqual(await run({ shown: recorded, now: removed }), [at]);
        assert.deepEqual(await run({ shown: recorded, now: removed, streamLive: false }), [WITHOUT_STREAM_MS]);
        assert.deepEqual(await run({ shown: removed, now: removed }), [], 'the page says it already');
        assert.deepEqual(await run({ shown: removed, now: final }), [at], 'a host typed one again');
        const pieces = { ...recorded, board: board(row('official', null, 412)), own: null, screen: 'after' };
        assert.deepEqual(await run({ shown: pieces, now: { ...removed, screen: 'after' }, ended: true }), [at], 'the pieces at time-up too');
    },

    'a failed read keeps the last rows and says the time is saved': async () => {
        const { panel, element, context, timers } = setUpPanel({ answers: [ANSWER, 'offline'], streamLive: false });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(0);
        await timers.advance(WITHOUT_STREAM_MS);
        assert.equal(rowsOf(element).length, 5);
        assert.match(element.textContent, /No connection - your time is saved\./);
        panel.unmount();
    },

    'a failed read is tried again after 3 s, 6 s… with a live stream too - the rows come back without a new signal': async () => {
        const later = { ...ANSWER, rows: ANSWER.rows.slice(0, 2) };
        const { panel, element, context, timers, reads } = setUpPanel({ answers: [ANSWER, 'offline', 'offline', later], streamLive: true });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(0);
        panel.received({ type: 'online.board', roundId: 'r1' });
        await timers.advance(60_000);
        const spread = SPREAD_MS * 0.5;
        assert.deepEqual(reads, [0, MIN_BETWEEN_READS_MS, MIN_BETWEEN_READS_MS * 2 + spread, MIN_BETWEEN_READS_MS * 4 + spread * 2]);
        assert.equal(rowsOf(element).length, 2, 'the newer answer is drawn');
        assert.doesNotMatch(element.textContent, /No connection/);
        panel.unmount();
    },

    'the page back (shown again, online again) reads the board again, spread and paced': async () => {
        const later = { ...ANSWER, rows: ANSWER.rows.slice(0, 3) };
        const { panel, element, context, timers, reads } = setUpPanel({ answers: [ANSWER, later], streamLive: true });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(30_000);
        assert.deepEqual(reads, [0], 'with a stream nothing by itself');
        panel.resumed();
        await timers.advance(SPREAD_MS);
        assert.deepEqual(reads, [0, 30_000 + SPREAD_MS * 0.5]);
        assert.equal(rowsOf(element).length, 3);
        // Again right after: held to 3 s after the last read
        panel.resumed();
        await timers.advance(SPREAD_MS * 0.25);
        assert.equal(reads.length, 2, 'never closer than 3 s');
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(reads.length, 3);
        assert.equal(reads[2] - reads[1], MIN_BETWEEN_READS_MS);
        panel.unmount();
    },

    'the names arriving redraw the board, unmount leaves the element empty and stops listening': async () => {
        const { panel, element, context, timers, people } = setUpPanel({ names: {} });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'after' });
        await timers.advance(0);
        assert.equal(rowsOf(element).length, 1, 'the own row only');
        assert.equal(people.listeners.size, 1);
        panel.unmount();
        assert.equal(element.children.length, 0);
        assert.equal(people.listeners.size, 0);
    },

    'the round ending reads the board again without a signal': async () => {
        const { panel, element, context, timers, reads } = setUpPanel();
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'running' });
        await timers.advance(10_000);
        panel.update({ round: { id: 'r1', status: 'stopped' } }, { screen: 'finished' });
        await timers.advance(SPREAD_MS);
        assert.equal(reads.length, 2);
        panel.unmount();
    },

    'somebody who joined after the last read of the names is asked for within 10-15 s and then drawn': async () => {
        const timers = fakeTimers();
        const known = [{ id: ID(1), name: 'Anna', video: null }, { id: ME, name: 'Me Myself', video: null }];
        const peopleReads = [];
        const people = new PeopleDirectory({
            load: async () => {
                peopleReads.push(timers.now());

                return { people: [...known], hosts: [], self: ME };
            },
            now: timers.now,
            random: () => 0.5,
            timers,
        });
        const answer = {
            ...ANSWER,
            rows: [
                { ids: [ID(1)], state: 'official', place: 1, seconds: 600, pieces: null },
                { ids: [ID(7)], state: 'just_now', place: 2, seconds: 650, pieces: null },
                { ids: [ME], state: 'just_now', place: 3, seconds: 700, pieces: null },
            ],
        };
        const { panel, element, context } = setUpPanel({ timers, people, answers: [answer] });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'finished' });
        await timers.advance(0);
        assert.deepEqual(peopleReads, [0], 'the names are read once at the start');
        assert.equal(rowsOf(element).length, 2, 'the newcomer is not drawn yet, the places stay');
        assert.match(textOf(rowsOf(element)[1]), /^3 \//);

        // The newcomer joined after that read: the next read of the names comes within 10-15 s, not after a minute
        known.push({ id: ID(7), name: 'Gil', video: null });
        await timers.advance(UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS);
        assert.equal(peopleReads.length, 2);
        assert.ok(peopleReads[1] >= UNSEEN_DELAY_MS && peopleReads[1] <= UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS, `read at ${peopleReads[1]}`);
        const rows = rowsOf(element);
        assert.equal(rows.length, 3);
        assert.match(textOf(rows[1]), /^2 \/ Gil\|just now/);

        // Known now: nothing more is asked for until the minute's net
        await timers.advance(NET_MS);
        assert.equal(peopleReads.length, 3);
        assert.equal(peopleReads[2], peopleReads[1] + NET_MS);
        panel.unmount();
    },

    'somebody the viewer may not see is asked for at most a few times, then the names are read once a minute only': async () => {
        const timers = fakeTimers();
        const peopleReads = [];
        const people = new PeopleDirectory({
            load: async () => {
                peopleReads.push(timers.now());

                return { people: [{ id: ME, name: 'Me Myself', video: null }], hosts: [], self: ME };
            },
            now: timers.now,
            random: () => 0.5,
            timers,
        });
        const answer = { ...ANSWER, rows: [{ ids: [ID(9)], state: 'official', place: 1, seconds: 600, pieces: null }, { ids: [ME], state: 'just_now', place: 2, seconds: 700, pieces: null }] };
        const { panel, element, context } = setUpPanel({ timers, people, answers: [answer] });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'finished' });
        await timers.advance(0);
        // Every redraw (a board read every 20 s here would be one too) asks again - the tries are per id, not per draw
        panel.received({ type: 'online.board', roundId: 'r1' });
        await timers.advance(3 * (UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS));
        await timers.advance(2 * NET_MS);
        // The first read, UNKNOWN_TRIES asks 10-15 s apart, then only the minute's net
        const gaps = peopleReads.slice(1).map((at, index) => at - peopleReads[index]);
        assert.ok(gaps.slice(0, UNKNOWN_TRIES).every((gap) => gap <= UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS), `reads at ${peopleReads.join(', ')}`);
        assert.ok(gaps.length > UNKNOWN_TRIES && gaps.slice(UNKNOWN_TRIES).every((gap) => gap === NET_MS), `reads at ${peopleReads.join(', ')}`);
        assert.equal(rowsOf(element).length, 1, 'only the own row');
        panel.unmount();
    },

    'nothing is asked for the names while they were never read, nor with the switch off': async () => {
        const asked = [];
        const people = { ...directory({}), state: () => 'loading', missedId: (id) => asked.push(id) };
        const { panel, element, context, timers } = setUpPanel({ people, storage: memoryStorage({ [SWITCH_KEY]: 'off' }) });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'finished' });
        await timers.advance(0);
        assert.deepEqual(asked, []);
        panel.unmount();

        const second = setUpPanel({ people });
        second.panel.mount(second.element, second.context);
        second.panel.update({ round: { id: 'r1', status: 'running' } }, { screen: 'finished' });
        await second.timers.advance(0);
        assert.deepEqual(asked, [], 'the first read answers for everybody anyway');
        second.panel.unmount();
    },

    'the reader stops for good': async () => {
        const timers = fakeTimers();
        const reads = [];
        const reader = new BoardReader({ load: async () => reads.push(timers.now()), onAnswer: () => {}, now: timers.now, random: () => 1, timers });
        reader.start();
        await timers.advance(0);
        reader.stop();
        reader.signal();
        await timers.advance(60_000);
        assert.deepEqual(reads, [0]);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results, null, 2));
