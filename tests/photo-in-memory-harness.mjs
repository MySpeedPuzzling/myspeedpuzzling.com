// Two places that take a photo without a harness of their own, with the real Stimulus controllers in jsdom, for
// tests/PhotoInMemoryScriptTest.php: the pictures of the feedback form (feedback_screenshots_controller.js) and the plain
// drop area of "Suggest a change" and other forms (file_drop_area_controller.js). What they send is a copy read into memory,
// a photo that cannot be read is said at once. Prints {place: facts}.
//
// By hand: node tests/photo-in-memory-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { asCopy, phonePhoto } from './phone-photo.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// jsdom has no DataTransfer and takes no files from a script: a plain list stands in for both
globalThis.DataTransfer = class {
    files = [];
    items = { add: (file) => this.files.push(file) };
};
globalThis.FileReader = class {
    readAsDataURL(file) {
        setTimeout(() => this.onload({ target: { result: 'data:text/plain,' + file.name } }), 0);
    }
};
URL.createObjectURL = (file) => 'blob:' + file.name;
URL.revokeObjectURL = () => {};

const reports = [];
Object.defineProperty(globalThis, 'navigator', {
    configurable: true,
    value: {
        onLine: true,
        sendBeacon: (url, blob) => {
            blob.text().then((body) => reports.push(JSON.parse(body)));

            return true;
        },
    },
});

const { Application } = await import(stimulusUrl);
const { default: FeedbackScreenshots } = await import('../assets/controllers/feedback_screenshots_controller.js');
const { default: FileDropArea } = await import('../assets/controllers/file_drop_area_controller.js');
const application = new Application(document.documentElement);
application.handleError = (error) => { throw error; };
await application.start();
application.register('feedback-screenshots', FeedbackScreenshots);
application.register('file-drop-area', FileDropArea);

const settle = (ms = 30) => new Promise((resolve) => setTimeout(resolve, ms));
const heldBy = (input) => {
    let files = [];
    Object.defineProperty(input, 'files', { configurable: true, get: () => files, set: (value) => { files = [...value]; } });
    Object.defineProperty(input, 'value', { configurable: true, get: () => files[0]?.name ?? '', set: (value) => { files = value === '' ? [] : files; } });
};
const pick = async (input, ...names) => {
    const files = names.map((name) => phonePhoto(name));
    input.files = files;
    input.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();

    return files;
};

// _feedback_screenshots.html.twig without background uploads: the pictures go with the form as files
async function feedback() {
    document.body.innerHTML = `<form><div data-controller="feedback-screenshots" data-feedback-screenshots-max-value="3" data-feedback-screenshots-report-url-value="/report"
        data-feedback-screenshots-texts-value='{"unreadable":"UNREADABLE"}'><ul data-feedback-screenshots-target="list"></ul>
        <input type="hidden" data-feedback-screenshots-target="had"><p hidden data-feedback-screenshots-target="again"></p>
        <input type="file" data-feedback-screenshots-target="input" data-action="change->feedback-screenshots#picked">
        <button type="button" data-feedback-screenshots-target="addButton">Add</button><p hidden data-feedback-screenshots-target="error"></p></div></form>`;
    const input = document.querySelector('input[type="file"]');
    heldBy(input);
    await settle();
    const [picked] = await pick(input, 'a.jpg', 'stuck.jpg');
    const facts = { pictures: document.querySelectorAll('li').length, said: document.querySelector('[data-feedback-screenshots-target="error"]').textContent };
    document.querySelector('form').addEventListener('submit', (event) => event.preventDefault());
    document.querySelector('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    await settle();

    return { ...facts, sent: [...input.files].map((file) => asCopy(file, picked)), reports: reports.map(({ event, reason, field, error }) => [event, reason, field, error]) };
}

// photo_stash/_photo_drop_area.html.twig; `attributes` as the template writes them
async function dropArea(attributes) {
    document.body.innerHTML = `<form><div data-controller="file-drop-area"><div class="file-drop-area" ${attributes}>
        <div class="file-drop-icon"><i></i></div><span class="file-drop-message">Drop it here</span>
        <input type="file" class="file-drop-input"><button type="button" class="file-drop-btn">Choose</button></div></div></form>`;
    const input = document.querySelector('input');
    heldBy(input);
    await settle();
    const now = () => ({ files: input.files.length, notes: [...document.querySelectorAll('[data-photo-unreadable]')].map((note) => note.textContent.trim()), words: document.querySelector('.file-drop-message').textContent });
    const facts = {};
    const [stuck] = await pick(input, 'stuck.jpg');
    facts.stuck = { ...now(), still: input.files[0] === stuck };
    const [picked] = await pick(input, 'b.jpg');
    facts.read = { ...now(), held: asCopy(input.files[0], picked) };

    return facts;
}

const results = {
    feedback: await feedback(),
    suggestion: await dropArea('data-photo-read data-photo-unreadable-text="UNREADABLE"'),
    onlineEvent: await dropArea('data-photo-read'),
    notAsked: await dropArea(''),
};

process.stdout.write(JSON.stringify(results), () => process.exit(0));
