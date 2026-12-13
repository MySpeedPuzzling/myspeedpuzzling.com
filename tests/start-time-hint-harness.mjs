// Runs the hint under a round's start time - the real Stimulus controller (assets/controllers/start_time_hint_controller.js,
// real @hotwired/stimulus) on fields built by the real flatpickr as datepicker_controller.js builds them, on a desktop
// (our picker) and on a phone (the device's own input) - in jsdom for tests/StartTimeHintScriptTest.php. Also runs the
// pure rules (assets/start_time_hint.js) over tests/fixtures/start-time-hint-cases.json. The scenarios' names come on
// stdin as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["desktopTime"]' | node tests/start-time-hint-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

process.env.TZ = 'UTC';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const here = path.dirname(fileURLToPath(import.meta.url));

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/new-event/basics', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLSelectElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 Hotwire Native iOS';
const DESKTOP = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
const setDevice = (phone) => Object.defineProperty(globalThis, 'navigator', { value: { userAgent: phone ? PHONE : DESKTOP, language: 'en-GB' }, configurable: true, writable: true });
setDevice(false);

const flatpickr = require('flatpickr');
const { fitDeviceInput, labelShownInput, pickerOptions } = await import('../assets/datepicker_locale.js');
const { nightStart } = await import('../assets/start_time_hint.js');
const { Application } = await import(stimulusUrl);
const { default: StartTimeHintController } = await import('../assets/controllers/start_time_hint_controller.js');

const application = Application.start(window.document.documentElement);
application.register('start-time-hint', StartTimeHintController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

const MESSAGE = 'Starting at %time% in the early hours? Times are in 24-hour format and in %zone%. For %hour12% PM, enter %afternoon%.';
const TOUCH_MESSAGE = 'Starting at %hour12% AM, in the early hours? Times are in %zone%. For an afternoon start, choose %hour12% PM.';
const TIME = { noCalendar: true, enableTime: true, time_24hr: true, dateFormat: 'H:i' };
const DATETIME = { altInput: true, dateFormat: 'd.m.Y H:i', enableTime: true, time_24hr: true };
const SCHEDULE = { dateFormat: 'Y-m-d\\TH:i', enableTime: true, time_24hr: true, altInput: true };

// The markup templates/competition/_start_time_hint.html.twig renders; `night` = the server's alert text (a night
// start already in the field), `controllerAttrs` = the controller's options
async function mount({ value = '', options = TIME, phone = false, night = null, label = 'Eastern Time (Toronto)', controllerAttrs = '', outside = '' } = {}) {
    setDevice(phone);
    document.body.innerHTML = `
        ${outside}
        <form>
            <div id="hint" data-controller="start-time-hint"
                 data-start-time-hint-label-value="${label}"
                 data-start-time-hint-message-value="${MESSAGE}"
                 data-start-time-hint-touch-message-value="${TOUCH_MESSAGE}"
                 data-start-time-hint-locale-value="en-GB" ${controllerAttrs}>
                <label for="start">Starts at</label>
                <input type="text" id="start" name="startTime" class="form-control date-picker" value="${value}" data-start-time-hint-target="field">
                <div class="form-text" data-start-time-hint-help>24-hour format, <span data-start-time-hint-target="zone">${label}</span></div>
                <div class="mt-2" data-start-time-hint-target="alert"${night === null ? ' hidden' : ''}>
                    <div class="alert alert-info"><span data-start-time-hint-target="alertText">${night ?? ''}</span><span data-start-time-hint-target="alertTouchText">${night ?? ''}</span></div>
                </div>
            </div>
        </form>`;

    const field = document.getElementById('start');
    const instance = flatpickr(field, pickerOptions(options, { pageLang: 'en', visitorLocale: 'en-GB', defaultFormat: flatpickr.formatDate, touchFirst: phone }));

    if (instance.mobileInput) {
        fitDeviceInput(instance);
        labelShownInput(field, instance.mobileInput, { retarget: true });
    }

    await settle();

    return { field, instance };
}

const alertShown = () => !document.querySelector('[data-start-time-hint-target="alert"]').hidden;
const alertText = () => document.querySelector('[data-start-time-hint-target="alertText"]').textContent;
const zoneText = () => document.querySelector('[data-start-time-hint-target="zone"]').textContent;
const touchText = () => document.querySelector('[data-start-time-hint-target="alertTouchText"]').textContent;
const state = () => ({ shown: alertShown(), text: alertShown() ? alertText() : null, zone: zoneText() });

// What the player does on the device's own input: its value and its change event (flatpickr writes the field)
async function typeOnDevice(instance, value) {
    instance.mobileInput.value = value;
    instance.mobileInput.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();
}

// What our picker does when a time is chosen on the desktop: setDate with its change (flatpickr fires change + input)
async function pick(instance, value, format) {
    instance.setDate(value, true, format);
    await settle();
}

async function change(selector, value) {
    const element = document.querySelector(selector);
    element.value = value;
    element.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();
}

const scenarios = {
    // The pure rule over the cases the server's twin reads
    cases() {
        const cases = JSON.parse(readFileSync(path.join(here, 'fixtures/start-time-hint-cases.json'), 'utf8'));

        return { results: cases.map(({ value }) => ({ value, night: nightStart(value) })) };
    },
    // Our time picker on a desktop: 02:00 asks, 14:00 does not, 6:59 asks, 7:00 does not
    async desktopTime() {
        const { field, instance } = await mount();
        const start = state();
        await pick(instance, '02:00');
        const night = { ...state(), value: field.value };
        await pick(instance, '14:00');
        const afternoon = state();
        await pick(instance, '06:59');
        const lastNight = state();
        await pick(instance, '07:00');
        const morning = state();
        instance.destroy();

        return { start, night, afternoon, lastNight, morning, mobile: Boolean(instance.mobileInput) };
    },
    // The phone's own time input: flatpickr writes the hidden field and fires its change
    async phoneTime() {
        const { field, instance } = await mount({ phone: true });
        const mobile = instance.mobileInput !== undefined && instance.mobileInput !== null;
        const nativeType = instance.mobileInput?.type ?? null;
        await typeOnDevice(instance, '00:30');
        const night = { ...state(), value: field.value, touch: touchText() };
        await typeOnDevice(instance, '19:00');
        const evening = state();
        instance.destroy();

        return { mobile, nativeType, night, evening };
    },
    // The round form's day + time (d.m.Y H:i, shown in an altInput) and the schedule table's on a phone
    async dateTimeFields() {
        let { field, instance } = await mount({ options: DATETIME });
        await pick(instance, '14.12.2026 01:15', 'd.m.Y H:i');
        const desktop = { ...state(), value: field.value, altInput: Boolean(instance.altInput) };
        await pick(instance, '14.12.2026 13:15', 'd.m.Y H:i');
        const desktopDay = state();
        instance.destroy();

        ({ field, instance } = await mount({ options: SCHEDULE, phone: true }));
        const nativeType = instance.mobileInput?.type ?? null;
        await typeOnDevice(instance, '2027-06-15T04:00');
        const phone = { ...state(), value: field.value };
        instance.destroy();

        return { desktop, desktopDay, nativeType, phone };
    },
    // A night start the server already rendered (a saved round, a 422): connect() changes nothing - no blip
    async serverRendered() {
        const serverText = 'Starting at 2:00 in the early hours? Server words.';
        const { instance } = await mount({ value: '02:00', night: serverText });
        const hint = document.getElementById('hint');
        let mutations = 0;
        const observer = new MutationObserver((records) => {
            mutations += records.length;
        });
        // Connected afresh (a Turbo morph, the apps' restored copy): every change inside it while it connects is counted
        const clone = hint.cloneNode(true);
        observer.observe(clone, { subtree: true, childList: true, attributes: true, characterData: true });
        hint.replaceWith(clone);
        await settle();
        await settle();
        const afterReconnect = { shown: alertShown(), text: alertText(), zone: zoneText() };
        observer.disconnect();
        instance.destroy();

        return { mutations, afterReconnect, serverText };
    },
    // The zone question (outside the controller's element, as on Structure and the round form) renames the zone in
    // the help and in a shown alert
    async zoneSelect() {
        const outside = `<select id="tz"><option value="America/Toronto" selected>America/Toronto</option><option value="America/Chicago">America/Chicago</option></select>`;
        const { instance } = await mount({ controllerAttrs: 'data-start-time-hint-zone-select-value="#tz"', outside });
        await pick(instance, '03:00');
        const before = state();
        await change('#tz', 'America/Chicago');
        const after = state();
        await pick(instance, '15:00');
        const hidden = state();
        instance.destroy();

        return { before, after, hidden };
    },
    // Basics: the country chosen on the page decides while the zone question is hidden (a country with one clock); no
    // country = the fallback zone, named without its city; the shown question wins
    async basicsCountry() {
        const outside = `
            <select id="country"><option value="0">Czechia</option><option value="1" selected>Canada</option><option value="2">Germany</option><option value="">-</option></select>
            <div id="tz-box" hidden><select id="tz"><option value="America/Toronto" selected>America/Toronto</option><option value="America/Vancouver">America/Vancouver</option></select></div>`;
        const zones = JSON.stringify({ 0: 'Europe/Prague', 1: 'America/Toronto', 2: 'Europe/Berlin' }).replace(/"/g, '&quot;');
        const { instance } = await mount({ outside, controllerAttrs: `data-start-time-hint-zone-select-value="#tz" data-start-time-hint-country-select-value="#country" data-start-time-hint-country-zones-value="${zones}" data-start-time-hint-fallback-zone-value="Europe/Prague"` });
        await change('#country', '2');
        const germany = zoneText();
        await change('#country', '');
        const none = zoneText();
        document.getElementById('tz-box').hidden = false;
        await change('#tz', 'America/Vancouver');
        const question = zoneText();
        instance.destroy();

        return { germany, none, question };
    },
    // Gone from the page: its listener on the document goes with it
    async disconnected() {
        const outside = `<select id="tz"><option value="America/Toronto" selected>America/Toronto</option><option value="America/Chicago">America/Chicago</option></select>`;
        const { instance } = await mount({ controllerAttrs: 'data-start-time-hint-zone-select-value="#tz"', outside });
        const hint = document.getElementById('hint');
        instance.destroy();
        hint.remove();
        await settle();
        await change('#tz', 'America/Chicago');

        return { zone: hint.querySelector('[data-start-time-hint-target="zone"]').textContent };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const results = [];

for (const name of names) {
    try {
        results.push(await scenarios[name]());
    } catch (error) {
        results.push({ crashed: String(error?.stack ?? error) });
    }
}

process.stdout.write(JSON.stringify(results));
application.stop();
window.close();
