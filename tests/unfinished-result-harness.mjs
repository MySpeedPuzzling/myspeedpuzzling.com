// Runs the real Stimulus controller of "I didn't finish within the time limit" in the add / edit-time form
// (assets/controllers/unfinished_result_controller.js, with the real @hotwired/stimulus) in jsdom for
// tests/UnfinishedResultScriptTest.php: the hint endpoint answers (or fails), the player picks the event, types a time,
// turns the switch on and off - what is shown, what is enabled and what the form would post. The scenarios' names come
// on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// Faked: fetch (the hint endpoint - every call is recorded and answered as the scenario says).
//
// By hand: echo '["asksLimit"]' | node tests/unfinished-result-harness.mjs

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'URLSearchParams', 'URL', 'AbortController']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const world = { calls: [], answer: null };
globalThis.world = world;

// The hint endpoint: `world.answer` is the JSON it answers, `'offline'` a failed request, a number an error status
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
const { default: UnfinishedResultController } = await import('../assets/controllers/unfinished_result_controller.js');

const application = Application.start(window.document.documentElement);
application.register('unfinished-result', UnfinishedResultController);

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
// The controller asks the hint 300 ms after the last change
const hinted = () => settle(450);

const ASKS_LIMIT = { round: { name: null, minutesLimit: null, category: 'solo', asksLimit: true } };
const ASKS_LIMIT_OF_ROUND = { round: { name: 'Qualification Round', minutesLimit: null, category: 'solo', asksLimit: true } };
const KNOWN_LIMIT = { round: { name: 'Qualification Round', minutesLimit: 60, category: 'solo', asksLimit: false } };

const texts = {
    round: '%round% · %minutes% min limit',
    nudge: '%time% is over the %minutes% min limit of %round%.',
    pieces_left_forms: { message: '{1}1 piece left|[0,Inf[%count% pieces left', locale: 'en' },
    time: 'Time',
    time_total: 'Total time, if you finished it afterwards',
    limit_for_everyone: '%round% has no time limit on MySpeedPuzzling yet - this sets it for everyone in the round.',
    limit_help: "The round's time limit - the event has none for this puzzle yet.",
};

// The form as _solving_time_form.html.twig + _unfinished_result_fields.html.twig render it - nothing asked yet
// (or `round` = the state the page was rendered with)
async function mount(round = {}, competition = '') {
    document.body.innerHTML = `
        <form name="puzzle_add_form"
              data-controller="unfinished-result"
              data-unfinished-result-hint-url-value="/en/solving-time-round-hint"
              data-unfinished-result-round-value='${JSON.stringify(round)}'
              data-unfinished-result-pieces-total-value="500"
              data-unfinished-result-texts-value='${JSON.stringify(texts).replace(/'/g, '&#39;')}'>
            <input type="hidden" name="puzzle_add_form[mode]" value="speed_puzzling">
            <input name="puzzle_add_form[puzzle]" value="018d0003-0000-0000-0000-000000000005">
            <input name="puzzle_add_form[competition]" value="${competition}">
            <input name="puzzle_add_form[finishedAt]" value="01.07.2024">
            <label class="field-label"><span class="field-label-text"><span data-unfinished-result-target="timeLabel" class="field-label-words required">Time</span><span class="field-star">*</span></span> <span class="field-optional">optional</span></label>
            <input name="puzzle_add_form[timeHours]" value="0">
            <input name="puzzle_add_form[timeMinutes]" value="0">
            <input name="puzzle_add_form[timeSeconds]" value="0">
            <div class="d-none" data-unfinished-result-target="timeHelp">Leave empty if you stopped when the time ran out.</div>
            <div class="d-none" data-unfinished-result-target="question" id="question">
                <div class="d-none" data-unfinished-result-target="roundLine" id="round-line"><span data-unfinished-result-target="roundText"></span></div>
                <input type="checkbox" name="puzzle_add_form[unfinished]" value="1" disabled data-unfinished-result-target="switch" data-action="unfinished-result#render">
                <div class="d-none" data-unfinished-result-target="nudge" id="nudge"></div>
                <div class="d-none" data-unfinished-result-target="details" id="details">
                    <input name="puzzle_add_form[piecesPlaced]" disabled data-unfinished-result-target="pieces">
                    <span data-unfinished-result-target="piecesTotal"></span>
                    <span data-unfinished-result-target="piecesLeft"></span>
                    <div class="d-none" data-unfinished-result-target="limitRow" id="limit-row">
                        <input name="puzzle_add_form[timeLimitMinutes]" disabled data-unfinished-result-target="limit">
                        <div data-unfinished-result-target="limitHelp"></div>
                    </div>
                </div>
            </div>
        </form>`;
    await settle();
}

const form = () => document.querySelector('form');
const field = (name) => form().elements.namedItem('puzzle_add_form[' + name + ']');
const shown = (id) => {
    let element = document.getElementById(id);

    while (element !== null) {
        if (element.classList.contains('d-none')) {
            return false;
        }
        element = element.parentElement;
    }

    return true;
};

function set(name, value) {
    const input = field(name);
    input.value = value;
    input.dispatchEvent(new window.Event(name === 'competition' ? 'change' : 'input', { bubbles: true }));
}

function toggleSwitch() {
    field('unfinished').click();
}

// What the player sees and what the form would post now
function state() {
    const posted = [...new window.FormData(form()).keys()].map((key) => key.replace(/^puzzle_add_form\[(.*)\]$/, '$1'));
    const submit = new window.Event('submit', { cancelable: true, bubbles: true });
    form().dispatchEvent(submit);

    return {
        question: shown('question'),
        switchEnabled: field('unfinished').disabled === false,
        on: field('unfinished').checked,
        roundLine: shown('round-line'),
        nudge: shown('nudge'),
        details: shown('details'),
        limitShown: shown('limit-row'),
        limitEnabled: field('timeLimitMinutes').disabled === false,
        piecesEnabled: field('piecesPlaced').disabled === false,
        limitHelp: document.querySelector('[data-unfinished-result-target="limitHelp"]').textContent,
        timeLabel: document.querySelector('[data-unfinished-result-target="timeLabel"]').textContent,
        timeRequired: document.querySelector('[data-unfinished-result-target="timeLabel"]').classList.contains('required'),
        timeMarks: document.querySelectorAll('label > .field-label-text > .field-star, label > .field-optional').length,
        posted: posted.filter((key) => ['unfinished', 'piecesPlaced', 'timeLimitMinutes'].includes(key)),
        submitBlocked: submit.defaultPrevented,
    };
}

const scenarios = {
    // No round for the puzzle at the event (or a round without a limit): the switch whatever the time, the limit with it
    async asksLimit() {
        await mount();
        world.answer = ASKS_LIMIT;
        set('competition', '018d0004-0000-0000-0000-000000000001');
        await hinted();
        const picked = state();

        set('timeMinutes', '41');
        await hinted();
        const timeTyped = state();

        toggleSwitch();
        await settle();
        const on = state();

        toggleSwitch();
        await settle();
        const offAgain = state();

        return { calls: world.calls.length, firstCall: world.calls[0], picked, timeTyped, on, offAgain };
    },
    // A round without a limit: its name in the help - the limit becomes the round's for everyone
    async asksLimitOfRound() {
        await mount();
        world.answer = ASKS_LIMIT_OF_ROUND;
        set('competition', '018d0004-0000-0000-0000-000000000001');
        await hinted();
        toggleSwitch();
        await settle();

        return state();
    },
    // A round with a known limit: never the limit field; the existing rules (hidden within the limit, nudge over it)
    async knownLimit() {
        await mount();
        world.answer = KNOWN_LIMIT;
        set('competition', '018d0004-0000-0000-0000-000000000001');
        await hinted();
        const picked = state();

        set('timeMinutes', '41');
        await settle();
        const withinLimit = state();

        set('timeHours', '1');
        set('timeMinutes', '10');
        await settle();
        const overLimit = state();

        toggleSwitch();
        await settle();
        const on = state();

        return { picked, withinLimit, overLimit, on };
    },
    // Of 500 pieces: what is left beside the field as it is typed - nothing for an empty field, all of them or more
    async piecesLeft() {
        await mount();
        world.answer = KNOWN_LIMIT;
        set('competition', '018d0004-0000-0000-0000-000000000001');
        await hinted();
        toggleSwitch();
        const said = {};

        for (const typed of ['499', '498', '495', '479', '', '500', '501', 'x']) {
            set('piecesPlaced', typed);
            await settle();
            said[`typed ${typed}`] = document.querySelector('[data-unfinished-result-target="piecesLeft"]').textContent;
        }

        return said;
    },
    // The hint cannot be fetched (offline, an error page): no round - the form works as without the controller
    async offline() {
        await mount();
        world.answer = 'offline';
        set('competition', '018d0004-0000-0000-0000-000000000001');
        await hinted();
        const offline = state();

        world.answer = 500;
        set('timeMinutes', '41');
        set('competition', '018d0004-0000-0000-0000-000000000002');
        await hinted();

        return { offline, errorPage: state() };
    },
    // Rendered asking the limit (a deep link, a refused submit), then another event picked and the hint fails: the
    // rendered round is not kept for another question - nothing is asked, nothing of it posted
    async renderedThenFailed() {
        await mount(ASKS_LIMIT.round, '018d0004-0000-0000-0000-000000000001');
        const rendered = state();

        world.answer = 'offline';
        set('competition', '018d0004-0000-0000-0000-000000000002');
        await hinted();

        return { rendered, failed: state() };
    },
    // The answer of the release before (no `asksLimit`, a round without a limit): no round, as that release meant it
    async olderAnswer() {
        await mount();
        world.answer = { round: { name: null, minutesLimit: null, category: 'solo' } };
        set('competition', '018d0004-0000-0000-0000-000000000001');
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

    try {
        results.push(await scenarios[name]());
    } catch (crash) {
        results.push({ crashed: String(crash?.stack ?? crash) });
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
