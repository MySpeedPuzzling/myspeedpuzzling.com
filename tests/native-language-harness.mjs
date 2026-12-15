// Runs assets/native_language.js in jsdom for tests/NativeLanguageScriptTest.php. Turbo is not loaded - its events are
// dispatched the way Turbo does. A scenario is a list of steps on one page of one WebView; `storage` is what the app's
// other WebViews wrote to the shared localStorage. Answer per scenario: the visits asked for, the storage, `keep`.
//
// By hand: echo '[{"storage":{"msp-native-language":"cs"},"steps":[["page","en"],["shown"]]}]' | node tests/native-language-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const { installNativeLanguage } = await import(new URL('../assets/native_language.js', import.meta.url).href);

const BODY = '<input id="field" type="text" value="">'
    + '<div hidden><a href="#" data-native-nav-buttons-target="button" data-id="menu"></a></div>'
    + '<form data-msp-language><input type="hidden" name="keep" value="0"><button type="submit" lang="cs">CS</button></form>';
const results = [];

for (const { steps, storage = {} } of JSON.parse(readFileSync(0, 'utf8'))) {
    const win = new JSDOM('<!doctype html><html><head></head><body></body></html>', { url: 'https://example.test/en/puzzle' }).window;
    const doc = win.document;
    const visits = [];
    let visibility = 'visible';
    Object.defineProperty(doc, 'visibilityState', { get: () => visibility });
    Object.entries(storage).forEach(([key, value]) => win.localStorage.setItem(key, value));
    installNativeLanguage({ visit: (url, options) => visits.push([url, options.action]) }, win);

    const form = () => doc.querySelector('form');
    const fire = (target, name, detail = undefined) => target.dispatchEvent(new win.CustomEvent(name, { bubbles: true, cancelable: true, detail }));
    const run = {
        page: (language, { keeps = false, copy = false } = {}) => {
            doc.head.innerHTML = `<meta name="msp-language" content="${language}"${keeps ? ' data-keeps-page' : ''}>`;
            doc.body.innerHTML = BODY;
            doc.body.toggleAttribute('data-msp-snapshot', copy);
            fire(doc, 'turbo:load');
        },
        elsewhere: (language) => win.localStorage.setItem('msp-native-language', language),
        // As a Live Component does right after the page loaded
        filters: () => { doc.body.insertAdjacentHTML('beforeend', '<div data-controller="live"><input type="text" id="filter"></div>'); doc.getElementById('filter').value = 'set'; },
        modal: () => doc.body.insertAdjacentHTML('beforeend', '<div class="modal show"></div>'),
        type: () => { doc.getElementById('field').value = 'typed'; },
        hidden: () => { visibility = 'hidden'; fire(doc, 'visibilitychange'); },
        shown: () => { visibility = 'visible'; fire(doc, 'visibilitychange'); },
        shownAgain: () => fire(doc, 'msp:shown-again'),
        menu: () => doc.querySelector('[data-id="menu"]').click(),
        submit: () => fire(form(), 'submit'),
        saved: (success) => fire(form(), 'turbo:submit-end', { success, formSubmission: { submitter: form().querySelector('button') } }),
    };
    steps.forEach(([step, ...values]) => run[step](...values));

    results.push({ visits, chosen: win.localStorage.getItem('msp-native-language'), keep: doc.querySelector('input[name="keep"]').value });
}

process.stdout.write(JSON.stringify(results));
