// Runs the real scripts of a question that names other puzzlers (named_puzzlers_controller.js with registration_question_controller.js, real
// @hotwired/stimulus) in jsdom on the page NamedPuzzlersScriptTest rendered (standard input). Prints {scenario: "ok" | error}.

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

let page = '';
for await (const part of process.stdin) {
    page += part;
}

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const person = (key, label, more = {}) => ({ key, value: '#X', label, code: key.toUpperCase(), guest: false, country: null, avatar: null, together: 0, score: 0, hidden: false, ...more });
const MINE = [person('alma', 'Alma Berg', { together: 3 }), person('guest:zed', 'Zed', { guest: true, code: null, together: 5 }), person('gone', 'Al Hidden', { hidden: true, together: 9 })];
const FOUND = [person('alma', 'Alma Berg'), person('al2', 'Al <b>Two'), person('me', 'Al Me')];
let requests = [];
let answer = (url) => ({ ok: true, json: async () => (url.includes('co-puzzlers') ? { people: MINE, teams: [] } : FOUND) });
globalThis.fetch = async (url) => {
    requests.push(String(url));

    return answer(String(url));
};

const { Application } = await import(stimulusUrl);
const { default: NamedPuzzlers } = await import('../assets/controllers/named_puzzlers_controller.js');
const { default: RegistrationQuestion } = await import('../assets/controllers/registration_question_controller.js');
NamedPuzzlers.WAIT = 0;

const $ = (selector) => document.querySelector(selector);
const all = (selector) => [...document.querySelectorAll(selector)];
const soon = () => new Promise((resolve) => { setTimeout(resolve, 5); });
const target = (name) => $(`[data-named-puzzlers-target="${name}"]`);
const words = (selector) => all(selector).map((one) => one.textContent.trim());
const chips = () => words('.named-puzzlers-chip .copuzzler-option__title');
const offered = (list) => words(`[data-named-puzzlers-target="${list}"] .copuzzler-option__title`);
const type = async (text) => {
    target('field').focus();
    target('field').value = text;
    target('field').dispatchEvent(new window.Event('input', { bubbles: true }));
    await soon();
};
// What a browser would send, empty fields left out
const sent = () => [...new window.FormData($('form')).entries()].filter(([name, value]) => value !== '' && !name.endsWith('[asked]')).map(([name, value]) => [name.replace(/^own\[[^\]]+]/, ''), value]);
const press = (key) => target('field').dispatchEvent(new window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));

const scenarios = {
    async 'the people they puzzled with are asked for once, at the first tap'() {
        assert.deepEqual(requests, []);
        target('field').focus();
        await soon();
        assert.equal(requests.length, 1);
        assert.deepEqual(offered('knownList'), ['Zed', 'Alma Berg'], 'the most often first, nobody hidden');
        assert.equal(target('written').hidden, true);
        target('field').blur();
        target('field').focus();
        await soon();
        assert.equal(requests.length, 1);
    },
    async 'a suggestion goes into a line with its account, a name as written without one'() {
        await type('al');
        assert.deepEqual(offered('knownList'), ['Alma Berg']);
        assert.deepEqual(offered('foundList'), ['Al <b>Two'], 'neither twice nor the person themselves');
        $('[data-named-puzzlers-target="foundList"] button').click();
        assert.equal(document.activeElement, target('field'));
        await type('Kim $& Reed');
        assert.equal($('[data-named-puzzlers-target="written"] button').textContent, 'Use “Kim $& Reed” as written');
        $('[data-named-puzzlers-target="written"] button').click();
        assert.deepEqual(chips(), ['Al <b>Two', 'Kim $& Reed']);
        assert.deepEqual(sent(), [['[people][1]', 'Al <b>Two'], ['[players][1]', 'al2'], ['[people][2]', 'Kim $& Reed']]);
        assert.equal(target('left').textContent, 'You can name 1 more.');
    },
    async 'Enter adds what is typed and never sends the form'() {
        let submitted = false;
        $('form').addEventListener('submit', () => { submitted = true; });
        await type('Alma Berg');
        assert.equal(press('Enter'), false);
        assert.deepEqual(sent(), [['[people][1]', 'Alma Berg']], 'whom they mean is theirs to say');
        assert.equal(press('Enter'), false);
        assert.equal(submitted, false);
    },
    async 'what is typed and not added is sent too'() {
        await type('Pat');
        assert.deepEqual(sent(), [['[people][typed]', 'Pat']]);
    },
    async 'full: the field goes, and comes back with the first one taken out'() {
        for (const name of ['One', 'Two', 'Three']) {
            await type(name);
            press('Enter');
        }

        assert.equal(target('adding').hidden, true);
        assert.equal(target('left').textContent, '');
        assert.equal(document.activeElement.getAttribute('aria-label'), 'Remove Three');
        all('.named-puzzlers-chip button')[0].click();
        assert.deepEqual(chips(), ['Two', 'Three']);
        assert.equal(target('adding').hidden, false);
        assert.equal(document.activeElement, target('field'));
        assert.deepEqual(sent(), [['[people][2]', 'Two'], ['[people][3]', 'Three']]);
    },
    async '"I do not know yet" takes the pills away and brings them back'() {
        await type('Kim');
        press('Enter');
        const unknown = $('[name$="[unknown]"]');
        unknown.click();
        assert.deepEqual(chips(), []);
        assert.deepEqual(sent().map(([name]) => name), ['[unknown]']);
        unknown.click();
        assert.deepEqual(chips(), ['Kim']);
        unknown.click();
        await type('Sam');
        press('Enter');
        assert.equal(unknown.checked, false, 'a name is an answer');
    },
    async 'without an answer from the server names are still written'() {
        answer = () => { throw new TypeError('offline'); };
        await type('Kim');
        assert.equal(target('found').hidden, true);
        press('Enter');
        assert.deepEqual(chips(), ['Kim']);
    },
};

const online = answer;
const said = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    document.body.innerHTML = page;
    requests = [];
    answer = online;
    const application = new Application(document.documentElement);
    application.handleError = (error) => { said[name] = String(error); };
    await application.start();
    application.register('registration-question', RegistrationQuestion);
    application.register('named-puzzlers', NamedPuzzlers);
    await soon();

    try {
        await scenario();
        said[name] ??= 'ok';
    } catch (error) {
        said[name] = error.message;
    }

    application.stop();
}

console.log(JSON.stringify(said));
