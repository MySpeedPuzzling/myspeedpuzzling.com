// Runs the real Stimulus controller of "Choose your rounds" (assets/controllers/round_choice_controller.js, with the real
// @hotwired/stimulus) in jsdom for tests/RoundChoiceScriptTest.php: what the bar says before Save, the question about
// paid rounds, the place chips and the note on two rounds at the same time. The scenarios' names come on stdin as a JSON
// list; one object of observed facts per scenario is printed.
//
// By hand: echo '["bar"]' | node tests/round-choice-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The package's "main" is its UMD build - the controller imports named exports, like the bundler gives it
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/choose-rounds/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'sessionStorage']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: RoundChoiceController } = await import('../assets/controllers/round_choice_controller.js');
const { default: RegistrationQuestionController } = await import('../assets/controllers/registration_question_controller.js');

const application = new Application(window.document.documentElement);
await application.start();
application.register('round-choice', RoundChoiceController);
application.register('registration-question', RegistrationQuestionController);

const settle = () => clock.advance(20);
const plural = (one, many) => ({ message: `{1}1 ${one}|[0,Inf[%count% ${many}`, locale: 'en' });
const texts = {
    places: plural('place', 'places'),
    waitlists: plural('waitlist', 'waitlists'),
    rounds: plural('round', 'rounds'),
    ticked: '%count% ticked',
    mostUnfolded: 3,
    giveUp: 'You give up: %rounds%',
    sameTime: 'Same time as %rounds%.',
    paidRounds: 'You paid for %rounds%.',
    paidAhead: 'You paid already.',
    questionsAdded: plural('more question', 'more questions'),
};

// The page as templates/choose_registration_rounds.html.twig renders it: rounds of two places in two months
async function mount(rounds, { paidAhead = false, asksPaid = false, ends = false, adds = null, refused = false, questions = '' } = {}) {
    const row = (round) => `
        <label data-round-choice-target="row" data-place="${round.place ?? ''}">
            <input type="checkbox" data-round-choice-target="box" value="${round.name}" data-name="${round.name}" data-had="${round.had ?? false}"
                   data-paid="${round.paid === true}" data-full="${round.full === true}"${round.team ? ` data-team="${round.team}"` : ''}${round.start ? ` data-start="${round.start}"` : ''}${round.had ? ' checked' : ''}>
            <span data-round-note hidden></span>
        </label>`;
    const months = [...new Set(rounds.map((round) => round.month ?? 1))];
    document.body.innerHTML = `
        <form data-controller="round-choice" data-action="change->round-choice#update" data-round-choice-paid-ahead-value="${paidAhead}">
            <div data-round-choice-target="chips" hidden${refused ? ' data-refused' : ''}>${['', 'Mill', 'Harbour'].map((place) => `<button type="button" data-action="round-choice#place" data-place="${place}"></button>`).join('')}</div>
            ${months.map((month) => `<details data-round-choice-target="month"><summary><span data-round-choice-target="monthTicked" hidden><span></span></span><span data-round-choice-target="monthCount">all</span></summary>${rounds.filter((round) => (round.month ?? 1) === month).map(row).join('')}</details>`).join('')}
            ${asksPaid ? '<div data-round-choice-target="paid"><input type="checkbox" id="paid"><label for="paid">I give back a paid round.</label></div>' : ''}
            ${ends ? '<div data-round-choice-target="ends"><input type="checkbox" id="ends"><label for="ends">My registration ends.</label></div>' : ''}
            ${questions}
            <span data-round-choice-target="summary">Tick the rounds.</span>
            <button type="submit" class="btn btn-primary" data-round-choice-target="submit">Save</button>
        </form>`;
    document.querySelector('form').dataset.roundChoiceTextsValue = JSON.stringify({ ...texts, adds, ends: ends ? { text: 'Without a round it ends.', button: 'Cancel my registration' } : null });
    await settle();
}

const box = (name) => document.querySelector(`input[value="${name}"]`);
const tick = (name) => box(name).click();
const bar = () => document.querySelector('[data-round-choice-target="summary"]').textContent;
const canSave = () => !document.querySelector('[data-round-choice-target="submit"]').disabled;
const question = () => {
    const element = document.querySelector('[data-round-choice-target="paid"]');

    return element.hidden ? null : element.querySelector('label').textContent;
};
const note = (name) => box(name).parentElement.querySelector('[data-round-note]').textContent;
const show = (place) => document.querySelector(`button[data-place="${place}"]`).click();
const shown = () => [...document.querySelectorAll('[data-round-choice-target="row"]')].filter((row) => !row.hidden && !row.closest('details').hidden).map((row) => row.querySelector('input').value);
const months = () => [...document.querySelectorAll('[data-round-choice-target="monthCount"]')].filter((count) => !count.closest('details').hidden).map((count) => count.textContent);

const scenarios = {
    async bar() {
        await mount([{ name: 'Evening 1' }, { name: 'Evening 2', had: true }, { name: 'Night', full: true }, { name: 'Final', full: true }]);
        const start = { bar: bar(), canSave: canSave() };
        tick('Evening 1');
        tick('Night');
        tick('Final');
        const added = { bar: bar(), canSave: canSave() };
        tick('Evening 2');

        return { start, added, both: bar() };
    },

    async paid() {
        await mount([{ name: 'Evening 1', had: true, paid: true }, { name: 'Evening 2', had: true, paid: true }], { asksPaid: true });
        const start = question();
        tick('Evening 2');
        const one = question();
        const yes = document.getElementById('paid');
        yes.click();
        const answered = yes.checked;
        tick('Evening 1');
        const two = question();

        return { start, one, answered, two, answeredForTwo: yes.checked, required: yes.required };
    },

    async paidAhead() {
        await mount([{ name: 'Night', had: true, full: true }, { name: 'Final', had: true, full: true }], { asksPaid: true, paidAhead: true });
        tick('Night');
        const oneLeft = question();
        tick('Final');

        return { oneLeft, nothingLeft: question() };
    },

    // "Not on the list?": the rounds they chose on the name they let go of, ticked
    async letGoOf() {
        await mount([{ name: 'Evening 1', had: 'name', paid: true }, { name: 'Evening 2', had: 'name', full: true }, { name: 'Night' }], { asksPaid: true });
        const again = { bar: bar(), question: question() };
        tick('Evening 1');

        return { again, without: { bar: bar(), question: question() } };
    },

    // The page of a registration without an account: the last round given back ends it
    async ends() {
        await mount([{ name: 'Evening 1', had: true }, { name: 'Evening 2' }], { ends: true });
        const facts = () => ({
            bar: bar(),
            button: document.querySelector('[data-round-choice-target="submit"]').textContent,
            red: document.querySelector('[data-round-choice-target="submit"]').className === 'btn btn-delete',
            yes: document.getElementById('ends').checked,
            asks: !document.querySelector('[data-round-choice-target="ends"]').hidden,
        });
        const start = facts();
        tick('Evening 1');
        const none = facts();
        tick('Evening 2');

        return { start, none, another: facts() };
    },

    // One person registers the whole pair or team: each says itself what it takes, also on a waitlist
    async wholeTeams() {
        await mount([{ name: 'Solo' }, { name: 'Night', full: true }, { name: 'Pairs', full: true, team: '1 pair on the waitlist' }, { name: 'Teams', team: '1 team with 4 places' }]);
        tick('Pairs');
        const waits = bar();
        ['Solo', 'Night', 'Teams'].forEach(tick);

        return { waits, all: bar() };
    },

    // The form of a registration without an account says it in a sentence
    async adds() {
        await mount([{ name: 'Evening 1' }], { adds: 'You are asking for: %rounds%' });
        const start = bar();
        tick('Evening 1');

        return { start, ticked: bar() };
    },

    // Paid for, and the last round: the red button is the yes to the end, the question about the money is asked beside it
    async endsPaid() {
        await mount([{ name: 'Evening 1', had: true, paid: true }, { name: 'Night', had: true, full: true }], { asksPaid: true, ends: true });
        const facts = () => ({
            bar: bar(),
            button: document.querySelector('[data-round-choice-target="submit"]').textContent,
            ends: document.getElementById('ends').checked,
            question: question(),
            required: document.getElementById('paid').required,
            answered: document.getElementById('paid').checked,
        });
        tick('Night');
        const oneLeft = facts();
        tick('Evening 1');
        const none = facts();
        document.getElementById('paid').click();
        const answered = facts();
        tick('Evening 1');

        return { oneLeft, none, answered, kept: facts() };
    },

    // A folded month says how many are ticked in it; a chip opens the short ones only
    async folds() {
        const month = (number, count) => Array.from({ length: count }, (_, index) => ({ name: `M${number} ${index + 1}`, month: number, place: 'Mill' }));
        await mount([...month(1, 4), ...month(2, 2)]);
        const facts = () => [...document.querySelectorAll('details')].map((details) => {
            const label = details.querySelector('[data-round-choice-target="monthTicked"]');

            return [details.open, label.hidden ? null : label.textContent];
        });
        const start = facts();
        tick('M1 1');
        tick('M1 3');
        tick('M2 2');
        const ticked = facts();
        tick('M2 2');
        show('Mill');

        return { start, ticked, byPlace: facts() };
    },

    async places() {
        await mount([
            { name: 'Evening 1', place: 'Mill' },
            { name: 'Evening 2', place: 'Mill', had: true },
            { name: 'Night', place: 'Harbour' },
            { name: 'Final', place: 'Mill', month: 2 },
        ]);
        tick('Evening 2');
        show('Harbour');
        const harbour = { shown: shown(), months: months() };
        show('');

        return { harbour, everywhere: { shown: shown(), months: months() } };
    },

    // A refused form is a new page: the place chosen before is chosen on it again. A visit of its own starts with every place
    async refused() {
        const rounds = [{ name: 'Evening 1', place: 'Mill' }, { name: 'Night', place: 'Harbour' }];
        const facts = () => ({ chosen: [...document.querySelectorAll('button[data-place][aria-pressed="true"]')].map((chip) => chip.dataset.place), shown: shown() });
        await mount(rounds);
        show('Harbour');
        const before = facts();
        await mount(rounds, { refused: true });
        const once = facts();
        await mount(rounds, { refused: true });
        const twice = facts();
        show('');
        await mount(rounds, { refused: true });
        const everywhere = shown();
        show('Mill');
        await mount(rounds);
        const visit = shown();
        await mount(rounds.slice(1), { refused: true });

        return { before, once, twice, everywhere, visit, gone: shown() };
    },

    // The organiser's own questions (templates/_registration_question.html.twig): one for two rounds, one for the last of them
    async questions() {
        await mount([{ name: 'Pairs' }, { name: 'Teams' }, { name: 'Solo' }], {
            questions: `<p data-round-choice-target="questionAdded"></p>
                <div data-round-choice-target="questions" hidden>
                    <div data-registration-question data-round-choice-target="question" data-rounds="Pairs Teams" hidden><input id="both"></div>
                    <fieldset data-registration-question data-round-choice-target="question" data-rounds="Teams" data-controller="registration-question" hidden>
                        <input type="radio" name="size" id="small"><input type="radio" name="size" id="large">
                        <button type="button" data-action="registration-question#takeBack">Take my answer back</button>
                        <details><summary data-action="click->registration-question#reveal">Add more people</summary><input id="more"></details>
                    </fieldset>
                </div>`,
        });
        const facts = () => ({
            card: !document.querySelector('[data-round-choice-target="questions"]').hidden,
            asked: [...document.querySelectorAll('[data-registration-question]')].map((question) => !question.hidden),
            said: document.querySelector('[data-round-choice-target="questionAdded"]').textContent,
        });
        tick('Solo');
        const solo = facts();
        tick('Teams');
        const teams = facts();
        document.getElementById('both').value = 'Typed';
        document.getElementById('large').click();
        const changes = [];
        document.querySelector('form').addEventListener('change', (event) => changes.push(event.target.id));
        document.querySelector('fieldset button').click();
        const back = { marked: document.querySelectorAll('fieldset input:checked').length, changes: [...changes], focused: document.activeElement.id };
        const names = document.getElementById('more').closest('details');
        names.querySelector('summary').click();
        // What a browser does with that tap and jsdom does not
        names.open = true;
        await settle();
        const more = document.activeElement.id;
        tick('Teams');
        const none = facts();
        tick('Pairs');

        return { solo, teams, back, more, none, pairs: { ...facts(), typed: document.getElementById('both').value } };
    },

    // "I don't know yet" and an answer never stand together
    async notKnownYet() {
        await mount([{ name: 'Pairs' }], {
            questions: `<fieldset data-controller="registration-question" data-action="input->registration-question#known change->registration-question#known">
                <input type="hidden" id="asked" value="1">
                <input id="name"><input type="checkbox" id="friday">
                <input type="checkbox" id="unknown" data-registration-question-target="unknown" data-action="registration-question#notKnownYet">
            </fieldset>`,
        });
        const [name, friday, unknown] = ['name', 'friday', 'unknown'].map((id) => document.getElementById(id));
        const type = (words) => {
            name.value = words;
            name.dispatchEvent(new Event('input', { bubbles: true }));
        };
        const facts = () => [name.value, friday.checked, unknown.checked];
        type('Kim');
        friday.click();
        unknown.click();
        const ticked = facts();
        unknown.click();
        const back = facts();
        unknown.click();
        type(' ');
        const space = facts();
        type('Sam');
        const typed = facts();
        unknown.click();
        friday.click();

        return { ticked, back, space, typed, marked: facts(), asked: document.getElementById('asked').value };
    },

    async sameTime() {
        await mount([{ name: 'Evening 1', start: '100' }, { name: 'Evening 2', start: '100' }, { name: 'Night', start: '200' }, { name: 'Some day' }, { name: 'Another day' }]);
        ['Evening 1', 'Evening 2', 'Night', 'Some day', 'Another day'].forEach(tick);
        const all = ['Evening 1', 'Evening 2', 'Night', 'Some day'].map(note);
        tick('Evening 2');

        return { all, one: note('Evening 1'), canSave: canSave() };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
