// Runs assets/controllers/online_round_settings_controller.js and organizer_edit_form_controller.js (both use
// assets/invalid_field_opener.js) in jsdom with the real Stimulus, for tests/OnlineRoundSettingsScriptTest.php: the browser refuses a form with a wrong number and can show its message only
// beside a field that is seen. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        // Only an undo after a refused save visits a page
        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const visit = () => {};', format: 'module', shortCircuit: true };
        }

        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: OnlineRoundSettingsController } = await import('../assets/controllers/online_round_settings_controller.js');
const { default: OrganizerEditFormController } = await import('../assets/controllers/organizer_edit_form_controller.js');
const application = Application.start(document.documentElement);
application.register('online-round-settings', OnlineRoundSettingsController);
application.register('organizer-edit-form', OrganizerEditFormController);

// jsdom has no layout
const scrolled = [];
window.HTMLElement.prototype.scrollIntoView = function (options) { scrolled.push([this.name, options.behavior]); };

// Two folded parts, the number in the second (season.html.twig "More settings", organizer/_edit_row.html.twig)
async function page(days, controller = 'online-round-settings') {
    scrolled.length = 0;
    document.body.innerHTML = `
        <form action="/settings" data-controller="${controller}">
            <details id="other"><summary>Other</summary><input name="other" value="1"></details>
            <details id="more"><summary>More settings</summary><input type="number" name="days" min="0" max="60" value="${days}"></details>
            <button>Save</button>
        </form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    const sent = [];
    document.querySelector('form').addEventListener('submit', (event) => { event.preventDefault(); sent.push(event); });
    document.querySelector('button').click();

    return { sent: sent.length, open: [...document.querySelectorAll('details[open]')].map((part) => part.id), scrolled: [...scrolled] };
}

// "Allow late times" (venue-parts.md §5 "As built: late times"): its days only while on; switched off, a number the
// browser would refuse goes back to the last good one - hidden, it must never block the save
async function lateTimes() {
    scrolled.length = 0;
    document.body.innerHTML = `
        <form action="/settings" data-controller="online-round-settings" data-action="change->online-round-settings#draw">
            <input type="checkbox" id="late" data-online-round-settings-target="lateTimes">
            <div id="days-row" hidden data-online-round-settings-target="lateTimesDays"><input type="number" name="days" min="1" max="90" required value="14"></div>
        </form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    const late = document.getElementById('late');
    const row = document.getElementById('days-row');
    const days = row.querySelector('input');
    const flip = (on) => { late.checked = on; late.dispatchEvent(new Event('change', { bubbles: true })); };

    flip(true);
    assert.equal(row.hidden, false);
    days.value = '999';
    flip(false);
    assert.equal(row.hidden, true);
    assert.equal(days.value, '14');
    assert.deepEqual(scrolled, [], 'nothing scrolls to the field going away');
    flip(true);
    assert.equal(row.hidden, false);
}

// "Extra time after the limit" (extra-time.md): its minutes only while on, a refused number back to the last good one
async function extraTime() {
    scrolled.length = 0;
    document.body.innerHTML = `
        <form action="/settings" data-controller="online-round-settings" data-action="change->online-round-settings#draw">
            <input type="checkbox" id="extra" data-online-round-settings-target="extraTime">
            <div id="minutes-row" hidden data-online-round-settings-target="extraTimeMinutes"><input type="number" name="minutes" min="1" max="60" required value="10"></div>
        </form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    const extra = document.getElementById('extra');
    const row = document.getElementById('minutes-row');
    const minutes = row.querySelector('input');
    const flip = (on) => { extra.checked = on; extra.dispatchEvent(new Event('change', { bubbles: true })); };

    flip(true);
    assert.equal(row.hidden, false);
    minutes.value = '75';
    flip(false);
    assert.equal(row.hidden, true);
    assert.equal(minutes.value, '10');
    assert.deepEqual(scrolled, [], 'nothing scrolls to the field going away');
}

// "Order and labels" of a round's puzzles: a move belongs to no single panel, so it calls for the save bar. A form without
// one keeps its own Save (_organizer.scss hides it under `has-bar`)
async function moved(bar) {
    document.body.innerHTML = `
        <form action="/order" data-controller="organizer-edit-form">
            <ol>
                <li data-organizer-edit-form-item><input name="a" value="1" data-organizer-edit-form-position><button type="button" data-action="organizer-edit-form#move" data-organizer-edit-form-step-param="1">Down</button></li>
                <li data-organizer-edit-form-item><input name="b" value="2" data-organizer-edit-form-position></li>
            </ol>
            ${bar ? '<div class="mng-savebar"><button>Save</button></div>' : ''}
        </form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    document.querySelector('button').click();

    return [...document.querySelector('form').classList].filter((name) => name !== 'is-ready');
}

// An empty label there is the letter of its place, so the letter shown in the empty field stays where it is when a line moves,
// and after Z come numbers
async function letters() {
    const line = (index) => `<li data-organizer-edit-form-item><input name="n${index}" placeholder="?" data-organizer-edit-form-numbered="%letter%"><button type="button" data-action="organizer-edit-form#move" data-organizer-edit-form-step-param="1">Down</button></li>`;
    document.body.innerHTML = `<form action="/order" data-controller="organizer-edit-form"><ol>${Array.from({ length: 28 }, (_, index) => line(index)).join('')}</ol></form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    document.querySelector('button').click();
    const shown = [...document.querySelectorAll('input')].map((field) => [field.name, field.placeholder]);

    return [...shown.slice(0, 3), ...shown.slice(25)];
}

const scenarios = {
    'late times show their days only while allowed': lateTimes,
    'extra time shows its minutes only while on': extraTime,
    // At once, never smoothly: the browser closes its message when the page scrolls
    'a wrong number opens the part it stands in and is gone to at once': async () => assert.deepEqual(await page(99), { sent: 0, open: ['more'], scrolled: [['days', 'instant']] }),
    // A league's "More options" closed over the row whose panel holds the number
    'the organiser forms do the same': async () => assert.deepEqual(await page(99, 'organizer-edit-form'), { sent: 0, open: ['more'], scrolled: [['days', 'instant']] }),
    'a move calls for the save bar only where there is one': async () => assert.deepEqual([await moved(true), await moved(false)], [['is-dirty', 'has-bar'], ['is-dirty']]),
    'the letter in an empty label is the one of its place': async () => assert.deepEqual(await letters(), [['n1', 'A'], ['n0', 'B'], ['n2', 'C'], ['n25', 'Z'], ['n26', '27'], ['n27', '28']]),
    'a right one opens nothing': async () => assert.deepEqual(await page(3), { sent: 1, open: [], scrolled: [] }),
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

console.log(JSON.stringify(results));
process.exit(0);
