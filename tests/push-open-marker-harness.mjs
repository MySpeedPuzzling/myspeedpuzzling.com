// Runs the push open marker's clean-up (assets/push_open_marker.js) through its scenarios and prints
// {"scenarios": {scenario: "ok" | error}} as JSON. tests/PushOpenMarkerScriptTest.php asserts every scenario is "ok".

import assert from 'node:assert/strict';
import { installPushOpenMarkerCleanup, urlWithoutPushOpenMarker } from '../assets/push_open_marker.js';

const ID = '018d0009-0000-0000-0000-0000000000a1';

function fakePage(href) {
    const listeners = {};
    const calls = [];
    const doc = { addEventListener: (name, listener) => { listeners[name] = listener; } };
    const win = {
        location: { href },
        history: {
            state: { turbo: { restorationIdentifier: 'r1' } },
            replaceState: (state, title, url) => calls.push({ state, url }),
        },
    };
    installPushOpenMarkerCleanup(doc, win);

    return { load: () => listeners['turbo:load'](), calls };
}

const scenarios = {
    'a page without the marker is left alone': () => {
        assert.equal(urlWithoutPushOpenMarker('https://myspeedpuzzling.com/en/notifications'), null);
        assert.equal(urlWithoutPushOpenMarker('https://myspeedpuzzling.com/en/sheet?tab=people'), null);
    },
    'the marker alone goes with its question mark': () => assert.equal(
        urlWithoutPushOpenMarker(`https://myspeedpuzzling.com/en/notifications?pushed=${ID}`),
        '/en/notifications',
    ),
    'other parameters and the fragment stay': () => assert.equal(
        urlWithoutPushOpenMarker(`https://myspeedpuzzling.com/en/sheet/1?tab=people&filter=asks&pushed=${ID}#row`),
        '/en/sheet/1?tab=people&filter=asks#row',
    ),
    'turbo:load replaces the address and keeps Turbo state': () => {
        const page = fakePage(`https://myspeedpuzzling.com/en/profile?pushed=${ID}#hidden-results`);
        page.load();
        assert.deepEqual(page.calls, [{ state: { turbo: { restorationIdentifier: 'r1' } }, url: '/en/profile#hidden-results' }]);
    },
    'turbo:load without the marker changes nothing': () => {
        const page = fakePage('https://myspeedpuzzling.com/en/profile');
        page.load();
        assert.deepEqual(page.calls, []);
    },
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
