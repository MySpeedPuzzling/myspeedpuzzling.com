// Runs the real puzzle_record_controller.js and same_box_controller.js (with the real @hotwired/stimulus) in jsdom on the form the
// server rendered, for PuzzleBoxChangeReviewTest, PuzzleChangeRequestControllerTest and PictureProposalReviewControllerTest
// (tests/Controller/Admin/). Input: the form and what is typed or pressed; answer:
// what the form says before and after each step.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { serve } from './harness-serve.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const application = Application.start(document.documentElement);

for (const [name, file] of [['puzzle-record', 'puzzle_record'], ['same-box', 'same_box']]) {
    application.register(name, (await import(`../assets/controllers/${file}_controller.js`)).default);
}

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const words = (element) => element.textContent.trim();

function says() {
    const summary = document.querySelector('[data-puzzle-record-target="summary"]');
    const items = [...summary.querySelectorAll('li')].map((item) => `${item.firstChild.textContent} ${words(item.querySelector('.badge'))}`);
    const kept = [...summary.querySelectorAll('p')].map(words).find((line) => line.startsWith('Proposed, but not applied:'));

    return {
        save: document.querySelector('[data-puzzle-record-target="save"]')?.disabled !== true,
        changes: items.length > 0 ? items : words(summary),
        kept: kept === undefined ? null : kept.replace('Proposed, but not applied: ', ''),
        tiles: [...document.querySelectorAll('[data-tile] [data-role="badge"]')].map(words),
        group: document.querySelector('[data-role="group-badge"]')?.textContent.trim() ?? null,
    };
}

// The links under the field: "Use proposed", "Keep current"
function offers(within) {
    const field = document.querySelector(within).closest('[data-puzzle-record-target="field"]');

    return [...field.querySelectorAll('[data-role="use-proposed"], [data-role="use-current"]')].filter((link) => !link.classList.contains('d-none')).map(words);
}

await serve(async ({ html, steps }) => {
    document.body.innerHTML = html;
    await settled();
    const answers = [says()];

    for (const { type, press, tap, photo } of steps) {
        if (type) {
            const input = document.querySelector(type[0]);
            input.value = type[1];
            input.dispatchEvent(new window.Event('input', { bubbles: true }));
        } else if (tap) {
            document.querySelector(tap).click();
        } else if (photo) {
            // An own photo in the drop area, as the server gives it back after a refused form
            const area = document.querySelector(photo);
            area.insertAdjacentHTML('beforeend', '<input type="hidden" value="a-photo" data-kept-photo-target="token">');
            area.dispatchEvent(new window.Event('change', { bubbles: true }));
        } else {
            document.querySelector(`[data-puzzle-id="${press[0]}"] [data-role="${press[1]}"]`).click();
        }

        answers.push(tap || photo ? { ...says(), offers: offers((tap || photo)) } : says());
    }

    return answers;
});
