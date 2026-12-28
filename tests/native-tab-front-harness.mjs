// The Android app keeps one WebView per tab, every one `visible` to its page: a scanner left open in a tab the player
// switched away from kept the camera running. Runs assets/native_tab_front.js in three jsdom documents (= three tabs)
// joined by a BroadcastChannel stand-in, and the barcode scanner controller's tab decisions (the real methods, camera
// start and stop recorded instead of run), for tests/NativeTabFrontScriptTest.php. Prints what happened as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// One bus for the whole "app": a message reaches every other channel of the name, never the sender, later (as the real one)
const channels = new Set();
class FakeChannel {
    constructor(name) {
        this.name = name;
        this.onmessage = null;
        channels.add(this);
    }

    postMessage(data) {
        for (const other of channels) {
            if (other !== this && other.name === this.name) {
                queueMicrotask(() => other.onmessage?.({ data }));
            }
        }
    }
}
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

const tab = (name) => new JSDOM(`<!doctype html><html><body data-tab="${name}"></body></html>`, { url: `https://msp.test/en/${name}`, pretendToBeVisual: true }).window;
const home = tab('home');
const add = tab('add');
const me = tab('me');

// The controller module reads `window` / `document` globals at call time: the Add tab's
for (const name of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MutationObserver']) {
    globalThis[name] = name === 'window' ? add : add[name];
}

const { installNativeTabFront, SHOWN_AGAIN_EVENT, TAB_LEFT_EVENT } = await import('../assets/native_tab_front.js');
const { default: BarcodeScanner } = await import('../assets/controllers/barcode_scanner_controller.js');

const fronts = {
    home: installNativeTabFront(home.document, FakeChannel),
    add: installNativeTabFront(add.document, FakeChannel),
    me: installNativeTabFront(me.document, FakeChannel),
};
const result = {};
result.installedOnce = installNativeTabFront(add.document, FakeChannel) === fronts.add;

const left = { home: 0, add: 0, me: 0 };
for (const [name, win] of [['home', home], ['add', add], ['me', me]]) {
    win.document.addEventListener(TAB_LEFT_EVENT, () => left[name]++);
}
const behind = () => Object.fromEntries(Object.entries(fronts).map(([name, front]) => [name, front.behind()]));
const show = async (win) => {
    win.document.dispatchEvent(new win.Event(SHOWN_AGAIN_EVENT));
    await settle();
};

// The Add tab's scanner - the real methods, the camera recorded
const camera = [];
const scanner = Object.create(BarcodeScanner.prototype);
scanner.wrapperTarget = add.document.createElement('div');
scanner.wrapperTarget.className = 'd-none';
scanner.toggleButtonTarget = add.document.createElement('button');
scanner.tabFront = fronts.add;
scanner.scanning = false;
scanner.resumeWhenVisible = false;
scanner.retryWhenVisible = false;
scanner.initCamera = () => {
    camera.push('start');
    scanner.resumeWhenVisible = false;
    scanner.toggleButtonTarget.classList.add('active');
    scanner.scanning = true;
    scanner.wrapperTarget.classList.remove('d-none');
};
scanner.stopScanning = () => {
    camera.push('stop');
    scanner.toggleButtonTarget.classList.remove('active');
    scanner.scanning = false;
    scanner.wrapperTarget.classList.add('d-none');
};
add.document.addEventListener(TAB_LEFT_EVENT, () => scanner._tabLeft());
add.document.addEventListener(SHOWN_AGAIN_EVENT, () => scanner._tabShown());
let hidden = false;
Object.defineProperty(add.document, 'hidden', { get: () => hidden });
const visibility = (isHidden) => {
    hidden = isHidden;
    scanner._visibilityChanged();
};

// 1. The player is on Add and scans; nothing else happened yet: nobody is behind
await show(add);
result.atStart = behind();
scanner.initCamera();

// 2. The player taps Home: Home's page is told, Add and Me hear they are behind, the scanner gives the camera back
await show(home);
result.homeShown = { behind: behind(), left: { ...left }, camera: [...camera] };

// 3. The app goes to the background and comes back with Home in front: every tab turns visible together, the shell
// tells only Home - Add's scanner stays off
visibility(true);
visibility(false);
await show(home);
result.appBackOnHome = { camera: [...camera], left: { ...left } };

// 4. The player taps Add again: the scanner takes the camera again
await show(add);
result.addShownAgain = { behind: behind(), camera: [...camera] };

// 5. A camera still opening when the tab is left is closed too (Scan tapped, not scanning yet)
scanner.stopScanning();
camera.length = 0;
scanner.toggleButtonTarget.classList.add('active');
await show(me);
result.openingLeft = { camera: [...camera], resumes: scanner.resumeWhenVisible };

// 6. Shown again while the app is still coming to the front (WebView not visible yet): the camera waits for visible
hidden = true;
await show(add);
const whileHidden = [...camera];
visibility(false);
result.shownWhileHidden = { whileHidden, afterVisible: [...camera] };

// 7. A "shown again" the shell could not deliver: the player's tap on the page clears "behind"
await show(home);
const before = fronts.add.behind();
add.document.body.dispatchEvent(new add.Event('pointerdown', { bubbles: true }));
result.tapClears = { before, after: fronts.add.behind() };

// 8. A scanner not scanning ignores the tab left; the web (no shell word) never marks a page behind
scanner.stopScanning();
camera.length = 0;
scanner.resumeWhenVisible = false;
await show(me);
result.idleLeft = { camera: [...camera], resumes: scanner.resumeWhenVisible };
// 9. The add form shows the wrapper before the scanner was ever opened: a tab round trip must not start a camera
scanner.wrapperTarget.classList.remove('d-none');
await show(add);
await show(home);
await show(add);
result.neverOpened = { camera: [...camera], resumes: scanner.resumeWhenVisible };
// 10. A browser without a camera API: the scanner's own panel with "Type the code instead", never the browser's own box
const noCamera = Object.create(BarcodeScanner.prototype);
const page = add.document.createElement('div');
page.innerHTML = '<button></button><input type="text"><div class="problem d-none"><p data-reason="denied"></p><p data-reason="failed"></p>'
    + '<button class="d-none" data-barcode-scanner-type-instead></button></div>';
const boxes = [];
globalThis.alert = (text) => boxes.push(text);
Object.assign(noCamera, { typeInsteadSelectorValue: '', hasCameraProblemTarget: true });
for (const [name, value] of Object.entries({
    element: page,
    toggleButtonTarget: page.querySelector('button'),
    inputTarget: page.querySelector('input'),
    cameraProblemTarget: page.querySelector('.problem'),
})) {
    Object.defineProperty(noCamera, name, { value });
}
const consoleError = console.error;
console.error = () => {};
noCamera.initCamera();
console.error = consoleError;
result.noCamera = {
    boxes,
    hidden: [...page.querySelectorAll('.problem, .problem *')].filter((part) => part.classList.contains('d-none')).map((part) => part.dataset.reason ?? part.tagName),
};
const web = tab('web');
result.webWithoutChannel = installNativeTabFront(web.document, undefined).behind();

process.stdout.write(JSON.stringify(result));

for (const win of [home, add, me, web]) {
    win.close();
}
process.exit(0);
