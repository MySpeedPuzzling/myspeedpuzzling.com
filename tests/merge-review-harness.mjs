// Runs the real merge_review_controller.js (with the real @hotwired/stimulus) in jsdom on the form the server rendered, for
// tests/Controller/Admin/MergeKeepsBothPicturesTest.php: "Keep the other one as the box picture". Input: the form and what is tapped or added;
// answer: what the offer shows before and after each step.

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

// jsdom has no addresses for files
window.URL.createObjectURL = () => 'blob:new-photo';
window.URL.revokeObjectURL = () => {};
globalThis.URL = window.URL;

const { Application } = await import(stimulusUrl);
const application = Application.start(document.documentElement);
application.register('merge-review', (await import('../assets/controllers/merge_review_controller.js')).default);

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const shown = (element) => element.closest('.d-none') === null;
const picture = (element) => (element.style.backgroundImage.match(/(blob:[\w-]+|[\w-]+\.jpg)/) || [''])[0];

// One line per row on the screen: ticked?, its words, the main picture and the box picture of its small result
function says() {
    const offer = document.querySelector('[data-merge-review-target="boxOffer"]');
    const boxNow = [...offer.querySelectorAll('[data-role="box-picture-now"] img')].filter(shown).map((image) => (image.src.match(/[\w-]+\.jpg/) || [''])[0]);

    return {
        boxNow: boxNow[0] ?? null,
        rows: [...offer.querySelectorAll('.picture-answer')].filter(shown).map((row) => [
            row.querySelector('input').checked ? 'x' : '-',
            row.querySelector('[data-role="words"]').textContent,
            picture(row.querySelector('.picture-answer-main')),
            picture(row.querySelector('.picture-answer-box')),
            [...row.querySelectorAll('.picture-answer-words > .small')].filter(shown).map((line) => line.textContent.trim()).join(' '),
        ].join(' | ').replace(/( \| )+$/, '')),
        sent: new window.FormData(document.querySelector('form')).getAll('puzzle_merge_review_form[keptAsBoxPuzzleId]'),
    };
}

await serve(async ({ html, steps }) => {
    document.body.innerHTML = html;
    await settled();
    const answers = [says()];

    for (const { tap, photo } of steps) {
        if (tap) {
            document.querySelector(tap).click();
        } else {
            const input = document.querySelector('.file-drop-input');
            const files = photo ? [new window.File(['x'], 'box.jpg', { type: 'image/jpeg' })] : [];
            Object.defineProperty(input, 'files', { value: files, configurable: true });
            // Emptying the area sets the value - in a browser that takes the file out too
            Object.defineProperty(input, 'value', { set: () => Object.defineProperty(input, 'files', { value: [], configurable: true }), get: () => '', configurable: true });
            input.dispatchEvent(new window.Event('change', { bubbles: true }));
        }

        answers.push(says());
    }

    return answers;
});
