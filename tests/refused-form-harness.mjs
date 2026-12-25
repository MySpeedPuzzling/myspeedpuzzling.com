// Runs organizer_landing_controller.js with the real Stimulus in jsdom on a refused form of an organiser, for
// tests/RefusedFormScriptTest.php: where the focus is after it came back. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/duplicate-event', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no layout: what was scrolled to is written down
let scrolledTo = null;
window.Element.prototype.scrollIntoView = function () { scrolledTo = this; };
let fieldEndsAt = 5000;
window.Element.prototype.getBoundingClientRect = function () { return { top: 0, height: 100, bottom: this.id === 'place' ? fieldEndsAt : 100 }; };
window.matchMedia = () => ({ matches: true });

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: OrganizerLandingController } = await import('../assets/controllers/organizer_landing_controller.js');
const application = new Application(document.documentElement);
application.register('organizer-landing', OrganizerLandingController);
await application.start();

// Lets the frames and timers of the page pass, on the clock above: a busy machine changes nothing
const settle = () => clock.advance(50);
const focused = () => document.activeElement.id;
const refusedNotice = '<div id="notice" data-organizer-refused><a id="show" href="#card" data-action="organizer-landing#show">Show me</a></div>';

// As event_manage/_refused.html.twig and form/fields.html.twig render it
async function page(fields, { notice = refusedNotice, target = 'card' } = {}) {
    document.body.innerHTML = '';
    await settle();
    scrolledTo = null;
    document.body.innerHTML = `<div data-controller="organizer-landing" data-organizer-landing-target-value="${target}">${notice}<form><div id="card">${fields}</div></form></div>`;
    await settle();
}

const good = '<div class="field"><input id="good" value="Cup"></div>';
const wrong = '<div class="field" id="place"><input id="wrong" class="is-invalid"><p class="invalid-feedback">Enter a name.</p></div>';

const scenarios = {
    async 'the first wrong field has the focus, not its card'() {
        await page(`${good}${wrong}<div class="field"><input id="second" class="is-invalid"></div>`);
        assert.equal(focused(), 'wrong');
        assert.equal(scrolledTo.id, 'place');
    },
    async 'on a short form the notice stays on the screen with the field'() {
        fieldEndsAt = 500;
        await page(good + wrong);
        assert.deepEqual([focused(), scrolledTo.id], ['wrong', 'notice']);
    },
    async '"Show me" leads to the same field again'() {
        await page(good + wrong);
        document.getElementById('good').focus();
        document.getElementById('show').click();
        assert.equal(focused(), 'wrong');
    },
    async 'a page without a landing card finds it as well'() {
        await page(wrong, { target: '' });
        assert.equal(focused(), 'wrong');
    },
    async 'a fold it stands in opens'() {
        await page(`<details id="outer"><summary>More</summary><details id="inner"><summary>More</summary>${wrong}</details></details>`);
        assert.deepEqual([document.getElementById('outer').open, document.getElementById('inner').open, focused()], [true, true, 'wrong']);
    },
    async 'a message about a group: its first tick'() {
        await page(`${good}<fieldset class="field"><legend>Rounds</legend><input type="checkbox" id="round"><input type="checkbox" id="other"><p class="invalid-feedback">Choose at least one round.</p></fieldset>`);
        assert.equal(focused(), 'round');
    },
    async 'the places of one round: its row, not the whole card'() {
        await page('<div class="rr-setting"><input id="right"></div><div class="rr-setting" id="place"><input type="checkbox" id="offered"><input id="places" class="is-invalid"><p class="invalid-feedback">Enter a number.</p></div>');
        assert.deepEqual([focused(), scrolledTo.id], ['places', 'place']);
    },
    async 'a hidden field and an empty message are passed over'() {
        await page(`<input type="hidden" class="is-invalid" id="unseen"><div hidden><input class="is-invalid" id="folded"></div><p class="invalid-feedback"></p>${wrong}`);
        assert.equal(focused(), 'wrong');
    },
    async 'a date: its place, so that no calendar covers the message'() {
        await page('<div class="field" id="place"><input id="date" class="date-picker is-invalid"><p class="invalid-feedback">Choose the date.</p></div>');
        assert.equal(focused(), 'place');
    },
    async 'the list of a picker stays closed and opens on the next focus'() {
        document.body.innerHTML = '';
        await settle();
        document.body.innerHTML = `<div data-controller="organizer-landing">${refusedNotice}<div class="field"><select id="pick" class="is-invalid"></select><input id="control"></div></div>`;
        const settings = { openOnFocus: true };
        let opened = null;
        document.getElementById('control').addEventListener('focus', () => { opened = settings.openOnFocus; });
        document.getElementById('pick').tomselect = { settings, control_input: document.getElementById('control') };
        await settle();
        assert.deepEqual([focused(), opened, settings.openOnFocus], ['control', false, true]);
    },
    async 'nothing marked: the card, without one the notice itself'() {
        await page(good);
        assert.equal(focused(), 'card');
        await page(good, { target: '' });
        assert.equal(focused(), 'notice');
    },
    async 'a page that is not a refused form lands where it did'() {
        await page(wrong, { notice: '' });
        assert.equal(focused(), 'card');
    },
    async 'Back does not take the focus once more'() {
        await page(good + wrong);
        document.dispatchEvent(new Event('turbo:before-cache'));
        const copy = document.body.innerHTML;
        document.body.innerHTML = '';
        await settle();
        document.body.innerHTML = copy;
        await settle();
        assert.equal(document.activeElement, document.body);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    fieldEndsAt = 5000;

    try {
        await scenario();
        assert.deepEqual(clock.errors, []);
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
