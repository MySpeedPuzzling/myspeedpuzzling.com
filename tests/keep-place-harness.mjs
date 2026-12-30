// Runs assets/keep_place.js (a frame drawn again after every choice keeps its place) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/KeepPlaceScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { holdStill, placeOf, putBack } from '../assets/keep_place.js';

// A page that scrolls by `y`; the frame's elements are {id: [top in the page, scrollTop of a box or null]}
const page = (elements, focused = null) => {
    const state = { y: 1000, moves: [] };
    const document = { activeElement: { id: '' }, defaultView: { get scrollY() { return state.y; }, scrollTo: (to) => { state.y = to.top; state.moves.push(to); } } };
    const frame = { ownerDocument: document };
    const draw = (content) => {
        const all = Object.entries(content).map(([id, [top, scrollTop = null]]) => ({
            id,
            scrollTop,
            box: scrollTop !== null,
            getBoundingClientRect: () => ({ top: top - state.y }),
            focus(options) { document.activeElement = this; state.focusedWith = options; },
        }));
        frame.contains = (one) => all.includes(one);
        frame.querySelectorAll = () => all.filter((one) => one.box);
        document.getElementById = (id) => all.find((one) => one.id === id) ?? null;
        // What had the focus went with the old content
        document.activeElement = { id: '' };
    };
    draw(elements);
    if (focused) {
        document.getElementById(focused).focus();
    }

    return { frame, draw, state, document };
};

// A window 800 high scrolled to `y`: the picker at `place`, the field or text further down at `seen` (tops in the page)
const form = ({ place, seen, header = 0, y = 1000, focused = true, shown = true, belowIt = true }) => {
    const state = { y, moves: [], anchor: [], frames: [] };
    const box = (one, height) => ({ top: one.top - state.y, bottom: one.top - state.y + height });
    const field = { top: seen, isConnected: true, matches: () => focused, getBoundingClientRect: () => box(field, 40), getClientRects: () => (shown ? [1] : []) };
    const page = {
        body: {},
        activeElement: focused ? field : { matches: () => false },
        elementFromPoint: () => field,
        scrollingElement: {
            get scrollTop() { return state.y; },
            scrollTo(to) { state.y = to.top; state.moves.push(to); },
            style: { setProperty: (name, value) => state.anchor.push(value), removeProperty: () => state.anchor.push('back') },
        },
        documentElement: {},
        defaultView: { innerWidth: 390, innerHeight: 800, getComputedStyle: () => ({ getPropertyValue: (name) => (name === '--header-height' ? `${header}px` : '') }), requestAnimationFrame: (run) => run(), setTimeout: () => {}, ResizeObserver: class { constructor(run) { state.grown = () => state.stopped || run(); } observe() {} disconnect() { state.stopped = true; } } },
    };
    page.defaultView.document = page;
    const picker = { top: place, ownerDocument: page, parentElement: page.body, contains: () => false, compareDocumentPosition: () => (belowIt ? 4 : 2), getBoundingClientRect: () => box(picker, 50) };

    return { state, picker, moves: (by) => () => { field.top += by; } };
};

const scenarios = {
    'the field somebody is in stays when a line comes above it'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1500 });
        holdStill(picker, moves(44));
        assert.deepEqual(state.moves, [{ top: 1044, behavior: 'instant' }]);
        assert.deepEqual(state.anchor, ['none', 'back'], 'the browser does not move the page as well');
    },
    'and when much goes above it'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1700 });
        holdStill(picker, moves(-500));
        assert.deepEqual(state.moves, [{ top: 500, behavior: 'instant' }]);
    },
    'the picture of the chosen puzzle that comes later moves nothing either'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1500 });
        holdStill(picker, moves(-100));
        moves(17)();
        state.grown();
        assert.deepEqual(state.moves.map(({ top }) => top), [900, 917]);
    },
    'who scrolled meanwhile is not pulled back'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1500 });
        holdStill(picker, moves(-100));
        state.y = 700;
        moves(17)();
        state.grown();
        assert.deepEqual([state.moves.length, state.y, state.stopped], [1, 700, true]);
    },
    'nobody in a field and the place in sight: the page is not touched'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1500, focused: false });
        holdStill(picker, moves(44));
        assert.deepEqual([state.moves, state.anchor], [[], []]);
    },
    'nobody in a field and the place off the top: what is read stays'() {
        const { state, picker, moves } = form({ place: 300, seen: 1500, focused: false });
        holdStill(picker, moves(44));
        assert.deepEqual(state.moves, [{ top: 1044, behavior: 'instant' }]);
    },
    'nobody in a field and the place behind the header of the page: nobody sees it either'() {
        const { state, picker, moves } = form({ place: 976, seen: 1500, focused: false, header: 95 });
        holdStill(picker, moves(-46));
        assert.deepEqual(state.moves, [{ top: 954, behavior: 'instant' }]);
    },
    'a place that shows under the header is seen: the page changes as usual'() {
        const { state, picker, moves } = form({ place: 1060, seen: 1500, focused: false, header: 95 });
        holdStill(picker, moves(-46));
        assert.deepEqual(state.moves, []);
    },
    'a field above the place never moves the page'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1100, belowIt: false });
        holdStill(picker, moves(0));
        assert.deepEqual(state.moves, []);
    },
    'a field that goes with the change is nothing to hold on to'() {
        const { state, picker, moves } = form({ place: 1200, seen: 1500, shown: false });
        holdStill(picker, moves(-1500));
        assert.deepEqual(state.moves, []);
    },
    'the changed control stays at its place on the screen when the page above it got shorter'() {
        const { frame, draw, state } = page({ tick: [1300] });
        const place = placeOf(frame, 'tick');
        draw({ tick: [1220] });
        putBack(frame, place);
        assert.deepEqual(state.moves, [{ top: 920, behavior: 'instant' }]);
    },
    'nothing moves when it stands where it stood'() {
        const { frame, draw, state } = page({ tick: [1300] });
        const place = placeOf(frame, 'tick');
        draw({ tick: [1300.4] });
        putBack(frame, place);
        assert.deepEqual(state.moves, []);
    },
    'a box that scrolls comes back as far as it was, one that is gone is left out'() {
        const { frame, draw, document } = page({ box: [1200, 90], other: [1500, 30], tick: [1300] });
        const place = placeOf(frame, 'tick');
        draw({ box: [1200, 0], tick: [1300] });
        putBack(frame, place);
        assert.equal(document.getElementById('box').scrollTop, 90);
    },
    'the focus comes back without scrolling'() {
        const { frame, draw, state, document } = page({ tick: [1300] }, 'tick');
        const place = placeOf(frame, 'tick');
        draw({ tick: [1300] });
        putBack(frame, place);
        assert.equal(document.activeElement.id, 'tick');
        assert.deepEqual(state.focusedWith, { preventScroll: true });
    },
    'nobody gets a focus they did not have'() {
        const { frame, draw, document } = page({ tick: [1300] });
        const place = placeOf(frame, 'tick');
        draw({ tick: [1300] });
        putBack(frame, place);
        assert.equal(document.activeElement.id, '');
    },
    'a control that is not there any more moves nothing'() {
        const { frame, draw, state } = page({ select: [1300] }, 'select');
        const place = placeOf(frame, 'select');
        draw({ tick: [900] });
        putBack(frame, place);
        assert.deepEqual(state.moves, []);
    },
    'without a changed control the focused one is the measure'() {
        const { frame, draw, state } = page({ field: [1300] }, 'field');
        const place = placeOf(frame, null);
        draw({ field: [1350] });
        putBack(frame, place);
        assert.deepEqual(state.moves, [{ top: 1050, behavior: 'instant' }]);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message);
    }
}

process.stdout.write(JSON.stringify(results));
