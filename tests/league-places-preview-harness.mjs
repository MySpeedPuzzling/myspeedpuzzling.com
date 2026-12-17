// Runs the real Stimulus controller of the league wizard's "Where and when" (assets/controllers/
// league_places_controller.js) in jsdom for tests/LeaguePlacesPreviewScriptTest.php: "Create the nights" creates what the
// preview shows, so it makes way while the answers below differ from the previewed ones. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/league-wizard/1/places', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: LeaguePlacesController } = await import('../assets/controllers/league_places_controller.js');

Application.start(document.documentElement).register('league-places', LeaguePlacesController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const place = (index, name) => `<div data-league-places-target="place">
    <input name="places[places][${index}][name]" value="${name}">
    <input name="places[places][${index}][side]" data-league-places-target="side"><div data-league-places-target="picks"></div></div>`;

// As templates/league_wizard/places.html.twig renders it, with and without the preview
async function mount(preview) {
    document.body.innerHTML = `
        ${preview ? '<form method="post" data-league-wizard-create-nights><button>Create the nights</button></form><div data-league-wizard-stale hidden></div>' : ''}
        <form id="league-wizard-places" action="/en/league-wizard/1/places" data-controller="league-places"
              data-action="input->league-places#changed change->league-places#changed optional-rows:change->league-places#rowsChanged">
            <div data-rows>${place(0, 'Old Mill')}</div>
            <div data-league-places-target="addPlace"><p data-league-places-target="oneSide" data-text="%side%" hidden></p></div>
            <input name="places[weeks]" value="3">
            <input name="places[awardsNight]" data-league-places-target="awardsDate" value="">
            <div data-league-places-target="season"></div>
        </form>`;
    await settle();
}

const create = () => document.querySelector('[data-league-wizard-create-nights]');
const stale = () => document.querySelector('[data-league-wizard-stale]');
const shown = () => ({ create: !create().hidden, stale: !stale().hidden });

function type(name, value) {
    const field = document.querySelector(`input[name="${name}"]`);
    field.value = value;
    field.dispatchEvent(new Event('input', { bubbles: true }));
}

const scenarios = {
    async 'a changed answer takes the button away, the old answer brings it back'() {
        await mount(true);
        assert.deepEqual(shown(), { create: true, stale: false });
        type('places[weeks]', '4');
        assert.deepEqual(shown(), { create: false, stale: true });
        type('places[weeks]', '3');
        assert.deepEqual(shown(), { create: true, stale: false });
        type('places[places][0][name]', 'Harbour Hall');
        assert.deepEqual(shown(), { create: false, stale: true });
    },
    async 'a place added is a change too'() {
        await mount(true);
        const rows = document.querySelector('[data-rows]');
        rows.insertAdjacentHTML('beforeend', place(1, ''));
        await settle();
        rows.dispatchEvent(new CustomEvent('optional-rows:change', { bubbles: true }));
        assert.deepEqual(shown(), { create: false, stale: true });
    },
    async 'Back brings the page with the changed answers: still no button'() {
        await mount(true);
        type('places[weeks]', '4');
        const body = document.body.cloneNode(true);
        document.body.replaceWith(body);
        await settle();
        assert.deepEqual(shown(), { create: false, stale: true });
        type('places[places][0][name]', 'Old Mill');
        assert.deepEqual(shown(), { create: false, stale: true });
        type('places[weeks]', '3');
        assert.deepEqual(shown(), { create: true, stale: false });
    },
    async 'before the preview there is nothing to take away'() {
        await mount(false);
        type('places[weeks]', '4');
        assert.equal(create(), null);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
