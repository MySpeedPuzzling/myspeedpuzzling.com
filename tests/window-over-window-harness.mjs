// A window over the shared window (#dynamic-modal-container), in jsdom with the real Stimulus and Bootstrap, for
// tests/WindowOverWindowScriptTest.php. The upper one stands inside the shared window ("Please verify your time") or at the
// end of <body> (the photo editor). [scenario, id of the upper window] pairs on stdin as JSON, one fact object each on stdout.
//
// By hand: echo '[["answered","question"],["escape","editor"]]' | node tests/window-over-window-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const modules = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
};

registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/my-data', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'history']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}

const { Application } = await import(modules['@hotwired/stimulus']);
const { Modal } = await import('bootstrap');
const { default: DynamicModalController } = await import('../assets/controllers/dynamic_modal_controller.js');
const { default: LoadingPlaceController } = await import('../assets/controllers/loading_place_controller.js');
const { installRefusedForms } = await import('../assets/refused_form.js');
const application = Application.start(document.documentElement);
application.register('dynamic-modal', DynamicModalController);
application.register('loading-place', LoadingPlaceController);
installRefusedForms(window);

// Waits until `done()` holds, up to a cap: a busy CI machine is slow, and Bootstrap ignores hide() while a window still opens.
// The scenario then reports what it sees
const until = async (done, cap = 5000) => {
    const start = Date.now();
    while (!done() && Date.now() - start < cap) {
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
    // What must not happen gets a moment to happen
    await new Promise((resolve) => setTimeout(resolve, 40));
};
const happens = (on, type) => {
    let seen = false;
    on.addEventListener(type, (event) => { seen ||= event.target === on; });

    return () => seen;
};
const shared = () => document.getElementById('dynamic-modal-container');
const UPPER = (id) => `<div class="modal fade" id="${id}" tabindex="-1"><div class="modal-dialog"><div class="modal-content">
    <button type="button" data-bs-dismiss="modal">Let me check</button></div></div></div>`;

async function open(upperId) {
    document.body.innerHTML = `<div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal">
        <div class="modal-dialog"><div class="modal-content">
            <div data-dynamic-modal-target="loading" hidden></div><div data-dynamic-modal-target="error" hidden></div>
            <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame>
        </div></div></div>${UPPER('editor')}`;
    await until(() => Modal.getInstance(shared()) !== null);
    const sharedShown = happens(shared(), 'shown.bs.modal');
    const frame = document.getElementById('modal-frame');
    frame.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { detail: { url: '/en/edit-time/1' } }));
    frame.innerHTML = `<div data-modal-size="modal-lg" data-modal-scrollable><h5 class="modal-title">Edit time</h5><form><input id="minutes">${UPPER('question')}</form></div>`;
    frame.dispatchEvent(new Event('turbo:frame-load'));
    await until(sharedShown);
    document.getElementById('minutes').value = '2';
    const upper = document.getElementById(upperId);
    const upperShown = happens(upper, 'shown.bs.modal');
    Modal.getOrCreateInstance(upper).show();
    await until(upperShown);

    return upper;
}

const facts = () => {
    const open = shared().classList.contains('show');

    return {
        shared: open,
        typed: document.getElementById('minutes')?.value ?? null,
        layout: shared().querySelector('.modal-dialog').className,
        upper: document.querySelectorAll('.modal.show').length - (open ? 1 : 0),
        greys: document.querySelectorAll('.modal-backdrop').length,
        pageHeld: document.body.style.overflow === 'hidden' && document.body.classList.contains('modal-open'),
        focusInside: shared().contains(document.activeElement),
        scrolled: shared().querySelector('.modal-content').scrollTop,
    };
};
const escape = (on) => on.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
// Escape on the shared window, then it is closed
const leave = async () => {
    const hidden = happens(shared(), 'hidden.bs.modal');
    escape(document.getElementById('minutes') ?? document.body);
    await until(hidden, 1500);

    return facts();
};
const press = (on) => ['mousedown', 'click'].forEach((type) => on.dispatchEvent(new MouseEvent(type, { bubbles: true, cancelable: true })));

const scenarios = {
    // "Let me check" / the × of the upper window, then the shared one closed by hand
    async answered(id) {
        const upper = await open(id);
        const before = facts();
        const hidden = happens(upper, 'hidden.bs.modal');
        press(upper.querySelector('button'));
        await until(hidden);

        return { before, after: facts(), closed: await leave() };
    },
    async escape(id) {
        const upper = await open(id);
        const hidden = happens(upper, 'hidden.bs.modal');
        escape(upper);
        await until(hidden);

        return { after: facts(), closed: await leave() };
    },
    async outside(id) {
        const upper = await open(id);
        const hidden = happens(upper, 'hidden.bs.modal');
        press(upper);
        await until(hidden);

        return { after: facts() };
    },
    // "Yes" sends the form and its answer empties the frame while the upper window still closes
    async savedWhileClosing(id) {
        const upper = await open(id);
        const hidden = happens(upper, 'hidden.bs.modal');
        const sharedHidden = happens(shared(), 'hidden.bs.modal');
        Modal.getInstance(upper).hide();
        document.getElementById('modal-frame').innerHTML = '';
        await until(() => hidden() && sharedHidden());

        return { closed: facts() };
    },
    // The refused form comes back while the upper window still closes: it is out of the page by the time it says so
    async refusedWhileClosing(id) {
        const upper = await open(id);
        const hidden = happens(upper, 'hidden.bs.modal');
        Modal.getInstance(upper).hide();
        document.getElementById('modal-frame').innerHTML = '<div data-modal-size=""><form><input id="minutes" value="2"></form></div>';
        await until(hidden);

        return { after: facts(), closed: await leave() };
    },
    // An error page for a frame inside the window ("Show earlier comments"), for a part that loads ("Same box"), for a form that part
    // brought, or for a form of the window itself
    async partFails(kind) {
        const upper = await open('question');
        const hidden = happens(upper, 'hidden.bs.modal');
        press(upper.querySelector('button'));
        await until(hidden);
        const content = {
            'still loading': '<div data-loading-place-target="shapes"><i></i><template><p id="words">This did not load.</p></template></div>',
            'its form': '<p>Same box?</p>',
        }[kind];
        document.querySelector('#modal-frame form').insertAdjacentHTML('beforeend', `<turbo-frame id="part"${content ? ' data-controller="loading-place"' : ''}>${content ?? ''}</turbo-frame>`);
        await until(() => true);
        const part = document.getElementById(kind === 'form of the window' ? 'modal-frame' : 'part');
        let visits = 0;
        part.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: '/en/part' } }));
        const missing = new CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true, detail: { visit: () => { visits++; } } });

        if (kind === 'dealt with inside') {
            part.addEventListener('turbo:frame-missing', (event) => event.preventDefault());
        }

        part.dispatchEvent(missing);
        await until(() => !shared().classList.contains('show'), 300);

        return { after: facts(), visits, isBusy: shared().hasAttribute('aria-busy'), says: document.getElementById('words')?.textContent ?? null };
    },
    // On a phone on its side the whole window scrolls: other content comes into it while it is at its end
    async contentAtTheEnd(end) {
        const upper = await open('question');
        const hidden = happens(upper, 'hidden.bs.modal');
        press(upper.querySelector('button'));
        await until(hidden);
        shared().querySelector('.modal-content').scrollTop = 200;
        const frame = document.getElementById('modal-frame');
        frame.dispatchEvent(new CustomEvent('turbo:before-fetch-request', { detail: { url: '/en/edit-time/1' } }));
        frame.innerHTML = `<div data-modal-size=""><form><input id="minutes" value="2"><div class="${end}"></div></form></div>`;
        frame.dispatchEvent(new Event('turbo:frame-load'));
        await until(() => shared().querySelector('.modal-content').scrollTop === 0, 300);

        return { after: facts() };
    },
    // A form of the window comes back refused, with the script that shows the topmost mistake (refused_form.js) at work as well:
    // where the window stands and what has the focus, after each of the answers. On a phone on its side the whole window scrolls
    async refused(kind) {
        const field = (y) => `<div class="field" id="field" data-y="${y}"><input class="is-invalid" id="wrong"><p class="invalid-feedback">Enter it.</p></div>`;
        const about = (y) => `<div role="alert" id="about" data-y="${y}">This offer is gone.</div>`;
        const always = '<div role="alert" id="always" data-y="10">Your profile is private.</div>';
        const end = '<p class="form-end-wrong" data-y="900">One thing is missing.</p>';
        const [status, before, answers] = {
            fieldUnderWhatAlwaysStood: [422, always, [always + field(300) + end, always + field(300) + end]],
            fieldAboveTheSentence: [422, '', [field(300) + about(500) + end]],
            sentenceAboveTheField: [422, '', ['<p data-y="10">What this is.</p>' + about(300) + field(500) + end]],
            sentenceFirstOfAll: [422, '', [about(30) + field(500) + end]],
            fieldWithoutALineAtTheEnd: [422, '', [field(300)]],
            sentenceAlone: [200, '', [about(10), about(10)]],
            onlyWhatAlwaysStood: [200, always, [always]],
        }[kind];
        const upper = await open('question');
        const hidden = happens(upper, 'hidden.bs.modal');
        press(upper.querySelector('button'));
        await until(hidden);

        const content = shared().querySelector('.modal-content');
        const frame = document.getElementById('modal-frame');
        const inside = (parts) => `<div data-modal-size=""><div class="modal-body"><form id="sent" method="post">${parts}</form></div></div>`;
        const tell = (target, name, detail = {}) => target.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: true, detail }));
        const own = Object.fromEntries(['getClientRects', 'getBoundingClientRect', 'scrollIntoView'].map((name) => [name, Element.prototype[name]]));
        const yOf = (element) => Number(element.closest('[data-y]')?.dataset.y ?? 0);
        // jsdom has no layout: `data-y` is where a part stands in the window
        Element.prototype.getClientRects = () => [{}];
        Element.prototype.getBoundingClientRect = function () { const top = yOf(this) - content.scrollTop; return { top, bottom: top + 60, height: 60 }; };
        Element.prototype.scrollIntoView = function () { content.scrollTop = yOf(this); };

        frame.innerHTML = inside(before);
        const seen = [];

        for (const answer of answers) {
            const form = document.getElementById('sent');
            content.scrollTop = 700;
            tell(form, 'turbo:before-fetch-request', { url: '/en/offer', fetchOptions: { method: 'POST', headers: { 'Turbo-Frame': 'modal-frame' } } });
            tell(form, 'turbo:before-fetch-response', { fetchResponse: { statusCode: status, redirected: false, contentType: 'text/html' } });
            const detail = { render: (current, next) => { current.innerHTML = next; } };
            tell(frame, 'turbo:before-frame-render', detail);
            detail.render(frame, inside(answer));
            await until(() => true);
            tell(frame, 'turbo:frame-render');
            const shownAt = content.scrollTop;
            tell(frame, 'turbo:frame-load');
            await until(() => true);
            seen.push({ shownAt, scrolled: content.scrollTop, focus: document.activeElement.id });
        }

        Object.assign(Element.prototype, own);

        return seen;
    },
};

const results = [];
for (const [name, id] of JSON.parse(readFileSync(0, 'utf8'))) {
    results.push(await scenarios[name](id));
}
process.stdout.write(JSON.stringify(results));
process.exit(0);
