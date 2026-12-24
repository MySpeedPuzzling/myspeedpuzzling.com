// Runs the real Stimulus controller of an album's order (assets/controllers/photo_gallery_order_controller.js, with
// the real @hotwired/stimulus; SortableJS stubbed - the drag itself is the library's) in jsdom for
// tests/PhotoGalleryOrderScriptTest.php: a move posts the full order as JSON with the X-CSRF-Token header, and a
// refused save puts the tiles back in the last order the server took and says so. Scenario names on stdin as JSON.
//
// By hand: echo '["moves","refused"]' | node tests/photo-gallery-order-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const messageStub = 'data:text/javascript,export const say = (text, type = "success") => globalThis.messages.push([text, type]);';
const sortableStub = 'data:text/javascript,export default { create(list, options) { globalThis.sortableOptions = options; return { destroy() {} }; } }';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'sortablejs') {
            return { url: sortableStub, format: 'module', shortCircuit: true };
        }

        if (specifier === '../floating_message.js') {
            return { url: messageStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/my-galleries/g1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const posts = [];
globalThis.messages = [];
let answer = 204;
globalThis.fetch = async (url, options) => {
    posts.push({ url, body: JSON.parse(options.body), token: options.headers['X-CSRF-Token'], type: options.headers['Content-Type'] });

    return { ok: answer < 300, status: answer };
};

const { Application } = await import(stimulusUrl);
const { default: OrderController } = await import('../assets/controllers/photo_gallery_order_controller.js');

const application = Application.start(window.document.documentElement);
application.register('photo-gallery-order', OrderController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 30));

const tile = (id) => `<li data-result-id="${id}"><button type="button" data-move="earlier" data-action="photo-gallery-order#earlier">←</button><button type="button" data-move="later" data-action="photo-gallery-order#later">→</button></li>`;

async function mount() {
    posts.length = 0;
    globalThis.messages.length = 0;
    answer = 204;
    document.body.innerHTML = `
        <div data-controller="photo-gallery-order" data-photo-gallery-order-url-value="/en/my-galleries/g1/order" data-photo-gallery-order-token-value="tok" data-photo-gallery-order-failed-message-value="Could not save">
            <ol data-photo-gallery-order-target="list">${tile('a')}${tile('b')}${tile('c')}</ol>
        </div>`;
    await settle();
}

const order = () => [...document.querySelectorAll('[data-result-id]')].map((item) => item.dataset.resultId);
const button = (id, direction) => document.querySelector(`[data-result-id="${id}"] [data-move="${direction}"]`);

const scenarios = {
    async moves() {
        await mount();
        const ends = { firstEarlier: button('a', 'earlier').disabled, lastLater: button('c', 'later').disabled };
        button('a', 'later').click();
        await settle();
        const afterMove = order();
        // A drag ends: Sortable moved the element, the controller saves what the page shows
        const list = document.querySelector('ol');
        list.prepend(document.querySelector('[data-result-id="c"]'));
        globalThis.sortableOptions.onEnd({ oldIndex: 2, newIndex: 0 });
        await settle();

        return { ends, afterMove, afterDrag: order(), posts: posts.map((post) => ({ ...post })), messages: [...globalThis.messages], draggable: globalThis.sortableOptions.draggable, touchDelay: globalThis.sortableOptions.delayOnTouchOnly };
    },

    async refused() {
        await mount();
        button('a', 'later').click();
        await settle();
        const saved = order();
        answer = 403;
        button('c', 'earlier').click();
        await settle();

        return { saved, after: order(), messages: [...globalThis.messages], posts: posts.length };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = [];

for (const name of names) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
