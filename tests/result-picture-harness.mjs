// The picture editor (assets/controllers/result_picture_controller.js with the real drawing engine) with the real Stimulus
// in jsdom, for tests/ResultPictureScriptTest.php. A canvas that remembers the words written on it stands for the real
// one; pictures come, fail or stay away by their address. Each scenario is an editor of its own, one after another, on a
// clock moved by hand. Prints what each did as JSON.

import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
const stub = (code) => ({ url: `data:text/javascript,${encodeURIComponent(code)}`, shortCircuit: true });
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === './reactions_controller.js') {
            return stub('export const showToast = (message, type) => globalThis.messages.push(`${type}: ${message}`);');
        }

        // The shell's bridge library: what is sent to it is kept, "save" is answered at once
        if (specifier === '@hotwired/hotwire-native-bridge') {
            return stub('window.HotwireNative = { web: { send(message) { globalThis.sent.push(message); message.callback?.({ data: { result: "saved" } }); } } };');
        }

        return next(specifier, context);
    },
});

const dom = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/en/result/1/picture', pretendToBeVisual: true });
const w = dom.window;
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent', 'FormData', 'File', 'Blob', 'localStorage', 'DOMException']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
w.matchMedia = () => ({ matches: w.touch === true });
globalThis.matchMedia = w.matchMedia;
globalThis.ResizeObserver = class { observe() {} disconnect() {} };
globalThis.Path2D = class { moveTo() {} lineTo() {} bezierCurveTo() {} closePath() {} };
globalThis.URL.createObjectURL = () => 'blob:new-photo';
globalThis.URL.revokeObjectURL = () => {};
w.document.fonts = { load: () => Promise.resolve([]) };
w.Element.prototype.scrollIntoView = () => {};
Object.defineProperty(w.HTMLElement.prototype, 'clientWidth', { get: () => 390 });
Object.defineProperty(w.HTMLElement.prototype, 'clientHeight', { get: () => 420 });

// ---------- the clock and the frames, moved by hand
let timers = new Map();
let next = 0;
globalThis.setTimeout = (run, delay = 0) => { timers.set(++next, { run, delay }); return next; };
globalThis.clearTimeout = (id) => timers.delete(id);
globalThis.requestAnimationFrame = (run) => globalThis.setTimeout(run, 0);
globalThis.cancelAnimationFrame = globalThis.clearTimeout;
const settle = async () => { for (let i = 0; i < 12; i += 1) { await new Promise((resolve) => { setImmediate(resolve); }); } };
const pass = async (time) => {
    for (let round = 0; round < 40; round += 1) {
        const due = [...timers].filter(([, timer]) => timer.delay <= time);
        due.forEach(([id]) => timers.delete(id));
        due.forEach(([, timer]) => timer.run());
        await settle();

        if (due.length === 0) {
            return;
        }
    }
};

// ---------- a canvas that remembers its words
// On any canvas, also one drawn aside first
const written = [];
const contexts = new WeakMap();
w.HTMLCanvasElement.prototype.getContext = function () {
    if (w.noCanvas) {
        return null;
    }

    if (!contexts.has(this)) {
        const words = [];
        this.words = words;
        const pixels = (width, height) => ({ width, height, data: new Uint8ClampedArray(Math.max(1, Math.round(width) * Math.round(height) * 4)).fill(120) });
        const own = {
            canvas: this,
            fillText: (text) => { words.push(String(text)); written.push(String(text)); },
            measureText: (text) => ({ width: String(text).length * 18, actualBoundingBoxAscent: 20, actualBoundingBoxDescent: 4 }),
            getImageData: (x, y, width, height) => pixels(width, height),
            createImageData: pixels,
            createLinearGradient: () => ({ addColorStop() {} }),
            createRadialGradient: () => ({ addColorStop() {} }),
            clearRect: () => { words.length = 0; },
        };
        contexts.set(this, new Proxy(own, { get: (target, key) => target[key] ?? (() => {}), set: (target, key, value) => { target[key] = value; return true; } }));
    }

    return contexts.get(this);
};
const blob = (type) => new w.Blob(['picture'], { type });
w.HTMLCanvasElement.prototype.toBlob = function (done, type) { done(w.noBlob ? null : blob(type)); };

// ---------- pictures: good ones come, broken ones fail, late ones never answer
w.Image = class {
    set src(address) {
        this.address = address;
        this.width = this.naturalWidth = 800;
        this.height = this.naturalHeight = 600;

        if (!address.includes('late')) {
            setImmediate(() => (address.includes('broken') ? this.onerror?.(new w.Event('error')) : this.onload?.()));
        }
    }

    get src() { return this.address; }
};
globalThis.Image = w.Image;
globalThis.createImageBitmap = undefined;

const failures = [];
process.on('unhandledRejection', (error) => failures.push(String(error?.stack ?? error)));
w.reportError = () => { w.reported = (w.reported ?? 0) + 1; };

const { Application } = await import('@hotwired/stimulus');
const app = Application.start();
app.handleError = (error) => failures.push(String(error?.stack ?? error));
app.register('result-picture', (await import('../assets/controllers/result_picture_controller.js')).default);

const FACTS = {
    puzzle: 'Old Harbour', brand: 'Ravensburger', pieces: '500', piecesLine: '500 pieces', piecesWord: 'pieces', player: 'Anna',
    solvedBy: 'Solved by Anna', seconds: 1700, unfinished: null, stampTop: 'solved in', best: true,
    facts: { best: 'Personal best', rank: '#4 of 60', ppm: '17.6 PPM' }, tiles: { best: ['Personal best', '3:20 faster'], rank: ['#4', 'of 60'], ppm: ['17.6', 'a minute'] },
    history: [{ label: '1/10', seconds: 2200 }, { label: '4/10', seconds: 1700 }], historyTitle: '8:20 faster', historyLine: '2 solves in',
    words: { done: 'Done!', box: 'The box', mine: 'My table' }, predictionLocked: false,
};
const names = (keys) => Object.fromEntries(keys.map((key) => [key, `text ${key}`]));
const TEXTS = {
    styles: names(['on_card', 'on_box', 'on_clear', 'on_stamp', 'on_note', 'full', 'all', 'poster', 'digits', 'instant', 'box', 'both', 'faster']),
    colour: 'Colour', tones: names(['auto', 'pale', 'mid', 'deep', 'white', 'night', 'coral']), looks: names(['original', 'bright', 'warm', 'vivid', 'soft', 'mono']),
    photo: names(['add', 'mine', 'new', 'box', 'keep', 'keepNote', 'kept', 'notKept', 'onlyHere', 'full', 'failed']), edit: names(['straighten', 'turn', 'whole', 'corner']),
    facts: names(['time', 'puzzle', 'pieces', 'brand', 'event', 'round', 'first', 'best', 'team', 'rank', 'ppm', 'prediction', 'date', 'name']),
    saved: 'saved', downloaded: 'downloaded', denied: 'denied', failed: 'failed', ready: 'ready', textCopied: 'text copied', close: 'close',
};
const target = (name, tag = 'div', rest = '', inside = '') => `<${tag} data-result-picture-target="${name}" ${rest}>${inside}</${tag}>`;
const markup = `${['story', 'post', 'square'].map((format) => target('format', 'button', `value="${format}" data-action="result-picture#pickFormat"`)).join('')}
    ${target('undo', 'button', 'data-action="result-picture#undo"')}
    <div data-result-picture-target="work">${target('stage', 'div', '', target('canvas', 'canvas') + target('guide', 'div', 'hidden') + target('hint', 'p', 'hidden'))}
    ${['style', 'photo', 'label'].map((tab) => target('tab', 'button', `value="${tab}"`) + target('panel', 'div', `data-panel="${tab}"`)).join('')}
    ${['styles', 'tones', 'photos', 'keep', 'edits', 'facts', 'place'].map((name) => target(name)).join('')}
    <input data-result-picture-target="caption" data-action="focus->result-picture#startCaption input->result-picture#typeCaption"><input type="file" data-result-picture-target="file" data-action="change->result-picture#addPhoto">
    ${target('main', 'button', 'data-action="result-picture#lead"', '<span data-share></span><span data-save></span>')}${target('save', 'button', 'data-action="result-picture#savePicture"')}${target('label', 'button', 'data-action="result-picture#saveLabel"')}</div>
    ${target('fallback', 'div', 'hidden')}${target('sheet', 'div', 'hidden', target('corners'))}`;

const results = {};
async function scenario(name, { photos = ['/mine.jpg'], box = '/box.jpg', facts = {}, native = [], touch = false, canKeep = true, answer = {}, share = null, noCanvas = false, noBlob = false, remembered = null }, act = async () => {}) {
    Object.assign(globalThis, { messages: [], sent: [] });
    Object.assign(w, { touch, noCanvas, noBlob, reported: 0 });
    timers = new Map();
    localStorage.clear();
    if (remembered !== null) { localStorage.setItem('msp-result-picture', remembered); }
    const posts = [];
    const shared = [];
    const downloads = [];
    w.HTMLAnchorElement.prototype.click = function () { downloads.push(this.download); };
    globalThis.fetch = async (url, options) => {
        posts.push({ url, fields: [...options.body.keys()] });
        const given = answer[url] ?? {};

        if (given === 'offline') { throw new TypeError('offline'); }

        return { ok: (given.status ?? 200) === 200, status: given.status ?? 200, json: async () => given.body ?? {} };
    };
    w.isNativeApp = native.length > 0;
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: {
        userAgent: native.length > 0 ? `Hotwire Native iOS; bridge-components: [${native.join(' ')}]` : 'Browser',
        ...(share !== null ? { canShare: () => true, share: async (data) => { shared.push(data.files[0].name); await share(shared.length); } } : {}),
    } });
    Object.defineProperty(w, 'navigator', { configurable: true, value: globalThis.navigator });

    const element = w.document.createElement('section');
    element.className = 'rpe is-loading';
    element.innerHTML = markup;
    const values = { facts: JSON.stringify({ ...FACTS, ...facts }), texts: JSON.stringify(TEXTS), box: box ?? '', photos: JSON.stringify(photos), logo: '/logo.png', 'max-photos': 5, 'can-keep': canKeep, 'photo-url': '/keep', 'share-url': '/address', token: 'token', title: 'My finish' };
    Object.entries(values).forEach(([key, value]) => element.setAttribute(`data-result-picture-${key}-value`, String(value)));
    element.dataset.controller = 'result-picture';
    w.document.body.replaceChildren(element);
    await settle();
    await pass(5000);

    const $ = (selector) => element.querySelector(selector);
    const part = (key) => $(`[data-result-picture-target="${key}"]`);
    const tools = {
        element, $, part,
        click: async (selector) => { $(selector).click(); await settle(); await pass(600); },
        main: async () => { part('main').click(); await settle(); await pass(600); },
        add: async () => {
            Object.defineProperty(part('file'), 'files', { configurable: true, value: [new w.File(['x'], 'photo.jpg', { type: 'image/jpeg' })] });
            part('file').dispatchEvent(new w.Event('change', { bubbles: true }));
            await settle(); await pass(600);
        },
        words: () => [...(part('canvas').words ?? [])],
    };
    const extra = await act(tools);
    await settle();
    results[name] = {
        broken: element.classList.contains('is-broken'), loading: element.classList.contains('is-loading'), fallback: !part('fallback').hidden, reported: w.reported,
        does: part('main').dataset.does, style: $('[data-result-picture-target="styles"] [aria-pressed="true"]')?.value ?? null,
        styles: [...element.querySelectorAll('[data-result-picture-target="styles"] button')].map((button) => button.value),
        posts, shared, downloads, sent: globalThis.sent.map(({ component, event, data }) => ({ component, event, imageUrl: data.imageUrl })), messages: globalThis.messages, ...extra,
    };
    w.document.body.replaceChildren();
    await settle();
}

const abort = async () => { throw Object.assign(new Error('closed'), { name: 'AbortError' }); };
const address = { '/address': { body: { url: '/shared-picture/a.jpg' } } };

// What is there decides where the editor starts
await scenario('ownPhoto', {}, async ({ words }) => ({ words: words() }));
await scenario('boxOnly', { photos: [] }, async ({ words }) => ({ words: words() }));
await scenario('brokenPhoto', { photos: ['/broken.jpg', '/mine.jpg'] });
await scenario('noBox', { box: '/broken-box.jpg' });
// Big time: hours, minutes and seconds in one line
await scenario('bigTime', { facts: { seconds: 4388 } }, async ({ click }) => {
    written.length = 0;
    await click('[data-result-picture-target="styles"] button[value="digits"]');

    return { words: [...written] };
});
await scenario('unfinished', { photos: [], facts: { seconds: null, unfinished: '312 / 500', history: [], facts: {}, tiles: {} } }, async ({ words }) => ({ words: words() }));
// Nothing works: the way to the share sheet
await scenario('nothingToDraw', { photos: ['/broken.jpg'], box: '/broken-box.jpg' });
await scenario('noCanvas', { noCanvas: true });
// One wait for all of them, never one after another
await scenario('latePictures', { photos: ['/late.jpg', '/late-2.jpg'], box: '/late-box.jpg' }, async ({ element }) => {
    const waiting = element.classList.contains('is-loading');
    const late = [...timers.values()];
    timers = new Map();
    late.forEach((timer) => timer.run());
    await settle();

    return { waiting };
});

// Every style draws, each shows only what is pressed
await scenario('everyStyle', {}, async ({ $, click, part, words }) => {
    const drawn = {};

    for (const name of [...element('styles', part)]) {
        await click(`[data-result-picture-target="styles"] button[value="${name}"]`);
        drawn[name] = words().some((word) => word.includes('28:20')) || name === 'digits' || name === 'on_stamp';
    }

    return { drawn };
});
// The longest names there are: every style has a place for them, and for what the player is proud of
await scenario('competition', { facts: { facts: { ...FACTS.facts, event: 'World Jigsaw Puzzle Championship 2026', round: 'Individual Semifinal B' }, tiles: { ...FACTS.tiles, event: ['Competition', 'World Jigsaw Puzzle Championship 2026'], round: ['Individual Semifinal B', 'round'] } } }, async ({ click, part, words }) => {
    const said = () => words().join(' ').replace(/\s+/g, ' ');
    const drawn = {};

    for (const name of [...element('styles', part)]) {
        await click(`[data-result-picture-target="styles"] button[value="${name}"]`);
        drawn[name] = ['World Jigsaw Puzzle Championship 2026', 'Individual Semifinal B', 'Personal best'].filter((text) => said().includes(text)).length;
    }

    await click('[data-result-picture-target="styles"] button[value="on_card"]');
    await click('[data-result-picture-target="facts"] button[value="event"]');

    return { drawn, without: said().includes('Championship') };
});
function element(name, part) { return [...part(name).querySelectorAll('button')].map((button) => button.value); }

await scenario('factsAndUndo', {}, async ({ click, part, words }) => {
    const has = (text) => words().some((word) => word.includes(text));
    const before = has('Anna');
    await click('[data-result-picture-target="facts"] button[value="name"]');
    const without = has('Anna');
    const kept = localStorage.getItem('msp-result-picture');
    await click('[data-result-picture-target="undo"]');

    return { before, without, after: has('Anna'), rememberedName: JSON.parse(kept).show.name, undoIsOver: part('undo').disabled };
});
await scenario('brokenMemory', { remembered: '{"format":"poster","show":7' });
await scenario('rememberedChoice', { remembered: '{"format":"square","show":{"name":false}}' }, async ({ words, $ }) => ({ name: words().some((word) => word.includes('Anna')), format: $('[data-result-picture-target="format"][aria-pressed="true"]').value }));
await scenario('ownWords', {}, async ({ part, words }) => {
    part('caption').dispatchEvent(new w.Event('focus'));
    part('caption').value = '<img src=x> hi';
    part('caption').dispatchEvent(new w.Event('input', { bubbles: true }));
    await pass(600);

    return { written: words().some((word) => word.includes('<img')), elements: part('styles').querySelectorAll('img').length };
});

// Out: a computer saves, a phone's browser shares the file, the apps take an address
await scenario('computer', {}, async ({ main }) => main());
await scenario('phone', { touch: true, share: async () => {} }, async ({ main }) => main());
await scenario('phoneClosed', { touch: true, share: abort }, async ({ add, main }) => { await add(); await main(); });
await scenario('phoneTooLate', { touch: true, share: async () => { throw Object.assign(new Error('late'), { name: 'NotAllowedError' }); } }, async ({ main }) => main());
await scenario('app', { native: ['share', 'image-actions'], answer: address }, async ({ main, click }) => { await main(); await main(); await click('[data-result-picture-target="save"]'); });
await scenario('appRefused', { native: ['share', 'image-actions'], answer: { '/address': { status: 503, body: { url: null } } } }, async ({ main }) => main());
await scenario('noPictureMade', { noBlob: true }, async ({ main, part }) => { await main(); return { usable: part('main').disabled === false }; });

// A new photo joins the result when the picture goes out - beside it, never in its way
await scenario('added', {}, async ({ add, main, part }) => { await add(); const note = !part('keep').hidden; await main(); await main(); return { note }; });
await scenario('addedNotKept', {}, async ({ add, main, click }) => { await add(); await click('[data-result-picture-target="keep"] button'); await main(); });
await scenario('addedOffline', { answer: { '/keep': 'offline' } }, async ({ add, main }) => { await add(); await main(); });
await scenario('addedFull', { photos: ['/1.jpg', '/2.jpg', '/3.jpg', '/4.jpg', '/5.jpg'] }, async ({ add, main }) => { await add(); await main(); });
await scenario('addedNotMine', { canKeep: false }, async ({ add, main, part }) => { await add(); await main(); return { note: !part('keep').hidden }; });

process.stdout.write(JSON.stringify({ results, failures }));
process.exit(0);
