// Runs what lets go of a page after Turbo replaced its <body> in jsdom for tests/LeftPageReleaseScriptTest.php: the
// apps keep one document per tab for the whole session, so anything still holding an element of a page that went
// holds that whole page (docs/features/mobile-apps/performance.md). Real libraries from the project's node_modules:
// @hotwired/stimulus, @hotwired/turbo (where a scenario follows a link), bootstrap 5.2, flatpickr, lightgallery 2.7 with its fullscreen plugin. Every listener added to
// window and document is counted (the leaks were listeners and Bootstrap's instance map). Scenario names on stdin as
// JSON, one fact object per scenario on stdout.
//
// By hand: echo '["bootstrapSweep","toastListener"]' | node tests/left-page-release-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrapUrl = pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href;
const turboUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href;
const lightGalleryDir = path.dirname(require.resolve('lightgallery/package.json'));
// The build takes these packages' ES modules; node's resolution would hand over CommonJS / UMD bundles
const esModules = {
    bootstrap: bootstrapUrl,
    lightgallery: pathToFileURL(path.join(lightGalleryDir, 'lightgallery.es5.js')).href,
    'lightgallery/plugins/fullscreen': pathToFileURL(path.join(lightGalleryDir, 'plugins/fullscreen/lg-fullscreen.es5.js')).href,
    'lightgallery/plugins/zoom': pathToFileURL(path.join(lightGalleryDir, 'plugins/zoom/lg-zoom.es5.js')).href,
};
const emptyStub = 'data:text/javascript,export default {}';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (esModules[specifier]) {
            return { url: esModules[specifier], format: 'module', shortCircuit: true };
        }

        // Only a tap in the comparison's sheets asks for the live component
        if (specifier === '@symfony/ux-live-component') {
            return { url: 'data:text/javascript,export const getComponent = null', format: 'module', shortCircuit: true };
        }

        if (specifier.endsWith('.css')) {
            return { url: emptyStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/puzzle/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    const value = name === 'window' ? window : window[name];
    try {
        globalThis[name] = typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value;
    } catch {
        Object.defineProperty(globalThis, name, { value, configurable: true, writable: true });
    }
}

// The phones' WebViews allow fullscreen: lightGallery's fullscreen plugin sets itself up only then
Object.defineProperty(window.document, 'fullscreenEnabled', { value: true, configurable: true });

// The live listeners of window and document: type → count (what was added and not removed again)
const live = new Map([[window, new Map()], [window.document, new Map()]]);
const prototype = window.EventTarget.prototype;
const add = prototype.addEventListener;
const remove = prototype.removeEventListener;
const keyOf = (listener, options) => [listener, typeof options === 'boolean' ? options : Boolean(options && options.capture)];
prototype.addEventListener = function (type, listener, options) {
    const table = live.get(this);
    if (table && listener) {
        const [fn, capture] = keyOf(listener, options);
        const list = table.get(type) ?? [];
        if (!list.some((entry) => entry[0] === fn && entry[1] === capture)) {
            list.push([fn, capture]);
        }
        table.set(type, list);
    }

    return add.call(this, type, listener, options);
};
prototype.removeEventListener = function (type, listener, options) {
    const table = live.get(this);
    if (table && listener) {
        const [fn, capture] = keyOf(listener, options);
        table.set(type, (table.get(type) ?? []).filter((entry) => !(entry[0] === fn && entry[1] === capture)));
    }

    return remove.call(this, type, listener, options);
};
const count = (target, type) => (live.get(target).get(type) ?? []).length;
const total = (target) => [...live.get(target).values()].reduce((sum, list) => sum + list.length, 0);

const { Application } = await import(stimulusUrl);
const bootstrap = await import('bootstrap');
const { installLeftPageRelease, releaseResponsivePictures, EMPTY_PICTURE, TRANSITION_SETTLED_MS } = await import('../assets/left_page_release.js');
const { default: DynamicModalController } = await import('../assets/controllers/dynamic_modal_controller.js');
const { default: ToastController } = await import('../assets/controllers/toast_controller.js');
const { default: DatepickerController } = await import('../assets/controllers/datepicker_controller.js');
const { default: GalleryController } = await import('../assets/controllers/gallery_controller.js');
const { default: ComparisonSheetController } = await import('../assets/controllers/comparison_sheet_controller.js');

const { Modal, Dropdown, Collapse, Tab, Toast } = bootstrap;
const application = Application.start(document.documentElement);
application.register('dynamic-modal', DynamicModalController);
application.register('toast', ToastController);
application.register('datepicker', DatepickerController);
application.register('gallery', GalleryController);
application.register('comparison-sheet', ComparisonSheetController);

// The timers of the release, run when the scenario says so (the 600 ms wait is what keeps Turbo's copy for Back whole)
let timers = [];
const setTimer = (callback, ms) => timers.push({ callback, ms });
const runTimers = () => {
    const due = timers;
    timers = [];
    due.forEach(({ callback }) => callback());
};
installLeftPageRelease(document, [Modal, Dropdown, Collapse, Tab, Toast], setTimer);

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
// Waits until `done()` holds - up to a cap (a busy CI machine loads flatpickr and lightGallery slowly); the scenario then
// reports what it sees, so a leak still fails the test
const until = async (done, cap = 5000) => {
    const start = Date.now();
    while (!done() && Date.now() - start < cap) {
        await settle(10);
    }
};

// Turbo's own event: whoever wants to act when the page is replaced wraps `render`. A visit that only corrects the
// address (after a redirect) fires it too and never calls it
const beforeRender = (render, renderMethod = 'replace') => {
    const detail = { render, renderMethod };
    document.dispatchEvent(new CustomEvent('turbo:before-render', { detail }));

    return detail.render;
};

// A Turbo visit as the document sees it: before-render, the new <body> in place, render, load
async function visit(html, controllers = '') {
    const body = document.createElement('body');
    if (controllers) {
        body.setAttribute('data-controller', controllers);
    }
    body.innerHTML = html;
    beforeRender((current, next) => current.replaceWith(next))(document.body, body);
    document.dispatchEvent(new Event('turbo:render'));
    await settle(0);
    document.dispatchEvent(new Event('turbo:load'));
    await settle();

    return body;
}

const DYNAMIC_MODAL = `<div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal">
    <div class="modal-dialog"><div class="modal-content">
        <div data-dynamic-modal-target="loading" hidden></div>
        <div data-dynamic-modal-target="error" hidden></div>
        <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame>
    </div></div>
</div>`;
const DROPDOWN = '<div class="dropdown"><button id="toggle" class="dropdown-toggle" data-bs-toggle="dropdown">Menu</button><ul class="dropdown-menu"><li>One</li></ul></div>';
const PICTURES = `<img id="plain" src="/a.webp" alt="">
<img id="responsive" src="/b.webp" srcset="/b.webp 1x, /b2.webp 2x" sizes="(min-width: 992px) 340px, 112px" alt="">
<picture><source id="source" media="(min-width: 768px)" srcset="/c-wide.webp"><img id="inPicture" src="/c.webp" alt=""></picture>`;

const scenarios = {
    // The dynamic modal on every page (base.html.twig): its instance and its window `resize` handler went with the page
    async dynamicModalDisposed() {
        const first = await visit(DYNAMIC_MODAL);
        const element = first.querySelector('#dynamic-modal-container');
        const before = { instance: Modal.getInstance(element) !== null, resize: count(window, 'resize') };
        await visit(DYNAMIC_MODAL);
        await visit(DYNAMIC_MODAL);
        await visit(DYNAMIC_MODAL);

        return { before, oldInstance: Modal.getInstance(element) !== null, resizeAfterThreeVisits: count(window, 'resize'), current: Modal.getInstance(document.querySelector('#dynamic-modal-container')) !== null };
    },

    // The real Turbo follows a link to a page that redirects ("my profile"): it draws the page, then corrects the address with
    // a second visit that leaves the page as it is. A link of that page still opens its window
    async windowAfterARedirect() {
        for (const key of Object.getOwnPropertyNames(window)) {
            if (!(key in globalThis)) {
                globalThis[key] = window[key];
            }
        }
        for (const key of ['EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal']) {
            globalThis[key] = window[key];
        }
        for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent']) {
            globalThis[key] = window[key].bind(window);
        }
        window.scrollTo = globalThis.scrollTo = () => {};
        globalThis.CSS = window.CSS = { supports: () => false, escape: (value) => value };
        globalThis.IntersectionObserver = window.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };

        const page = (title) => `<!DOCTYPE html><html lang="en"><head><title>${title}</title></head><body><h1>${title}</h1>
            <a id="mine" href="/en/my-profile">My profile</a><a id="feedback" href="/en/feedback" data-turbo-frame="modal-frame">Send feedback</a>${DYNAMIC_MODAL}</body></html>`;
        globalThis.fetch = window.fetch = async (request) => {
            const { pathname } = new URL(String(request.url ?? request), 'https://example.test');
            const html = pathname === '/en/feedback'
                ? '<html><body><turbo-frame id="modal-frame"><div data-modal-size=""><h2 class="modal-title">Send feedback</h2></div></turbo-frame></body></html>'
                : page('Profile');
            const response = new Response(html, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            if (pathname === '/en/my-profile') {
                Object.defineProperties(response, { redirected: { value: true }, url: { value: 'https://example.test/en/player-profile/1' } });
            }

            return response;
        };
        document.body.innerHTML = page('FAQ').replace(/^.*<body>|<\/body>.*$/gs, '');
        await settle();
        const errors = [];
        application.handleError = (error) => errors.push(error.message);
        window.addEventListener('error', (event) => { errors.push(event.message); event.preventDefault(); });
        process.on('unhandledRejection', (error) => errors.push(String(error?.message ?? error)));

        const Turbo = await import(turboUrl);
        Turbo.start();
        const renders = [];
        document.addEventListener('turbo:render', () => renders.push(document.querySelector('h1').textContent));

        const shown = () => document.querySelector('#dynamic-modal-container.show .modal-title')?.textContent ?? null;
        const left = document.querySelector('#dynamic-modal-container');
        const before = { instance: Modal.getInstance(left) !== null, resize: count(window, 'resize') };
        document.querySelector('#mine').click();
        await until(() => renders.length === 2);
        await settle();
        const at = window.location.pathname;
        const instance = Modal.getInstance(document.querySelector('#dynamic-modal-container')) !== null;
        document.querySelector('#feedback').click();
        await until(() => shown() !== null || errors.length > 0, 2000);

        return { before, renders, at, instance, leftIsHeld: Modal.getInstance(left) !== null, resize: count(window, 'resize'), window: shown(), errors };
    },

    // Whatever else disposed the instance of the live page: asked for again when the window opens
    async windowWithADisposedInstance() {
        const body = await visit(DYNAMIC_MODAL);
        const element = body.querySelector('#dynamic-modal-container');
        Modal.getInstance(element).dispose();
        const frame = body.querySelector('#modal-frame');
        frame.innerHTML = '<div data-modal-size=""><h2 class="modal-title">Send feedback</h2></div>';
        application.getControllerForElementAndIdentifier(element, 'dynamic-modal').open();
        await until(() => element.classList.contains('show'), 2000);

        return { open: element.classList.contains('show') };
    },

    // An instance Bootstrap's data API made (a dropdown opened by a tap): gone once the page went and the wait passed,
    // kept while the page is the one shown (a morph)
    async bootstrapSweep() {
        const first = await visit(DROPDOWN);
        const toggle = first.querySelector('#toggle');
        Dropdown.getOrCreateInstance(toggle);
        // A morph: the same <body> stays - nothing is released
        beforeRender(() => {}, 'morph')(document.body, document.body);
        document.dispatchEvent(new Event('turbo:render'));
        runTimers();
        const keptOnMorph = Dropdown.getInstance(toggle) !== null;

        await visit('<main>Next</main>');
        const beforeWait = Dropdown.getInstance(toggle) !== null;
        runTimers();

        return { keptOnMorph, beforeWait, afterWait: Dropdown.getInstance(toggle) !== null };
    },

    // A window closed by the answer to its form, and the page under it refreshed at once ("Your copy" saved): the grey behind
    // the window still fades, and Bootstrap's last callback must find a whole instance
    async modalOpeningWhenThePageGoes() {
        const errors = [];
        const onError = (event) => { errors.push(event.message); event.preventDefault(); };
        window.addEventListener('error', onError);
        const first = await visit(`<style>.fade { transition-duration: 5s; }</style>
            <div class="modal fade" id="window"><div class="modal-dialog"><div class="modal-content"></div></div></div>`);
        const element = first.querySelector('#window');
        const modal = new Modal(element, { focus: false });
        modal.show();
        const grey = document.querySelector('.modal-backdrop');
        const notShownYet = grey !== null && !element.classList.contains('show');

        await visit('<main>Another page</main>');
        grey.dispatchEvent(new Event('transitionend', { bubbles: true }));
        await settle();
        const onTheNextPage = document.body.querySelector('.modal') !== null;
        runTimers();
        window.removeEventListener('error', onError);

        return { notShownYet, onTheNextPage, afterWait: Modal.getInstance(element) !== null, errors };
    },
    async modalClosingWhenThePageGoes() {
        const errors = [];
        const onError = (event) => { errors.push(event.message); event.preventDefault(); };
        window.addEventListener('error', onError);
        const first = await visit(`<style>.fade { transition-duration: 5s; }</style>
            <div class="modal fade" id="window"><div class="modal-dialog"><div class="modal-content"></div></div></div>`);
        const element = first.querySelector('#window');
        const faded = (target) => target.dispatchEvent(new Event('transitionend', { bubbles: true }));
        const modal = new Modal(element, { focus: false });
        modal.show();
        faded(document.querySelector('.modal-backdrop'));
        faded(element.querySelector('.modal-dialog'));
        modal.hide();
        faded(element);
        const grey = document.querySelector('.modal-backdrop');
        const greyFading = grey !== null && element.style.display === 'none';

        await visit('<main>The same page, new</main>');
        const beforeWait = Modal.getInstance(element) !== null;
        faded(grey);
        runTimers();
        window.removeEventListener('error', onError);

        return { greyFading, beforeWait, afterWait: Modal.getInstance(element) !== null, errors };
    },

    // The comparison's two sheets, one of them open: the release takes their windows before the controllers go
    async comparisonSheetsLetGo() {
        const errors = [];
        const handleError = application.handleError;
        application.handleError = (error, message) => errors.push(`${message}: ${error.message}`);
        const sheet = (id, open) => `<div id="${id}" class="modal" data-controller="comparison-sheet" data-comparison-sheet-open-value="${open}"><div class="modal-dialog"></div></div>`;
        const first = await visit(sheet('add', false) + sheet('swap', true));
        const held = () => ['#add', '#swap'].filter((id) => Modal.getInstance(first.querySelector(id)) !== null).length;
        const before = held();
        await visit('<main>Next</main>');
        runTimers();
        application.handleError = handleError;

        return { before, after: held(), errors };
    },

    // Chromium's hold on viewport-dependent pictures is on copies never shown (Turbo's Back copies): a page that went is
    // left whole (taking srcset off would fetch the 1x file); releaseResponsivePictures() on a copy takes srcset / sizes
    // / media off and points src at an empty picture - without src Chromium keeps the picture, with the plain src it
    // fetches it (both measured in real Chromium)
    async picturesReleased() {
        const first = await visit(PICTURES);
        await visit(PICTURES);
        runTimers();
        const old = (id) => first.querySelector('#' + id);
        const leftWhole = old('responsive').hasAttribute('srcset') && old('source').hasAttribute('media');
        const copy = document.body.cloneNode(true);
        const changed = releaseResponsivePictures(copy);
        const inCopy = (id) => copy.querySelector('#' + id);
        const now = (id) => document.querySelector('#' + id);

        return {
            leftWhole,
            changed,
            responsive: ['srcset', 'sizes'].filter((name) => inCopy('responsive').hasAttribute(name)),
            source: ['srcset', 'media'].filter((name) => inCopy('source').hasAttribute(name)),
            plainSrc: inCopy('plain').getAttribute('src'),
            responsiveSrc: inCopy('responsive').getAttribute('src') === EMPTY_PICTURE,
            inPictureSrc: inCopy('inPicture').getAttribute('src') === EMPTY_PICTURE,
            shownPage: now('responsive').getAttribute('src') === '/b.webp' && now('responsive').hasAttribute('srcset') && now('source').hasAttribute('media'),
            changedWhenNothing: releaseResponsivePictures(document.createElement('div')),
        };
    },

    // Modal.dispose() takes every Modal resize handler off window: a modal of the page that went (opened through the data
    // API) is disposed before the next page's modal exists, so the live one keeps its handler
    async liveModalKeepsItsResize() {
        const first = await visit('<div id="plain-modal" class="modal fade" tabindex="-1"><div class="modal-dialog"></div></div>');
        const before = count(window, 'resize');
        Modal.getOrCreateInstance(first.querySelector('#plain-modal'));
        const withOld = count(window, 'resize') - before;
        await visit(DYNAMIC_MODAL);
        runTimers();
        await settle();

        return {
            withOld,
            oldInstance: Modal.getInstance(first.querySelector('#plain-modal')) !== null,
            live: Modal.getInstance(document.querySelector('#dynamic-modal-container')) !== null,
            resize: count(window, 'resize') - before,
        };
    },

    // The toast container on <body>: one listener on the document at a time, and a toast shows once
    async toastListener() {
        document.elementsFromPoint = () => [];
        const markup = '<div id="toast-container" data-toast-target="container"></div><template id="floating-message-template"><div class="floating-message" data-kind="done" data-toast-target="message"><p data-floating-message-text></p></div></template>';
        await visit(markup, 'toast');
        await visit(markup, 'toast');
        await visit(markup, 'toast');
        const listeners = count(document, 'toast:show');
        document.dispatchEvent(new CustomEvent('toast:show', { detail: { message: 'Saved' } }));
        await settle();

        return { listeners, shownOnPage: document.querySelectorAll('#toast-container .floating-message').length };
    },

    // flatpickr's window and document listeners go with the page of its field; a modal's own datepicker controller
    // going leaves the page's picker working
    async datepickerDestroyed() {
        const before = { resize: count(window, 'resize'), focus: count(document, 'focus'), touchstart: count(document, 'touchstart') };
        const first = await visit('<input id="day" class="date-picker" type="text">', 'datepicker');
        await until(() => first.querySelector('#day')._flatpickr !== undefined);
        const built = first.querySelector('#day')._flatpickr !== undefined;
        const whileShown = { resize: count(window, 'resize') - before.resize, focus: count(document, 'focus') - before.focus };

        // A modal with a datepicker controller and a field of its own opens and closes on the page
        const modal = document.createElement('div');
        modal.innerHTML = '<div data-controller="datepicker"><input id="modal-day" class="date-picker" type="text"></div>';
        const pagePicker = document.querySelector('#day')._flatpickr;
        document.body.append(modal);
        await until(() => modal.querySelector('#modal-day')._flatpickr !== undefined);
        modal.remove();
        await settle(50);
        const pageFieldAfterModal = document.querySelector('#day')._flatpickr === pagePicker
            && document.querySelector('.flatpickr-calendar') !== null;

        await visit('<main>Next</main>', 'datepicker');
        await until(() => count(window, 'resize') === before.resize, 1000);

        return {
            built,
            whileShown,
            pageFieldAfterModal,
            afterLeaving: { resize: count(window, 'resize') - before.resize, focus: count(document, 'focus') - before.focus, touchstart: count(document, 'touchstart') - before.touchstart },
        };
    },

    // lightGallery's fullscreen plugin left its document listeners (and blank "event names") after every destroy()
    async galleryListeners() {
        const markup = '<main><div class="gallery"><a class="gallery-item" href="/p/1.jpg"><img src="/p/1-thumb.jpg" alt=""></a></div></main>';
        const before = total(document);
        const builtIn = () => document.body.querySelector('.lg-container') !== null;
        await visit(markup, 'gallery');
        await until(builtIn);
        const built = document.querySelector('.gallery').getAttribute('lg-uid') !== null || document.querySelectorAll('.lg-container').length > 0;
        const whileShown = total(document) - before;
        const shown = total(document);
        for (let i = 0; i < 3; i++) {
            await visit(markup, 'gallery');
            await until(builtIn);
        }
        await visit('<main>Next</main>', 'gallery');
        const fullscreenCount = () => ['fullscreenchange', 'webkitfullscreenchange', 'mozfullscreenchange', 'MSFullscreenChange']
            .reduce((sum, type) => sum + count(document, type), 0);
        const blankCount = () => [...live.get(document).entries()].filter(([type]) => type.trim() === '').reduce((sum, [, list]) => sum + list.length, 0);
        // lightGallery finishes its destroy() after the viewer's closing time; the leftovers go 50 ms later
        await until(() => fullscreenCount() === 0 && blankCount() === 0 && total(document) <= shown, 3000);
        const fullscreen = fullscreenCount();
        const blank = blankCount();

        return { built, whileShown, fullscreen, blank, growth: total(document) - shown, left: [...live.get(document).entries()].filter(([, list]) => list.length).map(([type, list]) => `${type}:${list.length}`) };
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
