// Runs the real Stimulus controller of an event's photo order (assets/controllers/event_photos_order_controller.js, with
// the real @hotwired/stimulus; SortableJS stubbed) in jsdom for tests/EventPhotosOrderScriptTest.php. `drag()` calls the
// controller in SortableJS's own order: "choose", then on a touch screen a floating copy of the photo at the end of the
// same list, then "start", the move, the copy gone, "end". Scenario names on stdin as JSON.
//
// By hand: echo '["touch","mouse"]' | node tests/event-photos-order-harness.mjs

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
        const stub = { '@hotwired/stimulus': stimulusUrl, sortablejs: sortableStub, '../floating_message.js': messageStub }[specifier];

        return stub === undefined ? nextResolve(specifier, context) : { url: stub, format: 'module', shortCircuit: true };
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/events/e1/photos', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const posts = [];
globalThis.messages = [];
let answer = 204;
globalThis.fetch = async (url, options) => {
    posts.push(JSON.parse(options.body).order.join(''));

    return { ok: answer < 300, status: answer };
};

const { Application } = await import(stimulusUrl);
const { default: OrderController } = await import('../assets/controllers/event_photos_order_controller.js');

const application = Application.start(window.document.documentElement);
application.register('event-photos-order', OrderController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 30));
const list = () => document.querySelector('ul');
const photo = (id) => document.querySelector(`[data-photo-id="${id}"]`);
const order = () => [...document.querySelectorAll('[data-photo-id]')].map((item) => item.dataset.photoId).join('');

async function mount() {
    posts.length = 0;
    globalThis.messages.length = 0;
    answer = 204;
    document.body.innerHTML = `
        <ul data-controller="event-photos-order" data-event-photos-order-url-value="/order" data-event-photos-order-token-value="tok" data-event-photos-order-failed-value="Not saved">
            ${['1', '2', '3'].map((id) => `<li data-event-photos-order-target="photo" data-photo-id="${id}"></li>`).join('')}
        </ul>`;
    await settle();
}

// A tap, or a long press that ends without a move: SortableJS calls "choose" and "unchoose", never "end"
const press = () => {
    globalThis.sortableOptions.onChoose?.({});
    globalThis.sortableOptions.onUnchoose?.({});
};

// `before`: the id the photo is dropped in front of, null: at the end, the photo's own id: where it was
async function drag(id, before, touch) {
    const item = photo(id);
    globalThis.sortableOptions.onChoose?.({ item });
    const copy = touch ? item.cloneNode(true) : null;

    if (copy) {
        list().append(copy);
    }

    globalThis.sortableOptions.onStart?.({ item });

    if (before !== id) {
        list().insertBefore(item, before === null ? copy : photo(before));
    }

    copy?.remove();
    globalThis.sortableOptions.onUnchoose?.({ item });
    globalThis.sortableOptions.onEnd({ item });
    await settle();
}

const facts = () => ({ order: order(), posts: [...posts], messages: [...globalThis.messages] });

async function refused(touch) {
    await mount();
    answer = 500;
    await drag('1', '3', touch);

    return facts();
}

const scenarios = {
    touch: () => refused(true),
    mouse: () => refused(false),

    // The order of a press that moved nothing is never the one a later failed save goes back to
    async pressFirst() {
        await mount();
        press();
        await drag('1', '3', true);
        const saved = order();
        press();
        answer = 500;
        await drag('3', '2', true);

        return { saved, ...facts() };
    },

    // Put down where it was: nothing to save
    async putBack() {
        await mount();
        await drag('1', '1', true);

        return facts();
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
