// Runs the real Stimulus controllers of the organizers (docs/features/events-page/README.md "Organizers") in jsdom for
// tests/OrganizersScriptTest.php, over HTML the server rendered:
// - `events`: the events page (assets/controllers/events_page_controller.js) - types a query into its search field and
//   reports which organizer cards show, whether their section and "Nothing found" show, and where the section is;
// - `directory`: the organizations directory's filter box (assets/controllers/organizations_filter_controller.js) -
//   types into the box and reports which items show and whether "No organization matches" shows, then what the × and Escape do.
// Input on stdin: {"events": [{html, lang, queries}], "directory": [{html, queries}]}; one result per query is printed.
//
// Faked: matchMedia (a wide screen), ResizeObserver, requestAnimationFrame, CSS.escape, scrolling - jsdom has none.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The package's "main" is its UMD build - the controllers import named exports, like the bundler gives them
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

// The country window is not part of these walks
const bootstrapStub = 'data:text/javascript,export const Modal = { getInstance: () => null };';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === 'bootstrap') {
            return { url: bootstrapStub, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        // kept_for_back.js only asks it for the history entry
        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const session = { restorationIdentifier: "entry" };', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const input = JSON.parse(readFileSync(0, 'utf8'));

const wait = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));

async function settle(rounds = 6) {
    for (let i = 0; i < rounds; i++) {
        await wait(0);
    }
}

function mount(html, { url, lang = 'en' }) {
    const dom = new JSDOM(`<!doctype html><html lang="${lang}"><body>${html}</body></html>`, { url, pretendToBeVisual: true });
    const { window } = dom;

    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
        globalThis[name] = name === 'window' ? window : window[name];
    }

    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { language: 'en-US', languages: ['en-US'] } });
    window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {}, addListener() {}, removeListener() {} });
    window.scrollTo = () => {};
    window.Element.prototype.scrollIntoView = () => {};
    globalThis.requestAnimationFrame = (callback) => setTimeout(callback, 0);
    window.requestAnimationFrame = globalThis.requestAnimationFrame;
    globalThis.cancelAnimationFrame = (id) => clearTimeout(id);
    window.cancelAnimationFrame = globalThis.cancelAnimationFrame;
    globalThis.ResizeObserver = class {
        observe() {}

        unobserve() {}

        disconnect() {}
    };
    window.ResizeObserver = globalThis.ResizeObserver;
    globalThis.CSS = { escape: (value) => String(value).replace(/[^a-zA-Z0-9_-]/g, (character) => `\\${character}`) };
    window.CSS = globalThis.CSS;

    return dom;
}

async function start(dom, name, controller) {
    const { Application } = await import(stimulusUrl);
    const application = Application.start(dom.window.document.documentElement);
    application.register(name, controller);
    await settle();

    return application;
}

function type(dom, field, text) {
    field.value = text;
    field.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
}

// An element shows when neither it nor an ancestor is hidden
function shows(element) {
    for (let node = element; node; node = node.parentElement) {
        if (node.hidden) {
            return false;
        }
    }

    return true;
}

const results = { events: [], directory: [] };
const { default: EventsPageController } = await import('../assets/controllers/events_page_controller.js');
const { default: OrganizationsFilterController } = await import('../assets/controllers/organizations_filter_controller.js');
const { default: SearchFieldController } = await import('../assets/controllers/search_field_controller.js');

for (const page of input.events ?? []) {
    const observed = [];

    for (const query of page.queries) {
        const dom = mount(page.html, { url: page.url, lang: page.lang });
        const application = await start(dom, 'events-page', EventsPageController);
        const document = dom.window.document;
        type(dom, document.querySelector('[data-events-page-target="search"]'), query);
        await settle();

        const section = document.querySelector('[data-events-page-target="searchOrganizers"]');
        const listView = document.querySelector('[data-events-page-target="listView"]');
        observed.push({
            query,
            cards: [...document.querySelectorAll('[data-ev-organizer]')].filter(shows).map((card) => card.dataset.evOrganizer),
            section: section !== null && shows(section),
            first: listView?.firstElementChild?.dataset.evSection ?? null,
            nothing: shows(document.querySelector('[data-events-page-target="searchNothing"]')),
            searching: document.querySelector('.ev-page').classList.contains('is-searching'),
        });

        application.stop();
        dom.window.close();
    }

    results.events.push(observed);
}

for (const page of input.directory ?? []) {
    const observed = [];

    for (const query of page.queries) {
        const dom = mount(page.html, { url: page.url });
        const application = await start(dom, 'organizations-filter', OrganizationsFilterController);
        application.register('search-field', SearchFieldController);
        const document = dom.window.document;
        const box = document.querySelector('[data-organizations-filter-target="box"]');
        const field = document.querySelector('[data-organizations-filter-target="input"]');
        const items = () => [...document.querySelectorAll('[data-org-directory-item]')].filter(shows).map((item) => item.dataset.orgDirectoryItem);
        type(dom, field, query);
        await settle();
        const none = document.querySelector('[data-org-directory-no-match]');
        const found = { query, box: shows(box), items: items(), none: shows(none), says: null };

        if (found.none) {
            // Its button empties the field, on a phone without opening the keyboard
            const says = none.querySelector('[data-nothing-found]').textContent;
            none.querySelector('button').click();
            await settle();
            found.says = { title: says, valueAfter: field.value, itemsAfter: items(), noneAfter: shows(none) };
            type(dom, field, query);
            await settle();
        }

        document.querySelector('.search-field-clear').click();
        await settle();
        const cross = { value: field.value, items: items(), inField: document.activeElement === field };

        // Escape empties a field with a text in it; an empty one leaves the key to the page
        const escape = () => !field.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        type(dom, field, query);
        field.focus();
        const taken = escape();
        await settle();
        observed.push({ ...found, cross, escape: { taken, takenEmpty: escape(), value: field.value, items: items(), inField: document.activeElement === field } });

        application.stop();
        dom.window.close();
    }

    results.directory.push(observed);
}

process.stdout.write(JSON.stringify(results));
