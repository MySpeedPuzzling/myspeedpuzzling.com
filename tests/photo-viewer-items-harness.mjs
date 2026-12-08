// Runs the real Stimulus controller of the photo viewer (assets/controllers/photo_viewer_controller.js, with the real
// @hotwired/stimulus; lightGallery stubbed - its toolbar and container are what the controller reads) in jsdom for
// tests/PhotoViewerItemsScriptTest.php: the menu's "Open the result" / "Add to gallery" / "Report photo" per photo -
// an item's own `data-*-url` wins over the element's value, an item's empty one hides the entry, the element's report
// URL names the photo by its place, and nothing of a masked item carries a player id. Scenario names on stdin as JSON.
//
// By hand: echo '["album","mixed"]' | node tests/photo-viewer-items-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
// lightGallery as far as the controller uses it: an instance that renders its toolbar and container, opens at an index
// and slides (lgAfterSlide on the element)
const lightGalleryStub = 'data:text/javascript,' + encodeURIComponent(`
let next = 1;
export default function lightGallery(element, options) {
    const id = next++;
    const container = document.createElement('div');
    container.id = 'lg-container-' + id;
    const toolbar = document.createElement('div');
    toolbar.id = 'lg-toolbar-' + id;
    container.append(toolbar);
    document.body.append(container);
    const gallery = {
        lgId: id,
        index: 0,
        lgOpened: false,
        items: options.dynamicEl,
        openGallery(index) {
            this.index = index;
            this.lgOpened = true;
            element.dispatchEvent(new CustomEvent('lgBeforeOpen'));
            element.dispatchEvent(new CustomEvent('lgAfterOpen'));
        },
        slide(index) {
            element.dispatchEvent(new CustomEvent('lgBeforeSlide'));
            this.index = index;
            element.dispatchEvent(new CustomEvent('lgAfterSlide'));
        },
        closeGallery() { this.lgOpened = false; },
        destroy() { container.remove(); },
    };
    globalThis.lastGallery = gallery;
    return gallery;
}`);
const emptyStub = 'data:text/javascript,export default {}';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'lightgallery') {
            return { url: lightGalleryStub, format: 'module', shortCircuit: true };
        }

        if (specifier === 'lightgallery/plugins/zoom' || specifier.endsWith('.css')) {
            return { url: emptyStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/gallery/x', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: ViewerController } = await import('../assets/controllers/photo_viewer_controller.js');

const application = Application.start(window.document.documentElement);
application.register('photo-viewer', ViewerController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 30));

async function open(index) {
    document.querySelectorAll('[data-photo-viewer-target="item"]')[index].dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle();
}

// What the menu offers for the photo shown now
function menu() {
    const button = document.querySelector('.msp-photo-viewer-more');

    if (!button) {
        return null;
    }

    const entries = {};
    document.querySelectorAll('.msp-photo-viewer-menu [data-menu]').forEach((link) => {
        entries[link.dataset.menu] = link.hidden ? null : link.getAttribute('href');
    });

    return { button: !button.hidden, entries };
}

const scenarios = {
    // A result of the viewer's own on their grid (result_photos/_tiles.html.twig): the element's values, Add to gallery
    async album() {
        document.body.innerHTML = `
            <div data-controller="photo-viewer"
                 data-photo-viewer-result-url-value="/en/result/r1"
                 data-photo-viewer-report-url-value=""
                 data-photo-viewer-add-url-value="/en/add-to-gallery?results=r1"
                 data-photo-viewer-add-label-value="Add to gallery"
                 data-photo-viewer-texts-value='{"open_result":"Open the result","report":"Report photo"}'>
                <a href="/p/1.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open">1</a>
                <a href="/p/2.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open">2</a>
            </div>`;
        await settle();
        await open(1);
        const opened = menu();
        const label = document.querySelector('.msp-photo-viewer-menu [data-menu="add"]').textContent;
        const frame = document.querySelector('.msp-photo-viewer-menu [data-menu="add"]').dataset.turboFrame;

        return { opened, label, frame };
    },

    // Somebody else's result: open and report (the photo by its place), no Add
    async others() {
        document.body.innerHTML = `
            <div data-controller="photo-viewer"
                 data-photo-viewer-result-url-value="/en/result/r2"
                 data-photo-viewer-report-url-value="/en/report/result/r2"
                 data-photo-viewer-texts-value='{}'>
                <a href="/p/1.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open">1</a>
                <a href="/p/2.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open">2</a>
            </div>`;
        await settle();
        await open(1);

        return { opened: menu() };
    },

    // A page mixing results and uploads (an event's photos): each photo its own URLs; a masked item none at all
    async mixed() {
        document.body.innerHTML = `
            <div data-controller="photo-viewer" data-photo-viewer-texts-value='{}'>
                <a href="/p/r.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open" data-result-url="/en/result/r3" data-report-url="/en/report/result/r3?photo=1" data-add-url="/en/add-to-gallery?results=r3">r</a>
                <a href="/p/u.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open" data-result-url="" data-report-url="/en/report/event_photo/u1" data-add-url="">u</a>
                <a href="/p/m.jpg" data-photo-viewer-target="item" data-action="photo-viewer#open" data-result-url="" data-report-url="" data-add-url="">m</a>
            </div>`;
        await settle();
        await open(0);
        const result = menu();
        globalThis.lastGallery.slide(1);
        await settle();
        const upload = menu();
        globalThis.lastGallery.slide(2);
        await settle();
        const masked = menu();

        return { result, upload, masked, html: document.body.innerHTML };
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
