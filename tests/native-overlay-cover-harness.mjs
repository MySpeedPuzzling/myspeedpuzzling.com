// What the page tells the apps about an open window (assets/controllers/native_overlay_controller.js, native_cover.js) in jsdom
// with the real Stimulus, Bootstrap and list behind ⋯, for tests/NativeOverlayCoverTest.php. Only the bridge is a stub that writes
// down every message, in one log with Bootstrap's own events: so it shows which came first. Scenario names on stdin as JSON, one
// fact object each on stdout.
//
// By hand: echo '["window","nextPage"]' | node tests/native-overlay-cover-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const modules = {
    '@hotwired/stimulus': stimulus,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
    '@hotwired/hotwire-native-bridge': 'data:text/javascript,' + encodeURIComponent(`
        import { Controller } from ${JSON.stringify(stimulus)};
        export class BridgeComponent extends Controller {
            connect() {}
            disconnect() {}
            send(event, data, reply) { globalThis.log.push(data); globalThis.reply = reply; }
        }`),
};

registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en', pretendToBeVisual: true });
for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'AbortController', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}

let width = 390;
window.matchMedia = (media) => ({ media, matches: width <= Number(/max-width: ([\d.]+)px/.exec(media)?.[1] ?? 0), addEventListener() {} });
globalThis.matchMedia = window.matchMedia;
// jsdom knows no popover: a browser writes the property into the attribute
Object.defineProperty(window.HTMLElement.prototype, 'popover', { get() { return this.getAttribute('popover'); }, set(value) { this.setAttribute('popover', value); } });
window.HTMLElement.prototype.showPopover = function () {};

const { Application } = await import(stimulus);
const { Dropdown, Modal, Offcanvas } = await import('bootstrap');
const { installActionLists } = await import('../assets/action_list.js');
const { installNativeSheets } = await import('../assets/native_sheets.js');
const { default: Overlay } = await import('../assets/controllers/native_overlay_controller.js');
const { COVER_CHANGED } = await import('../assets/native_cover.js');
const { prepareSnapshot, FETCHED_AT } = await import('../assets/native_page_cache.js');
globalThis.log = [];
installActionLists(Dropdown);
installNativeSheets(Modal);
const application = new Application(document.documentElement);
await application.start();
application.register('native-overlay', Overlay);

const EVENTS = ['show', 'shown', 'hide', 'hidden'].flatMap((name) => [`${name}.bs.modal`, `${name}.bs.offcanvas`]);
EVENTS.forEach((name) => window.addEventListener(name, () => log.push(name.split('.')[0])));

const until = async (done, cap = 5000) => {
    const start = Date.now();
    while (!done() && Date.now() - start < cap) {
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
    if (!done()) {
        throw new Error('The scenario did not get where it should');
    }
};
// What must not happen gets a moment to happen
const calm = () => new Promise((resolve) => setTimeout(resolve, 40));
const APP = '<div hidden data-controller="native-overlay" data-native-overlay-cover-value="true"></div>';
const INSTALLED = '<div hidden data-controller="native-overlay"></div>';
const modal = (id = 'window', dialog = '') => `<div class="modal fade" id="${id}" tabindex="-1"><div class="modal-dialog ${dialog}"><div class="modal-content"><button type="button">x</button></div></div></div>`;
const $ = (selector) => document.querySelector(selector);
const heard = (name) => log.includes(name);
const messages = () => log.filter((entry) => typeof entry === 'object');
const covers = () => messages().map(({ cover }) => cover);
const page = async (html, { app = APP, classes = '', wide = 390 } = {}) => {
    width = wide;
    document.documentElement.className = classes;
    document.body.className = '';
    document.body.innerHTML = html + app;
    await calm();
    const first = messages();
    log.length = 0;

    return first;
};
const show = async (id = 'window') => {
    Modal.getOrCreateInstance(document.getElementById(id)).show();
    await until(() => heard('shown'));
};
const hide = async (id = 'window') => {
    Modal.getInstance(document.getElementById(id)).hide();
    await until(() => heard('hidden'));
};
const said = () => { const now = [...log]; log.length = 0; return now; };

const scenarios = {
    async window() {
        const first = await page(modal());
        await show();
        const opening = said();
        await hide();
        await calm();

        return { first, opening, closing: said() };
    },
    // The sheet's own script touches <body> before Bootstrap does, and the observer of <body> is the first to speak
    async sheet() {
        await page(modal().replace('<div class="modal fade"', '<div class="modal fade" data-sheet="look"'));
        await show();
        const opening = covers();
        log.length = 0;
        await hide();
        await calm();

        return { opening, closing: covers() };
    },
    // Signed in or the switch turned in a page of the same document: <html> follows, before the page is painted
    async switched() {
        const has = () => document.documentElement.classList.contains('native-cover');
        const result = {};
        for (const [name, app] of [['on', APP], ['off', INSTALLED], ['onAgain', APP]]) {
            document.body.replaceWith(Object.assign(document.createElement('body'), { innerHTML: app }));
            await calm();
            result[name] = has();
        }

        return result;
    },
    async installed() {
        const first = await page(modal(), { app: INSTALLED });
        await show();
        const opening = said();
        await hide();
        await calm();

        return { first, opening, closing: said() };
    },
    async kinds() {
        const result = {};
        for (const [name, dialog, wide] of [['window', '', 390], ['fullScreen', 'modal-fullscreen', 390], ['question', 'modal-question', 390], ['tablet', '', 800]]) {
            await page(modal('window', dialog), { wide });
            await show();
            result[name] = covers();
            await hide();
            log.length = 0;
        }

        return result;
    },
    async questionOverCard() {
        await page(modal() + modal('question', 'modal-question'));
        await show();
        log.length = 0;
        await show('question');
        await hide('question');
        await calm();
        const over = covers();
        log.length = 0;
        await hide();
        await calm();

        return { over, after: covers() };
    },
    async refused() {
        await page(modal());
        const no = (event) => event.preventDefault();
        $('#window').addEventListener('show.bs.modal', no);
        Modal.getOrCreateInstance($('#window')).show();
        await calm();
        const opening = covers();
        $('#window').removeEventListener('show.bs.modal', no);
        await show();
        log.length = 0;
        $('#window').addEventListener('hide.bs.modal', no);
        Modal.getInstance($('#window')).hide();
        await calm();

        return { opening, closing: covers() };
    },
    async filters() {
        await page('<div class="offcanvas offcanvas-bottom filter-sheet" id="filters" tabindex="-1"></div>');
        const sheet = Offcanvas.getOrCreateInstance($('#filters'));
        sheet.show();
        await until(() => heard('shown'));
        const opening = said();
        sheet.hide();
        await until(() => heard('hidden'));
        await calm();

        return { opening, closing: said() };
    },
    async list() {
        const html = '<div class="dropdown"><button type="button" id="dots" data-bs-toggle="dropdown">⋯</button><ul class="dropdown-menu action-list" data-list-title="A puzzle" data-list-close="Close"><li><a class="dropdown-item" href="#">Edit</a></li></ul></div>';
        await page(html);
        const list = Dropdown.getOrCreateInstance($('#dots'));
        list.show();
        await calm();
        const opened = messages();
        log.length = 0;
        list.hide();
        const leaving = messages();
        // The list goes down for 200 ms, then its place in the page is tidied up
        await until(() => !$('.action-list').hasAttribute('popover'));

        return { opened, leaving };
    },
    async playerCard() {
        await page('<div class="players-card-layer is-sheet" hidden></div>');
        const layer = $('.players-card-layer');
        const change = (does) => { does(); document.dispatchEvent(new CustomEvent('msp:overlay-changed')); };
        change(() => { layer.hidden = false; });
        change(() => layer.classList.add('is-leaving'));
        change(() => { layer.hidden = true; layer.classList.remove('is-leaving'); });

        return { messages: messages() };
    },
    // The scanner's sheets and the organisers' ⋯ tell nobody but such an app; Back and a tap on the app's bar close them
    async ownWindows() {
        const result = {};
        for (const [name, app] of [['app', APP], ['installed', INSTALLED]]) {
            await page('<div class="multiscan-sheet-backdrop d-none"></div><div class="multiscan-sheet d-none"></div>', { app });
            const both = [...document.querySelectorAll('[class^="multiscan-"]')];
            const turn = (away) => { both.forEach((part) => part.classList.toggle('d-none', away)); document.dispatchEvent(new CustomEvent(COVER_CHANGED)); };
            both[0].addEventListener('click', () => turn(true));
            turn(false);
            const opened = messages();
            if (name === 'app') {
                reply();
            }
            result[name] = { opened, open: !both[1].classList.contains('d-none'), last: messages().slice(-1)[0] ?? null };
        }

        return result;
    },
    async dialog() {
        const result = {};
        for (const [name, html] of [['card', '<dialog class="modal"><div class="modal-dialog"></div></dialog>'], ['question', '<dialog class="question"></dialog>'], ['photo', '<dialog class="copy-photos-lightbox"></dialog>']]) {
            await page(html);
            // jsdom has no showModal(), and an older WebView no `toggle`: only the attribute tells
            $('dialog').setAttribute('open', '');
            await calm();
            $('dialog').removeAttribute('open');
            await calm();
            result[name] = covers();
        }

        return result;
    },
    async onlineEvent() {
        await page(modal(), { classes: 'native-cover dim-as-before' });
        await show();
        await hide();

        return { covers: [...new Set(covers())] };
    },
    async turned() {
        await page(modal());
        await show();
        log.length = 0;
        width = 844;
        window.dispatchEvent(new window.Event('resize'));
        const onItsSide = covers();
        window.dispatchEvent(new window.Event('resize'));

        return { onItsSide, again: covers().length };
    },
    // A link in the window: another page takes the place of this one while it is open
    async nextPage() {
        await page(modal());
        await show();
        log.length = 0;
        document.body.replaceWith(Object.assign(document.createElement('body'), { innerHTML: APP }));
        await calm();
        const next = messages();
        log.length = 0;
        // Nobody of the page before speaks any more
        document.dispatchEvent(new CustomEvent(COVER_CHANGED));
        window.dispatchEvent(new window.Event('resize'));
        await calm();

        return { next, later: messages() };
    },
    // The page is refreshed in place and the window is gone with it, without a word from Bootstrap
    async refreshed() {
        await page(modal());
        await show();
        log.length = 0;
        $('#window').remove();
        document.body.classList.remove('modal-open');
        document.dispatchEvent(new CustomEvent('turbo:render'));
        await calm();

        return { covers: covers() };
    },
    async broughtBack() {
        await page('');
        window.dispatchEvent(Object.assign(new window.Event('pageshow'), { persisted: true }));

        return { messages: messages() };
    },
    // Never kept for Back with one of them open: Back would bring a window without its script
    async copies() {
        const kept = (html) => {
            const body = document.createElement('body');
            body.setAttribute(FETCHED_AT, '1');
            body.innerHTML = html;

            return prepareSnapshot(body);
        };

        return {
            plain: kept('<div class="multiscan-sheet d-none"></div><div class="ev-menu-layer" hidden></div>'),
            scanner: kept('<div class="multiscan-sheet"></div>'),
            organisers: kept('<div class="ev-menu-layer is-sheet"></div>'),
        };
    },
};

const facts = [];
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    log.length = 0;
    facts.push(await scenarios[name]());
}
process.stdout.write(JSON.stringify(facts));
process.exit(0);
