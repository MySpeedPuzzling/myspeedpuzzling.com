// Puzzle chess on its real page (puzzle_chess_controller.js, the real Stimulus in jsdom) for tests/Controller/PuzzleChessTest.php: the page
// comes on stdin, printed is {scenario: "ok" | error}. Time is virtual, both clocks of the phone can be moved apart.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context)),
});

const page = readFileSync(0, 'utf8');
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-chess', pretendToBeVisual: true });
const clock = createVirtualClock(Date.parse('2026-12-31T18:00:00Z'));
const T0 = clock.now();
let ticksLate = 0; // what performance.now() did not count
let isLandscape = false;
let isReduced = true;
let visibility = 'visible';
window.matchMedia = (query) => ({
    matches: query.includes('landscape') ? isLandscape : (query.includes('reduced-motion') ? isReduced : false),
    addEventListener() {}, removeEventListener() {},
});

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

installVirtualClock(clock, [window]);
Object.defineProperty(globalThis, 'performance', { configurable: true, value: { now: () => clock.now() - T0 - ticksLate } });
Object.defineProperty(window.document, 'visibilityState', { configurable: true, get: () => visibility });
window.HTMLElement.prototype.focus = function focus() { focused = this; };
let focused = null;

const { Application } = await import(stimulusUrl);
const { default: PuzzleChessController } = await import('../assets/controllers/puzzle_chess_controller.js');
const { default: PuzzleChessPeopleController } = await import('../assets/controllers/puzzle_chess_people_controller.js');
let application = null;
let signedIn = null;
let withoutServer = false;
const failures = [];

const $ = (selector) => window.document.querySelector(selector);
const target = (name, at = 0) => window.document.querySelectorAll(`[data-puzzle-chess-target~="${name}"]`)[at];
const kept = () => JSON.parse(window.localStorage.getItem('puzzle-chess-game'));
const types = () => kept().entries.map(({ type }) => type);

/** Stimulus says goodbye to what leaves the page, not to what is there when it stops */
async function leave() {
    window.document.body.innerHTML = '';
    await clock.advance(20);
    application?.stop();
}

async function load() {
    await leave();
    // The script of the first paint, as a browser runs it
    window.document.body.innerHTML = '<aside id="elsewhere"></aside>' + page;
    if (signedIn !== null) $('.puzzle-chess').setAttribute('data-puzzle-chess-player-value', JSON.stringify(signedIn));
    if (withoutServer) $('.puzzle-chess').removeAttribute('data-puzzle-chess-save-value');
    if (window.localStorage.getItem('puzzle-chess-game') !== null) $('.puzzle-chess').classList.add('is-opening');
    application = new Application(window.document.documentElement);
    application.handleError = (error) => { failures.push(error); };
    await application.start();
    application.register('puzzle-chess', PuzzleChessController);
    application.register('puzzle-chess-people', PuzzleChessPeopleController);
    await clock.advance(20);
}

/** The next moment, not a new page: the clocks go on, as they do behind a page that is gone */
async function away(ms) {
    await leave();
    await clock.advance(ms);
}

const fire = (element, type, more = {}) => element.dispatchEvent(new window.MouseEvent(type, { bubbles: true, cancelable: true, button: 0, detail: 1, ...more }));

async function press(element) {
    fire(element, 'pointerdown');
    await clock.advance(30);
    fire(element, 'click');
    await clock.advance(20);
}

// What the server says to a finished game, and where the page goes then
const server = { sent: [], answer: () => new Response('{"ok":true,"puzzleLeftOut":false}') };
const visited = [];
window.fetch = async (address, request) => {
    server.sent.push([address, JSON.parse(request.body)]);

    return server.answer();
};
window.Turbo = { visit: (url) => visited.push(url) };
globalThis.AbortSignal.timeout = () => undefined;

const ME = { id: '018d0000-0000-0000-0000-000000000001', name: 'Anna' };
const face = () => (target('window').hidden ? null : window.document.querySelector('.puzzle-chess-window [data-face]:not([hidden])').dataset.face);
const inFace = (method) => window.document.querySelector(`.puzzle-chess-window [data-face]:not([hidden]) [data-action="puzzle-chess#${method}"]`);

/** A finished game, by `me` ("{}": signed out), on the page or on its copy */
async function finished({ me = ME, second = 'Tom', first = 'Anna', isCopy = false } = {}) {
    server.sent.length = 0;
    visited.length = 0;
    server.answer = () => new Response('{"ok":true,"puzzleLeftOut":false}');
    signedIn = me;
    withoutServer = isCopy;
    await begin(first, second);
    await half(1);
    await half(0);
    await clock.advance(10000);
    await half(1);
    await tap(button('pause'));
    await tap(button('finish'));
}

/** As a finger does it: whoever sees something new needs a moment */
async function tap(element) {
    await clock.advance(600);
    await press(element);
}

const half = async (side) => press(target('tap', side));
const button = (method) => [...window.document.querySelectorAll('.puzzle-chess-game [data-action]')].find((element) => element.dataset.action.split(/\s+/).some((action) => action.endsWith(`#${method}`)));
const line = (side) => target('line', side).textContent;
const big = (side) => target('big', side).textContent;
const stage = () => target('game').dataset.stage;

async function begin(first = 'Anna', second = 'Tom') {
    window.localStorage.clear();
    await load();
    target('name', 0).value = first;
    target('name', 1).value = second;
    fire($('.puzzle-chess-setup [type="submit"]'), 'click');
    await clock.advance(20);
}

async function run() {
    await begin();
    await half(0);
    await half(1);
}

const near = (value, wanted, by = 60) => assert.ok(Math.abs(value - wanted) <= by, `${value} is not near ${wanted}`);

const scenarios = {
    'from the names to a running clock, nothing from elsewhere over it': async () => {
        await begin();
        assert.equal(target('setup').hidden, true);
        assert.equal(target('game').hidden, false);
        assert.equal($('#elsewhere').hidden, true);
        assert.equal(window.document.body.classList.contains('plays-puzzle-chess'), true);
        assert.equal(stage(), 'ready');
        await half(1);
        assert.equal(stage(), 'begun');
        await half(1);
        assert.deepEqual(types(), [], 'the one who begins cannot start alone');
        await half(0);
        assert.deepEqual(types(), ['start']);
        assert.equal(kept().entries[0].side, 1);
        assert.equal(target('half', 1).classList.contains('is-lit'), true);
        assert.match(line(0), /Tom/);
    },
    'a tap counts when the finger touches, two hands at once, and a second tap is harmless': async () => {
        await run();
        await clock.advance(5000);
        fire(target('tap', 0), 'pointerdown');
        fire(target('tap', 1), 'pointerdown');
        assert.deepEqual(types(), ['start', 'turn', 'turn']);
        await clock.advance(3000);
        fire(target('tap', 0), 'click');
        assert.deepEqual(types(), ['start', 'turn', 'turn'], 'the finger let go');
        await half(1);
        assert.deepEqual(types(), ['start', 'turn', 'turn'], 'the half that waits');
        near(kept().entries[1].tookMs, 5000);
    },
    'the numbers go on by themselves, and other buttons of a mouse do nothing': async () => {
        await run();
        await clock.advance(65000);
        assert.match(big(0), /^1:0[45]$/);
        fire(target('tap', 0), 'pointerdown', { button: 2 });
        assert.deepEqual(types(), ['start']);
    },
    'keys: Space ends the turn once, Escape stops, a click without a finger is a screen reader': async () => {
        await run();
        const key = (name, more = {}) => window.document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true, ...more }));
        key(' ');
        key(' ', { repeat: true });
        assert.deepEqual(types(), ['start', 'turn']);
        fire(target('tap', 1), 'click', { detail: 0 });
        assert.deepEqual(types(), ['start', 'turn', 'turn']);
        key('Escape');
        key('Escape');
        key(' ');
        assert.deepEqual(types(), ['start', 'turn', 'turn', 'pause']);
    },
    'the window: turned to who is on turn, take back, play on': async () => {
        await run();
        await half(0);
        await tap(button('pause'));
        assert.equal(target('window').hidden, false);
        assert.equal(target('window').classList.contains('is-turned'), true);
        assert.equal(target('half', 0).inert, true);
        assert.equal(focused, target('window'));
        await tap(button('takeBack'));
        assert.deepEqual(kept().entries.at(-1).of, 1);
        assert.equal(target('window').classList.contains('is-turned'), false);
        assert.equal(target('goBack').hidden, true);
        await tap(button('go'));
        assert.equal(target('window').hidden, true);
        assert.equal(target('half', 0).inert, false);
        assert.deepEqual(types(), ['start', 'turn', 'pause', 'back', 'go']);
        assert.equal(stage(), 'running');
    },
    'a finger that was after something else hits nothing in the window that opens': async () => {
        await run();
        fire(button('pause'), 'pointerdown');
        fire(button('pause'), 'click');
        await press(button('finish'));
        assert.equal(stage(), 'paused');
        await tap(button('finish'));
        assert.equal(stage(), 'finished');
    },
    'the clocks stand from the touch, however long the finger stays': async () => {
        await run();
        await clock.advance(2000);
        fire(button('pause'), 'pointerdown');
        await clock.advance(1500);
        fire(button('pause'), 'click');
        near(kept().entries.at(-1).tookMs, 2000);
    },
    'the end, and "Play again" lets the other one begin': async () => {
        await run();
        await clock.advance(10000);
        await half(0);
        await clock.advance(4000);
        await tap(button('pause'));
        await tap(button('finish'));
        assert.match(line(1), /^Tom wins by 0:0\d!$/);
        assert.equal(target('half', 1).classList.contains('is-lit'), true);
        const before = kept().id;
        await tap(button('playAgain'));
        assert.notEqual(kept().id, before);
        assert.deepEqual([stage(), kept().entries.length, target('half', 1).classList.contains('is-lit')], ['begun', 0, true]);
    },
    'without a result: asked first, then nothing is kept': async () => {
        await run();
        await tap(button('pause'));
        target('window').scrollTop = 300;
        await tap(button('askToDrop'));
        assert.equal(target('face', 1).hidden, false);
        assert.equal(target('window').scrollTop, 0);
        await tap(button('keepPlaying'));
        assert.equal(target('face', 0).hidden, false);
        await tap(button('askToDrop'));
        await tap([...window.document.querySelectorAll('.puzzle-chess-window [data-action$="#close"]')][0]);
        assert.equal(window.localStorage.getItem('puzzle-chess-game'), null);
        assert.equal(target('setup').hidden, false);
        assert.equal(target('name', 1).value, 'Tom');
        assert.equal($('#elsewhere').hidden, false);
        assert.equal(window.document.body.classList.contains('plays-puzzle-chess'), false);
    },
    'the end on a low half: the pieces and seconds go, the rest stays': async () => {
        await run();
        const words = window.document.querySelector('[data-puzzle-chess-target="words"]');
        const small = words.querySelector('[data-puzzle-chess-target="small"]');
        Object.defineProperty(words, 'clientHeight', { configurable: true, value: 100 });
        Object.defineProperty(words, 'scrollHeight', { configurable: true, get: () => (small.hidden ? 100 : 140) });
        await tap(button('pause'));
        await tap(button('finish'));
        assert.notEqual(small.textContent, '');
        assert.equal(small.hidden, true);
        assert.equal(words.style.getPropertyValue('--fit'), '1.0');
    },
    'the window lies under both times, or in the middle where it would cover one': async () => {
        await run();
        const box = target('window');
        const time = window.document.querySelector('[data-puzzle-chess-target="big"]');
        box.getBoundingClientRect = () => ({ top: 400 });
        time.getBoundingClientRect = () => ({ bottom: 390 });
        await tap(button('pause'));
        assert.equal(box.classList.contains('is-low'), true);
        time.getBoundingClientRect = () => ({ bottom: 410 });
        window.dispatchEvent(new window.Event('resize'));
        assert.equal(box.classList.contains('is-low'), false);
    },
    'a game closed on the whole screen, which ends with it': async () => {
        await run();
        await tap(button('pause'));
        await tap(button('finish'));
        Object.defineProperty(window.document, 'fullscreenElement', { configurable: true, value: target('game') });
        window.document.exitFullscreen = () => {
            Object.defineProperty(window.document, 'fullscreenElement', { configurable: true, value: null });
            window.document.dispatchEvent(new window.Event('fullscreenchange'));
        };
        await tap(button('close'));
        await tap(inFace('throwAway'));
        assert.equal(target('game').hidden, true);
        delete window.document.fullscreenElement;
    },
    'loaded again: the clock went on, exactly': async () => {
        await run();
        await clock.advance(3000);
        await half(0);
        const { atMs } = kept().entries.at(-1);
        await away(60000);
        await load();
        assert.equal(stage(), 'running');
        assert.equal(target('setup').hidden, true);
        await clock.advance(2000);
        const wanted = clock.now() - atMs;
        fire(target('tap', 1), 'pointerdown');
        near(kept().entries.at(-1).tookMs, wanted, 1);
    },
    'the phone slept: what performance.now() missed counts': async () => {
        await run();
        visibility = 'hidden';
        window.document.dispatchEvent(new window.Event('visibilitychange'));
        await clock.advance(90000);
        ticksLate += 90000;
        visibility = 'visible';
        window.document.dispatchEvent(new window.Event('visibilitychange'));
        assert.match(big(0), /^1:3\d$/);
        await half(0);
        near(kept().entries.at(-1).tookMs, 90000, 100);
    },
    'twelve hours later the game waits where it stood': async () => {
        await run();
        await clock.advance(4000);
        await half(0);
        await away(13 * 3600 * 1000);
        await load();
        assert.equal(stage(), 'paused');
        assert.deepEqual([kept().entries.at(-1).type, kept().entries.at(-1).tookMs], ['pause', 0]);
        assert.match(big(0), /^0:04$/);
        assert.equal(big(1), '0:00');
    },
    'a limit: the clock counts down, at zero the other one wins, and they may play on': async () => {
        window.localStorage.clear();
        await load();
        fire($('#puzzle-chess-limit-0-5'), 'click');
        assert.match(target('limitSummary').textContent, /5 min/);
        fire($('.puzzle-chess-setup [type="submit"]'), 'click');
        await half(0);
        await half(1);
        assert.deepEqual(kept().sides.map(({ limitMs, people }) => [limitMs, people]), [[300000, []], [300000, []]]);
        assert.match(big(0), /^(5:00|4:59)$/);
        await clock.advance(300000);
        assert.equal(stage(), 'out');
        assert.equal(kept().entries.at(-1).tookMs, 300000);
        assert.equal(big(0), '0:00');
        assert.equal(target('goOn', 0).hidden, false);
        await tap(target('goOn', 0));
        assert.deepEqual([stage(), types().at(-1)], ['running', 'nolimit']);
    },
    'the toss: at once with reduced motion, else after a moment, and closing it stops it': async () => {
        await begin();
        await press(button('toss'));
        assert.equal(stage(), 'tossed');
        assert.match(target('tossed').textContent, /(Anna|Tom) begins/);
        isReduced = false;
        await begin();
        await press(button('toss'));
        assert.equal(stage(), 'ready');
        await half(0);
        assert.equal(stage(), 'ready', 'nobody chooses while it flies');
        await tap(button('close'));
        await clock.advance(2000);
        assert.equal(target('game').hidden, true);
        isReduced = true;
    },
    'side by side is kept, and a tablet across begins with it': async () => {
        await begin();
        assert.equal(target('game').dataset.seats, 'opposite');
        await press(target('seats'));
        assert.deepEqual([target('game').dataset.seats, target('game').dataset.halves], ['beside', 'rows']);
        await load();
        assert.equal(target('game').dataset.seats, 'beside');
        isLandscape = true;
        await begin();
        assert.deepEqual([target('game').dataset.seats, target('game').dataset.halves], ['beside', 'columns']);
        isLandscape = false;
    },
    'the apps\' Back stops the clocks first, then it leaves': async () => {
        await run();
        const root = $('.puzzle-chess');
        root.dataset.action = 'native-leave-guard:back->puzzle-chess#back';
        await clock.advance(20);
        assert.equal(root.getAttribute('data-native-leave-guard-held-value'), 'true');
        let left = 0;
        const back = () => root.dispatchEvent(new window.CustomEvent('native-leave-guard:back', { detail: { leave: () => { left++; } } }));
        back();
        assert.deepEqual([stage(), left, root.getAttribute('data-native-leave-guard-held-value')], ['paused', 0, 'false']);
        back();
        assert.equal(left, 1);
    },
    'a game that cannot be opened is said, not thrown away': async () => {
        window.localStorage.setItem('puzzle-chess-game', '{"v":9}');
        await load();
        assert.equal(target('game').hidden, true);
        assert.equal(target('broken').hidden, false);
        assert.equal($('.puzzle-chess').classList.contains('is-opening'), false);
        assert.equal(window.localStorage.getItem('puzzle-chess-game'), '{"v":9}');
        fire($('[data-action="puzzle-chess#deleteBroken"]'), 'click');
        assert.equal(window.localStorage.getItem('puzzle-chess-game'), null);
    },
    'a storage that refuses: the game goes on': async () => {
        await run();
        const real = window.Storage.prototype.setItem;
        window.Storage.prototype.setItem = () => { throw new Error('QuotaExceededError'); };
        await half(0);
        await half(1);
        window.Storage.prototype.setItem = real;
        assert.match(line(0), /Your turn/);
        assert.deepEqual(types(), ['start']);
    },
    'another tab moved the game on': async () => {
        await run();
        const game = kept();
        game.entries.push({ step: 1, by: null, atMs: clock.now(), type: 'turn', side: 0, tookMs: 100 });
        window.localStorage.setItem('puzzle-chess-game', JSON.stringify(game));
        window.dispatchEvent(new window.StorageEvent('storage', { key: 'puzzle-chess-game' }));
        assert.equal(target('half', 1).classList.contains('is-lit'), true);
    },
    'saved: the phone forgets it once the server has said yes, and the page of the game opens': async () => {
        await finished();
        const { id } = kept();
        await tap(button('save'));
        assert.equal(server.sent.length, 1);
        assert.equal(server.sent[0][0], '/api/puzzle-chess');
        assert.equal(server.sent[0][1].id, id);
        assert.equal(window.localStorage.getItem('puzzle-chess-game'), null);
        assert.equal(visited.length, 1);
        assert.match(visited[0], new RegExp(`/${id}\\?saved=1$`));
    },
    'no answer: it waits on the phone, is sent again by hand, with the signal and when the page opens': async () => {
        await finished();
        server.answer = () => { throw new TypeError('offline'); };
        await tap(button('save'));
        assert.deepEqual([face(), kept().isWaiting, visited.length], ['later', true, 0]);
        await tap(inFace('sendAgain'));
        assert.deepEqual([face(), server.sent.length], ['later', 2]);
        window.dispatchEvent(new window.Event('online'));
        await clock.advance(20);
        assert.equal(server.sent.length, 3);
        await tap(inFace('closeWindow'));
        assert.deepEqual([face(), kept().isWaiting], [null, true]);
        server.answer = () => new Response('{"ok":true}');
        await load();
        assert.deepEqual([server.sent.length, visited.length, window.localStorage.getItem('puzzle-chess-game')], [4, 1, null]);
    },
    'a page instead of a yes is no yes': async () => {
        await finished();
        server.answer = () => new Response('<html>Sign in');
        await tap(button('save'));
        assert.deepEqual([face(), kept().isWaiting, visited.length], ['later', true, 0]);
    },
    'refused: said, still on the phone, and not sent again': async () => {
        await finished();
        server.answer = () => new Response('{"ok":false,"reason":"entries"}', { status: 422 });
        await tap(button('save'));
        assert.deepEqual([face(), kept().isWaiting], ['refused', false]);
        await load();
        assert.deepEqual([face(), server.sent.length], [null, 1]);
        await tap(button('close'));
        assert.equal(window.localStorage.getItem('puzzle-chess-game'), null);
    },
    'signed out: the window about an account, and after the sign-in the game goes on its way': async () => {
        await finished({ me: {} });
        await tap(button('save'));
        assert.deepEqual([face(), server.sent.length, kept().isWaiting], ['guest', 0, true]);
        await tap(inFace('notNow'));
        assert.deepEqual([face(), kept().isWaiting], [null, false]);
        await tap(button('save'));
        signedIn = { ...ME, name: 'Anna K.' };
        await load();
        assert.equal(face(), 'who');
        assert.deepEqual([target('who', 0).textContent, target('who', 1).textContent], ['Anna', 'Tom']);
        assert.equal(server.sent.length, 0);
        await tap(window.document.querySelector('[data-side="1"]'));
        assert.deepEqual(server.sent[0][1].sides.map(({ people }) => people), [[{ playerId: null, name: 'Anna' }], [{ playerId: ME.id, name: 'Tom' }]]);
        assert.equal(visited.length, 1);
    },
    'two other accounts: nobody is asked who they are, the server says no': async () => {
        await finished();
        const game = kept();
        game.sides.forEach((side, at) => { side.people = [{ playerId: `018d0000-0000-0000-0000-00000000000${at + 5}`, name: `Other ${at}` }]; });
        window.localStorage.setItem('puzzle-chess-game', JSON.stringify(game));
        server.answer = () => new Response('{"ok":false,"reason":"not_theirs"}', { status: 422 });
        await load();
        await tap(button('save'));
        assert.deepEqual([face(), server.sent.length, kept().isWaiting], ['refused', 1, false]);
    },
    'one side is somebody\'s account: only the other one is asked about': async () => {
        await finished({ me: {} });
        const game = kept();
        game.sides[0].people = [{ playerId: '018d0000-0000-0000-0000-000000000005', name: 'Other' }];
        window.localStorage.setItem('puzzle-chess-game', JSON.stringify(game));
        signedIn = ME;
        await load();
        await tap(button('save'));
        assert.equal(face(), 'who');
        assert.deepEqual([0, 1].map((side) => target('who', side).closest('button').hidden), [true, false]);
    },
    'nobody was written down: whoever saves takes an empty side with their own name': async () => {
        await finished({ me: {}, first: '', second: '' });
        signedIn = ME;
        await load();
        await tap(button('save'));
        assert.equal(target('who', 1).textContent, 'Amber');
        await tap(window.document.querySelector('[data-side="1"]'));
        assert.deepEqual(server.sent[0][1].sides.map(({ people }) => people), [[], [{ name: 'Anna', playerId: ME.id }]]);
    },
    'the copy without a signal says that it waits': async () => {
        await finished({ me: {}, isCopy: true });
        await tap(button('save'));
        assert.deepEqual([face(), kept().isWaiting, server.sent.length], ['later', true, 0]);
    },
    'a game that waits is not thrown away unasked': async () => {
        await finished();
        server.answer = () => new Response('', { status: 503 });
        await tap(button('save'));
        await tap(inFace('closeWindow'));
        const { id } = kept();

        for (const method of ['close', 'playAgain']) {
            await tap(button(method));
            assert.deepEqual([face(), kept().id], ['waits', id], method);
            await tap(inFace('keepIt'));
            assert.deepEqual([face(), kept().id, server.sent.length], [null, id, 1], method);
        }

        await tap(button('playAgain'));
        await tap(inFace('throwAway'));
        assert.notEqual(kept().id, id);
        assert.deepEqual([face(), stage()], [null, 'begun']);
    },
    'the × asks about a game nobody has decided about, and "Keep it" saves it': async () => {
        await finished();
        await tap(button('close'));
        assert.deepEqual([face(), server.sent.length], ['waits', 0]);
        await tap(inFace('keepIt'));
        assert.deepEqual([server.sent.length, visited.length, window.localStorage.getItem('puzzle-chess-game')], [1, 1, null]);
        await finished();
        await tap(button('close'));
        await tap(inFace('throwAway'));
        assert.deepEqual([window.localStorage.getItem('puzzle-chess-game'), target('setup').hidden, server.sent.length], [null, false, 0]);
    },
    'somebody else\'s game waits on this phone: "Play" asks': async () => {
        await finished();
        window.localStorage.setItem('puzzle-chess-game', JSON.stringify({ ...kept(), isWaiting: true }));
        signedIn = { id: '018d0000-0000-0000-0000-000000000002', name: 'Tom' };
        await load();
        assert.equal(target('setup').hidden, false);
        const { id } = kept();
        assert.deepEqual([target('play').hidden, target('playOver').hidden], [true, false]);
        // What `onclick` does there (assets/question.js askFirstOnClick): the press goes no further without a yes
        let isSure = false;
        let asked = 0;
        target('playOver').addEventListener('click', (event) => { asked += 1; if (!isSure) event.stopImmediatePropagation(); }, { capture: true });
        const play = async () => { fire(target('play'), 'click'); await clock.advance(20); };
        await play();
        assert.deepEqual([asked, kept().id, server.sent.length], [1, id, 0]);
        isSure = true;
        await play();
        assert.notEqual(kept().id, id);
        await tap(button('close'));
        assert.deepEqual([target('setup').hidden, target('play').hidden, target('playOver').hidden], [false, false, true]);
    },
    'an old finished game goes after 30 days, an unfinished one stays': async () => {
        await finished();
        const month = 30 * 24 * 60 * 60 * 1000;
        const older = (game) => JSON.stringify({ ...game, startedAtMs: clock.now() - month - 1000 });
        window.localStorage.setItem('puzzle-chess-game', older(kept()));
        await load();
        assert.deepEqual([window.localStorage.getItem('puzzle-chess-game'), target('setup').hidden], [null, false]);
        await begin();
        await half(1);
        await half(0);
        await tap(button('pause'));
        window.localStorage.setItem('puzzle-chess-game', older(kept()));
        await load();
        assert.equal(stage(), 'paused');
        signedIn = null;
        withoutServer = false;
    },
};

const results = {};

for (const [name, play] of Object.entries(scenarios)) {
    failures.length = 0;
    clock.errors.length = 0;

    try {
        await play();
        results[name] = [...failures, ...clock.errors][0]?.stack ?? 'ok';
    } catch (error) {
        results[name] = String(error.stack ?? error).split('\n').slice(0, 5).join(' | ');
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
