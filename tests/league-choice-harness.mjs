// The choice of a division on the league's page (assets/league_divisions.js, controllers/league_table_controller.js and
// standing_live_controller.js) in jsdom on the markup the real templates print, for
// tests/Services/Leagues/LeagueDivisionChoiceTest.php (its HTML comes on the standard input). Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';

const { page, fresh, switch: twoShort, sides } = JSON.parse(readFileSync(0, 'utf8'));
const { JSDOM } = createRequire(import.meta.url)('jsdom');
const dom = new JSDOM('<!DOCTYPE html><html lang="en"><body></body></html>', { url: 'https://msp.test/en/leagues/made-up', pretendToBeVisual: true });
const { document } = dom.window;
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)),
});
for (const key of ['document', 'Element', 'HTMLElement', 'Node', 'MutationObserver', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'DOMParser', 'history']) {
    globalThis[key] = dom.window[key];
}
globalThis.window = dom.window;
globalThis.CSS = { escape: (value) => String(value) };
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);
globalThis.ResizeObserver = class {
    observe() {}

    disconnect() {}
};

const { Application } = await import(stimulusUrl);
const { default: LeagueTable } = await import('../assets/controllers/league_table_controller.js');
const { default: StandingLive } = await import('../assets/controllers/standing_live_controller.js');
const application = new Application(document.documentElement);
application.register('league-table', LeagueTable);
application.register('standing-live', StandingLive);
await application.start();

const turn = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));
const show = async (tables) => {
    dom.window.history.replaceState(null, '', '/en/leagues/made-up');
    document.body.innerHTML = '<a data-locale-preference-locale-param="de" href="https://msp.test/de/ligen/made-up">DE</a>'
        + `<div id="root" data-controller="standing-live league-table" data-standing-live-url-value="/table"><turbo-frame id="standing-table" data-standing-live-target="frame">${tables}</turbo-frame></div>`;
    await turn();
};
const state = () => {
    const tabs = [...document.querySelectorAll('[data-league-tab-input]')];

    return [
        dom.window.location.search,
        document.querySelector('[data-league-choice-line]')?.textContent ?? null,
        document.querySelector('[data-league-choice-name]')?.textContent ?? null,
        // The styles show the table at the place of the checked radio
        document.querySelectorAll('[data-league-table]')[tabs.findIndex((tab) => tab.checked)].id,
        [...document.querySelectorAll('[data-league-choice][aria-current="page"]')].map((link) => link.dataset.leagueChoice),
        [...document.querySelectorAll('[data-league-choice-step]')].map((arrow) => arrow.getAttribute('aria-disabled')),
    ];
};
const press = (selector, more = {}) => {
    const event = new dom.window.MouseEvent('click', { bubbles: true, cancelable: true, ...more });
    document.querySelector(selector).dispatchEvent(event);

    return event.defaultPrevented;
};

const facts = {};
await show(page);
const entries = dom.window.history.length;
press('[data-league-choice-step="1"]');
facts.next = state();
press('[data-league-choice-step="1"]');
facts.nextAtTheEnd = state();
press('[data-league-choice-step="-1"]');
facts.previous = state();
press('[data-league-choice="overall"]');
facts.overall = state();
press('[data-league-choice="3"]');
facts.chosen = state();
facts.steps = dom.window.history.length - entries + 1;
facts.languages = new URL(document.querySelector('[data-locale-preference-locale-param]').href).search;
document.addEventListener('click', (event) => event.preventDefault(), { once: true });
{
    const before = document.querySelector('[data-league-choice="5"]');
    let left = null;
    before.addEventListener('click', (event) => {
        left = event.defaultPrevented;
    });
    press('[data-league-choice="5"]', { ctrlKey: true });
    facts.newTab = [left, dom.window.location.search];
}

const live = application.getControllerForElementAndIdentifier(document.getElementById('root'), 'standing-live');
const answer = (tables) => `<turbo-frame id="standing-table">${tables}</turbo-frame>`;
// What Bootstrap leaves on a list that was open
document.querySelector('.lg-choice .dropdown-menu').setAttribute('style', 'position: absolute;');
facts.sameIsNoChange = live.apply(answer(page));

// Somebody reads the list: the new table waits until it is closed, and is then asked for once
let loads = 0;
live.live.load = () => {
    loads += 1;
};
const button = document.querySelector('[data-league-choice-button]');
button.setAttribute('aria-expanded', 'true');
const swapped = [live.apply(answer(fresh)), live.apply(answer(fresh))].includes(true);
const whileOpen = loads;
button.setAttribute('aria-expanded', 'false');
button.dispatchEvent(new dom.window.Event('hidden.bs.dropdown', { bubbles: true }));
await turn(350);
facts.whileTheListIsOpen = [swapped, whileOpen, loads];

facts.newIsAChange = live.apply(answer(fresh));
facts.afterTheSwap = state();

await show(twoShort);
press('[data-league-choice="2"]');
facts.switch = state();

// The sides of a league: each choice brings the part anew, the keyboard stays at the list's button or at the arrow
facts.sides = [];
await show(sides[0]);
for (const [pressed, answered] of [['[data-league-part-step="1"]', 1], ['[data-league-part-step="1"]', 2], ['.action-list [data-league-part-link]', 0]]) {
    const table = application.getControllerForElementAndIdentifier(document.getElementById('root'), 'league-table');
    document.querySelector(pressed).focus();
    table.partComing({ detail: { newFrame: null } });
    document.getElementById('standing-table').innerHTML = sides[answered];
    table.partShown();
    const at = document.activeElement;
    facts.sides.push([dom.window.location.search, 'leaguePartButton' in at.dataset ? 'button' : `arrow ${at.dataset.leaguePartStep}`]);
}

// A side that does not come (assets/frame_lost.js says `frame-lost`): the choice says what was asked for, a live update leaves the words
await show(sides[0]);
{
    const root = document.getElementById('root');
    const table = application.getControllerForElementAndIdentifier(root, 'league-table');
    const frame = document.getElementById('standing-table');
    frame.querySelector('[data-league-part]').insertAdjacentHTML('beforeend', '<nav class="lg-parts-list" data-league-part-dates><a class="lg-part" href="/en/leagues/made-up?table=side-0" aria-current="true">Season</a><a class="lg-part" href="/en/leagues/made-up?table=side-0&round=2">2</a></nav>');
    const said = () => [
        frame.querySelector('.lg-choice-button b').textContent,
        [...frame.querySelectorAll('[aria-current]')].map((link) => link.getAttribute('href').split('?')[1]),
        [...frame.querySelectorAll('.lg-choice-step')].map((arrow) => arrow.getAttribute('aria-disabled')),
        frame.querySelectorAll('.lg-part').length,
    ];
    facts.lost = [];

    for (const asked of ['table=side-0&round=2', 'table=side-2']) {
        table.partLost({ detail: { url: `/en/leagues/made-up?${asked}` } });
        facts.lost.push(said());
    }

    facts.addressAfterLost = dom.window.location.search;
    frame.insertAdjacentHTML('beforeend', '<p class="ls-words">It did not load.</p>');
    facts.liveOverTheWords = application.getControllerForElementAndIdentifier(root, 'standing-live').apply(answer(sides[0]));
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
