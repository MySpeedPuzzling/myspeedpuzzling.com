// Runs the Solo / Pair / Team picker (assets/controllers/copuzzler_picker_controller.js) with the real Stimulus, Bootstrap and
// Tom Select in jsdom, for tests/CoPuzzlerPickerThirdPersonScriptTest.php: somebody else is picked for a pair that has a
// person already. Prints {scenario: facts} for the scenarios given on stdin as a JSON list.
//
// Faked: fetch (the suggestions) and the clock (moved on past the time in which a second tap counts as a double tap, and to
// the days of `calendarDays`).
//
// By hand: echo '["cancel"]' | node tests/copuzzler-picker-third-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const modules = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
};

registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'FocusEvent', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}
window.HTMLElement.prototype.scrollIntoView = () => {};
// While the focus moves from one element to another, jsdom says that the page has none. Tom Select then takes it for
// another browser tab, believes its box still has the focus and takes it back once the search answers
window.document.hasFocus = () => true;

const person = (code, label) => ({ key: `code:${code.toLowerCase()}`, value: `#${code}`, label, code, guest: false, country: null, avatar: null, count: 3, pairCount: 3 });
const TOM = person('TOM', 'Tom %new%');
const EVA = person('EVA', 'Eva');
const JAN = person('JAN', 'Jan');
let teams = [];
let people = [TOM, EVA, JAN];
globalThis.fetch = window.fetch = async () => ({ ok: true, status: 200, json: async () => ({ teams, people: structuredClone(people) }) });

const { Application } = await import(modules['@hotwired/stimulus']);
const { default: CopuzzlerPickerController } = await import('../assets/controllers/copuzzler_picker_controller.js');
const application = Application.start(document.documentElement);
application.register('copuzzler-picker', CopuzzlerPickerController);

const now = Date.now.bind(Date);
let ahead = 0;
globalThis.Date = class extends Date {
    constructor(...given) {
        super(...(given.length === 0 ? [now() + ahead] : given));
    }

    static now() {
        return now() + ahead;
    }
};

const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const until = async (done, cap = 5000) => {
    for (const start = now(); !done() && now() - start < cap;) {
        await wait(5);
    }
    // What must not happen gets a moment to happen
    await wait(20);
};
const $ = (selector) => document.querySelector(selector);
const target = (name, tag = 'div', rest = '') => `<${tag} data-copuzzler-picker-target="${name}" ${rest}></${tag}>`;
const attribute = (value) => JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;');

// templates/_copuzzler_picker.html.twig: what the controller reads. Every text not looked at here is its own name
const TEXTS = {
    ...Object.fromEntries(['pickSomeone', 'pairWith', 'teamNamed', 'teamOf', 'timesTogether', 'firstTime', 'you', 'trackedIt', 'guest', 'addGuest', 'addSeveral', 'pendingText', 'pendingAddOne', 'pendingAddSeveral', 'nobodyAdded', 'remove', 'whichOne', 'whoWith', 'yourTeams', 'completeTeam', 'people', 'showAll', 'showLess', 'full', 'undo', 'searchPlaceholder', 'searchFailed', 'noResults', 'leavingTime', 'hideTeam', 'teamHidden', 'hidePair', 'pairHidden', 'hideFailed'].map((name) => [name, name])),
    thirdQuestion: 'Replace %name%?',
    thirdText: '%name% stays, %new% joins.',
    thirdReplace: 'Replace %name%',
};

async function mount(defaultMode = 'solo') {
    document.body.innerHTML = '';
    await wait(5);
    document.body.innerHTML = `<form><div data-controller="copuzzler-picker" data-copuzzler-picker-suggestions-url-value="/people" data-copuzzler-picker-search-url-value="/search" data-copuzzler-picker-default-mode-value="${defaultMode}" data-copuzzler-picker-texts-value="${attribute(TEXTS)}">
        ${['solo', 'pair', 'team'].map((mode) => `<button type="button" data-mode="${mode}" data-copuzzler-picker-target="modeButton" data-action="copuzzler-picker#switchMode"></button>`).join('')}
        ${target('notice')}
        <div data-copuzzler-picker-target="card">
            <div data-copuzzler-picker-target="summary">${target('summaryText', 'span')}<button type="button" id="change" data-action="copuzzler-picker#expand"></button></div>
            <div data-copuzzler-picker-target="body">
                ${target('chips')}${target('identity')}
                <div data-copuzzler-picker-target="teamsSection">${target('teamsLabel')}${target('teams')}</div>
                <div data-copuzzler-picker-target="peopleSection">${target('peopleLabel')}${target('people')}</div>
                <label data-copuzzler-picker-target="searchLabel"></label>${target('search', 'select')}
                <div data-copuzzler-picker-target="pending">${target('pendingText', 'p')}${target('pendingAdd', 'button', 'type="button" data-action="copuzzler-picker#addPending"')}${target('pendingDiscard', 'button', 'type="button"')}</div>
                <div data-copuzzler-picker-target="nameRow">${target('nameToggle', 'button', 'type="button"')}<div data-copuzzler-picker-target="nameField"><input name="team_name" value="" data-copuzzler-picker-target="nameInput" data-action="input->copuzzler-picker#nameChanged"></div></div>
                ${target('doneButton', 'button', 'type="button"')}
            </div>
        </div>
        <div class="modal fade" id="third" tabindex="-1" data-copuzzler-picker-target="third"><div class="modal-dialog"><div class="modal-content">
            <h2 data-third-words="thirdQuestion"></h2><div id="text" data-third-words="thirdText"></div>
            <button type="button" id="team" data-action="copuzzler-picker#answerThird" data-answer="team"></button>
            <button type="button" id="replace" data-action="copuzzler-picker#answerThird" data-answer="replace" data-third-words="thirdReplace"></button>
            <button type="button" id="cancel" data-bs-dismiss="modal"></button>
        </div></div></div>
        ${target('inputs')}
        <script type="application/json" data-copuzzler-picker-target="initial">{}</script>
    </div></form>`;
    await wait(20);
}

const press = (selector) => $(selector).click();
const sent = () => [...document.querySelectorAll('input[name="group_players[]"]')].map((input) => input.value);
const mode = () => $('[data-mode][aria-checked="true"]').dataset.mode;
const isOpen = () => $('#third').classList.contains('show');
const offered = (who) => `[data-action="copuzzler-picker#pickPerson"][data-key="${who.key}"]`;
const facts = () => ({ sent: sent(), mode: mode(), open: isOpen(), focus: document.activeElement.id || document.activeElement.dataset.mode || document.activeElement.tagName });

async function pick(who) {
    if (!$('[data-copuzzler-picker-target="summary"]').hidden) {
        press('#change');
    }
    await until(() => $(offered(who)) !== null);
    press(offered(who));
}

async function pairWithTomThenTyped(text) {
    await mount();
    press('[data-mode="pair"]');
    await pick(TOM);
    press('#change');
    await until(() => $('select').tomselect !== undefined);
    const search = $('select').tomselect;
    search.focus();
    search.control_input.value = text;
    search.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(20);

    return search;
}

async function pairWithTomThenEva() {
    await mount();
    press('[data-mode="pair"]');
    await pick(TOM);
    await pick(EVA);
}

// The window has opened, and the time in which a second tap counts as a double tap is over
const opened = async () => {
    await until(isOpen);
    ahead += 1000;
};
const closed = () => until(() => !isOpen() && !document.body.classList.contains('modal-open'));

const scenarios = {
    async words() {
        await pairWithTomThenEva();
        await opened();

        return { ...facts(), words: ['h2', '#text', '#replace'].map((selector) => $(`#third ${selector}`).textContent) };
    },
    async cancel() {
        await pairWithTomThenEva();
        await opened();
        press('#cancel');
        await closed();

        return facts();
    },
    async replace() {
        await pairWithTomThenEva();
        await opened();
        press('#replace');
        await closed();

        return facts();
    },
    async team() {
        await pairWithTomThenEva();
        await opened();
        press('#team');
        await closed();

        return facts();
    },
    // Jan was in a team put together before, with a name: the answer is about these three
    async teamAfterAnother() {
        await mount();
        press('[data-mode="team"]');
        await pick(JAN);
        await until(() => sent().length === 1);
        $('[name="team_name"]').value = 'The old one';
        press('[data-mode="pair"]');
        await pick(TOM);
        await pick(EVA);
        await opened();
        press('#team');
        await closed();

        return { ...facts(), name: $('[name="team_name"]').value };
    },
    async doubleTap() {
        await pairWithTomThenEva();
        press('#replace');
        await opened();

        return facts();
    },
    // A guest typed into the search
    async typed() {
        const search = await pairWithTomThenTyped('Aunt Zoe');
        search.createItem('Aunt Zoe');
        await opened();
        const asked = $('#text').textContent;
        press('#team');
        await closed();

        return { ...facts(), asked };
    },
    // Saved with a name typed and not added, then "Add “Aunt Zoe”"
    async pending() {
        await pairWithTomThenTyped('Aunt Zoe');
        $('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
        press('[data-copuzzler-picker-target="pendingAdd"]');
        await opened();
        press('#replace');
        await closed();

        return facts();
    },
    // Six teams, the most frequent one with somebody the suggestions do not know (an unclaimed spot of an imported result)
    async teamsOffered() {
        const team = (id, count, members) => ({ id, name: null, size: members.length + 1, count, together: count, last: null, score: 1, archived: false, members });
        teams = [
            team('short', 9, [TOM.key, EVA.key, 'a:1']),
            team('fourth', 4, [TOM.key, EVA.key]),
            team('first', 7, [TOM.key, JAN.key]),
            team('fifth', 3, [EVA.key, JAN.key]),
            team('second', 6, [TOM.key, EVA.key, JAN.key]),
            team('third', 5, [JAN.key, TOM.key]),
        ];
        await mount();
        press('[data-mode="team"]');
        await until(() => $('[data-team-id]') !== null);
        teams = [];

        return { offered: [...document.querySelectorAll('.copuzzler-option--team')].map((button) => button.dataset.teamId) };
    },
    // "Done" folds the card up; without solo (Pairs & teams, "Who solved it?" of My data) it stays open and has none
    async done() {
        const offersDone = () => !$('[data-copuzzler-picker-target="body"]').hidden && !$('[data-copuzzler-picker-target="doneButton"]').hidden;
        await mount();
        press('[data-mode="pair"]');
        await pick(TOM);
        press('#change');
        const withSolo = offersDone();
        await mount('pair');
        await pick(TOM);
        await until(() => sent().length === 1);

        return { withSolo, open: !$('[data-copuzzler-picker-target="body"]').hidden, withoutSolo: offersDone() };
    },
    // "Somebody else?" above the search: seen only with somebody offered or picked, always the field's name
    async searchLabel() {
        const shown = () => !$('[data-copuzzler-picker-target="searchLabel"]').classList.contains('visually-hidden');
        people = [];
        await mount();
        press('[data-mode="pair"]');
        await until(() => $('select').tomselect !== undefined);
        const nobody = shown();
        $('select').tomselect.createItem('Aunt Zoe');
        await until(() => sent().length === 1);
        press('#change');
        const picked = shown();
        people = [TOM, EVA, JAN];
        await mount();
        press('[data-mode="pair"]');
        await until(() => $(offered(TOM)) !== null);

        return { nobody, picked, offered: shown() };
    },
    // How long ago "together" was: by the calendar of the device, at every hour, in every zone, over a day of 23 or 25 hours
    async calendarDays() {
        await mount();
        const picker = application.getControllerForElementAndIdentifier($('[data-controller="copuzzler-picker"]'), 'copuzzler-picker');
        const clock = (zone, day, time) => {
            process.env.TZ = zone;
            ahead = new Date(`${day}T${time}:00`).getTime() - now();
        };
        const day = (from, days) => new Date(Date.parse(`${from}T00:00:00Z`) + days * 86400000).toISOString().slice(0, 10);
        const words = {};
        for (const [zone, today] of [
            ['UTC', '2026-12-28'],
            ['America/Los_Angeles', '2026-12-28'],
            ['Pacific/Auckland', '2026-12-28'],
            // The clocks change: the day itself, and the day after
            ['Europe/Prague', '2027-03-28'],
            ['Europe/Prague', '2027-03-29'],
            ['Europe/Prague', '2026-10-25'],
            ['Europe/Prague', '2026-10-26'],
        ]) {
            for (const time of ['00:10', '11:59', '12:01', '23:50']) {
                clock(zone, today, time);
                const said = [1, 0, -1, -2, -13, -14].map((days) => picker.relativeTime(day(today, days))).join(', ');
                (words[said] ??= []).push(`${zone} ${today} ${time}`);
            }
        }

        // On the card, late in the evening: together today, 30 days ago (still recent, before whoever was there more often) and 31
        clock('UTC', '2026-12-28', '23:50');
        teams = [{ id: 'today', name: null, size: 3, count: 4, together: 4, last: '2026-12-28', score: 1, archived: false, members: [TOM.key, EVA.key] }];
        people = [
            { ...TOM, count: 9, last: '2026-11-27' },
            { ...EVA, count: 2, last: '2026-11-28' },
            { ...JAN, count: 5, last: null },
        ];
        await mount();
        press('[data-mode="team"]');
        await until(() => $('[data-team-id]') !== null);
        const card = $('[data-team-id]').textContent;
        const order = [...document.querySelectorAll('[data-action="copuzzler-picker#pickPerson"]')].map((button) => button.dataset.key);
        teams = [];
        people = [TOM, EVA, JAN];
        ahead = 0;

        return { words, onTheCard: card.includes('today'), order };
    },
    // "Tom" typed: Tom stands above "Add as a guest", and Enter takes Tom. Nobody of the name: the guest
    async guestLast() {
        const list = (search) => [...search.dropdown_content.querySelectorAll('[data-selectable]')].map((row) => `${row.classList.contains('active') ? '*' : ''}${row.classList.contains('create') ? `+${row.querySelector('.create__name').textContent}` : row.querySelector('.pick-row__name').textContent}`);
        const enter = (search) => {
            const event = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
            Object.defineProperty(event, 'keyCode', { value: 13 });
            search.control_input.dispatchEvent(event);
        };
        const typed = async (text) => {
            await mount('team');
            await until(() => $('select').tomselect !== undefined && $(offered(TOM)) !== null);
            const search = $('select').tomselect;
            search.focus();
            search.control_input.value = text;
            search.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
            await wait(20);
            const rows = list(search);
            enter(search);
            await until(() => sent().length === 1);

            return [rows, sent()];
        };

        return { known: await typed('Tom'), nobody: await typed('Aunt Zoe') };
    },
    async several() {
        const search = await pairWithTomThenTyped('Aunt Zoe, Uncle Bob');
        search.createItem('Aunt Zoe, Uncle Bob');
        await wait(20);

        return facts();
    },
};

const result = {};
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    result[name] = await scenarios[name]();
}
process.stdout.write(JSON.stringify(result), () => process.exit(0));
