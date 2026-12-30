// The real email_confirmation_controller.js with the real Stimulus in jsdom, for tests/EmailConfirmation/WatchScriptTest.php.
// Input: { name: scenario }, each in a fresh window: { step (what the page shows), answers: [step | null (no answer)], the last
// one repeats, typed, hiddenFor (ms before somebody looks), seconds (how long the page stays open) }.
// Prints { name: { asked: [ms, …], visits: [[url, options], …], errors } } on virtual time.

import path from 'node:path';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});

async function run(input) {
    const { window } = new JSDOM(`<!DOCTYPE html><body><div data-controller="email-confirmation"
        data-email-confirmation-url-value="/confirm-email/status" data-email-confirmation-step-value="${input.step}">
        <input data-email-confirmation-target="typed"></div></body>`, { url: 'https://example.test/confirm-email' });

    for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }

    let visible = input.hiddenFor === undefined;
    Object.defineProperty(window.document, 'visibilityState', { get: () => (visible ? 'visible' : 'hidden') });

    const clock = createVirtualClock();
    installVirtualClock(clock, [window]);
    const start = Date.now();
    const asked = [];
    const visits = [];
    window.Turbo = { visit: (url, options) => visits.push([url, options]) };
    globalThis.fetch = window.fetch = async () => {
        const step = input.answers[Math.min(asked.length, input.answers.length - 1)];
        asked.push(Date.now() - start);
        if (step === null) throw new TypeError('Failed to fetch');

        return new Response(JSON.stringify({ step, must_correct: false }), { headers: { 'Content-Type': 'application/json' } });
    };

    const { Application } = await import('@hotwired/stimulus');
    const { default: EmailConfirmation } = await import('../assets/controllers/email_confirmation_controller.js');
    const application = new Application(window.document.documentElement);
    application.register('email-confirmation', EmailConfirmation);
    await application.start();
    await clock.advance(0);
    window.document.querySelector('input').value = input.typed ?? '';

    if (input.hiddenFor !== undefined) {
        await clock.advance(input.hiddenFor);
        visible = true;
        window.document.dispatchEvent(new window.Event('visibilitychange'));
    }

    await clock.advance(input.seconds * 1000);
    // Left: nothing asks any more
    const before = asked.length;
    window.document.querySelector('[data-controller]').remove();
    await clock.advance(120000);
    window.document.dispatchEvent(new window.Event('visibilitychange'));
    await clock.advance(1000);

    return { asked, visits, afterLeaving: asked.length - before, errors: clock.errors.map(String) };
}

const pages = {};

for (const [name, input] of Object.entries(JSON.parse(process.argv[2]))) {
    pages[name] = await run(input);
}

process.stdout.write(JSON.stringify(pages));
process.exit(0);
