// Runs the real Stimulus controller of "Choose people…" (assets/controllers/line_up_people_controller.js, with the
// real @hotwired/stimulus) in jsdom for tests/LineUpPeopleScriptTest.php: the Team tab's chips, the one
// comma-separated value of codes, the button's label and its 2-person minimum, the most a team may have, and the
// filter by name. Prints one object of observed facts.
//
// By hand: node tests/line-up-people-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle/1/line-ups', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: LineUpPeopleController } = await import('../assets/controllers/line_up_people_controller.js');

const application = Application.start(window.document.documentElement);
application.register('line-up-people', LineUpPeopleController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

const facts = {};

try {
    // The Team tab as templates/insights/line_up/_chooser_people.html.twig renders it (max = 6 people - the viewer = 5)
    const people = [['ANNA', 'Anna'], ['TOM', 'Tomáš'], ['EVA', 'Eva'], ['JAN', 'Jan'], ['OLA', 'Ola'], ['PIA', 'Pia'], ['ZOE', 'Zoë'], ['KIM', 'Kim']];
    document.body.innerHTML = `
        <div data-controller="line-up-people" data-line-up-people-max-value="5"
             data-line-up-people-submit-label-value="Show for your team (%count%)"
             data-line-up-people-pick-more-label-value="Tick at least 2 people">
            <input type="search" data-action="input->line-up-people#filter">
            <form>
                <input type="hidden" name="with" value="" data-line-up-people-target="codes">
                <div data-line-up-people-target="chips"><span class="lu-people__chip--self">You</span></div>
                <ul>${people.map(([code, label]) => `
                    <li data-line-up-people-target="row" data-name="${label}">
                        <input type="checkbox" value="${code}" data-label="${label}" data-action="line-up-people#changed" data-line-up-people-target="check">
                    </li>`).join('')}
                </ul>
                <button type="submit" disabled data-line-up-people-target="submit">Tick at least 2 people</button>
            </form>
            <p hidden data-line-up-people-target="noMatch">Nobody matches.</p>
        </div>`;
    await settle();

    const box = (code) => document.querySelector(`input[value="${code}"]`);
    const tick = (code) => box(code).click();
    const button = () => document.querySelector('button[type="submit"]');
    const state = () => ({
        codes: document.querySelector('input[name="with"]').value,
        chips: [...document.querySelectorAll('[data-code]')].map((chip) => chip.textContent),
        label: button().textContent,
        disabled: button().disabled,
    });

    facts.start = state();
    tick('ANNA');
    facts.one = state();
    tick('TOM');
    facts.two = state();

    // A tap on a chip unticks that person
    document.querySelector('[data-code="ANNA"]').click();
    facts.chipRemoved = { ...state(), annaTicked: box('ANNA').checked };

    // Five people at most: the rest of the boxes turn off, unticking one turns them on again
    ['ANNA', 'EVA', 'JAN', 'OLA'].forEach(tick);
    facts.full = { ...state(), piaDisabled: box('PIA').disabled, annaDisabled: box('ANNA').disabled };
    tick('OLA');
    facts.belowFull = { piaDisabled: box('PIA').disabled };

    // The filter: accents and case ignored; nothing found says so
    const filter = (text) => {
        const field = document.querySelector('input[type="search"]');
        field.value = text;
        field.dispatchEvent(new Event('input', { bubbles: true }));

        return {
            shown: [...document.querySelectorAll('li')].filter((row) => !row.hidden).map((row) => row.dataset.name),
            noMatch: !document.querySelector('[data-line-up-people-target="noMatch"]').hidden,
        };
    };
    facts.filterAccent = filter('tomas');
    facts.filterUmlaut = filter('ZOE');
    facts.filterNone = filter('nobody');
    facts.filterCleared = filter('');

    // "Show all your pairs and teams": in the place of the list whose last row was tapped it starts at its top, opened on its
    // own it stays where it is; the first letter keeps its height (at most what is in sight)
    const scrolled = [];
    window.Element.prototype.scrollIntoView = function (options) { scrolled.push([this.id, options.block]); };
    Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { configurable: true, get: () => 2000 });
    document.body.innerHTML = ['step', 'page'].map((id) => `
        <div id="${id}" data-controller="line-up-people"${id === 'step' ? ' data-line-up-people-to-top-value="true"' : ''}>
            <input type="search" data-action="input->line-up-people#filter">
            <ul>${['', 'Zebra crew Zoë', 'Anna Tom Grandma'].map((name) => `<li data-line-up-people-target="row" data-name="${name}"></li>`).join('')}</ul>
        </div>`).join('');
    await settle();
    const before = document.getElementById('step').style.minHeight;
    const field = document.querySelector('#step input');
    field.value = 'tom';
    field.dispatchEvent(new Event('input', { bubbles: true }));
    facts.all = {
        scrolled,
        shown: [...document.querySelectorAll('#step li')].filter((row) => !row.hidden).map((row) => row.dataset.name),
        height: [before, document.getElementById('step').style.minHeight, window.innerHeight],
    };
} catch (error) {
    facts.crashed = String(error?.stack ?? error);
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
