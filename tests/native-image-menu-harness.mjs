// Runs the real Stimulus controller of the Android image menu (assets/controllers/native_image_menu_controller.js, real
// @hotwired/stimulus) in jsdom for tests/NativeImageMenuScriptTest.php: a long press (`contextmenu`) on a loaded picture of
// the site outside a link asks the shell for its menu with the picture's path; anything else is left to the WebView.
// The bridge library is the shell's business: a stand-in BridgeComponent records what would be sent.
//
// By hand: node tests/native-image-menu-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bridgeStub = 'data:text/javascript,' + encodeURIComponent(`
    import { Controller } from '${stimulusUrl}';
    export class BridgeComponent extends Controller {
        send(event, data) { (globalThis.__sent ||= []).push({ component: this.constructor.component, event, data }); }
    }
`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }
        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: bridgeStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><head><title>Added time - MySpeedPuzzling</title></head><body></body></html>', { url: 'https://myspeedpuzzling.test/en/added-time/0193', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLImageElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: ImageMenuController } = await import('../assets/controllers/native_image_menu_controller.js');

const application = Application.start(window.document.documentElement);
application.register('native-image-menu', ImageMenuController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

document.body.innerHTML = `
    <div hidden data-controller="native-image-menu"></div>
    <img id="card" src="/en/result-image/0193?v=2&e=k" alt="">
    <img id="described" src="https://myspeedpuzzling.test/img/a.jpg" alt="  Costco,   the Treasure Hunt ">
    <img id="elsewhere" src="https://img.elsewhere.test/a.jpg" alt="x">
    <a href="/en/puzzle/1"><img id="linked" src="/img/b.jpg" alt="x"></a>
    <div data-native-image-menu="off"><img id="off" src="/img/c.jpg" alt="x"></div>
    <img id="loading" src="/img/d.jpg" alt="x">
    <img id="inline" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="x">
    <p id="text">Some text</p>`;

// jsdom loads no pictures: say which ones have arrived
for (const id of ['card', 'described', 'elsewhere', 'linked', 'off', 'inline']) {
    Object.defineProperty(document.getElementById(id), 'complete', { value: true });
    Object.defineProperty(document.getElementById(id), 'naturalWidth', { value: 800 });
}
Object.defineProperty(document.getElementById('loading'), 'complete', { value: false });

await settle();

const facts = {};

function press(id) {
    const event = new window.MouseEvent('contextmenu', { bubbles: true, cancelable: true });
    document.getElementById(id).dispatchEvent(event);

    return event.defaultPrevented;
}

try {
    facts.prevented = {};
    for (const id of ['card', 'described', 'elsewhere', 'linked', 'off', 'loading', 'inline', 'text']) {
        facts.prevented[id] = press(id);
    }
    facts.sent = [...(globalThis.__sent ?? [])];
    // The same picture pressed again: a new menu; a second event of that one press: none
    press('card');
    press('card');
    facts.sentAfterRepeat = (globalThis.__sent ?? []).length;
} catch (error) {
    facts.crashed = String(error?.stack ?? error);
}

process.stdout.write(JSON.stringify(facts));
