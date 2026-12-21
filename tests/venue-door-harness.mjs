// The online venue's door scripts in jsdom with the real Stimulus, for tests/VenueDoorScriptTest.php:
// venue_door_controller.js (a preset paints the switches, a switch picks the preset it equals - or Custom; "Same as the
// venue" leaves them) and the passcode field of online_venue_form_controller.js (it follows the chosen event's door).
// Prints {scenario: "ok" | error}.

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

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/play/riverbend', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: VenueDoorController } = await import('../assets/controllers/venue_door_controller.js');
const { default: OnlineVenueFormController } = await import('../assets/controllers/online_venue_form_controller.js');

const application = Application.start(document.documentElement);
application.register('venue-door', VenueDoorController);
application.register('online-venue-form', OnlineVenueFormController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// VenueDoorPolicy::toArray() of each preset, as the template hands them over
const presets = [
    { key: 'secure', door: { who: 'list', passcode: 'everyone', qr: false, remember_days: 0, account: true } },
    { key: 'balanced', door: { who: 'list_and_asked', passcode: 'strangers', qr: true, remember_days: 60, account: false } },
    { key: 'convenient', door: { who: 'anyone', passcode: 'nobody', qr: true, remember_days: 60, account: false } },
];

// As templates/online_venue/_door_fields.html.twig renders it (Balanced checked; optionally an event's "Same as the venue")
async function doorFields(venueChoice = false) {
    const radio = (name, value, checked, action) => `<input type="radio" name="door[${name}]" value="${value}" data-action="venue-door#${action}"${name === 'preset' ? ' data-venue-door-target="preset"' : ` data-venue-door-field="${name}"`}${checked ? ' checked' : ''}>`;
    const box = (name, checked) => `<input type="checkbox" name="door[${name}]" value="1" data-action="venue-door#changed" data-venue-door-field="${name}"${checked ? ' checked' : ''}>`;
    document.body.innerHTML = `
        <div data-controller="venue-door" data-venue-door-presets-value='${JSON.stringify(presets)}'>
            ${venueChoice ? radio('preset', 'venue', true, 'choose') : ''}
            ${radio('preset', 'secure', false, 'choose')}${radio('preset', 'balanced', !venueChoice, 'choose')}${radio('preset', 'convenient', false, 'choose')}${radio('preset', 'custom', false, 'choose')}
            ${radio('who', 'list', false, 'changed')}${radio('who', 'list_and_asked', true, 'changed')}${radio('who', 'anyone', false, 'changed')}
            ${radio('passcode', 'everyone', false, 'changed')}${radio('passcode', 'strangers', true, 'changed')}${radio('passcode', 'nobody', false, 'changed')}
            ${box('qr', true)}${box('remember', true)}${box('account', false)}
        </div>`;
    await settle();
}

const preset = () => document.querySelector('input[name="door[preset]"]:checked')?.value ?? null;
const switches = () => ({
    who: document.querySelector('input[name="door[who]"]:checked').value,
    passcode: document.querySelector('input[name="door[passcode]"]:checked').value,
    qr: document.querySelector('input[name="door[qr]"]').checked,
    remember: document.querySelector('input[name="door[remember]"]').checked,
    account: document.querySelector('input[name="door[account]"]').checked,
});

// A click as the browser reports it: input, then change (the templates' actions name no event = Stimulus's "input")
function click(selector) {
    const input = document.querySelector(selector);
    input.checked = input.type === 'checkbox' ? !input.checked : true;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

// As templates/online_venue/page.html.twig renders two events: the first one's door asks this visitor for the passcode
async function venueForm() {
    document.body.innerHTML = `
        <form data-controller="online-venue-form">
            <input type="radio" name="event" value="evening" data-action="online-venue-form#chooseEvent" checked>
            <input type="radio" name="event" value="league" data-action="online-venue-form#chooseEvent">
            <div data-online-venue-form-target="passcode" data-passcode-events="evening"><input name="passcode" required></div>
            <button data-online-venue-form-target="submit"><span data-online-venue-form-target="label">Check in</span><span data-online-venue-form-target="busy" hidden></span></button>
        </form>`;
    await settle();
}

const passcode = () => {
    const block = document.querySelector('[data-online-venue-form-target="passcode"]');
    const field = block.querySelector('input');

    return { hidden: block.hidden, disabled: field.disabled, required: field.required };
};

const scenarios = {
    async 'a preset paints the switches under "More options"'() {
        await doorFields();
        click('input[name="door[preset]"][value="secure"]');
        assert.deepEqual(switches(), { who: 'list', passcode: 'everyone', qr: false, remember: false, account: true });
        click('input[name="door[preset]"][value="convenient"]');
        assert.deepEqual(switches(), { who: 'anyone', passcode: 'nobody', qr: true, remember: true, account: false });
        assert.equal(preset(), 'convenient');
    },
    async 'a switch makes it Custom, and back to a preset when the switches equal one'() {
        await doorFields();
        click('input[name="door[account]"]');
        assert.equal(preset(), 'custom');
        click('input[name="door[account]"]');
        assert.equal(preset(), 'balanced');
        click('input[name="door[who]"][value="list"]');
        click('input[name="door[passcode]"][value="everyone"]');
        click('input[name="door[qr]"]');
        click('input[name="door[remember]"]');
        assert.equal(preset(), 'custom');
        click('input[name="door[account]"]');
        assert.equal(preset(), 'secure', 'every switch of Most secure by hand');
    },
    async 'Custom keeps the switches, "Same as the venue" too'() {
        await doorFields(true);
        assert.equal(preset(), 'venue');
        click('input[name="door[preset]"][value="custom"]');
        assert.deepEqual(switches(), { who: 'list_and_asked', passcode: 'strangers', qr: true, remember: true, account: false });
        click('input[name="door[preset]"][value="venue"]');
        assert.deepEqual(switches(), { who: 'list_and_asked', passcode: 'strangers', qr: true, remember: true, account: false });
        click('input[name="door[qr]"]');
        assert.equal(preset(), 'custom', 'a switch of an event that followed the venue makes a door of its own');
    },
    async 'the passcode field follows the chosen event\'s door'() {
        await venueForm();
        click('input[name="event"][value="league"]');
        assert.deepEqual(passcode(), { hidden: true, disabled: true, required: false });
        click('input[name="event"][value="evening"]');
        assert.deepEqual(passcode(), { hidden: false, disabled: false, required: true });
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
