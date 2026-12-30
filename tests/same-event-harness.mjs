// Runs the real Stimulus controller of "Is it one of these?" under the day of a new event
// (assets/controllers/same_event_controller.js, with the real @hotwired/stimulus) in jsdom for tests/SameEventScriptTest.php:
// what is asked and when, and what the page shows. The scenarios' names come on stdin as a JSON list; one object of observed
// facts per scenario is printed.
//
// Faked: fetch (every call is recorded and answered when the scenario says so).
//
// By hand: echo '["complete"]' | node tests/same-event-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/new-event/basics', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'URLSearchParams', 'URL', 'AbortController']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const world = { calls: [] };

// Each request waits until the scenario answers it
globalThis.fetch = (url, { signal }) => new Promise((resolve, reject) => {
    const call = {
        url: String(url),
        aborted: false,
        answer: (html, more = {}) => resolve({ ok: true, status: 200, redirected: false, text: async () => html, ...more }),
        fail: () => reject(new TypeError('Failed to fetch')),
    };
    signal.addEventListener('abort', () => {
        call.aborted = true;
        reject(new Error('aborted'));
    });
    world.calls.push(call);
});

const { Application } = await import(stimulusUrl);
const { default: SameEventController } = await import('../assets/controllers/same_event_controller.js');

Application.start(window.document.documentElement).register('same-event', SameEventController);

const settle = (ms = 20) => new Promise((resolve) => setTimeout(resolve, ms));
const asked = () => settle(160);

async function mount({ name = '', country = '', day = '' } = {}) {
    document.body.innerHTML = `
        <form>
            <input name="f[name]" value="${name}">
            <input type="radio" name="f[isOnline]" value="0" checked>
            <input type="radio" name="f[isOnline]" value="1">
            <input name="f[location]" value="">
            <input name="f[locationCountryCode]" value="${country}">
            <input name="f[dateFrom]" value="${day}">
            <input name="f[description]" value="">
            <div id="place" data-controller="same-event" data-same-event-url-value="/en/new-event/same" data-same-event-draft-value="d1"></div>
        </form>`;
    world.submits = 0;
    document.querySelector('form').addEventListener('submit', (event) => {
        world.submits += 1;
        event.preventDefault();
    });
    await asked();
}

const field = (name) => document.querySelector(`[name="f[${name}]"]`);

function type(name, value) {
    field(name).value = value;
    field(name).dispatchEvent(new window.Event('input', { bubbles: true }));
}

function leave(name, value) {
    type(name, value);
    field(name).dispatchEvent(new window.Event('change', { bubbles: true }));
}

const shown = () => document.getElementById('place').textContent;
const FULL = { name: 'Hedgehog Open', country: '7', day: '15.05.2027' };

const scenarios = {
    // Nothing is asked before everything is there, nor while typing; then once
    async complete() {
        await mount();
        leave('name', 'Hedgehog Open');
        await asked();
        leave('locationCountryCode', '7');
        await asked();
        type('dateFrom', '15.05.2027');
        await asked();
        const before = world.calls.length;
        // The calendar tells it twice
        leave('dateFrom', '15.05.2027');
        leave('dateFrom', '15.05.2027');
        await asked();
        world.calls[0]?.answer('<p>found</p>');
        await settle();

        return { before, calls: world.calls.length, url: world.calls[0]?.url, shown: shown(), submits: world.submits };
    },
    // Online needs no country
    async online() {
        await mount({ name: 'Hedgehog Open', day: '15.05.2027' });
        const before = world.calls.length;
        document.querySelectorAll('[name="f[isOnline]"]')[1].checked = true;
        document.querySelectorAll('[name="f[isOnline]"]')[1].dispatchEvent(new window.Event('change', { bubbles: true }));
        await asked();

        return { before, url: world.calls[0]?.url };
    },
    // Another field asks nothing; another day asks again and the older answer no longer counts
    async newer() {
        await mount(FULL);
        leave('description', 'Bring your own mat');
        await asked();
        const other = world.calls.length;
        leave('dateFrom', '16.05.2027');
        await asked();
        world.calls[1].answer('<p>second</p>');
        await settle();
        world.calls[0].answer('<p>first</p>');
        await settle();

        return { other, calls: world.calls.length, olderAborted: world.calls[0].aborted, shown: shown() };
    },
    // What was found goes when nothing is found for the new day, and when the name is taken away
    async gone() {
        await mount(FULL);
        world.calls[0].answer('<p>found</p>');
        await settle();
        leave('dateFrom', '16.05.2027');
        await asked();
        world.calls[1].answer('', { status: 204 });
        await settle();
        const nothing = shown();
        leave('dateFrom', '15.05.2027');
        await asked();
        world.calls[2].answer('<p>found</p>');
        await settle();
        const again = shown();
        leave('name', '');
        await asked();

        return { nothing, again, noName: shown(), calls: world.calls.length };
    },
    // Offline, an error, a sign-in page: nothing shown, and the same question may be asked again
    async failures() {
        const results = {};

        for (const [name, answer] of Object.entries({
            offline: (call) => call.fail(),
            error: (call) => call.answer('<p>broken</p>', { ok: false, status: 500 }),
            signedOut: (call) => call.answer('<p>Sign in</p>', { redirected: true }),
        })) {
            world.calls = [];
            await mount(FULL);
            answer(world.calls[0]);
            await settle();
            const after = shown();
            leave('description', 'x');
            await asked();
            results[name] = { shown: after, calls: world.calls.length };
        }

        return results;
    },
    // The form is sent while the answer is still out
    async waiting() {
        await mount(FULL);
        document.querySelector('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));

        return { submits: world.submits, calls: world.calls.length };
    },
};

let input = '';

for await (const chunk of process.stdin) {
    input += chunk;
}

const results = [];

for (const name of JSON.parse(input)) {
    world.calls = [];

    try {
        results.push(await scenarios[name]());
    } catch (crash) {
        results.push({ crashed: String(crash?.stack ?? crash) });
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
