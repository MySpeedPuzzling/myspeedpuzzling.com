// Runs assets/keep_place.js (a frame drawn again after every choice keeps its place) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/KeepPlaceScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { placeOf, putBack } from '../assets/keep_place.js';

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

const scenarios = {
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
