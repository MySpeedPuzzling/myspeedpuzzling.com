// Runs the fields "Nationality" and "Time zone" - the real controllers with the real Tom Select - in jsdom for
// tests/LongListScriptTest.php: when their list opens, which row is marked then, and that looking into it changes nothing.
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/edit-profile', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'HTMLElement', 'Element', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'FormData', 'requestAnimationFrame']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

// jsdom lays nothing out: the list tells of another height when the test says so
const observers = [];
globalThis.ResizeObserver = class {
    constructor(callback) { this.callback = callback; }

    observe(element) { observers.push({ element, callback: this.callback }); }
};
const resized = (element) => observers.filter(observer => observer.element === element).forEach(({ callback }) => callback());

Element.prototype.scrollIntoView = () => {};
// jsdom does not say it has the focus, and Tom Select then ignores that a field was left
document.hasFocus = () => true;

const { Application } = await import(stimulusUrl);
const { default: ProfileCountryController } = await import('../assets/controllers/profile_country_controller.js');
const { default: TimezoneSelectController } = await import('../assets/controllers/timezone_select_controller.js');
const { focusWithListShut } = await import('../assets/first_wrong_field.js');
const application = Application.start(document.documentElement);
application.register('profile-country', ProfileCountryController);
application.register('timezone-select', TimezoneSelectController);

// An opened list asks for the cursor once more, a tick after the first: several short waits, or a busy machine is asked in between
const settle = async () => {
    for (let turn = 0; turn < 5; turn++) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
};
const here = Intl.DateTimeFormat().resolvedOptions().timeZone;
const FIELDS = {
    country: (saved) => `<div data-controller="profile-country" data-profile-country-zone-countries-value='{"Europe/Prague":"cz"}' data-profile-country-saved-zone-value="Europe/Prague" data-profile-country-suggested-value="From %country%?">
        <select name="field" data-profile-country-target="select"><option value="">Choose your country</option>
            <optgroup label="Common"><option value="cz" data-flag="cz">Czechia</option></optgroup>
            <optgroup label="All"><option value="cz" data-flag="cz">Czechia</option><option value="fr" data-flag="fr">France</option><option value="zw" data-flag="zw"${saved ? ' selected' : ''}>Zimbabwe</option></optgroup></select>
        <p id="note" hidden data-profile-country-target="suggested"><span data-profile-country-target="sentence"></span></p></div>`,
    zone: (saved) => `<div data-controller="timezone-select" data-timezone-select-aliases-value="{}">
        <select id="timezone" name="field" data-timezone-select-target="select"><option value="">Choose your time zone</option>
            <option value="${here}">Here</option><option value="Mars/One">One</option><option value="Mars/Two"${saved ? ' selected' : ''}>Two</option></select>
        <p id="note" hidden data-timezone-select-target="detected">Detected</p></div>`,
};

async function walk(kind, saved) {
    window.location.hash = '';
    document.body.innerHTML = `<form>${FIELDS[kind](saved)}</form><button>Other</button>`;
    await settle();

    const tom = document.querySelector('select').tomselect;
    const heard = [];
    ['change', 'input'].forEach(type => document.querySelector('select').addEventListener(type, () => heard.push(type)));
    const marked = () => (tom.isOpen ? tom.dropdown_content.querySelector('.active')?.dataset.value ?? null : 'shut');
    const facts = () => [new FormData(document.forms[0]).get('field'), !document.getElementById('note').hidden];
    const key = (keyCode) => tom.control_input.dispatchEvent(Object.assign(new window.KeyboardEvent('keydown', { bubbles: true, cancelable: true, keyCode })));
    const tap = async () => { tom.control.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true })); await settle(); };
    const leave = async () => { tom.blur(); await settle(); };
    const seen = { 'at first': facts() };

    focusWithListShut(tom);
    await settle();
    seen['the cursor put there by a script'] = marked();
    await tap();
    seen['a tap after that'] = marked();
    await leave();

    tom.control_input.focus();
    await settle();
    seen['the Tab key'] = marked();
    key(40);
    key(40);
    key(27);
    await settle();
    await leave();
    await tap();
    seen['again, after the arrows went on and Escape'] = marked();

    // The keyboard is there now and the list gets lower
    const asked = [];
    tom.scrollToOption = (option) => asked.push(option?.dataset.value);
    resized(tom.dropdown_content);
    tom.dropdown_content.dispatchEvent(new window.Event('touchmove'));
    resized(tom.dropdown_content);
    seen['kept in view, until a finger scrolls the list'] = asked;
    delete tom.scrollToOption;

    tom.control_input.value = 'o';
    tom.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
    await leave();
    seen['after all of it'] = [...facts(), heard];

    return seen;
}

const result = {};

for (const kind of ['country', 'zone']) {
    for (const saved of [true, false]) {
        result[`${kind}, ${saved ? 'saved' : 'a guess'}`] = JSON.parse(JSON.stringify(await walk(kind, saved)).replaceAll(JSON.stringify(here), '"here"'));
    }
}

window.location.hash = '#timezone';
document.body.innerHTML = `<form>${FIELDS.zone(true)}</form>`;
await settle();
await settle();
const { tomselect } = document.querySelector('select');
result['opened through #timezone'] = [document.activeElement === tomselect.control_input, tomselect.isOpen];

process.stdout.write(JSON.stringify(result));
window.close();
process.exit(0);
