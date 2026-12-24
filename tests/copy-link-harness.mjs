// Runs the real Stimulus controller of "Copy link" (assets/controllers/copy_link_controller.js, with the real
// @hotwired/stimulus) in jsdom for tests/CopyLinkScriptTest.php: what the button says after one and two clicks, after
// leaving the page in between, and where copying is refused. Time is virtual (tests/harness-clock.mjs). The scenarios'
// names come on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["twice"]' | node tests/copy-link-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/page', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true });

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: CopyLinkController } = await import('../assets/controllers/copy_link_controller.js');

const application = Application.start(window.document.documentElement);
application.register('copy-link', CopyLinkController);

let written = [];

async function mount(button, refused = false) {
    clock.reset();
    written = [];
    Object.defineProperty(window.navigator, 'clipboard', {
        value: { writeText: (text) => (refused ? Promise.reject(new Error('refused')) : Promise.resolve(written.push(text))) },
        configurable: true,
    });
    document.body.innerHTML = `
        <div data-controller="copy-link" data-copy-link-url-value="https://example.test/a?b=1&amp;c=2" data-copy-link-copied-value="Link copied">
            <button type="button" data-copy-link-target="button" data-action="copy-link#copy">${button}</button>
            <input value="https://example.test/a?b=1&amp;c=2" readonly hidden data-copy-link-target="field">
        </div>`;
    await clock.advance(0);
}

const button = () => document.querySelector('button');
const click = async () => {
    button().click();
    await clock.advance(0);
};

const WITH_WORDS = '<i class="bi bi-copy"></i><span>Copy link</span>';
const SIGN_ONLY = '<i class="bi bi-link-45deg"></i>';

const scenarios = {
    async once() {
        await mount(WITH_WORDS);
        await click();
        const said = button().textContent;
        await clock.advance(2499);
        const before = button().textContent;
        await clock.advance(1);

        return { written, said, before, after: button().innerHTML };
    },

    // The second click starts the moment anew - and the button does not take "Link copied" for its own words
    async twice() {
        await mount(WITH_WORDS);
        await click();
        await clock.advance(1500);
        await click();
        await clock.advance(1500);
        const said = button().textContent;
        await clock.advance(1000);

        return { copies: written.length, said, after: button().innerHTML, pending: clock.pending() };
    },

    // A button that is only a sign gets it back
    async sign() {
        await mount(SIGN_ONLY);
        await click();
        await click();
        const said = button().innerHTML;
        await clock.advance(2500);

        return { said, after: button().innerHTML };
    },

    // Turbo copies the page for Back right after this event, before the controller leaves
    async cached() {
        await mount(WITH_WORDS);
        await click();
        document.dispatchEvent(new CustomEvent('turbo:before-cache'));

        return { kept: button().innerHTML, pending: clock.pending() };
    },

    async left() {
        await mount(WITH_WORDS);
        await click();
        const page = document.body.firstElementChild;
        page.remove();
        await clock.advance(0);

        return { kept: page.querySelector('button').innerHTML, pending: clock.pending() };
    },

    // No clipboard: the field shows, selected - the button keeps its words
    async refused() {
        await mount(WITH_WORDS, true);
        await click();
        const field = document.querySelector('input');

        return { hidden: field.hidden, focused: document.activeElement === field, selected: field.selectionEnd - field.selectionStart, length: field.value.length, button: button().innerHTML };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        const facts = await scenarios[name]();
        if (clock.errors.length > 0) {
            throw clock.errors[0];
        }
        answers.push(facts);
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
