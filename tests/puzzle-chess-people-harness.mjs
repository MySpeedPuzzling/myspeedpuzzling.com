// The people offered under the names of puzzle chess (puzzle_chess_people_controller.js beside puzzle_chess_controller.js, the real
// Stimulus in jsdom) for tests/Controller/PuzzleChessTest.php: {page, me} comes on stdin, printed is {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context)),
});

const { page, me } = JSON.parse(readFileSync(0, 'utf8'));
const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-chess', pretendToBeVisual: true });
let hasFinger = false;
window.matchMedia = (query) => ({ matches: hasFinger && query.includes('coarse'), addEventListener() {}, removeEventListener() {} });
// jsdom has neither a keyboard over the page nor anything to scroll
window.visualViewport = Object.assign(new window.EventTarget(), { offsetTop: 0, height: 300 });
const lifted = [];
window.Element.prototype.scrollIntoView = function scrollIntoView() { lifted.push(this.querySelector('input').id); };

for (const name of ['document', 'DOMParser', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    globalThis[name] = window[name];
}

globalThis.window = window;

const { Application } = await import(stimulusUrl);
const { default: PuzzleChessController } = await import('../assets/controllers/puzzle_chess_controller.js');
const { default: PuzzleChessPeopleController } = await import('../assets/controllers/puzzle_chess_people_controller.js');

const TOM = '018d0000-0000-0000-0000-00000000000a';
const row = (name, id) => `<li class="swp-line" data-text="${name}"><button type="button" class="swp-row" data-name="${name}"${id ? ` data-player-id="${id}"` : ''} data-action="puzzle-chess-people#pick">${name}</button></li>`;
const PEOPLE = `<ul class="swp-list">${row('Tom', TOM)}${row('Éva', '018d0000-0000-0000-0000-00000000000b')}${row('Grandma', null)}${[1, 2, 3, 4].map((at) => row(`Player ${at}`, `018d0000-0000-0000-0000-0000000000c${at}`)).join('')}</ul>`;
const moment = () => new Promise((resolve) => { setTimeout(resolve, 15); });
const failures = [];
let application = null;
let asked = 0;
let answer = () => new Response(PEOPLE);
globalThis.fetch = window.fetch = async () => { asked += 1; return answer(); };

const field = (side) => window.document.querySelector(`#puzzle-chess-name-${side}`);
const offered = (side) => [...field(side).closest('.field').querySelectorAll('ul:not([hidden]) li:not([hidden]) button')];
const names = (side) => offered(side).map(({ dataset }) => dataset.name);
const myName = () => JSON.parse(window.document.querySelector('.puzzle-chess').dataset.puzzleChessPlayerValue).name;
const people = () => JSON.parse(window.localStorage.getItem('puzzle-chess-game')).sides.map((side) => side.people.map(({ playerId }) => playerId));

async function load() {
    window.document.body.innerHTML = '';
    await moment();
    application?.stop();
    window.localStorage.clear();
    asked = 0;
    answer = () => new Response(PEOPLE);
    window.document.body.innerHTML = page;
    application = new Application(window.document.documentElement);
    application.handleError = (error) => { failures.push(error); };
    await application.start();
    application.register('puzzle-chess', PuzzleChessController);
    application.register('puzzle-chess-people', PuzzleChessPeopleController);
    await moment();
}

async function touch(side) {
    field(side).blur();
    field(side).focus();
    await moment();
}

async function type(side, text) {
    field(side).value = text;
    field(side).dispatchEvent(new window.Event('input', { bubbles: true }));
    await moment();
}

async function pick(side, name) {
    offered(side).find(({ dataset }) => dataset.name === name).click();
    await moment();
}

async function play() {
    window.document.querySelector('.puzzle-chess-setup [data-puzzle-chess-target="play"]').click();
    await moment();
}

const scenarios = {
    'asked for at the first touch of a name, once, five at a time': async () => {
        assert.equal(asked, 0);
        await touch(1);
        assert.deepEqual(names(1), ['Tom', 'Éva', 'Grandma', 'Player 1', 'Player 2']);
        await type(1, 'eva');
        assert.deepEqual(names(1), ['Éva']);
        await touch(0);
        await touch(1);
        assert.equal(asked, 1);
    },
    'a tap puts the account on that side': async () => {
        await touch(1);
        await pick(1, 'Tom');
        assert.deepEqual([field(1).value, names(1)], ['Tom', []]);
        await play();
        assert.deepEqual(people(), [[me], [TOM]]);
    },
    'a letter typed after it: a typed name again': async () => {
        await touch(1);
        await pick(1, 'Tom');
        await type(1, 'Tom B.');
        await play();
        assert.deepEqual(people(), [[me], [null]]);
    },
    'a name longer than the field takes is cut, the account stays': async () => {
        answer = () => new Response(`<ul class="swp-list">${row('x'.repeat(50), TOM)}</ul>`);
        await touch(1);
        await pick(1, 'x'.repeat(50));
        assert.equal(field(1).value, 'x'.repeat(40));
        await play();
        assert.deepEqual(people(), [[me], [TOM]]);
    },
    'on a phone: the keyboard may come before the list, then the name goes up; after a tap it goes away': async () => {
        hasFinger = true;
        let come = null;
        answer = () => new Promise((resolve) => { come = resolve; });
        await touch(1);
        window.visualViewport.dispatchEvent(new window.Event('resize'));
        await moment();
        assert.deepEqual(lifted, []);
        const rect = window.Element.prototype.getBoundingClientRect;
        window.Element.prototype.getBoundingClientRect = () => ({ top: 200, bottom: 500 });
        come(new Response(PEOPLE));
        await moment();
        window.Element.prototype.getBoundingClientRect = rect;
        assert.deepEqual(lifted, ['puzzle-chess-name-1']);
        await pick(1, 'Tom');
        assert.notEqual(window.document.activeElement, field(1));
        hasFinger = false;
    },
    'the page Turbo keeps has no open list': async () => {
        await touch(1);
        window.document.dispatchEvent(new window.Event('turbo:before-cache'));
        assert.equal(window.document.querySelector('ul.swp-list'), null);
    },
    'a name that stands there hides nobody, and the one who is tapped takes its place': async () => {
        await touch(0);
        assert.equal(names(0).length, 5);
        await pick(0, 'Tom');
        assert.deepEqual([field(0).value, names(0)], ['Tom', []]);
        field(0).click();
        await moment();
        assert.deepEqual(names(0), ['Éva', 'Grandma', 'Player 1', 'Player 2', 'Player 3']);
        await pick(0, 'Éva');
        assert.deepEqual([field(0).value, names(0)], ['Éva', []]);
        await type(0, 'Év');
        assert.deepEqual([names(0), field(0).dataset.playerId], [['Éva'], undefined]);
    },
    'a guest is a name': async () => {
        await touch(1);
        await pick(1, 'Grandma');
        await type(0, '');
        await touch(0);
        assert.equal(names(0).includes('Grandma'), false);
        await type(0, myName());
        await play();
        assert.deepEqual(people(), [[me], [null]]);
    },
    'whoever stands on one side is not offered on the other': async () => {
        await type(0, '');
        await touch(0);
        await pick(0, 'Tom');
        await touch(1);
        assert.deepEqual(names(1), ['Éva', 'Grandma', 'Player 1', 'Player 2', 'Player 3']);
        // The reader writes their own name where the free side is
        await type(1, myName());
        await play();
        assert.deepEqual(people(), [[TOM], [me]]);
    },
    'two others are picked: it says before the game that the reader cannot keep it, and "Play" still plays': async () => {
        const line = window.document.querySelector('[data-puzzle-chess-target="notPlaying"]');
        const isSaid = () => line.textContent.includes('not one of the players');
        assert.equal(line.getAttribute('role'), 'status');
        assert.equal(isSaid(), false);
        await touch(1);
        await pick(1, 'Tom');
        assert.equal(isSaid(), false, 'the reader against Tom');
        await touch(0);
        await pick(0, 'Éva');
        assert.equal(isSaid(), true, 'Éva against Tom');
        await type(0, 'Év');
        assert.equal(isSaid(), false, 'a typed name');
        await touch(0);
        await pick(0, 'Grandma');
        assert.equal(isSaid(), false, 'a guest');
        await touch(0);
        await pick(0, 'Éva');
        assert.equal(isSaid(), true);
        await type(1, myName());
        assert.equal(isSaid(), false, 'the reader on the other side');
        await touch(1);
        await pick(1, 'Tom');
        await play();
        assert.deepEqual(people(), [['018d0000-0000-0000-0000-00000000000b'], [TOM]]);
    },
    'no answer, or a page that is no list: nothing is shown, a name is typed, the next touch asks again': async () => {
        for (const [at, nothing] of [() => { throw new TypeError('offline'); }, () => new Response('', { status: 404 }), () => new Response('<h1>Sign in</h1>')].entries()) {
            answer = nothing;
            await touch(1);
            assert.deepEqual([names(1), asked], [[], at + 1]);
        }

        await type(1, 'Tom');
        await play();
        assert.deepEqual(people(), [[me], [null]]);
    },
    'the account is still there after the game': async () => {
        await touch(1);
        await pick(1, 'Tom');
        await play();
        window.document.dispatchEvent(new window.Event('visibilitychange'));
        const game = window.localStorage.getItem('puzzle-chess-game');
        window.document.body.innerHTML = '';
        await moment();
        window.localStorage.setItem('puzzle-chess-game', game);
        window.document.body.innerHTML = page;
        await moment();
        assert.equal(field(1).dataset.playerId, TOM);
        assert.equal(window.document.querySelector('[data-puzzle-chess-target="notPlaying"]').textContent, '');
        await type(1, 'Tim');
        assert.equal(field(1).dataset.playerId, undefined);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        failures.length = 0;
        await load();
        await run();

        if (failures.length > 0) {
            throw failures[0];
        }

        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
