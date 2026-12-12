// Runs the push soft ask's 30-day rule (assets/push_soft_ask.js) through its scenarios and prints
// {"scenarios": {scenario: "ok" | error}} as JSON. tests/PushSoftAskScriptTest.php asserts every scenario is "ok".

import assert from 'node:assert/strict';
import { ASK_SNOOZE_MS, OFFER_DISMISSED_KEY, askAllowed, offerAllowed } from '../assets/push_soft_ask.js';

const NOW = 1_796_342_400_000; // 2026-12-03T00:00:00Z
const DAY = 24 * 60 * 60 * 1000;

const scenarios = {
    'never shown asks': () => {
        assert.equal(askAllowed(null, NOW), true);
        assert.equal(askAllowed('', NOW), true);
    },
    'the period is 30 days': () => assert.equal(ASK_SNOOZE_MS, 30 * DAY),
    'shown a moment ago waits': () => assert.equal(askAllowed(String(NOW - 1000), NOW), false),
    'shown 29 days ago waits': () => assert.equal(askAllowed(String(NOW - 29 * DAY), NOW), false),
    'one millisecond before 30 days waits': () => assert.equal(askAllowed(String(NOW - ASK_SNOOZE_MS + 1), NOW), false),
    'exactly 30 days asks again': () => assert.equal(askAllowed(String(NOW - ASK_SNOOZE_MS), NOW), true),
    'shown 31 days ago asks again': () => assert.equal(askAllowed(String(NOW - 31 * DAY), NOW), true),
    'an unreadable value asks': () => {
        assert.equal(askAllowed('yesterday', NOW), true);
        assert.equal(askAllowed('0', NOW), true);
        assert.equal(askAllowed('-5', NOW), true);
    },
    'a value from the future (clock set back) asks': () => assert.equal(askAllowed(String(NOW + DAY), NOW), true),
    'the offer card shows until its "Not now"': () => {
        assert.equal(offerAllowed(null), true);
        assert.equal(offerAllowed(''), true);
    },
    'the offer card never shows again after "Not now", however long ago': () => {
        assert.equal(offerAllowed(String(NOW - 400 * DAY)), false);
        assert.equal(offerAllowed('1'), false);
    },
    'the offer has its own key, apart from the soft ask': () => assert.notEqual(OFFER_DISMISSED_KEY, 'msp-push-ask-snoozed-at'),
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
