// Runs the two photo viewers' real Stimulus controllers (assets/controllers/gallery_controller.js and
// photo_viewer_controller.js) with the real lightGallery and its real plugins in jsdom for tests/ViewerWordsScriptTest.php:
// what the open viewer shows of a photo's name and caption. The names on stdin as JSON, per name one fact object on stdout.
//
// By hand: echo '["Sheep <Valais Blacknose>"]' | node tests/viewer-words-harness.mjs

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
