// Runs assets/controllers/online_round_settings_controller.js and organizer_edit_form_controller.js (both use
// assets/invalid_field_opener.js) in jsdom with the real Stimulus, for tests/OnlineRoundSettingsScriptTest.php: the browser refuses a form with a wrong number and can show its message only
// beside a field that is seen. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        // Only an undo after a refused save visits a page
        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const visit = () => {};', format: 'module', shortCircuit: true };
        }

        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: OnlineRoundSettingsController } = await import('../assets/controllers/online_round_settings_controller.js');
const { default: OrganizerEditFormController } = await import('../assets/controllers/organizer_edit_form_controller.js');
const application = Application.start(document.documentElement);
application.register('online-round-settings', OnlineRoundSettingsController);
application.register('organizer-edit-form', OrganizerEditFormController);

// jsdom has no layout
const scrolled = [];
window.HTMLElement.prototype.scrollIntoView = function (options) { scrolled.push([this.name, options.behavior]); };

// Two folded parts, the number in the second (season.html.twig "More settings", organizer/_edit_row.html.twig)
async function page(days, controller = 'online-round-settings') {
    scrolled.length = 0;
    document.body.innerHTML = `
        <form action="/settings" data-controller="${controller}">
            <details id="other"><summary>Other</summary><input name="other" value="1"></details>
            <details id="more"><summary>More settings</summary><input type="number" name="days" min="0" max="60" value="${days}"></details>
            <button>Save</button>
        </form>`;
    await new Promise((resolve) => setTimeout(resolve, 20));
    const sent = [];
    document.querySelector('form').addEventListener('submit', (event) => { event.preventDefault(); sent.push(event); });
    document.querySelector('button').click();

    return { sent: sent.length, open: [...document.querySelectorAll('details[open]')].map((part) => part.id), scrolled: [...scrolled] };
}

const scenarios = {
    // At once, never smoothly: the browser closes its message when the page scrolls
    'a wrong number opens the part it stands in and is gone to at once': async () => assert.deepEqual(await page(99), { sent: 0, open: ['more'], scrolled: [['days', 'instant']] }),
    // A league's "More options" closed over the row whose panel holds the number
    'the organiser forms do the same': async () => assert.deepEqual(await page(99, 'organizer-edit-form'), { sent: 0, open: ['more'], scrolled: [['days', 'instant']] }),
    'a right one opens nothing': async () => assert.deepEqual(await page(3), { sent: 1, open: [], scrolled: [] }),
};
const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
