// Runs the real Stimulus controller of the library's order (assets/controllers/library_order_controller.js, with the real
// @hotwired/stimulus; SortableJS stubbed - the drag itself is the library's) in jsdom for
// tests/LibraryOrderScriptTest.php. Scenario names on stdin as JSON.
//
// By hand: echo '["moves","drag","refused"]' | node tests/library-order-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const sortableStub = 'data:text/javascript,export default { create(list, options) { globalThis.sortables.push(options); return { destroy() { globalThis.destroyed += 1; } }; } }';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'sortablejs') {
            return { url: sortableStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-library/p1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.getComputedStyle = window.getComputedStyle.bind(window);
window.Element.prototype.scrollIntoView = () => {};
globalThis.sortables = [];
globalThis.destroyed = 0;

// Requests wait until answered, as on a slow line
const posts = [];
globalThis.fetch = (url, options) => new Promise((resolve, reject) => {
    posts.push({ url, order: JSON.parse(options.body).order, token: options.headers['X-CSRF-Token'], redirect: options.redirect, keepalive: options.keepalive, answer: (status) => (status === 0 ? reject(new TypeError('offline')) : resolve({ ok: status >= 200 && status < 300, status })) });
});

const { Application } = await import(stimulusUrl);
const { default: LibraryOrderController } = await import('../assets/controllers/library_order_controller.js');

const application = Application.start(window.document.documentElement);
application.register('library-order', LibraryOrderController);

const toasts = [];
document.addEventListener('toast:show', (event) => toasts.push(event.detail));

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

const row = (id) => `<li data-collection="${id}" data-name="Name of ${id}"><span data-library-handle></span><button type="button" data-bs-toggle="dropdown">⋯</button><button type="button" data-move="up" data-action="library-order#up"></button><button type="button" data-move="down" data-action="library-order#down"></button></li>`;

async function mount() {
    posts.length = 0;
    toasts.length = 0;
    globalThis.sortables.length = 0;
    globalThis.destroyed = 0;
    document.body.innerHTML = `
        <section data-controller="library-order" data-library-order-url-value="/en/collections-order" data-library-order-token-value="tok"
            data-library-order-moved-value="{name}: place {position} of {total}" data-library-order-failed-value="Not saved"
            data-library-order-reorder-value="Reorder" data-library-order-done-value="Done">
            <button type="button" data-library-order-target="toggle" data-action="library-order#toggle">Reorder</button>
            <ul data-library-order-target="list">${['main', 'a', 'b', 'c'].map(row).join('')}</ul>
            <p data-library-order-target="status"></p>
        </section>`;
    await settle();
}

const list = () => document.querySelector('ul');
const order = () => [...document.querySelectorAll('[data-collection]')].map((item) => item.dataset.collection);
const button = (id, direction) => document.querySelector(`[data-collection="${id}"] [data-move="${direction}"]`);
const said = () => document.querySelector('[data-library-order-target="status"]').textContent;
const toggle = () => document.querySelector('[data-library-order-target="toggle"]');
const mode = () => ({ on: document.querySelector('section').classList.contains('is-reordering'), label: toggle().textContent });
const drop = (id, index) => {
    const oldIndex = order().indexOf(id);
    const item = document.querySelector(`[data-collection="${id}"]`);
    globalThis.sortables[0].onStart({ item });
    item.remove();
    list().insertBefore(item, list().children[index] ?? null);
    globalThis.sortables[0].onEnd({ item, oldIndex, newIndex: index });
};

const scenarios = {
    async moves() {
        await mount();
        const ends = { firstUp: button('main', 'up').disabled, lastDown: button('c', 'down').disabled, middle: button('a', 'up').disabled };
        button('a', 'up').click();
        const announced = said();
        const focused = document.activeElement.closest('[data-collection]')?.dataset.collection;
        posts[0].answer(204);
        await settle();

        return { ends, order: order(), announced, focused, firstUpNow: button('a', 'up').disabled, post: posts.map(({ answer, ...post }) => post), toasts: [...toasts], sortables: globalThis.sortables.length };
    },

    // Nothing of SortableJS with the page: with a mouse over the rows, or with "Reorder"
    async loading() {
        await mount();
        const atFirst = globalThis.sortables.length;
        const over = (pointerType) => {
            const event = new window.Event('pointerover', { bubbles: true });
            event.pointerType = pointerType;
            document.querySelector('[data-collection="a"]').dispatchEvent(event);
        };
        over('touch');
        await settle();
        const afterTouch = globalThis.sortables.length;
        over('mouse');
        over('mouse');
        await settle();
        const afterMouse = globalThis.sortables.length;

        await mount();
        toggle().click();
        await settle();
        const on = mode();
        const { handle, draggable, delay, forceFallback } = globalThis.sortables[0];
        toggle().click();
        const off = mode();
        toggle().click();
        await settle();
        const count = globalThis.sortables.length;
        const section = document.querySelector('section');
        section.remove();
        await settle();

        return { atFirst, afterTouch, afterMouse, on, off, count, options: { handle, draggable, delay: delay ?? 0, forceFallback }, left: { reordering: section.classList.contains('is-reordering'), destroyed: globalThis.destroyed } };
    },

    // A row held near the edge of what is seen scrolls the page on: under the player's bar (here 0 - 190) and above the iOS
    // app's tab bar (the last 100 of 800)
    async edges() {
        await mount();
        toggle().click();
        await settle();
        window.innerHeight = 800;
        document.querySelector('section').style.setProperty('--library-safe-bottom', '100px');
        const bar = document.createElement('div');
        bar.className = 'player-header--slim is-stuck';
        bar.innerHTML = '<div class="player-slim"></div>';
        bar.firstChild.getBoundingClientRect = () => ({ bottom: 190 });
        document.body.append(bar);
        const { onStart, scrollFn, scrollSensitivity } = globalThis.sortables[0];
        onStart({ item: document.querySelector('[data-collection="a"]') });
        const scrolls = (offsetY, clientY) => scrollFn(0, offsetY, null, { clientY }) === 'continue';
        const answer = { up: [100, 230, 260].map((y) => scrolls(-10, y)), down: [600, 660, 790].map((y) => scrolls(10, y)), reached: scrollSensitivity > 190 + 48 && scrollSensitivity > 100 + 48 };
        bar.className = 'player-header--slim';

        return { ...answer, upWithoutTheBar: [40, 100].map((y) => scrolls(-10, y)) };
    },

    async refused() {
        const answers = {};

        for (const [name, status] of Object.entries({ forbidden: 403, redirect: 302, offline: 0 })) {
            await mount();
            button('a', 'up').click();
            posts[0].answer(204);
            await settle();
            button('c', 'up').click();
            posts[1].answer(status);
            await settle();
            answers[name] = { order: order(), toasts: [...toasts], said: said(), firstUp: button('a', 'up').disabled };
        }

        return answers;
    },

    // Three drops while the first save is on its way: one request at a time, the newest order, and a first one that fails
    // does not undo what came after
    async queued() {
        await mount();
        toggle().click();
        await settle();
        drop('c', 0);
        drop('b', 0);
        drop('main', 3);
        await settle();
        const whileWaiting = posts.length;
        posts[0].answer(500);
        await settle();
        const second = posts[1].order;
        posts[1].answer(204);
        await settle();

        return { whileWaiting, second, count: posts.length, order: order(), toasts: [...toasts] };
    },

    // A save fails while the next row is in the hand: nothing moves under the finger
    async failedInHand() {
        await mount();
        toggle().click();
        await settle();
        drop('c', 0);
        const item = document.querySelector('[data-collection="a"]');
        globalThis.sortables[0].onStart({ item });
        posts[0].answer(500);
        await settle();
        const inHand = order();
        globalThis.sortables[0].onEnd({ item, oldIndex: 2, newIndex: 2 });
        await settle();

        return { inHand, after: order(), toasts: toasts.length, posts: posts.length };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = {};

for (const name of names) {
    try {
        answers[name] = await scenarios[name]();
    } catch (error) {
        answers[name] = { crashed: String(error && error.stack ? error.stack : error) };
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
