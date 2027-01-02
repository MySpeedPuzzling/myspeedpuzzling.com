// Runs the window "Who is solving with you?" of a stopwatch (assets/controllers/stopwatch_people_controller.js) with the real
// Stimulus in jsdom, for tests/StopwatchPeopleScriptTest.php. Prints {scenario: facts}. The markup is what
// templates/stopwatch_people/_choose.html.twig prints; faked is only fetch (the players' search).
//
// By hand: node tests/stopwatch-people-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: stimulus, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/stopwatch', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLFormElement', 'Node', 'Event', 'MouseEvent', 'KeyboardEvent', 'FocusEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}
window.HTMLElement.prototype.scrollIntoView = () => {};
window.matchMedia = () => ({ matches: false });

let found = [];
let answers = true;
globalThis.fetch = window.fetch = async () => {
    if (!answers) {
        throw new Error('offline');
    }

    return { ok: true, status: 200, json: async () => structuredClone(found) };
};

const { Application } = await import(stimulus);
const { default: StopwatchPeopleController } = await import('../assets/controllers/stopwatch_people_controller.js');
const application = Application.start(document.documentElement);
application.register('stopwatch-people', StopwatchPeopleController);

const $$ = (selector) => [...document.querySelectorAll(selector)];
const $ = (selector) => document.querySelector(selector);
const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const attribute = (value) => JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
const line = (target, value, label, hidden = false) => `<li data-stopwatch-people-target="${target}" data-text="${label}"${hidden ? ' hidden' : ''}><label class="swp-row">
    <span class="swp-row__words"><span data-swp="name">${label}</span><span data-swp="meta" hidden></span></span>
    <input type="checkbox" name="people[]" value="${value}" data-action="stopwatch-people#ticked"></label></li>`;

async function open({ teams = [], people = [], room = 15, kinds = false, each = false, invites = false } = {}) {
    found = [];
    answers = true;
    document.body.innerHTML = `<form id="stopwatch-people" action="/en/stopwatch-people/new" data-controller="stopwatch-people" data-action="submit->stopwatch-people#sending mousedown->stopwatch-people#holdField"
        data-stopwatch-people-search-url-value="/search" data-stopwatch-people-room-value="${room}" data-stopwatch-people-me-value="#ME"${each ? ' data-stopwatch-people-each-value="true"' : ''}${invites ? ' data-stopwatch-people-invites-value="true"' : ''}
        data-stopwatch-people-texts-value="${attribute({ addGuest: 'as a guest', guestNote: 'in the result', guestNoteEach: 'you stop', notAdded: '%text% is not added', add: 'Add', showCode: 'Show the code', invite: 'Add and invite' })}">
        ${kinds ? ['own', 'each'].map((kind) => `<input type="radio" name="kind" value="${kind}"${kind === 'own' ? ' checked' : ''} data-stopwatch-people-target="kind" data-action="stopwatch-people#count">`).join('') : ''}
        <div data-stopwatch-people-target="search"><input data-stopwatch-people-target="query" data-action="input->stopwatch-people#typed keydown.enter->stopwatch-people#enter focus->stopwatch-people#entered blur->stopwatch-people#left"></div>
        <div data-stopwatch-people-target="problem" hidden><p></p></div>
        <ul data-stopwatch-people-target="found" hidden></ul>
        <section data-stopwatch-people-target="section"><ul>${teams.map((team, index) => line('team', team, team, index >= 4)).join('')}</ul>
            <button type="button" data-stopwatch-people-target="more" data-action="stopwatch-people#showAll"></button></section>
        <section data-stopwatch-people-target="section"><ul data-stopwatch-people-target="people">${people.map((one) => line('person', one, one)).join('')}</ul></section>
        <p data-stopwatch-people-target="full" hidden></p>
        <template data-stopwatch-people-target="line">${line('person', '', '')}</template>
    </form><button id="send" type="submit" form="stopwatch-people"></button>${invites ? '<button id="silent" type="submit" form="stopwatch-people" data-swp-silent hidden></button>' : ''}`;
    await wait(20);
}

const query = () => $('[data-stopwatch-people-target="query"]');
const box = (value) => $$('form li input').find((input) => input.value === value);
const tap = (value) => box(value).click();
const ticked = () => $$('form li input:checked').map((input) => input.value);
const seen = () => $$('form section li:not([hidden]) input').map((input) => input.value);
const offered = () => $$('[data-stopwatch-people-target="found"] button').map((button) => button.textContent.replace(/\s+/g, ' ').trim());
const tapOffered = (index) => $$('[data-stopwatch-people-target="found"] button')[index].click();
const type = async (text) => {
    $('[data-stopwatch-people-target="query"]').value = text;
    $('[data-stopwatch-people-target="query"]').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(300);
};
const send = () => {
    let goes = false;
    const listen = (event) => { goes = !event.defaultPrevented; event.preventDefault(); };
    document.addEventListener('submit', listen, { once: true });
    $('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    document.removeEventListener('submit', listen);

    return goes;
};
const facts = {};

// A team is its people
await open({ teams: ['#EVA,Tom', '#EVA,#JAN'], people: ['#EVA', 'Tom', '#JAN'] });
facts.team = { start: [ticked(), $('#send').disabled] };
tap('#EVA,Tom');
facts.team.taken = [ticked(), $('#send').disabled];
tap('#JAN');
facts.team.other = ticked();
tap('Tom');
facts.team.without = ticked();
tap('#EVA,#JAN');
facts.team.given = [ticked(), $('#send').disabled];

// Each their own time: nobody has to be chosen, they come with the code
await open({ people: ['#EVA'], kinds: true });
const button = () => [$('#send').disabled, $('#send').textContent];
facts.kind = { own: button() };
$('[value="each"]').click();
facts.kind.each = button();
tap('#EVA');
$('[value="own"]').click();
facts.kind.chosen = button();
// What a guest is there for follows the kind
await type('Zoe');
tapOffered(0);
const note = () => $('li[data-guest] [data-swp="meta"]').textContent;
facts.kind.guest = [note()];
$('[value="each"]').click();
facts.kind.guest.push(note());
// Only who has an account gets a message: #EVA is chosen, then Zoe alone
facts.invite = { account: button() };
tap('#EVA');
facts.invite.guestOnly = button();

// Once it runs there is no kind to choose any more: who comes late is told too
await open({ people: ['#EVA', 'Tom'], each: true });
facts.invite.late = [button()];
tap('Tom');
facts.invite.late.push(button());
tap('#EVA');
facts.invite.late.push(button());

// One clock on several phones: who has an account may be told, or added without a word. [main button, its name, is the silent one hidden]
await open({ people: ['#EVA', 'Tom'], invites: true });
const both = () => [$('#send').disabled, $('#send').textContent, $('#send').name, $('#silent').hidden];
facts.sameClock = { nobody: both() };
tap('Tom');
facts.sameClock.guest = both();
tap('#EVA');
facts.sameClock.account = both();
tap('#EVA');
facts.sameClock.guestAgain = both();

// Room for two: a team of three is not to be had, and with two nobody else
await open({ teams: ['A,B,C', 'A,B'], people: ['A', 'B', 'C'], room: 2 });
const closed = () => $$('form li input:disabled').map((input) => input.value);
facts.room = { start: closed() };
tap('A,B');
facts.room.full = [ticked(), closed(), $('[data-stopwatch-people-target="full"]').hidden];
tap('B');
facts.room.again = [closed(), $('[data-stopwatch-people-target="full"]').hidden];

// More than four teams wait behind "Show all"
await open({ teams: ['A,B', 'A,C', 'A,D', 'B,C', 'B,D', 'C,D'], people: ['A', 'B', 'C', 'D'] });
facts.teams = { start: seen().filter((value) => value.includes(',')).length };
await type('c,d');
facts.teams.searched = seen().filter((value) => value.includes(','));
await type('');
$('[data-stopwatch-people-target="more"]').click();
facts.teams.all = [seen().filter((value) => value.includes(',')).length, $('[data-stopwatch-people-target="more"]').hidden, document.activeElement.value];

// Searching: who is there, whom the players' search finds, a guest as written
await open({ people: ['Žofie', '#EVA'] });
found = [
    { key: 'id-1', value: '#ZOE', label: '<b>Zoe</b>', code: 'ZOE', guest: false, country: 'cz', avatar: null, hidden: false },
    { key: 'id-2', value: '#EVA', label: 'Eva', code: 'EVA', guest: false, hidden: false },
    { key: 'id-3', value: '#ME', label: 'Me', code: 'ME', guest: false, hidden: false },
    { key: 'id-4', value: '#K7PLM2', label: '#K7PLM2', code: 'K7PLM2', guest: false, hidden: true },
];
await type('zo');
facts.search = { seen: seen(), offered: offered() };
tapOffered(0);
facts.search.added = [ticked(), $('[data-stopwatch-people-target="people"] li [data-swp="name"]').innerHTML, query().value, document.activeElement.value];
await type('zofie');
facts.search.known = offered().filter((words) => words.includes('guest'));
await type('#zzz');
facts.search.code = offered().filter((words) => words.includes('guest'));
found = [{ key: 'id-4', value: '#K7PLM2', label: '#K7PLM2', code: 'K7PLM2', guest: false, hidden: true }];
await type('k7');
tapOffered(0);
facts.search.hidden = $('[data-stopwatch-people-target="people"] li').outerHTML.includes('id-4');
found = [];
await type('Aunt Zoe, Ben');
facts.search.several = offered();
tapOffered(0);
facts.search.guest = [ticked(), $('[data-stopwatch-people-target="people"] li').textContent.replace(/\s+/g, ' ').trim()];
answers = false;
await type('#ABC');
facts.search.offline = offered();

// A name written and not added is not lost without a word
await open({ people: ['Tom'] });
tap('Tom');
facts.send = { chosen: send() };
await type('Aunt Zoe');
facts.send.written = [send(), $('[data-stopwatch-people-target="problem"]').textContent];
await type('tom');
facts.send.filtered = [send(), $('[data-stopwatch-people-target="problem"]').hidden];

// On a phone: the red sentence only for a press of the button, never for a keyboard that goes on the way to a row
const fingers = window.matchMedia;
window.matchMedia = () => ({ matches: true });
const isRed = () => !$('[data-stopwatch-people-target="problem"]').hidden;
const press = (height) => {
    const submitter = $('#send');
    Object.defineProperty(submitter, 'offsetHeight', { value: height, configurable: true });
    const event = new window.Event('submit', { bubbles: true, cancelable: true });
    Object.defineProperty(event, 'submitter', { value: submitter });
    $('form').dispatchEvent(event);

    return [event.defaultPrevented, isRed(), document.activeElement === query()];
};
const mouseDown = (element) => !element.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }));
const write = async () => {
    await open({ people: ['Tom', 'Eva'] });
    query().focus();
    await type('Aunt Zoe');
};
await write();
facts.phone = { buttonsAside: press(0) };
await write();
query().dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
facts.phone.enter = [document.activeElement === query(), isRed(), press(48)[1]];
await wait(520);
facts.phone.pressedLater = press(48);
await write();
facts.phone.pressedWhileWriting = press(48);
await write();
$('#send').disabled = false;
$('#send').focus();
facts.phone.focusMovedToButton = press(48)[1];
await write();
const row = $('[data-stopwatch-people-target="found"] button');
facts.phone.row = [mouseDown(row), mouseDown($('[data-stopwatch-people-target="problem"]'))];
row.click();
facts.phone.chosen = [ticked(), document.activeElement === query()];
window.matchMedia = fingers;

process.stdout.write(JSON.stringify(facts));
process.exit(0);
