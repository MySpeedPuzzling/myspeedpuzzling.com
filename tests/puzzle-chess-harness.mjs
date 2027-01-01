// The rules, the clock, the words and the storage of puzzle chess (assets/puzzle_chess/) without a page, as {scenario: "ok" | error}
// for tests/PuzzleChessScriptTest.php.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { isPlayable, isShownTo, limitsOf, newGame, standingOf, withEntry } from '../assets/puzzle_chess/game.js';
import { forgetGame, keepGame, KEY, readGame } from '../assets/puzzle_chess/kept_game.js';
import { askForCopy } from '../assets/puzzle_chess/offline_copy.js';
import { isTooOld, sendGame } from '../assets/puzzle_chess/send_game.js';
import { Stretch } from '../assets/puzzle_chess/stretch.js';
import { clockText, faces, limitText } from '../assets/puzzle_chess/words.js';

const s = (seconds) => seconds * 1000;
const list = (entries, limits) => standingOf({ limits, entries: entries.map((entry, step) => ({ step, by: null, atMs: 0, ...entry })) });
const start = (side) => ({ type: 'start', side });
const turn = (side, seconds) => ({ type: 'turn', side, tookMs: s(seconds) });
const pause = (seconds) => ({ type: 'pause', tookMs: s(seconds) });
const go = { type: 'go' };
const finish = { type: 'finish' };
const side = (name, limitMs = null) => ({ people: name === '' ? [] : [{ playerId: null, name }], limitMs });
const texts = {
    i_begin: 'I begin', how: 'How', you_begin: 'You begin', starts_when: 'when %name% taps', tap_to_start: 'Tap to start', first_piece: '%name% first',
    your_turn: 'Your turn', your_turn_keys: 'Your turn, Space', their_turn: '%name%\'s turn', last_minute: 'Last minute', paused: 'Paused', paused_your_turn: 'Paused, you',
    wins: '%name% wins!', wins_by: '%name% wins by %time%!', only_more: 'Only %time% more', more: '%time% more', time_up: 'Time is up', well_played: 'Well played', tie: 'The same time!',
    each_minutes: '%time% each', label_begins: '%name% begins', label_starts: '%name% taps, %other% first', label_turn: '%name%, in',
    limit_none: 'No limit', limit_open: 'open', limit_minutes: '%minutes% min', limit_each: '%minutes% min each',
    pieces: { message: '%count% piece|%count% pieces', locale: 'en' }, each: { message: '%count% second each|%count% seconds each', locale: 'en' },
};
const shown = (standing, { going = 0, begins = null, isTossed = false, hasKeys = false } = {}) => faces(standing, going, { names: ['Anna', 'Tom'], begins, isTossed, hasKeys, texts });

// Read by tests/Value/PuzzleChessStandingTest.php too: the page and the server say the same about every one of them
const games = JSON.parse(readFileSync(new URL('./puzzle-chess-games.json', import.meta.url), 'utf8'));

const scenarios = {
    'the games the server knows as well': () => {
        for (const [name, { limits, entries, standing }] of Object.entries(games)) {
            assert.deepEqual(standingOf({ limits, entries }), standing, name);
        }
    },
    'less time wins, and the last piece counts': () => {
        const game = list([start(0), turn(0, 10), turn(1, 15), pause(6), finish]);
        assert.deepEqual([game.used, game.pieces, game.winner, game.state], [[s(16), s(15)], [2, 1], 1, 'finished']);
    },
    'the resting half and a double tap are not allowed': () => {
        assert.equal(list([start(0), turn(1, 5)]), null);
        assert.equal(list([start(0), turn(0, 5), turn(0, 0)]), null);
        assert.equal(list([start(0), go]), null);
        assert.equal(list([turn(0, 1)]), null);
        assert.equal(list([start(2)]), null);
    },
    'a pause belongs to nobody': () => {
        const game = list([start(0), turn(0, 10), pause(2), go, pause(5)]);
        assert.deepEqual([game.used, game.turn, game.state], [[s(10), s(7)], 1, 'paused']);
    },
    'the last tap taken back gives the time since to who was on turn, again and again': () => {
        const taps = [start(0), turn(0, 10), turn(1, 2), turn(0, 4), pause(1)];
        const once = list([...taps, { type: 'back', of: 3 }]);
        assert.deepEqual([once.used, once.turn, once.pieces, once.lastTurn], [[s(15), s(2)], 0, [1, 1], 2]);
        const twice = list([...taps, { type: 'back', of: 3 }, { type: 'back', of: 2 }]);
        assert.deepEqual([twice.used, twice.turn, twice.pieces, twice.lastTurn], [[s(10), s(7)], 1, [1, 0], 1]);
        assert.equal(list([...taps, { type: 'back', of: 2 }]), null, 'only the last one');
        assert.equal(list([start(0), pause(1), { type: 'back', of: 0 }]), null, 'nothing to take back');
        assert.equal(list([start(0), { type: 'undone', tookMs: 1 }]), null, 'no entry of the list');
    },
    'whatever is tapped, nobody loses or gains time': () => {
        let seed = 7;
        const random = () => (seed = (seed * 48271) % 2147483647) / 2147483647;

        for (let round = 0; round < 300; round++) {
            let game = newGame('x', [side('Anna'), side('Tom')]);
            game = withEntry(game, start(round % 2), 0);
            let played = 0;

            for (let tap = 0; tap < 20; tap++) {
                const standing = standingOf({ limits: limitsOf(game), entries: game.entries });
                const tookMs = Math.floor(random() * 60000);

                if (standing.state === 'running') {
                    played += tookMs;
                    game = withEntry(game, random() < .7 ? { type: 'turn', side: standing.turn, tookMs } : { type: 'pause', tookMs }, tap);
                } else {
                    game = withEntry(game, random() < .4 && standing.lastTurn !== null ? { type: 'back', of: standing.lastTurn } : go, tap);
                }

                assert.notEqual(game, null);
                const { used } = standingOf({ limits: limitsOf(game), entries: game.entries });
                assert.equal(used[0] + used[1], played);
                assert.ok(used.every((ms) => ms >= 0));
            }
        }
    },
    'time up: the other one wins, also when they play on': () => {
        const limits = [s(10), s(10)];
        assert.equal(list([start(0), turn(0, 10)], limits), null, 'at zero it is no turn');
        assert.equal(list([start(0), { type: 'out', tookMs: s(9) }], limits), null, 'exactly what was left');
        const out = list([start(0), turn(0, 4), { type: 'out', tookMs: s(10) }], limits);
        assert.deepEqual([out.out, out.winner, out.state], [1, 0, 'out']);
        const on = list([start(0), { type: 'out', tookMs: s(10) }, { type: 'nolimit' }, turn(0, 5), pause(1), finish], limits);
        assert.deepEqual([on.winner, on.used, on.state], [1, [s(15), s(1)], 'finished']);
    },
    'the same shown second is a tie, one second is a win': () => {
        const end = (first, second) => list([start(0), { type: 'turn', side: 0, tookMs: first }, { type: 'pause', tookMs: second }, finish]);
        assert.equal(end(7999, 7000).winner, 'tie');
        assert.equal(end(7000, 7999).winner, 'tie');
        assert.equal(end(7999, 8000).winner, 0);
        assert.equal(end(8001, 7999).winner, 1);
        assert.deepEqual(shown(end(7999, 7000)).halves.map(({ line, isLit, big }) => [line, isLit, big]), [['The same time!', true, '0:07'], ['The same time!', true, '0:07']]);
        const close = shown(end(7999, 8000)).halves;
        assert.deepEqual([close[0].line, close[1].line, close[0].big, close[1].big], ['Anna wins by 0:01!', 'Only 0:01 more', '0:07', '0:08']);
    },
    'what each half says from the first moment to the end': () => {
        const ready = shown(list([]));
        assert.deepEqual([ready.stage, ready.halves[0].big, ready.halves[1].label], ['ready', 'I begin', 'Tom begins']);
        const chosen = shown(list([]), { begins: 1 });
        assert.deepEqual([chosen.stage, chosen.halves[1].big, chosen.halves[1].line, chosen.halves[1].label], ['begun', 'You begin', 'when Anna taps', null]);
        assert.deepEqual([chosen.halves[0].big, chosen.halves[0].line, chosen.halves[0].isLit], ['Tap to start', 'Tom first', false]);
        assert.equal(shown(list([]), { begins: 1, isTossed: true }).stage, 'tossed');
        const running = shown(list([start(0), turn(0, 10)]), { going: 3500 });
        assert.deepEqual(running.halves.map(({ isLit, big, line, label }) => [isLit, big, line, label]), [[false, '0:10', 'Tom\'s turn', null], [true, '0:03', 'Your turn', 'Tom, in']]);
        assert.equal(shown(list([start(0)]), { hasKeys: true }).halves[0].line, 'Your turn, Space');
        const paused = shown(list([start(0), turn(0, 10), pause(4)]));
        assert.deepEqual(paused.halves.map(({ isLit, line }) => [isLit, line]), [[false, 'Paused'], [false, 'Paused, you']]);
        const end = shown(list([start(0), turn(0, 432), pause(466), finish]));
        assert.deepEqual(end.halves.map(({ isLit, line, small }) => [isLit, line, small]), [[true, 'Anna wins by 0:34!', '1 piece'], [false, 'Only 0:34 more', '1 piece']]);
        assert.equal(shown(list([start(0), turn(0, 10), pause(100), finish])).halves[1].line, '1:30 more');
        const many = shown(list([start(0), turn(0, 10), turn(1, 199), turn(0, 18), pause(1), finish]));
        assert.deepEqual(many.halves.map(({ small }) => small), ['2 pieces, 14 seconds each', '2 pieces, 1:40 each']);
    },
    'with a limit the clocks count down, and 0:00 is only there when the time is up': () => {
        const limits = [s(300), s(300)];
        const almost = shown(list([start(0)], limits), { going: 299500 });
        assert.deepEqual([almost.halves[0].big, almost.halves[0].line, almost.halves[1].big], ['0:01', 'Last minute', '5:00']);
        const out = shown(list([start(0), { type: 'out', tookMs: s(300) }], limits));
        assert.deepEqual(out.halves.map(({ isLit, big, line, mayGoOn }) => [isLit, big, line, mayGoOn]), [[false, '0:00', 'Time is up', true], [true, '5:00', 'Tom wins!', false]]);
        assert.equal(limitText([null, null], ['Anna', 'Tom'], texts), 'No limit');
        assert.equal(limitText([10, 10], ['Anna', 'Tom'], texts), '10 min each');
        assert.equal(limitText([5, null], ['Anna', 'Tom'], texts), 'Anna: 5 min · Tom: open');
        assert.equal(clockText(3765999), '1:02:45');
    },
    'a phone clock set in the middle changes nothing while the page is awake': () => {
        const stretch = new Stretch({ ticks: 0, date: 1000 });
        for (let ticks = 16; ticks <= 5000; ticks += 16) stretch.awake({ ticks });
        assert.equal(stretch.length({ ticks: 5000, date: 9_000_000 }), 5000);
        assert.equal(stretch.length({ ticks: 5000, date: -9_000_000 }), 5000);
    },
    'after a sleep the longer of the two clocks': () => {
        const slept = new Stretch({ ticks: 0, date: 0 });
        slept.slept();
        assert.equal(slept.length({ ticks: 100, date: 60000 }), 60000, 'performance.now() stood still');
        assert.equal(slept.length({ ticks: 60000, date: 5 }), 60000, 'the clock was set back');
        const gap = new Stretch({ ticks: 0, date: 0 });
        gap.awake({ ticks: 3000 });
        assert.equal(gap.length({ ticks: 3001, date: 8000 }), 8000, 'nobody said that it slept');
        assert.equal(new Stretch({ ticks: 0, date: 0 }, 4000).length({ ticks: 1000, date: 1000 }), 5000, 'loaded again');
        assert.equal(new Stretch({ ticks: 0, date: 0 }, -4000).length({ ticks: 1000, date: 1000 }), 1000, 'never under 0');
    },
    'kept and read again, and what does not add up is not opened': () => {
        const data = new Map();
        const storage = () => ({ getItem: (key) => data.get(key) ?? null, setItem: (key, value) => data.set(key, value), removeItem: (key) => data.delete(key) });
        const game = withEntry(newGame('x', [side('Anna'), side('')], 'me'), start(1), 5);
        assert.equal(game.startedAtMs, 5);
        keepGame(storage, game);
        assert.deepEqual(readGame(storage), { game, isBroken: false });

        for (const broken of ['{', '{}', JSON.stringify({ ...game, v: 2 }), JSON.stringify({ ...game, entries: [go] }), JSON.stringify({ ...game, entries: [null] }), JSON.stringify({ ...game, sides: [] })]) {
            data.set(KEY, broken);
            assert.deepEqual(readGame(storage), { game: null, isBroken: true }, broken);
            assert.equal(data.get(KEY), broken, 'not thrown away');
        }

        forgetGame(storage);
        assert.deepEqual(readGame(storage), { game: null, isBroken: false });
        assert.equal(isPlayable(null), false);
    },
    'a storage that refuses stops nothing': () => {
        const refused = () => { throw new Error('SecurityError'); };
        keepGame(refused, newGame('x', [side(''), side('')]));
        forgetGame(refused);
        assert.deepEqual(readGame(refused), { game: null, isBroken: false });
    },
    'one phone, two accounts': () => {
        const mine = newGame('x', [side(''), side('')], 'me');
        assert.deepEqual([isShownTo(mine, 'me'), isShownTo(mine, 'other')], [true, false]);
        assert.equal(isShownTo(newGame('x', [side(''), side('')]), 'other'), true, 'started by nobody');
    },
    'a finished game on its way: only ok: true lets it go': async () => {
        const game = { ...newGame('x', [side('Anna'), side('Tom')], 'me'), startedAtMs: 5, isWaiting: true };
        const sent = [];
        const answered = (answer) => sendGame(async (address, request) => { sent.push([address, request]); return answer(); }, '/there', game);
        const json = (status, body) => () => new Response(JSON.stringify(body), { status });

        assert.deepEqual(await answered(json(200, { ok: true, puzzleLeftOut: false })), { state: 'kept', puzzleLeftOut: false });
        assert.deepEqual(await answered(json(200, { ok: true, puzzleLeftOut: true })), { state: 'kept', puzzleLeftOut: true });
        assert.equal((await answered(() => new Response('<html>Sign in', { status: 200 }))).state, 'later', 'a page is no yes');
        assert.equal((await answered(() => ({ type: 'opaqueredirect', status: 0 }))).state, 'signIn');
        for (const status of [409, 422]) assert.equal((await answered(json(status, { ok: false }))).state, 'refused', String(status));
        for (const status of [404, 429, 500, 503]) assert.equal((await answered(json(status, { ok: false }))).state, 'later', String(status));
        assert.equal((await answered(() => { throw new TypeError('offline'); })).state, 'later');

        const [address, { method, body, redirect }] = sent[0];
        assert.deepEqual([address, method, redirect], ['/there', 'POST', 'manual']);
        assert.deepEqual(Object.keys(JSON.parse(body)), ['v', 'id', 'startedAtMs', 'puzzleId', 'sides', 'entries'], 'nothing that is only for the phone');
    },
    'thirty days on the phone, not more': () => {
        const day = 24 * 60 * 60 * 1000;
        assert.deepEqual([isTooOld({ startedAtMs: 0 }, 30 * day), isTooOld({ startedAtMs: 0 }, 30 * day + 1), isTooOld({ startedAtMs: null }, 99 * day)], [false, true, false]);
    },
    'the service worker is asked to keep the page, where there is one': async () => {
        const asked = [];
        const worker = { postMessage: (message) => asked.push(message) };
        askForCopy(undefined, 'de');
        askForCopy({ ready: Promise.resolve({ active: worker }), controller: null }, 'de');
        askForCopy({ ready: Promise.reject(new Error('no worker')) }, 'de');
        await new Promise((resolve) => setTimeout(resolve));
        assert.deepEqual(asked, [{ type: 'puzzle-chess-copy:prepare', locale: 'de' }]);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.stack ?? error).split('\n').slice(0, 4).join(' | ');
    }
}

console.log(JSON.stringify(results));
