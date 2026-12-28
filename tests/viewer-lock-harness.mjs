// Runs the page galleries' Stimulus controller (assets/controllers/gallery_controller.js, real @hotwired/stimulus) and
// the stale-lock release (assets/viewer_lock.js) in jsdom for tests/ViewerLockScriptTest.php: a picture viewer still
// open when its page goes never leaves `lg-on` (overflow: hidden) on <html> for the next page - the Android tester
// reports "I can't scroll up or down, the buttons work" (docs/features/mobile-apps/crash-reporting.md "Page does not
// scroll"). lightGallery is stubbed with its own lock behaviour (lightgallery.es5.js 2.7.2): open puts `lg-show` on its
// container and `lg-on` on <html>; closeGallery() takes `lg-on` off at once and `lg-show` after the fade; destroy()
// closes first. Scenario names on stdin as JSON, one fact object per scenario on stdout.
//
// By hand: echo '["pageLeftWithViewerOpen","staleLockSwept"]' | node tests/viewer-lock-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const lightGalleryStub = 'data:text/javascript,' + encodeURIComponent(`
let next = 1;
export default function lightGallery(element, options) {
    const id = next++;
    const container = document.createElement('div');
    container.id = 'lg-container-' + id;
    container.className = 'lg-container';
    document.body.append(container);
    const html = document.documentElement;
    const gallery = {
        lgId: id,
        lgOpened: false,
        openGallery() {
            if (this.lgOpened) return;
            this.lgOpened = true;
            container.classList.add('lg-show', 'lg-show-in');
            html.classList.add('lg-on');
        },
        closeGallery() {
            if (!this.lgOpened) return;
            html.classList.remove('lg-on');
            container.classList.remove('lg-show-in');
            setTimeout(() => { container.classList.remove('lg-show'); this.lgOpened = false; }, 5);
        },
        destroy() {
            this.closeGallery(true);
            setTimeout(() => container.remove(), 10);
        },
    };
    element.addEventListener('click', (event) => {
        if (event.target.closest(options.selector)) { event.preventDefault(); gallery.openGallery(); }
    });
    globalThis.built = (globalThis.built ?? 0) + 1;
    return gallery;
}`);
const emptyStub = 'data:text/javascript,export default {}';
// The bridge library as far as the overlay component uses it: every send() recorded, its reply callback kept (the shell
// replies on system Back)
const bridgeStub = 'data:text/javascript,' + encodeURIComponent(`
import { Controller } from ${JSON.stringify(stimulusUrl)};
export class BridgeComponent extends Controller {
    send(event, data, reply) { globalThis.sent.push({ event, data }); globalThis.reply = reply; }
}`);
// Bootstrap's hide() as the overlay component calls it: the modal is no longer shown
const bootstrapStub = 'data:text/javascript,' + encodeURIComponent(`
const instance = (element) => ({ hide() { element.classList.remove('show'); } });
export const Modal = { getOrCreateInstance: instance };
export const Offcanvas = { getOrCreateInstance: instance };
export const Dropdown = { getOrCreateInstance: instance };`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'lightgallery') {
            return { url: lightGalleryStub, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: bridgeStub, format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: bootstrapStub, format: 'module', shortCircuit: true };
        }

        if (specifier.startsWith('lightgallery/plugins/') || specifier.endsWith('.css')) {
            return { url: emptyStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: GalleryController } = await import('../assets/controllers/gallery_controller.js');
const { installViewerLockRelease, releaseStaleViewerLock } = await import('../assets/viewer_lock.js');
const { default: OverlayController } = await import('../assets/controllers/native_overlay_controller.js');

const application = Application.start(document.documentElement);
application.register('gallery', GalleryController);
application.register('overlay', OverlayController);
globalThis.sent = [];
installViewerLockRelease(document);

const settle = (ms = 40) => new Promise((resolve) => setTimeout(resolve, ms));
const locked = () => document.documentElement.classList.contains('lg-on');
const PUZZLE_PAGE = '<main><div class="gallery"><a id="picture" class="gallery-item" href="/p/1.jpg">picture</a></div></main>';

// A fresh document per scenario: the puzzle page with its picture, the gallery controller on <body> (base.html.twig),
// the Android `overlay` bridge element when asked
async function puzzlePage(extra = '') {
    document.documentElement.className = '';
    globalThis.sent = [];
    globalThis.reply = null;
    const body = document.createElement('body');
    body.setAttribute('data-controller', 'gallery');
    body.innerHTML = PUZZLE_PAGE + extra;
    document.body.replaceWith(body);
    await settle();
}

async function openViewer() {
    document.getElementById('picture').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle(1);
}

// Turbo's visit: a new <body> in place, <html> and its classes stay
async function visit(html = '<main><p>Puzzles</p></main>') {
    const body = document.createElement('body');
    body.setAttribute('data-controller', 'gallery');
    body.innerHTML = html;
    document.body.replaceWith(body);
    document.dispatchEvent(new Event('turbo:render'));
    await settle(0);
    document.dispatchEvent(new Event('turbo:load'));
    await settle();
}

const OVERLAY = '<div data-controller="overlay"></div>';
const lastOpen = () => {
    const changes = globalThis.sent.filter((message) => message.event === 'change');

    return changes.length ? changes[changes.length - 1].data.open : null;
};

const scenarios = {
    // The tester's path: the picture open, the page left (top bar ←, a tapped push, the tab starting over)
    async pageLeftWithViewerOpen() {
        await puzzlePage();
        await openViewer();
        const openBefore = locked();
        await visit();

        return { openBefore, lockedAfter: locked() };
    },

    // The controller alone closes its viewer when its page goes - before Turbo's render events
    async disconnectClosesViewer() {
        await puzzlePage();
        await openViewer();
        const openBefore = locked();
        const body = document.createElement('body');
        document.body.replaceWith(body);
        await settle(0);

        return { openBefore, lockedAfter: locked() };
    },

    // Turbo keeps a copy of the page (the apps' Back): the viewer is closed first, not frozen open in the copy
    async beforeCacheClosesViewer() {
        await puzzlePage();
        await openViewer();
        document.dispatchEvent(new Event('turbo:before-cache'));

        return { lockedAfter: locked(), shown: document.querySelectorAll('.lg-container.lg-show-in').length };
    },

    // Android's system Back (overlay bridge component) asks the open viewer to close
    async closeRequestClosesViewer() {
        await puzzlePage();
        await openViewer();
        document.querySelector('.lg-container.lg-show-in').dispatchEvent(new CustomEvent('msp:close-viewer'));

        return { lockedAfter: locked() };
    },

    // Whatever left it: a lock with no shown viewer goes when the next page is put in place; an open viewer keeps it
    async staleLockSwept() {
        await puzzlePage();
        document.documentElement.classList.add('lg-on');
        const releasedAlone = releaseStaleViewerLock(document);
        const lockedAfterRelease = locked();

        await openViewer();
        const releasedWhileOpen = releaseStaleViewerLock(document);
        const lockedWhileOpen = locked();

        document.querySelector('.lg-container').classList.remove('lg-show', 'lg-show-in');
        document.documentElement.classList.add('lg-on');
        document.dispatchEvent(new Event('turbo:render'));

        return { releasedAlone, lockedAfterRelease, releasedWhileOpen, lockedWhileOpen, lockedAfterRender: locked() };
    },

    // Android Back (overlay bridge component): a lock left with no shown viewer is no open overlay - Back is not held
    async overlayStaleLock() {
        document.documentElement.classList.add('lg-on');
        await puzzlePage(OVERLAY);
        document.documentElement.classList.add('lg-on');
        await settle();

        return { lastOpen: lastOpen(), locked: locked() };
    },

    // The puzzle's picture open: Back is held, closes it and is released
    async overlayAnsweredViewer() {
        await puzzlePage(OVERLAY);
        await openViewer();
        await settle(0);
        const openBefore = lastOpen();
        globalThis.reply();
        await settle();

        return { openBefore, lockedAfter: locked(), lastOpen: lastOpen() };
    },

    // A viewer nobody answers for (no controller listening): Back is passed on, never dead
    async overlayUnansweredViewer() {
        await puzzlePage(OVERLAY + '<div class="lg-container lg-show lg-show-in"></div>');
        document.documentElement.classList.add('lg-on');
        await settle(0);
        const openBefore = lastOpen();
        globalThis.reply();

        return { openBefore, lastOpen: lastOpen() };
    },

    // The viewer over the result detail's modal: the first Back closes the viewer only, the next one the modal
    async overlayViewerOverModal() {
        await puzzlePage(OVERLAY + '<div id="detail" class="modal show"></div>');
        await openViewer();
        await settle(0);
        globalThis.reply();
        const afterFirst = { locked: locked(), modal: document.getElementById('detail').classList.contains('show'), open: lastOpen() };
        globalThis.reply();
        const afterSecond = { modal: document.getElementById('detail').classList.contains('show'), open: lastOpen() };

        return { afterFirst, afterSecond };
    },

    // A modal says `window` the moment it starts to open (Bootstrap marks <body> before the fade), Back is held once it is
    // there, and `window` ends with the last of it; a dropdown is no window (rc-fixes.md "A window inside a sheet")
    async overlayWindow() {
        await puzzlePage('<div class="modal" id="modal"></div><button id="toggle"></button>' + OVERLAY);
        const modal = document.getElementById('modal');
        const toggle = document.getElementById('toggle');
        document.body.classList.add('modal-open');
        await settle(1);
        modal.classList.add('show');
        modal.dispatchEvent(new CustomEvent('shown.bs.modal', { bubbles: true }));
        await settle(1);
        globalThis.reply();
        document.body.classList.remove('modal-open');
        modal.dispatchEvent(new CustomEvent('hidden.bs.modal', { bubbles: true }));
        await settle(1);
        toggle.dispatchEvent(new CustomEvent('shown.bs.dropdown', { bubbles: true }));
        toggle.dispatchEvent(new CustomEvent('hidden.bs.dropdown', { bubbles: true }));

        return { said: globalThis.sent.map(({ data }) => [data.open, data.window]) };
    },

    // A <dialog> closes and a script takes it out of the page in the same moment, or leaves it there: Back is released
    // either way, said once each time (jsdom has no modal dialogs: opened and closed as a browser does it, `toggle` and
    // `close` fired at the dialog afterwards)
    async overlayDialogClosed({ removed }) {
        await puzzlePage(OVERLAY);
        globalThis.sent = [];
        const dialog = document.createElement('dialog');

        for (const time of [1, 2]) {
            document.body.append(dialog);
            dialog.setAttribute('open', '');
            await settle(0);
            dialog.dispatchEvent(new Event('toggle'));
            dialog.removeAttribute('open');

            if (removed) {
                dialog.remove();
            }

            await settle(0);
            dialog.dispatchEvent(new Event('close'));
        }

        return { changes: globalThis.sent.map((message) => message.data.open) };
    },

    // The page goes while the viewer's code still loads: nothing is built for the gone page
    async leftWhileLoading() {
        document.documentElement.className = '';
        globalThis.built = 0;
        const body = document.createElement('body');
        body.setAttribute('data-controller', 'gallery');
        body.innerHTML = PUZZLE_PAGE;
        document.body.replaceWith(body);
        await Promise.resolve();
        document.body.replaceWith(document.createElement('body'));
        await settle();

        return { built: globalThis.built, locked: locked() };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = [];

for (const name of names) {
    try {
        const [scenario, option] = name.split(':');
        answers.push(await scenarios[scenario]({ removed: option === 'removed' }));
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
