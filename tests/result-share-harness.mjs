// Runs the real Stimulus controller of a result's share sheet (assets/controllers/result_share_controller.js, real
// @hotwired/stimulus, the real sendToNative() of assets/native_bridge.js) in jsdom for tests/ResultShareScriptTest.php:
// what the sheet hands the shells (`share`, `image-actions` copy / save - site paths only), what it says for each of
// the shells' answers, the format pick (the URL every action uses, the cookie, the story note) and the web without file
// sharing (Save image takes Share's place, Copy image only where the browser writes images).
// The bridge library is the shell's business: a stand-in records every message and answers when told to.
//
// By hand: node tests/result-share-harness.mjs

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
        // What the sheet never uses
        if (specifier === '@hotwired/turbo' || specifier === '@hotwired/hotwire-native-bridge') {
            return { url: 'data:text/javascript,export default {}', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const sheet = (withImageActions) => `
    <div id="toast-container"></div><template id="floating-message-template"><div data-kind="done"><p data-floating-message-text></p></div><div data-kind="trouble"><p data-floating-message-text></p></div></template>
    <div class="result-share" data-controller="result-share"
         data-result-share-image-url-value="/en/result-image/0193?v=2&amp;e=k"
         data-result-share-format-value="square"
         data-result-share-cookie-value="msp_share_format"
         data-result-share-title-value="My finish of London - MySpeedPuzzling"
         data-result-share-url-value="https://myspeedpuzzling.test/en/result/0193"
         data-result-share-failed-value="Sharing failed"
         data-result-share-action-failed-value="That didn't work"
         data-result-share-copied-value="Link copied"
         data-result-share-image-copied-value="Image copied"
         data-result-share-image-saved-value="Image saved"
         data-result-share-save-denied-value="Allow photos">
        <div class="result-share-preview" data-result-share-target="frame">
            <img data-result-share-target="preview" src="/en/result-image/0193?v=2&amp;e=k" width="800" height="800" alt="Square">
        </div>
        <input type="radio" id="square" value="square" checked data-url="/en/result-image/0193?v=2&amp;e=k" data-alt="Square" data-width="800" data-height="800" data-action="change->result-share#pick">
        <input type="radio" id="story" value="story" data-url="https://myspeedpuzzling.test/en/result/0193/story/sig.jpg?l=en" data-alt="Story" data-width="1080" data-height="1920" data-action="change->result-share#pick">
        <p data-result-share-target="storyNote" hidden>Who sees</p>
        <div class="result-share-actions">
            <button id="share" data-result-share-target="share" data-action="result-share#share">Share</button>
            <div class="result-share-more">
                <button id="copy-image" data-result-share-target="copyImage" data-action="result-share#copyImage" ${withImageActions ? '' : 'hidden'}>Copy image</button>
                ${withImageActions
                    ? '<button id="save" data-result-share-target="save" data-action="result-share#save">Save image</button>'
                    : '<a id="save" class="btn btn-outline-secondary" href="/en/result-image/0193?v=2&amp;e=k" download="x.jpg" data-result-share-target="save">Save image</a>'}
                <button id="copy-link" data-action="result-share#copyLink">Copy link</button>
            </div>
        </div>
    </div>`;

const settle = () => new Promise((resolve) => setTimeout(resolve, 30));
const toasts = () => [...document.querySelectorAll('#toast-container [data-floating-message-text]')].map((body) => body.textContent);

async function boot(html, url, setup) {
    const dom = new JSDOM(`<!doctype html><html><body>${html}</body></html>`, { url, pretendToBeVisual: true });
    const { window } = dom;

    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLImageElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'Image', 'File', 'Blob']) {
        globalThis[name] = name === 'window' ? window : window[name];
    }
    Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true, writable: true });
    // jsdom decodes no pictures: say they are ready at once
    window.HTMLImageElement.prototype.decode = function () { return Promise.resolve(); };
    // jsdom lays nothing out, so the ring in a button (assets/button_ring.js) finds no words to stand beside
    window.Range.prototype.getClientRects = () => [];
    setup?.(window);

    const { Application } = await import(stimulusUrl);
    const { default: ResultShareController } = await import('../assets/controllers/result_share_controller.js');
    const application = Application.start(window.document.documentElement);
    application.register('result-share', ResultShareController);
    await settle();

    return window;
}

function click(id) {
    document.getElementById(id).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
}

const facts = {};

try {
    // --- An app with `share` and `image-actions`
    const sent = [];
    let answer = null;
    const app = await boot(sheet(true), 'https://myspeedpuzzling.test/en/result/0193/share', (window) => {
        window.isNativeApp = true;
        window.document.documentElement.dataset.bridgeComponents = 'share image-actions';
        window.HotwireNative = { web: { send: (message) => {
            sent.push({ component: message.component, event: message.event, data: { ...message.data, metadata: undefined } });
            if (answer !== null && message.callback) {
                message.callback({ data: answer });
            }
        } } };
    });

    click('share');
    await settle();
    answer = { result: 'copied', confirmed: true };
    click('copy-image');
    await settle();
    facts.toastsAfterConfirmedCopy = toasts();
    answer = { result: 'copied' };
    click('copy-image');
    await settle();
    answer = { result: 'saved' };
    click('save');
    await settle();
    answer = { result: 'denied' };
    click('save');
    await settle();
    facts.toastsInApp = toasts();

    // Story picked: every action uses its URL (as a path), the choice is remembered, the note shows
    const story = document.getElementById('story');
    story.checked = true;
    story.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();
    answer = null;
    click('share');
    await settle();
    facts.cookie = document.cookie;
    facts.noteHidden = document.querySelector('[data-result-share-target="storyNote"]').hidden;
    facts.preview = {
        src: document.querySelector('[data-result-share-target="preview"]').getAttribute('src'),
        width: document.querySelector('[data-result-share-target="preview"]').width,
        alt: document.querySelector('[data-result-share-target="preview"]').alt,
    };

    answer = { result: 'unsupported' };
    click('save');
    await settle();
    facts.saveHiddenAfterUnsupported = document.getElementById('save').hidden;
    facts.sent = sent.map(({ component, event, data }) => ({ component, event, imageUrl: data.imageUrl ?? null, title: data.title ?? null }));
    app.close();

    // --- The web without file sharing, with image clipboard
    const web = await boot(sheet(false), 'https://myspeedpuzzling.test/en/result/0193/share', (window) => {
        window.ClipboardItem = function ClipboardItem() {};
        window.ClipboardItem.supports = (type) => type === 'image/png';
        Object.defineProperty(window.navigator, 'clipboard', { value: { write: async () => {}, writeText: async () => {} }, configurable: true });
    });
    facts.web = {
        copyImageHidden: document.getElementById('copy-image').hidden,
        saveClass: document.getElementById('save').className,
        saveFollowsShare: document.getElementById('share').nextElementSibling?.id ?? null,
    };
    click('copy-link');
    await settle();
    facts.web.toasts = toasts();
    web.close();

    // --- The web without image clipboard: no Copy image
    await boot(sheet(false), 'https://myspeedpuzzling.test/en/result/0193/share');
    facts.webWithoutClipboard = { copyImageHidden: document.getElementById('copy-image').hidden };
} catch (error) {
    facts.crashed = String(error?.stack ?? error);
}

process.stdout.write(JSON.stringify(facts));
