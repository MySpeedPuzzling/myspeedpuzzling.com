// Runs four small controllers of the event wizard in jsdom with the real Stimulus, for tests/WizardSmallScriptsTest.php:
// stale_preview_controller.js ("Add the next dates": the button creates what the list shows) and past_day_controller.js
// ("This day has passed"), wizard_bar_controller.js (Back and Continue have a ground only while they float) and the
// Puzzles grid's automatic reveal time (event_wizard_puzzles_controller.js). Prints {scenario: "ok" | error}.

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

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/new-event', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no layout: the bar stands 900 px below its parent's top, or where `floatsAt` says while it is sticky
const layout = { place: 900, floatsAt: null, resized: null };
globalThis.ResizeObserver = class { constructor(callback) { layout.resized = callback; } observe() {} disconnect() { layout.resized = null; } };
window.HTMLElement.prototype.getBoundingClientRect = function () {
    return { top: this.classList.contains('wz-bar') ? (this.style.position === 'static' ? layout.place : layout.floatsAt ?? layout.place) : 0 };
};

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: StalePreviewController } = await import('../assets/controllers/stale_preview_controller.js');
const { default: PastDayController } = await import('../assets/controllers/past_day_controller.js');
const { default: WizardBarController } = await import('../assets/controllers/wizard_bar_controller.js');

const application = new Application(document.documentElement);
await application.start();
application.register('stale-preview', StalePreviewController);
application.register('past-day', PastDayController);
application.register('wizard-bar', WizardBarController);
const { default: EventWizardPuzzlesController } = await import('../assets/controllers/event_wizard_puzzles_controller.js');
application.register('event-wizard-puzzles', EventWizardPuzzlesController);

const settle = () => clock.advance(20);
const hidden = (id) => document.getElementById(id).hidden;

function put(id, value, event) {
    document.getElementById(id).value = value;
    document.getElementById(id).dispatchEvent(new Event(event, { bubbles: true }));
}

// As templates/event_wizard/series_dates.html.twig renders it with a preview
async function dates() {
    document.body.innerHTML = `
        <div data-controller="stale-preview" data-action="input->stale-preview#check change->stale-preview#check click->stale-preview#checkSoon formdata->stale-preview#keep">
            <form id="answers" data-stale-preview-target="answers"><input id="count" name="count" value="6"><div id="rows"></div><button type="button" id="add">Add</button></form>
            <form><div data-stale-preview-target="item" data-dates-item="2027-01-16"><input id="name" name="names[2027-01-16]" data-pattern-name="January" value="January"><input type="checkbox" id="tick" data-proposed="1" checked>
                    <div data-date-rounds><div data-round-rows-target="list"><div data-round-row><input id="start" data-field="startTime" value="19:00"></div></div></div></div>
                <div data-stale-preview-target="item" data-dates-item="2027-01-23" data-own-rounds><input data-pattern-name="23 January" value="23 January"><input type="checkbox" data-proposed="0">
                    <div data-date-rounds><div data-round-rows-target="list"></div></div></div>
                <div id="note" data-stale-preview-target="stale" hidden></div>
                <button id="again" data-stale-preview-target="stale" hidden></button><button id="create" data-stale-preview-target="fresh"></button></form>
        </div>`;
    await settle();
}

const day = (shift) => {
    const date = new Date();
    date.setDate(date.getDate() + shift);

    return `${String(date.getDate()).padStart(2, '0')}.${String(date.getMonth() + 1).padStart(2, '0')}.${date.getFullYear()}`;
};

// As templates/event_wizard/basics.html.twig
async function when(first, last = '', several = false) {
    document.body.innerHTML = `
        <div data-controller="past-day" data-action="change->past-day#check">
            <input id="first" data-past-day-target="first" value="${first}"><input type="checkbox" id="several" data-past-day-target="several"${several ? ' checked' : ''}>
            <input id="last" data-past-day-target="last" value="${last}"><p id="past" data-past-day-target="note" hidden></p>
        </div>`;
    await settle();
}

const scenarios = {
    async 'an answer changed after the list: no "Add the dates", back with the answer'() {
        await dates();
        assert.deepEqual([hidden('create'), hidden('again'), hidden('note')], [false, true, true]);
        put('count', '7', 'input');
        assert.deepEqual([hidden('create'), hidden('again'), hidden('note')], [true, false, false]);
        put('count', '6', 'input');
        assert.deepEqual([hidden('create'), hidden('again'), hidden('note')], [false, true, true]);
    },
    async 'a round added by its button counts, a name in the list does not'() {
        await dates();
        put('name', 'New Year Cup', 'input');
        assert.equal(hidden('create'), false);
        document.getElementById('add').addEventListener('click', () => { document.getElementById('rows').innerHTML = '<input name="moreRounds[1][category]" value="duo">'; });
        document.getElementById('add').click();
        await settle();
        assert.equal(hidden('create'), true);
    },
    async 'the list made again takes along only what was changed by hand'() {
        // jsdom raises no "formdata" of its own
        const sent = () => {
            const event = Object.assign(new Event('formdata', { bubbles: true }), { formData: new FormData() });
            document.getElementById('answers').dispatchEvent(event);

            return [...event.formData].map((entry) => entry.join('='));
        };
        await dates();
        assert.deepEqual(sent(), ['kept[rounds][2027-01-23]=']);
        put('name', 'Christmas Eve Special', 'input');
        document.getElementById('tick').checked = false;
        put('start', '20:30', 'input');
        assert.equal(hidden('create'), false);
        assert.deepEqual(sent(), ['kept[names][2027-01-16]=Christmas Eve Special', 'kept[ticks][2027-01-16]=0', 'kept[rounds][2027-01-16][0][startTime]=20:30', 'kept[rounds][2027-01-23]=']);
        put('name', ' ', 'input');
        assert.equal(sent().length, 3);
    },
    async 'a restored page still knows the previewed answers'() {
        await dates();
        put('count', '7', 'input');
        const copy = document.body.firstElementChild;
        copy.remove();
        await settle();
        document.body.append(copy);
        await settle();
        assert.equal(hidden('create'), true);
    },
    async 'only a day before today is said to have passed'() {
        for (const [first, past] of [[day(-1), true], [day(0), false], [day(1), false], ['', false], ['soon', false]]) {
            await when(first);
            assert.equal(!hidden('past'), past, first);
        }
        put('first', day(-30), 'change');
        assert.equal(hidden('past'), false);
    },
    async 'an event of more days has passed with its last one'() {
        await when(day(-1), day(1), true);
        assert.equal(hidden('past'), true);
        document.getElementById('several').checked = false;
        document.getElementById('several').dispatchEvent(new Event('change', { bubbles: true }));
        assert.equal(hidden('past'), false);
    },
    async 'the bar is plain only at its place at the end of the step'() {
        Object.assign(layout, { place: 900, floatsAt: 400 });
        document.body.innerHTML = '<div data-controller="wizard-bar"><form><div class="wz-bar" id="bar"></div></form></div>';
        await settle();
        const plain = () => document.getElementById('bar').classList.contains('is-in-place');
        assert.equal(plain(), false, 'floats over the content');
        layout.floatsAt = null;
        window.dispatchEvent(new Event('scroll'));
        assert.equal(plain(), true, 'scrolled to the end');
        // A fold opens above it: its place moves down, the bar stays in the window
        Object.assign(layout, { place: 1500, floatsAt: 900 });
        layout.resized();
        assert.equal(plain(), false, 'the step grew');
        assert.equal(document.getElementById('bar').style.position, '', 'measured without a trace');
    },
    async 'the automatic reveal time stands only under a round revealed automatically'() {
        // As templates/event_wizard/puzzles.html.twig renders it: the reveal chosen once, two rounds with their own choice
        const choice = (id, value, checked) => `<input type="radio" id="${id}" name="p[revealMode]" value="${value}"${checked ? ' checked' : ''}>`;
        const round = (id) => `<section data-event-wizard-puzzles-row="${id}"><select id="own-${id}" data-event-wizard-puzzles-override-choice>
                <option value="" selected></option><option value="public"></option><option value="automatic"></option><option value="stopwatch"></option><option value="manual"></option></select>
                <p id="at-${id}" data-event-wizard-puzzles-automatic-at>22:40</p></section>`;
        document.body.innerHTML = `<div data-controller="event-wizard-puzzles" data-event-wizard-puzzles-brands-value="[]" data-event-wizard-puzzles-secret-field-value="p[secret]" data-event-wizard-puzzles-reveal-field-value="p[revealMode]">
            <form><input type="checkbox" id="secret" name="p[secret]" checked>${choice('automatic', 'automatic', true)}${choice('stopwatch', 'stopwatch', false)}${choice('manual', 'manual', false)}${round('a')}${round('b')}</form></div>`;
        await settle();
        const shown = () => [!hidden('at-a'), !hidden('at-b')];
        const pick = (id) => { document.getElementById(id).checked = true; document.getElementById(id).dispatchEvent(new Event('change', { bubbles: true })); };
        assert.deepEqual(shown(), [true, true], 'automatic for every round');
        pick('stopwatch');
        assert.deepEqual(shown(), [false, false], 'when I start the round\'s stopwatch');
        put('own-b', 'automatic', 'change');
        assert.deepEqual(shown(), [false, true], 'one round automatic on its own');
        pick('automatic');
        assert.deepEqual(shown(), [true, true], 'back to automatic');
        put('own-a', 'stopwatch', 'change');
        assert.deepEqual(shown(), [false, true], 'one round at the stopwatch start');
        document.getElementById('secret').checked = false;
        document.getElementById('secret').dispatchEvent(new Event('change', { bubbles: true }));
        put('own-a', '', 'change');
        assert.deepEqual(shown(), [false, true], 'not secret: nothing is revealed - but the round of its own choice');
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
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
