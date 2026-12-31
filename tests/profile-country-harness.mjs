// Runs the "Nationality" field - the real assets/controllers/profile_country_controller.js with the real Tom Select - in
// jsdom for tests/ProfileCountryScriptTest.php: what stands in the field and what the form would send, step by step.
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

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'HTMLElement', 'Element', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'FormData']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

// jsdom lays nothing out, no list gets another height
globalThis.ResizeObserver = class { observe() {} };

// jsdom does not say it has the focus, and Tom Select then ignores that a field was left
document.hasFocus = () => true;

const { Application } = await import(stimulusUrl);
const { default: ProfileCountryController } = await import('../assets/controllers/profile_country_controller.js');
const application = Application.start(document.documentElement);
application.register('profile-country', ProfileCountryController);

// An opened list asks for the cursor once more, a tick after the first: several short waits, or a busy machine is asked in between
const settle = async () => {
    for (let turn = 0; turn < 5; turn++) {
        await new Promise((resolve) => setTimeout(resolve, 10));
    }
};

const field = async (zones, saved = '') => {
    document.body.innerHTML = `<form><div data-controller="profile-country" data-profile-country-zone-countries-value='${JSON.stringify(zones)}' data-profile-country-saved-zone-value="${zones['Europe/Prague'] ? 'Europe/Prague' : 'Antarctica/Troll'}" data-profile-country-suggested-value="From %country%?">
        <select name="country" data-profile-country-target="select"><option value="">Choose your country</option>
            <optgroup label="Common"><option value="cz" data-flag="cz">Czechia</option></optgroup>
            <optgroup label="All"><option value="cz" data-flag="cz">Czechia</option><option value="fr" data-flag="fr"${saved === 'fr' ? ' selected' : ''}>France</option></optgroup></select>
        <p hidden data-profile-country-target="suggested"><span data-profile-country-target="sentence"></span></p></div></form>`;
    await settle();
    const tom = document.querySelector('select').tomselect;

    return {
        tom,
        write: (words) => { tom.control_input.value = words; tom.control_input.dispatchEvent(new Event('input', { bubbles: true })); },
        facts: () => ({
            entry: tom.control.querySelector('.item')?.dataset.value ?? null,
            // Out of use the input lies off the screen, with whatever it says
            hint: tom.isInputHidden ? null : tom.control_input.placeholder,
            searching: tom.wrapper.classList.contains('profile-country--searching'),
            sent: new FormData(document.forms[0]).getAll('country'),
        }),
    };
};

const seen = {};
// Only these two countries are offered and jsdom's language is en-US: without the zone nothing is guessed
let { tom, write, facts } = await field({});
seen['nothing chosen'] = facts();
seen['the entry stays in the list'] = tom.options['']?.text ?? null;
tom.focus();
await settle();
seen['the cursor in the field'] = facts();
write('fr');
seen['while typing'] = facts();
tom.blur();
await settle();
seen['left without choosing'] = facts();
write('fr');
tom.addItem('fr');
seen['a country picked'] = facts();
tom.focus();
await settle();
write('c');
seen['typing over a chosen country'] = facts();
write('');
// The emptied input opens the list, and that takes the cursor a tick later
await settle();
seen['the typed letter deleted'] = facts();
write('c');
tom.blur();
await settle();
seen['left, the chosen country stays'] = facts();
tom.addItem('');
seen['cleared by the entry'] = facts();
tom.removeItem('');
tom.inputState();
seen['the entry deleted by Backspace'] = facts();

({ facts } = await field({ 'Europe/Prague': 'cz' }));
seen['a guessed country'] = facts();
({ facts } = await field({}, 'fr'));
seen['a saved country'] = facts();

process.stdout.write(JSON.stringify(seen));
window.close();
process.exit(0);
