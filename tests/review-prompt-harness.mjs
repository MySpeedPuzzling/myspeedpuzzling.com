// Runs the rating window's rule (assets/review_prompt.js) through its scenarios and prints
// {"scenarios": {scenario: "ok" | error}} as JSON. tests/ReviewPromptScriptTest.php asserts every scenario is "ok".

import assert from 'node:assert/strict';
import { AFTER_PUSH_ASK_MS, ASK_AGAIN_MS, SETTLED_MS, reviewStep } from '../assets/review_prompt.js';

const NOW = 1_796_342_400_000; // 2026-12-03T00:00:00Z
const DAY = 24 * 60 * 60 * 1000;
const ago = (ms) => String(NOW - ms);
const step = (stored) => reviewStep({ firstSave: ago(30 * DAY), asked: null, pushAsked: null, ...stored }, NOW);

const scenarios = {
    'the first result saved in the app is only remembered': () => {
        assert.equal(step({ firstSave: null }), 'remember');
        assert.equal(step({ firstSave: '' }), 'remember');
    },
    'an unreadable or future first save starts again': () => {
        assert.equal(step({ firstSave: 'yesterday' }), 'remember');
        assert.equal(step({ firstSave: ago(-DAY) }), 'remember');
    },
    'the first three days wait': () => {
        assert.equal(SETTLED_MS, 3 * DAY);
        assert.equal(step({ firstSave: ago(SETTLED_MS - 1) }), 'wait');
        assert.equal(step({ firstSave: ago(SETTLED_MS) }), 'ask');
    },
    'once in four months': () => {
        assert.equal(ASK_AGAIN_MS, 120 * DAY);
        assert.equal(step({ asked: ago(1000) }), 'wait');
        assert.equal(step({ asked: ago(ASK_AGAIN_MS - 1) }), 'wait');
        assert.equal(step({ asked: ago(ASK_AGAIN_MS) }), 'ask');
    },
    'not on the day the notifications question was asked': () => {
        assert.equal(step({ pushAsked: ago(3000) }), 'wait');
        assert.equal(step({ pushAsked: ago(AFTER_PUSH_ASK_MS) }), 'ask');
    },
    'asks when nothing stands in the way': () => assert.equal(step({}), 'ask'),
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error && error.message ? error.message : error);
    }
}

process.stdout.write(JSON.stringify({ scenarios: results }));
