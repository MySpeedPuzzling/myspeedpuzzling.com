// The apps' Back closes what lies open over the page before it leaves it: native_leave_guard_controller.js (the arrow in the
// bar and the iPhone's swipe) and open_overlays.js in jsdom with the real Stimulus and Bootstrap, the bridge library stood in
// for, for tests/NativeBackScriptTest.php. Prints {scenario: "ok" | error}.
//
// By hand: node tests/native-back-harness.mjs

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bridge = `data:text/javascript,${encodeURIComponent(`
    import { Controller } from '${stimulusUrl}';
    export class BridgeComponent extends Controller {
        send(event, data = {}, reply) { globalThis.shell.hear(event, data, reply, this.constructor.component); }
    }
`)}`;

// Node finds no names in Bootstrap's file for browsers
const bootstrap = 'data:text/javascript,export const { Modal, Dropdown, Offcanvas } = globalThis.bootstrapItself;';
const BOOTSTRAP_FILE = require.resolve('bootstrap');
const STAND_INS = { '@hotwired/hotwire-native-bridge': bridge, bootstrap };

registerHooks({
    resolve: (specifier, context, next) => (specifier in STAND_INS ? { url: STAND_INS[specifier], format: 'module', shortCircuit: true } : next(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/', pretendToBeVisual: true });

for (const name of ['document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'DOMParser', 'getComputedStyle', 'MutationObserver', 'ShadowRoot', 'SVGElement']) {
    globalThis[name] = window[name];
}

globalThis.window = window;
window.HTMLElement.prototype.getClientRects = () => [{}];

const { Modal, Dropdown } = globalThis.bootstrapItself = require(BOOTSTRAP_FILE);
const { Application } = await import(stimulusUrl);
const { default: Guard } = await import('../assets/controllers/native_leave_guard_controller.js');
const { default: Overlay } = await import('../assets/controllers/native_overlay_controller.js');

// What LeaveGuardComponent does on both phones: one `held` per screen, Back answers the last `change`, and a page that does
// not say `asked` is left
class Shell {
    held = false;
    left = 0;

    hear(event, data, reply, component) {
        if (component === 'overlay') {
            // Android's system Back and first the arrow too (OverlayComponent.closesOver)
            this.overlay = reply;
        } else if (event === 'change') {
            this.held = data.held;
            this.covered = data.covered;
            this.reply = reply;
        } else if (event === 'asked') {
            this.waiting = false;
        } else if (event === 'leave') {
            this.left += 1;
        }
    }

    back() {
        if (!this.held) {
            this.left += 1;

            return;
        }

        this.waiting = true;
        this.reply();
        assert.equal(this.waiting, false, 'Back is dead: the page did not answer');
    }
}

const application = Application.start(window.document.documentElement);
application.register('native-leave-guard', Guard);
application.register('native-overlay', Overlay);

const { LeaveGuard } = await import('../assets/organizer_leave_guard.js');
const { document } = window;
const $ = (selector) => document.querySelector(selector);
const settle = (ms = 0) => new Promise((resolve) => { setTimeout(resolve, ms); });
const changed = () => document.dispatchEvent(new CustomEvent('msp:overlay-changed'));
const WINDOWS = '<div data-controller="native-leave-guard" data-native-leave-guard-windows-value="true"></div>';
// An organiser's page: its forms ask through the element of the windows (organizer_leave_guard.js)
const ORGANISER = '<form id="a"><input name="a"></form><form id="b"><input name="b"></form>';
const FORM = '<div id="form" data-controller="native-leave-guard"></div>';
const MODAL = '<div class="modal" id="window" tabindex="-1"><div class="modal-dialog"><div class="modal-content"></div></div></div>';

async function page(html) {
    const body = document.createElement('body');
    body.innerHTML = html;
    globalThis.shell = new Shell();
    document.body.replaceWith(body);
    await settle();

    return globalThis.shell;
}

// A window without its fade
async function open(selector = '#window') {
    Modal.getOrCreateInstance($(selector)).show();
    await settle(20);
}

// What Turbo says before a link or a script leads to another page, and when the app lets the visit begin - that comes at once,
// the answer of the server later. A link that opens elsewhere never begins one
const says = (type, detail) => document.documentElement.dispatchEvent(new CustomEvent(type, { bubbles: true, cancelable: true, detail }));
const HERE = window.location.href;
const NEXT = 'https://msp.test/next';
const visit = () => says('turbo:before-visit', { url: NEXT });
const begins = (url = NEXT) => says('turbo:visit', { url });
const touch = (type = 'touchend') => document.body.dispatchEvent(new Event(type, { bubbles: true }));

// Its forms, each unsaved once something is typed; every question it asks, and the answer it gets
let organisers = [];

async function organiser(html, answer = true) {
    organisers.forEach((guard) => guard.stop());
    const shell = await page(html + ORGANISER);
    const asked = [];
    const box = { asked, answer };
    window.confirm = (question) => {
        asked.push(question);

        return box.answer;
    };
    organisers = ['a', 'b'].map((id) => new LeaveGuard($(`#${id}`), () => $(`#${id} input`)?.value !== '', `leave ${id}?`, window));
    await settle();

    return { shell, box };
}

async function type(id) {
    $(`#${id} input`).value = 'typed';
    $(`#${id} input`).dispatchEvent(new Event('input', { bubbles: true }));
    await settle();
}

const card = () => {
    const layer = document.createElement('div');
    layer.className = 'players-card-layer';
    layer.innerHTML = '<button data-players-card-close></button>';
    layer.firstChild.addEventListener('click', () => { layer.hidden = true; changed(); });
    document.body.append(layer);
    changed();

    return layer;
};

const scenarios = {
    async 'nothing open: Back is the app\'s own'() {
        const shell = await page(WINDOWS + MODAL);
        assert.equal(shell.held, false);
        shell.back();
        assert.equal(shell.left, 1);
    },
    async 'an open window closes first, the next Back leaves'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        assert.equal(shell.held, true);
        shell.back();
        await settle(20);
        assert.deepEqual([$('#window').classList.contains('show'), shell.held, shell.left], [false, false, 0]);
        shell.back();
        assert.equal(shell.left, 1);
    },
    async 'a window over a card: one Back each, the upper one first'() {
        const shell = await page(WINDOWS + MODAL);
        const layer = card();
        await open();
        shell.back();
        await settle(20);
        assert.deepEqual([$('#window').classList.contains('show'), layer.hidden, shell.held], [false, false, true]);
        shell.back();
        assert.deepEqual([layer.hidden, shell.held, shell.left], [true, false, 0]);
    },
    async 'a list behind ⋯, a question, the organisers\' menu'() {
        const shell = await page(`${WINDOWS}<div class="dropdown"><button id="dots" data-bs-toggle="dropdown">…</button><ul class="dropdown-menu"><li><a class="dropdown-item" href="#a">A</a></li></ul></div>`);
        Dropdown.getOrCreateInstance($('#dots')).show();
        assert.equal(shell.held, true, 'list');
        shell.back();
        assert.deepEqual([$('.dropdown-menu').classList.contains('show'), shell.held], [false, false]);

        const dialog = document.createElement('dialog');
        dialog.setAttribute('open', '');
        dialog.close = () => { dialog.removeAttribute('open'); dialog.dispatchEvent(new Event('close')); };
        document.body.append(dialog);
        dialog.dispatchEvent(new Event('toggle'));
        assert.equal(shell.held, true, 'question');
        shell.back();
        assert.deepEqual([dialog.hasAttribute('open'), shell.held], [false, false]);

        const menu = document.createElement('div');
        menu.className = 'ev-menu-layer';
        menu.innerHTML = '<div data-ev-menu-close></div>';
        menu.firstChild.addEventListener('click', () => { menu.hidden = true; changed(); });
        document.body.append(menu);
        changed();
        assert.equal(shell.held, true, 'menu');
        shell.back();
        assert.deepEqual([menu.hidden, shell.held, shell.left], [true, false, 0]);
    },
    async 'a sheet of the scan tray: the server closes it, a second Back does not open it again'() {
        const shell = await page(WINDOWS);
        let taps = 0;
        const dim = document.createElement('div');
        dim.className = 'multiscan-sheet-backdrop';
        dim.addEventListener('click', () => { taps += 1; });
        document.body.append(dim);
        changed();
        shell.back();
        shell.back();
        assert.deepEqual([taps, shell.held, shell.left], [1, true, 0]);
        dim.classList.add('d-none');
        changed();
        assert.equal(shell.held, false);
    },
    async 'typed text under a window: the window closes first, then the page asks'() {
        const shell = await page(FORM + WINDOWS + MODAL);
        const questions = [];
        $('#form').addEventListener('native-leave-guard:back', ({ detail }) => questions.push(detail));
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        await open();
        shell.back();
        await settle(20);
        assert.deepEqual([questions.length, shell.held, shell.left], [0, true, 0], 'closed, and still held for the text');
        shell.back();
        assert.deepEqual([questions.length, shell.left], [1, 0]);
        questions[0].leave();
        assert.equal(shell.left, 1);
    },
    async 'typed inside the open window: Back still belongs to the window'() {
        const shell = await page(WINDOWS + MODAL + FORM);
        const questions = [];
        $('#form').addEventListener('native-leave-guard:back', ({ detail }) => questions.push(detail));
        await open();
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        shell.back();
        await settle(20);
        assert.deepEqual([$('#window').classList.contains('show'), questions.length, shell.held], [false, 0, true]);
        $('#form').setAttribute('data-native-leave-guard-held-value', 'false');
        await settle();
        assert.equal(shell.held, false);
    },
    async 'a guard that goes takes only its own hold with it'() {
        const shell = await page(FORM + WINDOWS);
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        const panel = document.createElement('div');
        panel.setAttribute('data-controller', 'native-leave-guard');
        document.body.append(panel);
        await settle();
        assert.equal(shell.held, true, 'one that comes with nothing to hold');
        $('#form').remove();
        await settle();
        assert.equal(shell.held, false);
    },
    async 'nothing it could close: Back leaves'() {
        const shell = await page(WINDOWS);
        document.documentElement.classList.add('lg-on');
        const viewer = document.createElement('div');
        viewer.className = 'lg-container lg-show lg-show-in';
        document.body.append(viewer);
        document.documentElement.classList.add('walk');
        await settle();
        assert.equal(shell.held, true);
        shell.back();
        document.documentElement.className = '';
        assert.equal(shell.left, 1);
    },
    async 'an error while it closes: Back leaves'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        const modal = Modal.getInstance($('#window'));
        const errors = [];
        window.reportError = (error) => errors.push(error.message);
        modal.hide = () => { throw new Error('no'); };
        shell.back();
        delete modal.hide;
        assert.deepEqual([shell.left, errors], [1, ['no']]);
        modal.hide();
        await settle(20);
    },
    async 'a page of an online event: its own panel\'s guard alone'() {
        const shell = await page(FORM + MODAL);
        await open();
        assert.equal(shell.held, false);
        Modal.getInstance($('#window')).hide();
        await settle(20);
    },
    async 'two panels of an online event: each speaks for itself, as before'() {
        const shell = await page(`${FORM}<div id="other" data-controller="native-leave-guard"></div>`);
        const asked = [];
        for (const id of ['form', 'other']) {
            $(`#${id}`).addEventListener('native-leave-guard:back', () => asked.push(id));
        }
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        shell.back();
        assert.deepEqual(asked, ['form']);
        $('#other').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        shell.back();
        assert.deepEqual(asked, ['form', 'other']);
        $('#other').setAttribute('data-native-leave-guard-held-value', 'false');
        await settle();
        assert.equal(shell.held, false);
    },
    async 'a name tapped in an open window, a slow answer: nothing holds Back on the screen that is coming'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        assert.equal(shell.held, true);
        visit();
        assert.equal(shell.held, false, 'free before the next screen comes');
        // Tapped twice: the second tap reaches the old page, before the visit begins and after
        touch();
        begins();
        touch();
        touch('click');
        document.body.dispatchEvent(new Event('focusin', { bubbles: true }));
        document.dispatchEvent(new Event('visibilitychange'));
        card();
        await settle(1700);
        assert.equal(shell.held, false, 'the answer takes longer than a second');
        shell.back();
        assert.equal(shell.left, 1);
    },
    async 'back before the next page came: held as soon as somebody touches the page'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        visit();
        begins();
        await settle(20);
        begins(HERE);
        touch('touchcancel');
        await settle(600);
        assert.equal(shell.held, false, 'nobody touched it: the swipe that came back is no touch');
        touch();
        await settle(600);
        assert.equal(shell.held, true);
        shell.back();
        await settle(20);
        assert.deepEqual([$('#window').classList.contains('show'), shell.held, shell.left], [false, false, 0]);
        shell.back();
        assert.equal(shell.left, 1);
    },
    async 'a link that opens elsewhere: held again when the app comes back, or by a click or a moved focus'() {
        for (const sign of [() => document.dispatchEvent(new Event('visibilitychange')), () => touch('click'), () => touch('focusin')]) {
            const shell = await page(WINDOWS + MODAL);
            await open();
            visit();
            await settle(600);
            assert.equal(shell.held, false, 'no clock');
            sign();
            await settle(600);
            assert.equal(shell.held, true, String(sign));
            shell.back();
            await settle(20);
            assert.deepEqual([$('#window').classList.contains('show'), shell.held, shell.left], [false, false, 0]);
        }
    },
    async 'not while the app is in the background'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        visit();
        Object.defineProperty(document, 'visibilityState', { configurable: true, value: 'hidden' });
        touch();
        await settle(600);
        delete document.visibilityState;
        assert.equal(shell.held, false);
    },
    async 'typed words and a link that opens elsewhere: held again without a touch, the first Back asks'() {
        const shell = await page(FORM + WINDOWS);
        const questions = [];
        $('#form').addEventListener('native-leave-guard:back', ({ detail }) => questions.push(detail));
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        visit();
        await settle(600);
        shell.back();
        assert.deepEqual([questions.length, shell.left], [1, 0]);
        visit();
        begins();
        await settle(600);
        assert.equal(shell.held, false, 'the next page is coming');
    },
    async 'a visit the app begins itself (the bell): nothing holds Back on its screen'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        begins();
        assert.equal(shell.held, false);
        touch();
        await settle(600);
        assert.equal(shell.held, false);
    },
    async 'the same page drawn anew in its place: held as before'() {
        const shell = await page(WINDOWS + MODAL);
        await open();
        visit();
        begins(HERE);
        says('turbo:load', { url: HERE });
        assert.equal(shell.held, true);
    },
    async 'Android asks twice for one Back when the page was busy: one step, the page stays'() {
        const both = '<div data-controller="native-overlay"></div>';
        // The app gave up on `overlay` after 400 ms and asked the guard: both arrive when the page is free again
        const askTwice = ({ overlay, reply }) => { overlay(); reply(); };
        const shell = await page(WINDOWS + both + MODAL);
        await open();
        askTwice(shell);
        await settle(20);
        assert.deepEqual([$('.modal.show'), shell.held, shell.left], [null, false, 0]);

        const typed = await page(FORM + WINDOWS + both + MODAL.replace('window', 'below') + MODAL);
        const questions = [];
        $('#form').addEventListener('native-leave-guard:back', () => questions.push('asked'));
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await open('#below');
        await open();
        await settle(300);
        askTwice(typed);
        await settle(300);
        assert.equal($('.modal.show').id, 'below', 'only the upper one');
        askTwice(typed);
        await settle(300);
        assert.deepEqual([$('.modal.show'), questions, typed.left], [null, [], 0]);
        typed.back();
        assert.deepEqual([questions, typed.left], [['asked'], 0], 'the next Back is heard');
    },
    async 'after a redirect only the address is corrected, the page stays: a window opened there is held'() {
        const shell = await page(WINDOWS + MODAL);
        begins();
        says('turbo:load', { url: NEXT });
        await open();
        assert.equal(shell.held, true);
        shell.back();
        await settle(20);
        assert.deepEqual([$('.modal.show'), shell.held, shell.left], [null, false, 0]);
    },
    async 'the iPhone does not answer: the visit still goes, and nothing holds Back while it waits'() {
        const shell = await page(WINDOWS + MODAL);
        const visits = [];
        const adapter = Object.create({ visitProposedToLocation: (...visit) => visits.push(visit) });
        window.Turbo = { session: { adapter } };
        window.nativePlatform = 'ios';

        try {
            await open();
            visit();
            adapter.visitProposedToLocation(NEXT, { action: 'replace' });
            touch();
            await settle(800);
            assert.deepEqual([visits.length, shell.held], [0, false], 'waits');
            await settle(300);
            assert.deepEqual(visits, [[NEXT, { action: 'replace' }]]);
            begins();
            await settle(600);
            assert.equal(shell.held, false);
        } finally {
            delete window.Turbo;
            delete window.nativePlatform;
        }
    },
    async 'the page went: nothing of it holds Back on the next one, that one holds its own'() {
        const before = await page(WINDOWS + MODAL);
        await open();
        visit();
        begins();
        touch();
        const shell = await page(WINDOWS + MODAL);
        await settle(600);
        assert.deepEqual([before.held, shell.held], [false, false]);
        await open();
        assert.equal(shell.held, true);
    },
    async 'a visit somebody stops to ask first: Back stays held'() {
        const shell = await page(FORM + WINDOWS);
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        const stop = (event) => event.preventDefault();
        document.addEventListener('turbo:before-visit', stop);
        visit();
        document.removeEventListener('turbo:before-visit', stop);
        assert.equal(shell.held, true, 'stopped');
        visit();
        assert.equal(shell.held, false, 'the player chose to leave');
    },
    async 'the iPhone hears what lies over the page, not of typed words; Android hears nothing new'() {
        window.nativePlatform = 'ios';
        const shell = await page(FORM + WINDOWS + MODAL);
        assert.equal(shell.covered, false);
        $('#form').setAttribute('data-native-leave-guard-held-value', 'true');
        await settle();
        assert.deepEqual([shell.held, shell.covered], [true, false], 'typed words');
        await open();
        assert.deepEqual([shell.held, shell.covered], [true, true], 'a window over them');
        shell.back();
        await settle(20);
        assert.deepEqual([shell.held, shell.covered], [true, false], 'closed');
        window.nativePlatform = 'android';
        await open();
        assert.deepEqual([shell.held, shell.covered], [true, undefined]);
        delete window.nativePlatform;
    },
    async 'a question already open when the page connects, taken out as it closes'() {
        const shell = await page(`<dialog open></dialog>${WINDOWS}`);
        assert.equal(shell.held, true);
        const dialog = $('dialog');
        dialog.removeAttribute('open');
        dialog.remove();
        dialog.dispatchEvent(new Event('close'));
        assert.equal(shell.held, false);
    },
    async 'an organiser\'s form, nothing typed: Back is the app\'s own'() {
        const { shell, box } = await organiser(WINDOWS);
        assert.equal(shell.held, false);
        shell.back();
        assert.deepEqual([shell.left, box.asked], [1, []]);
    },
    async 'an organiser\'s form with something typed: "no" stays and is asked again, after "yes" nothing is asked any more'() {
        const { shell, box } = await organiser(WINDOWS, false);
        await type('a');
        assert.equal(shell.held, true);
        shell.back();
        await settle();
        assert.deepEqual([shell.left, shell.held, $('#a input').value], [0, true, 'typed']);
        box.answer = true;
        shell.back();
        await settle();
        assert.deepEqual([shell.left, shell.held, box.asked], [1, false, ['leave a?', 'leave a?']]);
        shell.back();
        assert.deepEqual([shell.left, box.asked.length], [2, 2]);
    },
    async 'two organiser\'s forms with something typed: one question; one of them put back leaves the other\'s hold'() {
        const { shell, box } = await organiser(WINDOWS);
        await type('a');
        await type('b');
        $('#a input').value = '';
        $('#a input').dispatchEvent(new Event('change', { bubbles: true }));
        await settle();
        assert.equal(shell.held, true);
        await type('a');
        shell.back();
        await settle();
        assert.deepEqual([shell.left, shell.held, box.asked], [1, false, ['leave a?']]);
    },
    async 'a window over an organiser\'s typed form: it closes without a question, the next Back asks'() {
        const { shell, box } = await organiser(WINDOWS + MODAL, false);
        await type('a');
        await open();
        shell.back();
        await settle(20);
        assert.deepEqual([$('#window').classList.contains('show'), shell.held, shell.left, box.asked], [false, true, 0, []]);
        shell.back();
        assert.deepEqual([shell.left, box.asked], [0, ['leave a?']]);
    },
    async 'Android, an organiser\'s typed form: `overlay` with nothing to close is no step of its own, one question'() {
        const { shell, box } = await organiser(`${WINDOWS}<div data-controller="native-overlay"></div>`);
        await type('a');
        shell.overlay();
        assert.deepEqual([shell.left, box.asked], [0, []]);
        shell.back();
        assert.deepEqual([shell.left, box.asked], [1, ['leave a?']]);
    },
    async 'Android, a view in the place of a sheet\'s list: Back presses its "Back", the next one is the app\'s own'() {
        const shell = await page('<div data-controller="native-overlay"></div><a href="#list" data-sheet-step-back>Back</a>');
        const pressed = [];
        $('a').addEventListener('click', (event) => { event.preventDefault(); pressed.push('back'); });
        const said = [];
        const hear = shell.hear.bind(shell);
        shell.hear = (event, data, reply, component) => { said.push(data.open); hear(event, data, reply, component); };
        shell.overlay();
        shell.overlay();
        assert.deepEqual([pressed, said], [['back'], [false, false]]);
        $('a').setAttribute('data-sheet-step-back', '');
        changed();
        assert.equal(said.at(-1), true, 'the next such view holds Back again');
    },
    async 'an organiser\'s form on a page of an online event: Back is the app\'s own, as before'() {
        const { shell, box } = await organiser(FORM);
        await type('a');
        assert.deepEqual([shell.held, $('#form').hasAttribute('data-native-leave-guard-held-value')], [false, false]);
        shell.back();
        assert.deepEqual([shell.left, box.asked], [1, []]);
        organisers.forEach((guard) => guard.stop());
        organisers = [];
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
