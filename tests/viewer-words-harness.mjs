// Runs the two photo viewers' real Stimulus controllers (assets/controllers/gallery_controller.js and
// photo_viewer_controller.js) with the real lightGallery and its real plugins in jsdom for tests/ViewerWordsScriptTest.php:
// what the open viewer shows of a photo's name and caption. The names on stdin as JSON, per name one fact object on stdout.
//
// By hand: echo '["Sheep <Valais Blacknose>"]' | node tests/viewer-words-harness.mjs
//
// With `phone` as an argument: what both draw on a phone, and who has the focus (the names are not read then).

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const lightGalleryDir = path.dirname(require.resolve('lightgallery/package.json'));
// The files webpack takes (`module` in their package.json)
const lightGalleryFiles = {
    lightgallery: 'lightgallery.es5.js',
    'lightgallery/plugins/zoom': 'plugins/zoom/lg-zoom.es5.js',
    'lightgallery/plugins/fullscreen': 'plugins/fullscreen/lg-fullscreen.es5.js',
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier in lightGalleryFiles) {
            return { url: pathToFileURL(path.join(lightGalleryDir, lightGalleryFiles[specifier])).href, format: 'module', shortCircuit: true };
        }

        if (specifier.endsWith('.css')) {
            return { url: 'data:text/javascript,export default {}', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: GalleryController } = await import('../assets/controllers/gallery_controller.js');
const { default: PhotoViewerController } = await import('../assets/controllers/photo_viewer_controller.js');

const application = Application.start(document.documentElement);
application.register('gallery', GalleryController);
application.register('photo-viewer', PhotoViewerController);

async function until(ready) {
    for (let waited = 0; !ready() && waited < 5000; waited += 5) {
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
}

// The viewer opened last: one before it may still be closing
const viewer = () => [...document.querySelectorAll('.lg-container')].at(-1);

// The picture's own name (and its attributes: a name adds none), and what stands under it
function shown() {
    const image = viewer().querySelector('.lg-item img.lg-image');
    const caption = viewer().querySelector('.lg-sub-html');

    return {
        name: image?.getAttribute('alt'),
        attributes: image?.getAttributeNames().sort(),
        beside: image?.closest('picture').textContent.trim(),
        caption: caption.textContent,
        captionElements: caption.childElementCount,
    };
}

const picture = (name) => {
    const image = document.createElement('img');
    image.src = '/p/1-small.jpg';
    image.alt = name;

    return image;
};

const link = (name) => {
    const item = document.createElement('a');
    item.href = '/p/1.jpg';
    item.append(picture(name));

    return item;
};

async function openedFrom(host, item) {
    const before = viewer();
    document.body.append(host);
    // The page's viewer is built with the page, the photos' one by the tap
    await until(() => host.dataset.controller === 'photo-viewer' ? application.getControllerForElementAndIdentifier(host, 'photo-viewer') : viewer() !== before);
    item.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
    await until(() => viewer() !== before && viewer().querySelector('.lg-item picture'));
    const facts = shown();
    host.remove();

    return facts;
}

// The page's pictures (puzzle page, boxes, sell/swap): the name is the picture's `alt`
function fromPage(name) {
    const host = document.createElement('div');
    host.dataset.controller = 'gallery';
    host.className = 'gallery';
    const item = link(name);
    item.className = 'gallery-item';
    host.append(item);

    return openedFrom(host, item);
}

// Photos of results and events (result_photos/_viewer.html.twig): the name is the item's `data-alt`
function fromPhotos(name) {
    const host = document.createElement('div');
    host.dataset.controller = 'photo-viewer';
    const item = link(name);
    item.dataset.photoViewerTarget = 'item';
    item.dataset.action = 'photo-viewer#open';
    item.dataset.alt = name;
    host.append(item);

    return openedFrom(host, item);
}

if (process.argv[2] === 'phone') {
    Object.defineProperty(globalThis, 'navigator', { value: { userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X)' }, configurable: true });
    // The library's fades, twenty times as fast
    const { setTimeout: later } = globalThis;
    globalThis.setTimeout = (callback, ms = 0, ...others) => later(callback, ms / 20, ...others);
    window.scrollTo = () => {};
    // The page's words, and a browser that can do full screen
    document.body.dataset.galleryTextsValue = JSON.stringify({ close: 'Close', zoom: 'Přiblížení', fullscreen: 'Celá obrazovka' });
    Object.defineProperty(document, 'fullscreenEnabled', { value: true });
    const facts = {};

    for (const kind of ['gallery', 'photo-viewer']) {
        const host = document.createElement('div');
        host.dataset.controller = kind;
        host.className = kind;
        host.setAttribute(`data-${kind}-texts-value`, JSON.stringify({ close: 'Zavřít' }));
        // The second of two: the focus goes back to the one opened
        const [, item] = ['Goat', 'Sheep'].map((name) => {
            const picture = link(name);
            picture.className = 'gallery-item';
            picture.dataset.photoViewerTarget = 'item';
            picture.dataset.action = 'photo-viewer#open';
            host.append(picture);

            return picture;
        });
        const before = viewer();
        document.body.append(host);
        await until(() => kind === 'photo-viewer' ? application.getControllerForElementAndIdentifier(host, kind) : viewer() !== before);
        const open = async () => {
            item.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
            await until(() => viewer() !== before && viewer() === document.activeElement);
        };
        const close = async () => {
            viewer().querySelector('.lg-close')?.click();
            await until(() => !viewer().classList.contains('lg-show'));
        };
        await open();
        const drawn = ['.lg-close', '.lg-prev', '.lg-next', '.lg-download'].filter((button) => viewer().querySelector(button) !== null);
        const words = Object.fromEntries(['.lg-close', '.lg-zoom-in', '.lg-fullscreen'].map((button) => [button, viewer().querySelector(button)?.getAttribute('aria-label') ?? null]));
        const inTheViewer = viewer() === document.activeElement;
        await close();
        const back = document.activeElement === item;

        // Something else has it meanwhile
        await open();
        const field = document.createElement('input');
        document.body.append(field);
        viewer().querySelector('.lg-close')?.click();
        field.focus();
        await until(() => !viewer().classList.contains('lg-show'));
        facts[kind] = { drawn, words, inTheViewer, back, left: document.activeElement === field };
        field.remove();
        host.remove();
    }

    process.stdout.write(JSON.stringify(facts));
    process.exit(0);
}

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        answers.push({ page: await fromPage(name), photos: await fromPhotos(name) });
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
