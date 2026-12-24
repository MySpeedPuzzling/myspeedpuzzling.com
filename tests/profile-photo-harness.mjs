// "Position your photo" on Edit profile (assets/photo_position.js and assets/controllers/profile_photo_controller.js with
// the real Stimulus in jsdom; Bootstrap's Modal, the browser's picture and canvas replaced by recorders) for
// tests/ProfilePhotoScriptTest.php. Prints {scenarios: {name: "ok" | reason}} as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const modalStub = `data:text/javascript,${encodeURIComponent(`
    const instances = new Map();
    export class Modal {
        constructor(element) { this._element = element; this.open = false; instances.set(element, this); }
        static getInstance(element) { return instances.get(element) ?? null; }
        static getOrCreateInstance(element) { return instances.get(element) ?? new Modal(element); }
        show() { this.open = true; }
        hide() {
            const event = new window.CustomEvent('hide.bs.modal', { cancelable: true });
            if (this._element.dispatchEvent(event)) { this.open = false; this._element.dispatchEvent(new window.CustomEvent('hidden.bs.modal')); }
        }
        dispose() { instances.delete(this._element); this._element = null; }
    }
`)}`;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === 'bootstrap') return { url: modalStub, format: 'module', shortCircuit: true };

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM(`<!doctype html><html><body>
<div class="navbar-avatar-box"><span class="lb-avatar" id="nav">E</span></div>
<div id="page" data-controller="profile-photo" data-profile-photo-url-value="/en/profile-photo" data-profile-photo-token-value="t0ken" data-profile-photo-failed-value="Try again" data-profile-photo-expired-value="Reload">
    <form id="form"><span data-profile-photo-target="avatar"><span class="lb-avatar" id="mine">E</span></span>
        <span id="label" data-profile-photo-target="label" data-change="Change photo">Add photo</span>
        <input type="file" id="input" name="p[avatar]" data-profile-photo-target="input"></form>
    <span id="said" data-profile-photo-target="said" hidden>Photo saved</span>
    <div id="dialog" data-profile-photo-target="dialog">
        <p id="hint" data-profile-photo-target="hint"></p>
        <div id="stage" data-profile-photo-target="stage" data-action="pointerdown->profile-photo#grab pointermove->profile-photo#drag pointerup->profile-photo#drop keydown->profile-photo#key"><img id="picture" data-profile-photo-target="picture"></div>
        <div id="tools" data-profile-photo-target="tools"><input type="range" id="zoom" min="1" max="4" step="0.01" data-profile-photo-target="zoom" data-action="input->profile-photo#slide"><button id="turn" data-action="profile-photo#turn"></button></div>
        <p id="unreadable" data-profile-photo-target="unreadable" hidden></p><p id="error" data-profile-photo-target="error" hidden></p>
        <button id="close" data-profile-photo-target="cancel"></button><button id="cancel" data-profile-photo-target="cancel"></button><button id="save" data-profile-photo-target="save" data-action="profile-photo#save"></button>
    </div>
</div></body></html>`, { url: 'https://msp.test/en/edit-profile' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'Blob', 'File']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// A 3000 x 2000 photo, unless its name says the browser can not read it
let nextReadable = true;
let given = 0;
const revoked = [];
URL.createObjectURL = () => `blob:${given += 1}`;
URL.revokeObjectURL = (url) => revoked.push(url);
globalThis.Image = class {
    naturalWidth = 3000;
    naturalHeight = 2000;
    set src(url) { const readable = nextReadable; setTimeout(() => (readable ? this.onload() : this.onerror())); }
};
const drawn = [];
window.HTMLCanvasElement.prototype.getContext = function () {
    const size = this.width;

    return { fillRect() {}, translate: (x, y) => drawn.push({ size, x, y }), rotate: (angle) => { drawn.at(-1).angle = angle; }, drawImage: (image, x, y, width, height) => Object.assign(drawn.at(-1), { width, height }) };
};
window.HTMLCanvasElement.prototype.toBlob = (done, type) => done(new window.Blob(['cut'], { type }));
window.HTMLElement.prototype.getBoundingClientRect = () => ({ left: 0, top: 0, width: 300, height: 300 });

const requests = [];
globalThis.fetch = (url, options) => new Promise((resolve, reject) => {
    requests.push({
        url,
        form: Object.fromEntries(options.body.entries()),
        answer: (status, body) => resolve({ ok: status < 300, status, redirected: false, json: async () => body }),
        offline: () => reject(new TypeError('offline')),
        signedOut: () => resolve({ ok: true, status: 200, redirected: true, json: async () => { throw new Error('a page'); } }),
        signal: options.signal,
    });
});

const { Application } = await import('@hotwired/stimulus');
const { Modal } = await import('bootstrap');
const position = await import('../assets/photo_position.js');
Application.start(window.document.documentElement).register('profile-photo', (await import('../assets/controllers/profile_photo_controller.js')).default);
const tick = (ms = 5) => new Promise((resolve) => setTimeout(resolve, ms));
await tick(20);

const $ = (id) => window.document.getElementById(id);
const isOpen = () => Modal.getInstance($('dialog'))?.open === true;
let files = [];
Object.defineProperty($('input'), 'files', { get: () => files });
Object.defineProperty($('input'), 'value', { get: () => '', set: (value) => { if (value === '') files = []; } });
let heard = 0;
for (const name of ['input', 'change']) $('form').addEventListener(name, () => { heard += 1; });
const choose = async (readable = true, name = 'me.jpg') => {
    nextReadable = readable;
    files = [new window.File(['original'], name)];
    for (const event of ['input', 'change']) $('input').dispatchEvent(new window.Event(event, { bubbles: true }));
    await tick();
};
const pointer = (type, id, x, y) => {
    const event = new window.MouseEvent(type, { bubbles: true, clientX: x, clientY: y });
    Object.defineProperties(event, { pointerId: { value: id }, pointerType: { value: 'touch' } });
    $('stage').dispatchEvent(event);
};
const left = () => Number.parseFloat($('picture').style.left);
const near = (a, b) => Math.abs(a - b) < 0.001;

const scenarios = {};
const check = async (name, run) => {
    try {
        scenarios[name] = (await run()) ?? 'ok';
    } catch (error) {
        scenarios[name] = `threw: ${error.message}`;
    }
};

await check('the photo always covers the whole frame', async () => {
    const photo = { width: 3000, height: 2000 };
    let at = position.START;
    const steps = [(p) => position.moved(photo, p, 9, 9), (p) => position.turned(photo, p), (p) => position.zoomed(photo, p, 9, { x: 0.4, y: -0.4 }), (p) => position.moved(photo, p, -9, 0.1), (p) => position.turned(photo, p), (p) => position.zoomed(photo, p, 0.1)];
    for (const step of [...steps, ...steps]) {
        at = step(at);
        const { width, height } = position.sides(photo, at);
        if (width / 2 - Math.abs(at.x) < 0.4999 || height / 2 - Math.abs(at.y) < 0.4999) return `an empty place at ${JSON.stringify(at)}`;
        if (at.zoom < 1 || at.zoom > position.MAX_ZOOM || at.turn < 0 || at.turn > 3) return `out of bounds: ${JSON.stringify(at)}`;
    }
});

await check('zooming keeps what is under the fingers', async () => {
    const photo = { width: 2000, height: 2000 };
    const from = { x: 0, y: 0, zoom: 2, turn: 0 };
    const to = position.zoomed(photo, from, 3, { x: 0.2, y: -0.1 });
    // The same point of the photo: (finger - middle) / zoom
    if (!near((0.2 - to.x) / 3, 0.2 / 2) || !near((-0.1 - to.y) / 3, -0.1 / 2)) return JSON.stringify(to);
});

await check('the saved picture is never larger than its pixels', async () => {
    if (position.outputSize({ width: 3000, height: 2000 }, { zoom: 1 }, 800) !== 800) return 'a big photo';
    if (position.outputSize({ width: 300, height: 500 }, { zoom: 2 }, 800) !== 150) return 'a small photo';
});

await check('choosing a photo asks where it stands and the form hears nothing', async () => {
    await choose();
    if (!isOpen()) return 'the window did not open';
    if (heard !== 0 || files.length !== 0) return 'the form took the photo for a change of its own';
    if ($('stage').hidden || !$('unreadable').hidden || $('picture').style.width !== '150%') return 'not shown';
    if (requests.length !== 0) return 'sent before Save photo';
});

await check('one finger moves, two zoom, keys and the slider work too', async () => {
    pointer('pointerdown', 1, 150, 150);
    pointer('pointermove', 1, 120, 150);
    if (!near(left(), 40)) return `moved to ${left()}`;
    pointer('pointerdown', 2, 180, 150);
    pointer('pointermove', 2, 240, 150);
    pointer('pointerup', 1, 120, 150);
    pointer('pointerup', 2, 240, 150);
    if (!near(Number($('zoom').value), 2)) return `pinched to ${$('zoom').value}`;
    pointer('pointermove', 1, 0, 0);
    const before = left();
    $('stage').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));
    if (!near(left(), before + 4)) return 'the arrow key did not move it';
    $('zoom').value = '1';
    $('zoom').dispatchEvent(new window.Event('input', { bubbles: true }));
    if ($('picture').style.width !== '150%') return 'the slider did not zoom';
    $('turn').click();
    if (!$('picture').style.transform.includes('rotate(90deg)')) return 'not turned';
});

await check('a failure keeps the window open with the photo, nothing closes it while saving', async () => {
    $('save').click();
    await tick();
    if (!$('save').disabled || !$('cancel').disabled || !$('close').disabled) return 'can be pressed twice';
    Modal.getInstance($('dialog')).hide();
    if (!isOpen()) return 'closed while saving';
    requests.at(-1).offline();
    await tick();
    if (!isOpen() || $('error').hidden || $('error').textContent !== 'Try again' || $('save').disabled || $('cancel').disabled || $('close').disabled) return 'no second try';
    $('save').click();
    await tick();
    requests.at(-1).answer(422, { saved: false, error: 'Another one, please' });
    await tick();
    if ($('error').textContent !== 'Another one, please' || !$('said').hidden) return 'the wrong words';
    $('save').click();
    await tick();
    requests.at(-1).signedOut();
    await tick();
    if ($('error').textContent !== 'Reload') return 'a sign-out is called a bad connection';
    if (!(requests.at(-1).signal instanceof AbortSignal)) return 'a silent connection would hold the window';
});

await check('Save photo sends what the frame shows and the new face is everywhere', async () => {
    $('save').click();
    await tick();
    const { form, url } = requests.at(-1);
    if (url !== '/en/profile-photo' || form._token !== 't0ken' || form.photo.name !== 'photo.jpg' || form.photo.type !== 'image/jpeg') return 'not the cut-out photo';
    const last = drawn.at(-1);
    if (last.size !== 800 || !near(last.width, 1200) || !near(last.height, 800) || !near(last.angle, Math.PI / 2)) return JSON.stringify(last);
    requests.at(-1).answer(200, { saved: true, picture: 'https://img.test/new.jpg' });
    await tick();
    if (isOpen() || $('said').hidden || $('label').textContent !== 'Change photo') return 'not said';
    if (!$('mine').querySelector('img')?.src.startsWith('blob:') || !$('nav').querySelector('img')?.src.startsWith('blob:')) return 'the old face stayed';
    if (revoked.includes($('mine').querySelector('img').src)) return 'the new face was let go';
});

await check('a photo this browser can not read is sent whole, after saying so', async () => {
    await choose(false, 'me.heic');
    if (!isOpen() || !$('stage').hidden || !$('tools').hidden || $('unreadable').hidden || !$('said').hidden) return 'not said';
    $('save').click();
    await tick();
    if (requests.at(-1).form.photo.name !== 'me.heic') return 'not the original';
    requests.at(-1).answer(200, { saved: true, picture: 'https://img.test/new.jpg' });
    await tick();
    if ($('mine').querySelector('img')?.src !== 'https://img.test/new.jpg') return 'the old face stayed';
});

await check('Cancel sends nothing', async () => {
    const before = requests.length;
    await choose();
    Modal.getInstance($('dialog')).hide();
    await tick();
    if (requests.length !== before || $('picture').hasAttribute('src')) return 'kept or sent';
    if (heard !== 0) return 'the form heard of it';
});

process.stdout.write(JSON.stringify({ scenarios }));
process.exit(0);
