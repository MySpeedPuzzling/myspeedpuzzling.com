// Runs the real Stimulus controller of "Bring the file" (assets/controllers/data_import_upload_controller.js) in jsdom for
// tests/ImportUploadScriptTest.php: how the page of the import opens after a finished upload, on the website and in the
// apps. The server and object storage are stand-ins that say yes; so is Turbo. Prints JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboUrl = 'data:text/javascript,' + encodeURIComponent('export const visit = (url, options) => globalThis.visits.push([url, options]);');

registerHooks({
    resolve(specifier, context, nextResolve) {
        const stand = { '@hotwired/stimulus': stimulusUrl, '@hotwired/turbo': turboUrl }[specifier];

        return stand === undefined ? nextResolve(specifier, context) : { url: stand, format: 'module', shortCircuit: true };
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/import/new', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.visits = [];
// An address jsdom can really open: a place on the same page
globalThis.fetch = async (url) => ({
    ok: true,
    status: 200,
    json: async () => (url === '/start' ? { url: '/storage', importId: 'one', confirmUrl: '/confirm', importUrl: '#import' } : { status: 'uploaded', importUrl: '#import' }),
});
globalThis.XMLHttpRequest = class {
    upload = {};
    status = 200;
    open() {}
    setRequestHeader() {}
    send() { setImmediate(() => this.onload()); }
};

const { Application } = await import(stimulusUrl);
const { default: ImportUploadController } = await import('../assets/controllers/data_import_upload_controller.js');
const target = (name, tag = 'p') => `<${tag} data-data-import-upload-target="${name}"></${tag}>`;

const application = Application.start(document.documentElement);
application.register('data-import-upload', ImportUploadController);

async function upload(inApp) {
    globalThis.visits = [];
    window.location.hash = '';
    document.documentElement.classList.toggle('native-app', inApp);
    document.body.innerHTML = `<form data-controller="data-import-upload" data-action="submit->data-import-upload#submit" data-data-import-upload-start-url-value="/start" data-data-import-upload-max-bytes-value="1000">
        <input type="file" data-data-import-upload-target="input"><button data-data-import-upload-target="submit"></button>
        <div class="progress-line">${target('bar')}</div>${['progress', 'number', 'status', 'error', 'arrived', 'arrivedLink'].map((name) => target(name)).join('')}</form>`;
    const form = document.querySelector('form');

    while (application.getControllerForElementAndIdentifier(form, 'data-import-upload') === null) {
        await new Promise((resolve) => setImmediate(resolve));
    }

    const controller = application.getControllerForElementAndIdentifier(form, 'data-import-upload');
    Object.defineProperty(controller.inputTarget, 'files', { value: [{ name: 'times.csv', size: 10, slice: () => 'file' }] });
    await controller.submit(new window.Event('submit', { cancelable: true }));

    return { visits: globalThis.visits, opened: window.location.hash };
}

const facts = { web: await upload(false), app: await upload(true) };

process.stdout.write(JSON.stringify(facts), () => process.exit(0));
