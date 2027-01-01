// Runs the real Stimulus controller of "When was it?" in the add / edit-time form
// (assets/controllers/event_day_hint_controller.js, with the real @hotwired/stimulus) in jsdom for
// tests/EventDayHintScriptTest.php: the endpoint answers (or fails), the player picks the event, taps "Use" or "Keep my
// date" - what is shown, what the date field holds and that the form is never submitted. The scenarios' names come on
// stdin as a JSON list; one object of observed facts per scenario is printed.
//
// Faked: fetch (the endpoint - every call is recorded and answered as the scenario says) and flatpickr, except in `realPicker`.
//
// By hand: echo '["useDay"]' | node tests/event-day-hint-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

// The browser's zone the controller sends - fixed, whatever machine runs the test
process.env.TZ = 'UTC';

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'URLSearchParams', 'URL', 'AbortController']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const world = { calls: [], answer: null, submits: 0 };

// The endpoint: `world.answer` is the JSON it answers, `'offline'` a failed request, a number an error status
globalThis.fetch = async (url) => {
    world.calls.push(String(url));

    if (world.answer === 'offline') {
        throw new TypeError('Failed to fetch');
    }

    if (typeof world.answer === 'number') {
        return { ok: false, status: world.answer, json: async () => ({}) };
    }

    return { ok: true, status: 200, json: async () => world.answer };
};

const { Application } = await import(stimulusUrl);
const { default: EventDayHintController } = await import('../assets/controllers/event_day_hint_controller.js');

const application = Application.start(window.document.documentElement);
application.register('event-day-hint', EventDayHintController);

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
// The controller asks 250 ms after the last change
const hinted = () => settle(400);

const PUZZLE = '018d0003-0000-0000-0000-000000000005';
const EVENT = '018d0004-0000-0000-0000-000000000001';
const HINT = { hint: { day: '24.10.2026', text: 'Hazel Grove Open was on 24 Oct 2026. Did you solve it that day?', use: 'Use 24 Oct 2026', keep: 'Keep my date' } };

// The form as _solving_time_form.html.twig renders it: the competition card holds the controller and its output
async function mount({ competition = '', flatpickr = true, day = '11.12.2026' } = {}) {
    document.body.innerHTML = `
        <form name="puzzle_add_form">
            <input name="puzzle_add_form[puzzle]" value="${PUZZLE}">
            <input name="puzzle_add_form[finishedAt]" value="${day}">
            <input type="hidden" name="group_players[]" value="">
            <div data-controller="event-day-hint" data-event-day-hint-url-value="/en/solving-time-event-day-hint">
                <input name="puzzle_add_form[competition]" value="${competition}">
                <div data-event-day-hint-target="output" id="output"></div>
            </div>
        </form>`;
    world.submits = 0;
    form().addEventListener('submit', (event) => {
        world.submits += 1;
        event.preventDefault();
    });

    if (flatpickr) {
        // flatpickr's setDate(date, triggerChange, format) as the date-picker controller attaches it
        const date = field('finishedAt');
        date._flatpickr = {
            setDate(value, triggerChange) {
                date.value = value;
                world.setDateTriggered = triggerChange;
                if (triggerChange) {
                    date.dispatchEvent(new window.Event('change', { bubbles: true }));
                }
            },
        };
    }

    await settle();
}

const form = () => document.querySelector('form');
const field = (name) => form().elements.namedItem('puzzle_add_form[' + name + ']');
const buttons = () => [...document.querySelectorAll('#output button')];

function pick(competition) {
    field('competition').value = competition;
    field('competition').dispatchEvent(new window.Event('change', { bubbles: true }));
}

function state() {
    return {
        text: document.querySelector('#output .event-day-hint-text')?.textContent ?? null,
        buttons: buttons().map((button) => button.textContent),
        buttonTypes: buttons().map((button) => button.type),
        date: field('finishedAt').value,
        calls: world.calls.length,
        submits: world.submits,
    };
}

const scenarios = {
    // Nothing picked: nothing asked, nothing shown
    async idle() {
        await mount();
        world.answer = HINT;
        await hinted();

        return state();
    },
    // Picking the event asks once with the form's fields and shows the line
    async shown() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();

        return { ...state(), firstCall: world.calls[0] };
    },
    // "Use" sets the day through flatpickr (with its change event), the line goes, the form is not submitted
    async useDay() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        // The server answers null for the form's own day
        world.answer = { hint: null };
        buttons()[0].click();
        await hinted();

        return { ...state(), triggered: world.setDateTriggered === true };
    },
    // Without flatpickr (it failed to load) the plain input gets the day
    async useDayPlainInput() {
        await mount({ flatpickr: false });
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        world.answer = { hint: null };
        buttons()[0].click();
        await hinted();

        return state();
    },
    // "Keep my date" hides it, and the same answer is not shown again for this event, puzzle and day
    async keep() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        buttons()[1].click();
        await settle();
        const kept = state();
        pick(EVENT);
        await hinted();

        return { kept, again: state() };
    },
    // A failed request, an error status or garbage: nothing shown, nothing thrown, the form untouched
    async failures() {
        const results = {};

        for (const [name, answer] of Object.entries({ offline: 'offline', error: 500, garbage: { hint: { day: 5 } }, empty: {} })) {
            await mount();
            world.answer = answer;
            pick(EVENT);
            await hinted();
            results[name] = state();
        }

        return results;
    },
    // A change elsewhere in the form (a time box) asks nothing new and keeps the line; a new day asks again
    async repeatChange() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        field('puzzle').dispatchEvent(new window.Event('change', { bubbles: true }));
        await hinted();
        const unchanged = state();
        world.answer = { hint: null };
        field('finishedAt').value = '10.12.2026';
        field('finishedAt').dispatchEvent(new window.Event('change', { bubbles: true }));
        await hinted();

        return { unchanged, newDay: state() };
    },
    // A day the picker refuses (flatpickr leaves the field empty) keeps the player's date
    async refusedDay() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        field('finishedAt')._flatpickr.setDate = function (value, triggerChange) {
            field('finishedAt').value = value === '24.10.2026' ? '' : value;
            if (triggerChange) {
                field('finishedAt').dispatchEvent(new window.Event('change', { bubbles: true }));
            }
        };
        buttons()[0].click();
        await hinted();

        return state();
    },
    // The real flatpickr with the field's own options, the device's picker on a phone and our calendar with a mouse: "Use" within
    // one year and over New Year
    async realPicker() {
        const { default: buildPicker } = await import('flatpickr');
        const { addClearButton } = await import('../assets/datepicker_locale.js');
        const results = {};

        for (const [device, agent] of Object.entries({ phone: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) Mobile/15E148', computer: 'Mozilla/5.0 (X11; Linux x86_64)' })) {
            Object.defineProperty(globalThis, 'navigator', { value: { userAgent: agent }, configurable: true });

            for (const [name, day] of Object.entries({ 'within one year': '11.12.2026', 'over New Year': '01.01.2027', 'no day before': '', 'refused over New Year': '01.01.2027' })) {
                world.calls = [];
                await mount({ flatpickr: false, day });
                const date = field('finishedAt');
                const picker = buildPicker(date, { altInput: true, altFormat: 'j M Y', dateFormat: 'd.m.Y', maxDate: '01.01.2027', minDate: name.startsWith('refused') ? '01.12.2026' : undefined, disableMobile: false });
                const clear = addClearButton(picker, 'Clear', document);
                const fired = { change: 0, input: 0 };
                const thrown = [];
                const onError = (event) => {
                    thrown.push(event.message);
                    event.preventDefault();
                };
                window.addEventListener('error', onError);
                form().addEventListener('change', (event) => { fired.change += event.target === date ? 1 : 0; });
                form().addEventListener('input', (event) => { fired.input += event.target === date ? 1 : 0; });
                world.answer = HINT;
                pick(EVENT);
                await hinted();
                world.answer = { hint: null };
                buttons()[0].click();
                await hinted();
                window.removeEventListener('error', onError);
                results[device + ', ' + name] = {
                    ...state(),
                    shown: picker.mobileInput?.value ?? picker.altInput.value,
                    calendar: picker.isMobile ? null : picker.monthsDropdownContainer.selectedOptions[0]?.textContent + ' ' + picker.currentYearElement.value,
                    clearable: clear === null ? null : !clear.button.hidden,
                    fired,
                    thrown,
                };
                picker.destroy();
            }
        }

        return results;
    },
    // Taking the event away clears the line
    async cleared() {
        await mount();
        world.answer = HINT;
        pick(EVENT);
        await hinted();
        pick('');
        await hinted();

        return state();
    },
};

let input = '';

for await (const chunk of process.stdin) {
    input += chunk;
}

const results = [];

for (const name of JSON.parse(input)) {
    world.calls = [];
    world.answer = null;
    world.setDateTriggered = null;

    try {
        results.push(await scenarios[name]());
    } catch (crash) {
        results.push({ crashed: String(crash?.stack ?? crash) });
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
