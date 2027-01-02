// A finger on the photo viewer while it closes, for tests/ViewerClosingScriptTest.php: the real lightGallery in jsdom with its own
// styles and the two rules of assets/styles/components/_gallery.scss. jsdom knows no fade (an opacity is the one it ends at) and
// does not look for what lies under a finger: `under()` does. Prints the facts with our rules and without them.
//
// By hand: node tests/viewer-closing-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const library = path.dirname(require.resolve('lightgallery/package.json'));
const ours = [...readFileSync(new URL('../assets/styles/components/_gallery.scss', import.meta.url), 'utf8')
    .matchAll(/^ *(\.lg-container\.lg-show:not\(\.lg-show-in\) [^{]+\{[^}]+\})$/gm)].map(([, rule]) => rule);

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en', pretendToBeVisual: true });
Object.assign(globalThis, { window, document: window.document, Element: window.Element, CustomEvent: window.CustomEvent });
const { document } = window;
const { default: lightGallery } = await import(pathToFileURL(path.join(library, 'lightgallery.es5.js')).href);

const until = async (ready) => {
    for (let waited = 0; !ready() && waited < 5000; waited += 5) {
        await new Promise((resolve) => { setTimeout(resolve, 5); });
    }
};

async function viewer(rules) {
    document.head.innerHTML = `<style>${readFileSync(path.join(library, 'css/lightgallery.css'), 'utf8')}</style><style>${rules.join('')}</style>`;
    const host = document.createElement('div');
    document.body.replaceChildren(host);
    const gallery = lightGallery(host, {
        dynamic: true,
        dynamicEl: [{ src: '/p/1.jpg' }, { src: '/p/2.jpg' }],
        zoomFromOrigin: false,
        speed: 10,
        backdropDuration: 10,
        startAnimationDuration: 10,
    });
    const container = gallery.$container.get();
    const open = async () => {
        gallery.openGallery(0);
        await until(() => container.classList.contains('lg-show-in') && !gallery.lgBusy);
    };
    await open();

    return {
        gallery,
        container,
        open,
        // jsdom lets an inline style win over `!important`
        ground: () => {
            const backdrop = container.querySelector('.lg-backdrop');
            const held = rules.map((rule) => /^(.+) \{ opacity: ([\d.]+) !important; \}$/.exec(rule)).find((rule) => rule !== null && backdrop.matches(rule[1]));

            return Number(held?.[2] ?? window.getComputedStyle(backdrop).opacity);
        },
        // The photo, or what lies behind it where a finger goes through
        under: () => {
            const photo = container.querySelector('.lg-item.lg-current');
            const inner = container.querySelector('.lg-inner');

            return window.getComputedStyle(inner).pointerEvents === 'none' ? inner.parentElement : photo;
        },
        finger: (target, type, pageY) => {
            const event = new window.Event(type, { bubbles: true, cancelable: true });
            event.touches = type === 'touchend' ? [] : [{ pageX: 100, pageY }];
            target.dispatchEvent(event);

            return event.defaultPrevented;
        },
    };
}

async function facts(rules) {
    const found = {};
    let it = await viewer(rules);

    // Open: pulled and let go as ever
    let target = it.under();
    it.finger(target, 'touchstart', 100);
    found.pulled = [it.finger(target, 'touchmove', 180), it.ground() < 1 && it.ground() > .5];
    it.finger(target, 'touchend');
    await until(() => it.ground() === 1);
    found.letGo = it.ground();

    // Closing: the finger scrolls on
    it.gallery.closeGallery();
    target = it.under();
    found.onTheViewer = it.container.contains(target) && window.getComputedStyle(target).pointerEvents !== 'none';
    it.finger(target, 'touchstart', 100);
    found.scrollsOn = [it.finger(target, 'touchmove', 120), it.ground() > .5];
    it.finger(target, 'touchend');
    await until(() => !it.container.classList.contains('lg-show'));
    found.closed = [it.container.classList.contains('lg-show'), it.ground()];

    // Closed by Back while a finger is on the photo
    it = await viewer(rules);
    target = it.under();
    it.finger(target, 'touchstart', 100);
    it.gallery.closeGallery();
    it.finger(target, 'touchmove', 120);
    found.fingerWasThere = it.ground() > .5;
    await until(() => !it.container.classList.contains('lg-show'));
    it.finger(target, 'touchend');
    await it.open();
    found.openAgain = it.ground();

    return found;
}

process.stdout.write(JSON.stringify({ rules: ours.length, ours: await facts(ours), without: await facts([]) }));
process.exit(0);
