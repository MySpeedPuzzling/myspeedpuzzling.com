// The app's bars that go with a result (assets/native_bars.js) in jsdom with the real Stimulus, Bootstrap, page's window
// (dynamic_modal_controller.js), sheet and pull (native_sheets.js, sheet_pull.js), for tests/NativeBarsTest.php. The app is a stub at
// the bridge library: it writes every message down and answers when the scenario says so. Time is the harness's own. Scenario names
// on stdin as JSON, one fact object each on stdout.
//
// By hand: echo '["opens","tooLate"]' | node tests/native-bars-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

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
            send(event, data) { globalThis.log.push('cover ' + data.cover); }
        }`),
};
registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const RESULT = 'https://example.test/en/result/0193';
const PAGE = `
    <header id="bar" style="position: fixed; top: 0px"></header>
    <div id="days" style="position: sticky; top: 40px"></div>
    <div style="overflow-y: auto"><div id="inside" style="position: sticky; top: 0px"></div></div>
    <div id="foot" style="position: fixed; bottom: 0px"></div>
    <a id="link" href="/en/result/0193">1:02:03</a>
    <div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal"><div class="modal-dialog modal-dialog-scrollable"><div class="modal-content">
        <div data-dynamic-modal-target="loading" hidden></div>
        <div data-dynamic-modal-target="error" hidden></div>
        <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame>
    </div></div></div>
    <div id="question" class="modal fade" tabindex="-1"><div class="modal-dialog modal-question"><div class="modal-content"></div></div></div>
    <template id="sheet-handle" data-result="/en/result/0000"><button type="button" class="sheet-handle" aria-label="Close"></button></template>
    <div hidden data-controller="native-keyboard-fields" data-native-keyboard-fields-keep-value="true"></div>
    <div hidden data-controller="native-overlay" data-native-overlay-cover-value="true"></div>`;
const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/players', pretendToBeVisual: true });
// jsdom has no transitions. Bootstrap waits for these before it says `shown` and `hidden` (_sheet.scss)
const { getComputedStyle } = window;
window.getComputedStyle = (element, pseudo) => {
    const style = getComputedStyle(element, pseudo);
    const seconds = calm ? '0s' : (element.matches('.modal') && '.18s') || (element.matches('.modal-dialog') && '.22s') || '0s';
    Object.defineProperties(style, { transitionDuration: { value: seconds, configurable: true }, transitionDelay: { value: '0s', configurable: true } });

    return style;
};
let calm = false;
const clock = createVirtualClock();
installVirtualClock(clock, [window]);
for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'AbortController', 'getComputedStyle', 'history']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}
let height = 600;
window.matchMedia = (media) => ({ media, matches: media.includes('reduced-motion') ? calm : true, addEventListener() {} });
globalThis.matchMedia = window.matchMedia;
Object.defineProperty(document.documentElement, 'clientHeight', { get: () => height });
Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { get: () => 400 });
window.HTMLElement.prototype.getBoundingClientRect = function () {
    const top = this.id === 'foot' ? height - 50 : 0;

    return { top, height: 50, bottom: top + 50, left: 0, right: 390, width: 390 };
};
window.HTMLElement.prototype.checkVisibility = () => true;

// The keyboard lies over the page and makes only this one lower
let keyboard = 0;
window.visualViewport = Object.assign(new window.EventTarget(), { scale: 1, offsetTop: 0, pageTop: 0 });
Object.defineProperty(window.visualViewport, 'height', { get: () => height - keyboard });
Object.defineProperty(window, 'innerHeight', { get: () => height });
const resized = () => { window.dispatchEvent(new window.Event('resize')); window.visualViewport.dispatchEvent(new window.Event('resize')); };

globalThis.log = [];
const said = () => log.splice(0);
let answers = [];
window.isNativeApp = true;
document.documentElement.dataset.bridgeComponents = 'overlay bars';
window.HotwireNative = { web: { send: ({ event, data: { metadata, ...data }, callback }) => {
    log.push([event, ...Object.values(data)].join(' '));
    if (callback) answers.push((room) => callback({ data: room }));
} } };

const { Application } = await import(stimulus);
const { Modal } = await import('bootstrap');
const { installNativeSheets } = await import('../assets/native_sheets.js');
const { default: DynamicModal } = await import('../assets/controllers/dynamic_modal_controller.js');
const { default: KeyboardFields } = await import('../assets/controllers/native_keyboard_fields_controller.js');
const { default: Overlay } = await import('../assets/controllers/native_overlay_controller.js');
installNativeSheets(Modal);
const root = document.documentElement;
const application = new Application(root);
application.register('dynamic-modal', DynamicModal);
application.register('native-overlay', Overlay);
application.register('native-keyboard-fields', KeyboardFields);
await clock.runUntil(application.start());

const $ = (id) => document.getElementById(id);
const wait = (ms) => clock.advance(ms);
const fire = (target, type, detail = {}) => target.dispatchEvent(new CustomEvent(type, { bubbles: true, cancelable: true, detail }));
const page = async () => {
    calm = false;
    height = 600;
    root.className = '';
    document.body.replaceWith(Object.assign(document.createElement('body'), { innerHTML: PAGE }));
    await wait(500);
    said();
    answers = [];
};
const isOpen = () => $('dynamic-modal-container').classList.contains('show');
const tap = async (url = RESULT) => {
    $('link').addEventListener('click', (event) => event.preventDefault(), { once: true });
    $('link').dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    fire($('modal-frame'), 'turbo:before-fetch-request', { url: new URL(url) });
    await wait(0);
};
const content = async (html = '<div data-modal-size="modal-lg" data-modal-scrollable data-sheet="look"><div class="modal-body">A puzzle</div></div>') => {
    $('modal-frame').innerHTML = html;
    fire($('modal-frame'), 'turbo:frame-load');
    await wait(0);
};
// The app has made room: the page is higher, then it hears how much of it is where
const answer = async (room = { top: 100, bottom: 80 }) => {
    height = 600 + room.top + room.bottom;
    resized();
    answers.pop()(room);
    await wait(0);
};
const open = async () => {
    await tap();
    await answer();
    await content();
    await wait(400);
};
const close = () => Modal.getInstance($('dynamic-modal-container')).hide();
const finger = (type, y, at) => {
    const event = new window.Event(type, { bubbles: true, cancelable: true });
    Object.defineProperties(event, { touches: { value: type === 'touchend' ? [] : [{ clientX: 100, clientY: y }] }, timeStamp: { value: at } });
    document.querySelector('.sheet-handle').dispatchEvent(event);
};
const dim = () => document.querySelector('body > .modal-backdrop')?.style.opacity ?? null;
const marks = () => ['bars-away', 'bars-stay'].filter((name) => root.classList.contains(name));
const held = () => [$('bar').style.translate ?? '', $('days').style.top, $('inside').style.top, $('foot').style.translate ?? ''];

const scenarios = {
    async opens() {
        await page();
        await tap();
        const tapped = said();
        await answer();
        const answered = { said: said(), marks: marks(), top: root.style.getPropertyValue('--bars-top'), open: isOpen() };
        await content();
        await wait(400);
        const opened = said();
        close();
        await wait(0);
        const leaving = { marks: marks() };
        await wait(400);

        return { tapped, answered, opened, leaving, closed: said(), marks: marks(), top: root.style.getPropertyValue('--bars-top') };
    },
    // The content is there before the app has answered
    async quickContent() {
        await page();
        await tap();
        await content();
        await wait(50);
        const waits = !isOpen();
        await answer();
        await wait(50);

        return { waits, open: isOpen() };
    },
    // The page is longer from the tap until the app has its room back, with an answer in time and with a late one
    async longerPage() {
        const longer = () => root.style.paddingBottom;
        const walk = async (inTime) => {
            await page();
            const steps = [longer()];
            await tap();
            steps.push(longer());

            if (inTime) await answer();
            await content();
            await wait(400);
            if (!inTime) await answer();
            steps.push(longer());
            close();
            await wait(250);
            steps.push(said().includes('done'), longer());
            await wait(400);

            return [...steps, longer()];
        };

        return { inTime: await walk(true), late: await walk(false).then((steps) => steps.filter((step) => typeof step === 'string')) };
    },
    async tooLate() {
        await page();
        await tap();
        await content();
        await wait(99);
        const waits = !isOpen();
        await wait(30);
        const open = isOpen();
        const opened = { said: said(), marks: marks() };
        await answer();
        await wait(400);
        const lateAnswer = { said: said(), marks: marks() };
        close();
        await wait(400);

        return { waits, open, opened, lateAnswer, closed: { said: said(), marks: marks() } };
    },
    async pulledAndLetGo() {
        await page();
        await open();
        said();
        finger('touchstart', 10, 0);
        finger('touchmove', 20, 100);
        finger('touchmove', 60, 1100);
        finger('touchmove', 70, 2100);
        await wait(16);
        const pulled = { said: said(), dim: dim() };
        finger('touchend', 70, 3100);
        await wait(300);
        const back = { said: said(), dim: dim(), open: isOpen() };
        finger('touchstart', 10, 5000);
        finger('touchmove', 20, 5100);
        finger('touchmove', 220, 6100);
        await wait(16);
        const far = said();
        finger('touchend', 220, 7100);
        await wait(0);
        const dimOnItsWay = dim();
        await wait(400);

        return { pulled, back, far, dimOnItsWay, closed: said(), marks: marks() };
    },
    async lessMotion() {
        await page();
        calm = true;
        await open();
        close();
        await wait(400);

        return { said: said().filter((line) => !line.startsWith('cover')) };
    },
    async questionOverIt() {
        await page();
        await open();
        said();
        const question = Modal.getOrCreateInstance($('question'));
        question.show();
        await wait(400);
        question.hide();
        await wait(400);
        const over = { said: said().filter((line) => !line.startsWith('cover card')), marks: marks() };
        close();
        await wait(400);

        return { over, closed: said() };
    },
    // Tapped, and nothing comes: another place, an error, a second thought
    async nothingComes() {
        const result = {};
        for (const [name, ends] of Object.entries({
            stream: () => fire($('modal-frame'), 'turbo:before-fetch-response', { fetchResponse: { contentType: 'text/vnd.turbo-stream.html' } }),
            otherWindow: () => tap('https://example.test/en/feedback'),
            otherPage: () => document.body.replaceWith(Object.assign(document.createElement('body'), { innerHTML: PAGE })),
        })) {
            await page();
            await tap();
            await answer();
            said();
            await ends();
            await wait(20);
            result[name] = { done: said().filter((line) => line === 'done').length, marks: marks() };
        }

        return result;
    },
    async nextPageWhileOpen() {
        await page();
        await open();
        said();
        document.body.replaceWith(Object.assign(document.createElement('body'), { innerHTML: PAGE }));
        await wait(400);

        return { said: said(), marks: marks() };
    },
    // Another result while the first one still goes down: the bars stay away
    async anotherWhileItLeaves() {
        await page();
        await open();
        said();
        close();
        await tap('https://example.test/en/result/0194');
        await wait(20);
        const between = said();
        await content();
        await wait(400);
        const second = { said: said(), open: isOpen(), marks: marks() };
        close();
        await wait(400);

        return { between, second, closed: said() };
    },
    async held() {
        await page();
        const before = held();
        await tap();
        await answer();
        const withRoom = held();
        await content();
        await wait(400);
        close();
        await wait(300);
        const untilTheRoomGoes = held();
        height = 600;
        resized();
        const after = held();
        // The app never took the room back
        await open();
        close();
        await wait(700);

        return { before, withRoom, untilTheRoomGoes, after, inTheEnd: held() };
    },
    // The page gets lower when the room goes: that is no keyboard. One in the card still is
    async keyboard() {
        await page();
        const isUp = () => root.classList.contains('native-keyboard-up');
        const types = (px) => { keyboard = px; resized(); return isUp(); };
        await open();
        const inTheCard = [types(300), types(0)];
        close();
        await wait(250);
        height = 600;
        resized();
        const roomGone = isUp();
        await wait(400);

        return { inTheCard, roomGone, onThePage: [types(300), types(0)] };
    },
    async neverAsked() {
        const result = {};
        for (const [name, prepare] of Object.entries({
            otherWindow: () => tap('https://example.test/en/feedback'),
            onlineEvent: () => { root.classList.add('dim-as-before'); return tap(); },
            switchOff: () => { root.classList.remove('native-cover'); return tap(); },
        })) {
            await page();
            await prepare();
            await content();
            await wait(400);
            result[name] = { asked: said().includes('prepare card'), open: isOpen() };
            close();
            await wait(400);
        }

        return result;
    },
};

const facts = [];
for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    facts.push(await scenarios[name]());
    if (clock.errors.length > 0) throw clock.errors[0];
}
process.stdout.write(JSON.stringify(facts));
process.exit(0);
