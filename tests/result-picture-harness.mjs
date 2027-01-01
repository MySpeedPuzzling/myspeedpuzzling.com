// The picture editor (assets/controllers/result_picture_controller.js with the real drawing engine) with the real Stimulus
// in jsdom, for tests/ResultPictureScriptTest.php. A canvas that remembers the words written on it stands for the real
// one; pictures come, fail or stay away by their address. Each scenario is an editor of its own, one after another, on a
// clock moved by hand. Prints what each did as JSON.

import { createRequire, registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { pictureShell } from './picture-share-shell.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
const stub = (code) => ({ url: `data:text/javascript,${encodeURIComponent(code)}`, shortCircuit: true });
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '../floating_message.js') {
            return stub('export const say = (message, type = "success") => globalThis.messages.push(`${type}: ${message}`);');
        }

        // The shell's bridge library: what is sent to it is kept, "save" is answered with `shellSays`, at once or when the test says so
        if (specifier === '@hotwired/hotwire-native-bridge') {
            return stub('window.HotwireNative = { web: { send(message) { if (message.component === "picture-share") { globalThis.shell.receive(message); return "picture"; } globalThis.sent.push(message); const reply = () => message.callback?.({ data: { result: globalThis.shellSays } }); if (globalThis.shellWaits) { globalThis.shellReplies = reply; } else { reply(); } } } };');
        }

        return next(specifier, context);
    },
});

const dom = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/en/result/1/picture', pretendToBeVisual: true });
const w = dom.window;
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent', 'FormData', 'File', 'Blob', 'localStorage', 'DOMException', 'FileReader']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
w.matchMedia = () => ({ matches: w.touch === true });
globalThis.matchMedia = w.matchMedia;
globalThis.ResizeObserver = class { observe() {} disconnect() {} };
globalThis.Path2D = class { moveTo() {} lineTo() {} bezierCurveTo() {} closePath() {} };
let objects = 0;
globalThis.URL.createObjectURL = (file) => `blob:${++objects}-${file?.name ?? ''}`;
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

// ---------- made-up photos with a calm foot, as pixels: a table, and puzzles that only look like one
const scene = (colour) => (n) => {
    const data = new Uint8ClampedArray(n * n * 4).fill(255);
    for (let y = 0; y < n; y += 1) {
        for (let x = 0; x < n; x += 1) { data.set(colour(x / n, y / n, x, y), (y * n + x) * 4); }
    }

    return { width: n, height: n, data };
};
// Something of every colour, then the foot
const busy = (x, y) => [(x * 37 + y * 91) % 200, (x * 53 + y * 17) % 200, (x * 11 + y * 71) % 200];
const onTable = (table, { left = 0.06, right = 0.94, end = () => 0.7 } = {}) => scene((u, v, x, y) => (u > left && u < right && v > 0.08 && v < end(u) ? busy(x, y) : table(x, y, v)));
const grey = (x, y, v) => [150 + v * 12, 165 + v * 12, 172 + v * 12];
// Wood: lines of the grain one way, through the whole photo and so also beside the puzzle; darker towards one side
const wood = (along) => (x, y) => {
    const line = along ? y : x;
    const tone = (Math.sin(line * 0.9) + Math.sin(line * 2.3 + 1)) * 7 + (line % 23 === 0 ? -16 : 0) - x * 0.08 + ((x * 7 + y * 13) % 5);

    return [168 + tone, 120 + tone, 78 + tone];
};
const SCENES = {
    wood: onTable(wood(true), { end: (u) => 0.69 + u * 0.02 }),
    woodTurned: onTable(wood(false)),
    // The same boards, but cut into pieces: a puzzle that fills the photo
    woodInPieces: onTable((x, y) => wood(true)(x, y).map((v) => v - (x % 8 === 0 || y % 8 === 0 ? 14 : 0))),
    table: onTable(grey),
    crookedTable: onTable(grey, { end: (u) => 0.68 + u * 0.03 }),
    // Cuts of a puzzle: a thin line every few pixels
    snow: scene((u, v, x, y) => (v < 0.66 ? busy(x, y) : [222 - (x % 7 === 0 || y % 7 === 0 ? 9 : 0), 228 - (x % 7 === 0 || y % 7 === 0 ? 9 : 0), 235])),
    smoothSnow: scene((u, v, x, y) => (v < 0.66 ? busy(x, y) : [222, 228, 235])),
    sea: scene((u, v, x, y) => (v < 0.64 ? busy(x, y) : [40, 120 - v * 12, 160])),
    night: onTable(() => [14, 18, 30]),
    glare: onTable(() => [250, 250, 250]),
    hills: onTable(grey, { end: (u) => 0.66 + Math.sin(u * 14) * 0.03 }),
    toTheSide: onTable(grey, { left: 0, right: 0.94 }),
    framed: onTable((x, y) => (x % 8 === 0 || y % 8 === 0 ? [217, 207, 183] : [226, 216, 192])),
};

// ---------- a canvas that remembers its words
// On any canvas, also one drawn aside first
const written = [];
const letterWidth = (text, font = '30px') => String(text).length * Number(/([\d.]+)px/.exec(font)[1]) * 0.55;
const contexts = new WeakMap();
// Where the last pixels of a canvas came from: a filter writes its own
w.HTMLCanvasElement.prototype.getContext = function () {
    if (w.noCanvas) {
        return null;
    }

    if (!contexts.has(this)) {
        const words = [];
        this.words = words;
        const pictures = [];
        this.pictures = pictures;
        const pixels = (width, height) => ({ width, height, data: new Uint8ClampedArray(Math.max(1, Math.round(width) * Math.round(height) * 4)).fill(120) });
        const own = {
            canvas: this,
            fillText: (text) => { words.push(String(text)); written.push(String(text)); },
            measureText: (text) => ({ width: letterWidth(text, own.font), actualBoundingBoxAscent: 20, actualBoundingBoxDescent: 4, actualBoundingBoxLeft: 0, actualBoundingBoxRight: letterWidth(text, own.font) }),
            getImageData: (x, y, width, height) => SCENES[this.address]?.(width) ?? pixels(width, height),
            createImageData: pixels,
            createLinearGradient: () => ({ addColorStop() {} }),
            createRadialGradient: () => ({ addColorStop() {} }),
            clearRect: () => { words.length = 0; pictures.length = 0; },
            putImageData: ({ data }) => { this.filtered = String(data.slice(0, 3)); },
            drawImage: (image, ...at) => { pictures.push({ address: image.address ?? this.address, filtered: image.filtered ?? null, width: at.length === 4 ? at[2] : at[6] }); this.address ??= image.address; },
        };
        contexts.set(this, new Proxy(own, { get: (target, key) => target[key] ?? (() => {}), set: (target, key, value) => { target[key] = value; return true; } }));
    }

    return contexts.get(this);
};
const blob = (type) => new w.Blob(['picture'], { type });
w.HTMLCanvasElement.prototype.toBlob = function (done, type) { done(w.noBlob ? null : blob(type)); };

// ---------- pictures: good ones come, broken ones fail, late ones never answer
const asked = [];
// Late ones answer after all
let answers = false;
let [open, mostOpen] = [0, 0];
w.Image = class {
    set src(address) {
        asked.push(address);
        this.address = address;
        mostOpen = Math.max(mostOpen, open += 1);
        this.width = this.naturalWidth = 800;
        this.height = this.naturalHeight = 600;

        if (answers || !address.includes('late')) {
            const answer = (run, ticks = address.includes('slower') ? 400 : address.includes('slow') ? 60 : 0) => setImmediate(() => (ticks > 0 ? answer(run, ticks - 1) : run()));
            answer(() => { open -= 1; });
            answer(() => (address.includes('broken') ? this.onerror?.(new w.Event('error')) : this.onload?.()));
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
    puzzle: 'Old Harbour', brand: 'Ravensburger', pieces: '500', piecesLine: '500 pieces', piecesWord: 'pieces', player: 'Anna', address: '/@anna',
    solvedBy: 'Solved by Anna', seconds: 1700, unfinished: null, stampTop: 'solved in', best: true,
    facts: { best: 'Personal best', rank: '#4 of 60', ppm: '17.6 PPM' }, tiles: { best: ['Personal best', '3:20 faster'], rank: ['#4', 'of 60'], ppm: ['17.6', 'a minute'] },
    history: [{ label: '1/10', seconds: 2200 }, { label: '4/10', seconds: 1700 }], historyTitle: '8:20 faster', historyLine: '2 solves in',
    words: { done: 'Done!', box: 'The box', mine: 'My table' }, news: { name: 'The Puzzle News', headline: 'Old Harbour: solved!' }, predictionLocked: false,
};
const names = (keys) => Object.fromEntries(keys.map((key) => [key, `text ${key}`]));
const TEXTS = {
    styles: names(['on_card', 'on_box', 'on_clear', 'on_stamp', 'on_note', 'full', 'all', 'poster', 'digits', 'instant', 'box', 'both', 'faster', 'on_bib', 'on_sticker', 'news', 'letter', 'timer', 'mosaic']),
    strip: names(['photo', 'box', 'whole']), colour: 'Colour', tones: names(['auto', 'pale', 'second', 'mid', 'deep', 'sand', 'white', 'night', 'coral']), types: names(['modern', 'tall', 'serif', 'hand']), looks: names(['original', 'bright', 'warm', 'cool', 'vivid', 'soft', 'retro', 'mono']),
    photo: { ...names(['add', 'mine', 'new', 'box', 'keep', 'kept', 'notKept', 'onlyHere', 'full', 'failed', 'notKeptSome', 'failedSome', 'leftOut', 'onlyFirst', 'together']), joins: [1, 2, 3, 4, 5].map((count) => `joins ${count}`), keptMany: [1, 2, 3, 4, 5].map((count) => `kept ${count}`) }, edit: names(['straighten', 'turn', 'whole', 'corner']),
    facts: names(['time', 'puzzle', 'pieces', 'brand', 'event', 'round', 'first', 'best', 'team', 'rank', 'ppm', 'prediction', 'date', 'name']),
    saved: 'saved', downloaded: 'downloaded', denied: 'denied', failed: 'failed', ready: 'ready', textCopied: 'text copied', close: 'close',
};
const target = (name, tag = 'div', rest = '', inside = '') => `<${tag} data-result-picture-target="${name}" ${rest}>${inside}</${tag}>`;
const markup = `${['story', 'post', 'square'].map((format) => target('format', 'button', `value="${format}" data-action="result-picture#pickFormat"`)).join('')}
    ${target('undo', 'button', 'data-action="result-picture#undo"')}
    <div data-result-picture-target="work">${target('stage', 'div', '', target('canvas', 'canvas') + target('guide', 'div', 'hidden') + target('hint', 'p', 'hidden'))}
    ${['style', 'photo', 'label'].map((tab) => target('tab', 'button', `value="${tab}"`) + target('panel', 'div', `data-panel="${tab}"`)).join('')}
    ${['styles', 'tones', 'photos', 'keep', 'edits', 'facts', 'place'].map((name) => target(name)).join('')}
    ${target('joins', 'button', 'hidden data-action="result-picture#showJoining"', '<span></span>')}
    <input data-result-picture-target="caption" data-action="focus->result-picture#startCaption input->result-picture#typeCaption"><input type="file" data-result-picture-target="file" data-action="change->result-picture#addPhotos" multiple>
    <div class="is-untold" data-result-picture-target="actions">${target('main', 'button', 'data-action="result-picture#lead"', '<span data-share></span><span data-save></span>')}${target('save', 'button', 'data-action="result-picture#savePicture"')}${target('story', 'button', 'hidden data-action="result-picture#shareStory"')}${target('label', 'button', 'data-action="result-picture#saveLabel"')}</div></div>
    ${target('fallback', 'div', 'hidden')}${target('sheet', 'div', 'hidden', target('corners'))}`;

const results = {};
async function scenario(name, { photos = ['/mine.jpg'], box = '/box.jpg', facts = {}, native = [], touch = false, canKeep = true, answer = {}, share = null, noCanvas = false, noBlob = false, remembered = null, android = false, shell = null, storyApp = '' }, act = async () => {}) {
    Object.assign(globalThis, { messages: [], sent: [], shell });
    Object.assign(w, { touch, noCanvas, noBlob, reported: 0 });
    timers = new Map();
    localStorage.clear();
    asked.length = 0;
    if (remembered !== null) { localStorage.setItem('msp-result-picture', remembered); }
    const posts = [];
    const shared = [];
    const downloads = [];
    w.HTMLAnchorElement.prototype.click = function () { downloads.push(this.download); };
    const tokens = [];
    let [sending, mostSending] = [0, 0];
    globalThis.fetch = async (url, options) => {
        // Is the picture's address still good?
        if (options.method === 'HEAD') {
            if (answer.head === 'offline') { throw new TypeError('offline'); }

            return { ok: (answer.head ?? 200) === 200 };
        }

        posts.push({ url, fields: [...options.body.keys()] });
        tokens.push(options.body.get('photo_token'));
        // Some answers depend on how many were asked for before
        const given = (Array.isArray(answer[url]) ? answer[url][posts.length - 1] : answer[url]) ?? {};
        mostSending = Math.max(mostSending, sending += 1);
        for (let tick = 0; tick < 8; tick += 1) { await new Promise((resolve) => { setImmediate(resolve); }); }
        sending -= 1;

        if (given === 'offline') { throw new TypeError('offline'); }

        return { ok: (given.status ?? 200) === 200, status: given.status ?? 200, json: async () => given.body ?? {} };
    };
    w.isNativeApp = native.length > 0;
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: {
        userAgent: native.length > 0 ? `Hotwire Native ${android ? 'Android' : 'iOS'}; bridge-components: [${native.join(' ')}]` : 'Browser',
        ...(share !== null ? { canShare: () => true, share: async (data) => { shared.push(data.files[0].name); await share(shared.length); } } : {}),
    } });
    Object.defineProperty(w, 'navigator', { configurable: true, value: globalThis.navigator });

    const element = w.document.createElement('section');
    element.className = 'rpe is-loading';
    element.innerHTML = markup;
    const values = { facts: JSON.stringify({ ...FACTS, ...facts }), texts: JSON.stringify(TEXTS), box: box ?? '', photos: JSON.stringify(photos), logo: '/logo.png', 'max-photos': 5, 'can-keep': canKeep, 'photo-url': '/keep', 'share-url': '/address', token: 'token', title: 'My finish', 'story-app': storyApp };
    Object.entries(values).forEach(([key, value]) => element.setAttribute(`data-result-picture-${key}-value`, String(value)));
    element.dataset.controller = 'result-picture';
    w.document.body.replaceChildren(element);
    await settle();
    // The row of buttons: is it told, what the main one does, the small ones that are there. And the format the page stands in
    const row = () => ({
        loading: element.classList.contains('is-loading'),
        told: !element.querySelector('[data-result-picture-target="actions"]').classList.contains('is-untold'),
        does: element.querySelector('[data-result-picture-target="main"]').dataset.does,
        small: ['save', 'story', 'label'].filter((name) => !element.querySelector(`[data-result-picture-target="${name}"]`).hidden),
        format: element.querySelector('[data-result-picture-target="format"][aria-pressed="true"]')?.value,
        shape: Number(element.style.getPropertyValue('--rpe-shape')),
    });
    const opening = row();
    await pass(5000);

    // Kept for the time after the page was left
    const editor = app.getControllerForElementAndIdentifier(element, 'result-picture');
    const $ = (selector) => element.querySelector(selector);
    const part = (key) => $(`[data-result-picture-target="${key}"]`);
    const tools = {
        element, $, part,
        click: async (selector) => { $(selector).click(); await settle(); await pass(600); },
        main: async () => { part('main').click(); await settle(); await pass(600); },
        pick: (...names) => {
            Object.defineProperty(part('file'), 'files', { configurable: true, value: names.map((name) => new w.File(['x'], `${name}.jpg`, { type: 'image/jpeg' })) });
            part('file').dispatchEvent(new w.Event('change', { bubbles: true }));
        },
        add: async (...names) => {
            tools.pick(...(names.length > 0 ? names : ['photo']));
            await settle(); await pass(600);
        },
        // The photos in the strip as they were picked: + joins the result, - does not, ! is in it, the one in hand in brackets
        strip: () => [...part('photos').querySelectorAll('button.rpe-thumb')].filter(({ value }) => /^(blob:|\/)/.test(value)).map((button) => {
            const tick = button.parentElement.querySelector('.rpe-tick');
            const sign = button.parentElement.querySelector('.is-kept') ? '!' : { true: '+', false: '-' }[tick?.getAttribute('aria-pressed')] ?? '';
            const name = `${button.value.replace(/^blob:\d+-|\.jpg$/g, '')}${sign}`;

            return button.getAttribute('aria-pressed') === 'true' ? `[${name}]` : name;
        }),
        joins: () => (part('joins').hidden ? null : part('joins').textContent),
        tick: async (name) => { part('photos').querySelector(`.rpe-tick[value$="-${name}.jpg"]`).click(); await settle(); },
        // What was sent, by the names
        sentPhotos: () => {
            const { added } = editor;

            return tokens.filter(Boolean).map((token) => added.find((photo) => photo.token === token)?.file.name.replace('.jpg', ''));
        },
        mostSending: () => mostSending,
        words: () => [...(part('canvas').words ?? [])],
    };
    const extra = await act(tools);
    await settle();
    results[name] = {
        broken: element.classList.contains('is-broken'), loading: element.classList.contains('is-loading'), fallback: !part('fallback').hidden, reported: w.reported,
        does: part('main').dataset.does, style: $('[data-result-picture-target="styles"] [aria-pressed="true"]')?.value ?? null,
        styles: [...element.querySelectorAll('[data-result-picture-target="styles"] button')].map((button) => button.value),
        opening, opened: row(), posts, shared, downloads, sent: globalThis.sent.map(({ component, event, data }) => ({ component, event, imageUrl: data.imageUrl })), messages: globalThis.messages, ...extra,
    };
    w.document.body.replaceChildren();
    await settle();
}

globalThis.getComputedStyle = w.getComputedStyle.bind(w);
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
await scenario('everyStyle', { photos: ['/mine.jpg', '/mine-2.jpg'] }, async ({ $, click, part, words }) => {
    const drawn = {};

    for (const name of [...element('styles', part)]) {
        await click(`[data-result-picture-target="styles"] button[value="${name}"]`);
        drawn[name] = words().some((word) => word.includes('28:20')) || ['digits', 'on_stamp', 'timer'].includes(name);
    }

    return { drawn };
});
// The strip: two groups with their own words, what most people want first
await scenario('strip', { photos: ['/mine.jpg', '/mine-2.jpg'] }, async ({ part, click }) => {
    const groups = () => [...part('styles').querySelectorAll('[role="group"]')].map((group) => [group.getAttribute('aria-label'), [...group.querySelectorAll('button')].map((button) => button.value)]);
    const own = groups();
    await click('[data-result-picture-target="photos"] button[value="box"]');

    return { own, box: groups().map(([title]) => title) };
});
// The longest names there are: every style has a place for them, and for what the player is proud of
await scenario('competition', { facts: { facts: { ...FACTS.facts, event: 'The Grand Harbour Puzzle Weekend 2026', round: 'Individual Semifinal B' }, tiles: { ...FACTS.tiles, event: ['Competition', 'The Grand Harbour Puzzle Weekend 2026'], round: ['Individual Semifinal B', 'round'] } } }, async ({ click, part, words }) => {
    const said = () => words().join(' ').replace(/\s+/g, ' ');
    const drawn = {};

    for (const name of [...element('styles', part)]) {
        await click(`[data-result-picture-target="styles"] button[value="${name}"]`);
        drawn[name] = ['The Grand Harbour Puzzle Weekend 2026', 'Individual Semifinal B', 'Personal best'].filter((text) => said().includes(text)).length;
    }

    await click('[data-result-picture-target="styles"] button[value="on_card"]');
    await click('[data-result-picture-target="facts"] button[value="event"]');

    return { drawn, without: said().includes('Grand Harbour') };
});
// Colour and letters belong to the picture in hand: the next style starts with its own
await scenario('letters', {}, async ({ click, part }) => {
    const pressed = () => [...part('tones').querySelectorAll('[aria-pressed="true"]')].map((button) => button.value);
    await click('[data-result-picture-target="styles"] button[value="on_sticker"]');
    const start = pressed();
    await click('[data-result-picture-target="tones"] button[value="night"]');
    await click('[data-result-picture-target="tones"] button[value="tall"]');
    const chosen = pressed();
    await click('[data-result-picture-target="styles"] button[value="news"]');
    const next = pressed();
    await click('[data-result-picture-target="undo"]');

    return { start, chosen, next, undone: pressed(), looks: part('edits').querySelectorAll('canvas').length };
});
// The photos together need more than one, whenever the second one comes; from photo to photo the style stays
await scenario('onePhoto', {}, async ({ add, click, part, $ }) => {
    const has = () => element('styles', part).includes('mosaic');
    const before = has();
    await add();
    const after = has();
    await click('[data-result-picture-target="styles"] button[value="mosaic"]');
    await click('[data-result-picture-target="photos"] button[value="/mine.jpg"]');

    return { before, after, kept: $('[data-result-picture-target="styles"] [aria-pressed="true"]').value };
});
await scenario('brokenSecondPhoto', { photos: ['/mine.jpg', '/broken.jpg'] }, async ({ click }) => click('[data-result-picture-target="styles"] button[value="mosaic"]'));
// The other photos come only for the picture that shows them - then all of them, all with the same filter
await scenario('gallery', { photos: ['/mine.jpg', '/mine-2.jpg', '/mine-3.jpg'] }, async ({ click, part }) => {
    const shown = () => part('canvas').pictures.filter(({ address }) => address?.startsWith('/mine')).map(({ address, filtered }) => [address, filtered]);
    const before = asked.filter((address) => address.startsWith('/mine-')).length;
    await click('[data-result-picture-target="styles"] button[value="mosaic"]');
    const plain = shown();
    await click('[data-result-picture-target="edits"] button[value="mono"]');

    return { before, plain, mono: shown() };
});
// A photo that failed is asked for again by the next tap; nothing goes out in another style than the one that was chosen
await scenario('secondChance', { photos: ['/mine.jpg', '/late-mine.jpg'] }, async ({ click, part, element: editor, $ }) => {
    const style = () => $('[data-result-picture-target="styles"] [aria-pressed="true"]').value;
    const loads = () => editor.classList.contains('is-fetching');
    const tap = async (name) => { $(`[data-result-picture-target="styles"] button[value="${name}"]`).click(); await settle(); };
    // The wait for a picture that does not answer is over
    const giveUpWaiting = async () => { const late = [...timers].filter(([, timer]) => timer.delay === 12000); late.forEach(([id, timer]) => { timers.delete(id); timer.run(); }); await settle(); await pass(600); };
    await tap('on_card');
    await tap('mosaic');
    const signs = [loads()];
    await tap('on_card');
    signs.push(loads());
    await tap('mosaic');
    signs.push(loads());
    part('main').click();
    await settle();
    await giveUpWaiting();
    signs.push(loads());
    const failed = { style: style(), offered: element('styles', part).includes('mosaic') };
    answers = true;
    await click('[data-result-picture-target="styles"] button[value="mosaic"]');
    const again = { style: style(), photos: part('canvas').pictures.filter(({ address }) => address?.includes('mine')).length };
    part('main').click();
    await settle();
    await pass(600);
    answers = false;

    return { signs, failed, again };
});
// Chosen by itself later, a photo that failed among the others is one of them again
await scenario('photoReturns', { photos: ['/mine.jpg', '/mine-2.jpg', '/late-mine.jpg'] }, async ({ click, part }) => {
    const shown = () => part('canvas').pictures.filter(({ address }) => address?.includes('mine')).length;
    part('styles').querySelector('button[value="mosaic"]').click();
    await settle();
    const late = [...timers].filter(([, timer]) => timer.delay === 12000);
    late.forEach(([id, timer]) => { timers.delete(id); timer.run(); });
    await settle();
    await pass(600);
    const before = shown();
    answers = true;
    await click('[data-result-picture-target="photos"] button[value="/late-mine.jpg"]');
    answers = false;

    return { before, after: shown() };
});
// Every filter gives another picture, the first one none
await scenario('filters', {}, async ({ click, part }) => {
    const seen = {};

    for (const name of Object.keys(TEXTS.looks)) {
        await click(`[data-result-picture-target="edits"] button[value="${name}"]`);
        seen[name] = part('canvas').pictures.filter(({ address }) => address === '/mine.jpg').map(({ filtered }) => filtered).find((filtered) => filtered !== null) ?? null;
    }

    return { seen };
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
globalThis.shellSays = 'saved';
await scenario('app', { native: ['share', 'image-actions'], answer: address }, async ({ main, click }) => { await main(); await main(); await click('[data-result-picture-target="save"]'); });
for (const result of ['saved', 'denied', 'failed']) {
    globalThis.shellSays = result;
    await scenario(`app-${result}`, { native: ['share', 'image-actions'], answer: address }, async ({ add, click, strip, sentPhotos }) => { await add('a', 'b'); await click('[data-result-picture-target="save"]'); await settle(); return { sent: sentPhotos(), shown: strip() }; });
    // Gone before the app answers
    globalThis.shellWaits = true;
    await scenario(`appLeft-${result}`, { native: ['share', 'image-actions'], answer: address }, async ({ pick, part, element, sentPhotos }) => {
        pick('a', 'slower-b', 'slower-c');
        await settle(); await settle();
        part('save').click();
        for (let i = 0; i < 6; i += 1) { await settle(); }
        element.remove();
        const opened = () => asked.filter((from) => from.startsWith('blob:') && from.includes('slower')).length;
        const before = { sent: sentPhotos(), opened: opened() };
        globalThis.shellReplies();
        for (let i = 0; i < 90; i += 1) { await settle(); }
        await pass(600);

        return { before: before.sent, stillToCome: before.opened < 2, sent: sentPhotos(), openedAfter: opened() - before.opened };
    });
    globalThis.shellWaits = false;
}
// Closed right after the tap, before the picture has its address (iOS): the photos still join, and the result page hears it
const hide = () => { Object.defineProperty(w.document, 'hidden', { configurable: true, value: true }); w.document.dispatchEvent(new w.Event('visibilitychange')); delete w.document.hidden; };
for (const button of ['main', 'save']) {
    await scenario(`appClosedAtOnce-${button}`, { native: ['share', 'image-actions'], answer: address }, async ({ add, part, sentPhotos }) => {
        await add('a', 'b');
        part(button).click();
        hide();
        for (let i = 0; i < 12; i += 1) { await settle(); }

        return { sent: sentPhotos(), told: JSON.parse(localStorage.getItem('msp-result-photo-joined'))?.address };
    });
}
// On Android the editor and the result page share one WebView: the page goes, the window stays in sight
await scenario('appLeftBeforeAddress', { native: ['share', 'image-actions'], android: true, answer: address }, async ({ add, part, element, sentPhotos }) => {
    await add('a', 'b');
    part('main').click();
    element.remove();
    for (let i = 0; i < 12; i += 1) { await settle(); }

    return { photos: sentPhotos() };
});
// The same picture again: its address is asked for first - the shells say nothing when it is gone
for (const head of [200, 404, 'offline']) {
    await scenario(`appAgain-${head}`, { native: ['share', 'image-actions'], answer: { ...address, head } }, async ({ main }) => { await main(); await main(); });
}
for (const android of [true, false]) {
    await scenario(`appBar-${android ? 'android' : 'ios'}`, { native: ['share'], android }, async ({ element }) => {
        const height = w.innerHeight;
        const at = (innerHeight) => { w.innerHeight = innerHeight; w.dispatchEvent(new w.Event('resize')); return element.classList.contains('is-over-bar'); };
        // The keyboard opens, closes, then the WebView says how high the bar is
        const bar = [element.classList.contains('is-over-bar'), at(height - 300), at(height)];
        element.style.paddingBottom = '24px';

        return { bar: [...bar, at(height)] };
    });
}
// No answer at all: the screen is gone and the bridge with it, or the app stays silent
for (const way of ['hidden', 'silent']) {
    globalThis.shellWaits = true;
    await scenario(`appNoAnswer-${way}`, { native: ['share', 'image-actions'], answer: address }, async ({ add, part, sentPhotos }) => {
        await add('a', 'b');
        part('save').click();
        for (let i = 0; i < 6; i += 1) { await settle(); }
        const before = { sent: sentPhotos(), busy: part('save').disabled };
        if (way === 'hidden') {
            hide();
        } else {
            await pass(30000);
        }
        for (let i = 0; i < 12; i += 1) { await settle(); }

        return { before, sent: sentPhotos(), busy: part('save').disabled };
    });
    globalThis.shellWaits = false;
}
globalThis.shellSays = 'saved';
await scenario('appShared', { native: ['share', 'image-actions'], answer: address }, async ({ add, main, sentPhotos }) => { await add('a', 'b'); await main(); await settle(); return { sent: sentPhotos() }; });
await scenario('appRefused', { native: ['share', 'image-actions'], answer: { '/address': { status: 503, body: { url: null } } } }, async ({ main }) => main());

// An app from 1.2.0 takes the picture itself: no address, and the older ways are still in the same shell
const NEW = ['share', 'image-actions', 'picture-share'];
const direct = async (name, options, act) => {
    const shell = pictureShell(options.says);
    await scenario(`direct-${name}`, { native: NEW, shell, answer: address, ...options }, async (tools) => {
        const value = await act?.(tools, shell);
        await settle();

        return { ...value, asked: shell.asked, photos: tools.sentPhotos(), busy: tools.part('main').disabled, buttons: { save: !tools.part('save').hidden, story: !tools.part('story').hidden } };
    });
};
const shareWithPhotos = async ({ add, main }) => { await add('a', 'b'); await main(); await settle(); };
await direct('completed', {}, async (tools, shell) => { await shareWithPhotos(tools); const open = [tools.sentPhotos(), tools.part('main').disabled]; shell.later[0](); await settle(); await settle(); return { open }; });
await direct('cancelled', { says: { share: ['opened', 'cancelled'] } }, async (tools, shell) => { await shareWithPhotos(tools); shell.later[0](); await settle(); return { shown: tools.strip() }; });
// The phone locked, or a look at another app, while the window is open: only what the app tells counts
for (const told of ['completed', 'cancelled']) {
    await direct(`hidden-${told}`, { says: { share: ['opened', told] } }, async (tools, shell) => {
        await shareWithPhotos(tools);
        hide();
        await settle();
        const hidden = tools.sentPhotos();
        shell.later[0]();
        await settle(); await settle(); await settle();

        return { hidden };
    });
}
await direct('hiddenAndroid', { says: { share: ['opened'], tells: false } }, async (tools) => { await shareWithPhotos(tools); hide(); await settle(); });
await direct('closedAtTheWindow', {}, async (tools) => { await shareWithPhotos(tools); tools.element.remove(); await settle(); await pass(60000); });
// Two ways out right after each other: the second waits for the app's word to the first. Instagram and Share are both windows
const TWO = { storyApp: '123', says: { share: ['opened', 'completed'] } };
const soonAfter = (one, other) => async (tools, shell) => {
    tools.part(one).click();
    tools.part(other).click();
    for (let i = 0; i < 12; i += 1) { await settle(); }

    return { mixed: shell.mixed, free: ['main', 'save', 'story'].every((name) => !tools.part(name).disabled) };
};
await direct('shareThenSave', TWO, soonAfter('main', 'save'));
await direct('saveThenShare', TWO, soonAfter('save', 'main'));
await direct('storyThenSave', TWO, soonAfter('story', 'save'));
await direct('storyThenShare', TWO, soonAfter('story', 'main'));
await direct('shareThenStory', TWO, soonAfter('main', 'story'));
await direct('failedThenSave', { says: { share: ['failed'] } }, soonAfter('main', 'save'));
await direct('silentThenSave', { says: { share: [null] } }, async (tools, shell) => {
    tools.part('main').click();
    tools.part('save').click();
    for (let i = 0; i < 12; i += 1) { await settle(); }
    const before = shell.asked.length;
    await pass(10000);
    for (let i = 0; i < 12; i += 1) { await settle(); }

    return { before, mixed: shell.mixed, free: !tools.part('save').disabled };
});
// The page gone while the app had not answered yet: the next one does not wait for it
await direct('leftWaiting', { says: { share: [null] } }, async ({ part, element }) => { part('main').click(); for (let i = 0; i < 12; i += 1) { await settle(); } element.remove(); await settle(); });
await direct('afterLeft', {}, async ({ main }) => { await main(); for (let i = 0; i < 12; i += 1) { await settle(); } });
await direct('open', {}, async (tools) => { await shareWithPhotos(tools); await pass(60000); });
await direct('android', { android: true, says: { share: ['opened'], tells: false } }, shareWithPhotos);
await direct('shareFailed', { says: { share: ['failed'] } }, shareWithPhotos);
await direct('silent', { says: { share: [null] } }, async ({ add, part }) => { await add('a'); part('main').click(); for (let i = 0; i < 6; i += 1) { await settle(); } await pass(10000); });
for (const result of ['saved', 'denied', 'unsupported']) {
    await direct(result, { says: { save: [result] } }, async ({ add, click }) => { await add('a', 'b'); await click('[data-result-picture-target="save"]'); await settle(); });
}
await direct('refused', { says: { picture: () => 'refused' } }, async ({ main }) => { await main(); return { old: globalThis.sent.map((message) => [message.component, message.event]) }; });
await direct('cannotSave', { says: { can: { saves: false, stories: false } } }, () => {});
await direct('left', {}, async ({ add, part, element }) => { await add('a'); part('main').click(); element.remove(); for (let i = 0; i < 12; i += 1) { await settle(); } });
const formats = async ({ click, part }) => { const seen = {}; for (const format of ['story', 'post', 'square']) { await click(`button[value="${format}"]`); seen[format] = !part('story').hidden; } await click('button[value="story"]'); return { seen }; };
await direct('story', { storyApp: '123' }, async (tools, shell) => {
    const seen = await formats(tools);
    await tools.click('[data-result-picture-target="story"]');
    await tools.click('[data-style="full"], button[value="full"]');
    await tools.click('[data-result-picture-target="story"]');

    return { ...seen, appId: shell.appId };
});
await direct('storyNoApp', {}, formats);
await direct('storyNoInstagram', { storyApp: '123', says: { can: { saves: true, stories: false } } }, formats);
await direct('storyGone', { storyApp: '123', says: { story: ['unavailable'] } }, async (tools) => { await formats(tools); await tools.click('[data-result-picture-target="story"]'); });

await scenario('noPictureMade', { noBlob: true }, async ({ main, part }) => { await main(); return { usable: part('main').disabled === false }; });

// A new photo joins the result when the picture goes out - beside it, never in its way
await scenario('added', {}, async ({ add, main, joins }) => { await add(); const note = joins(); await main(); await main(); return { note }; });
await scenario('addedNotKept', {}, async ({ add, main, click }) => { await add(); await click('[data-result-picture-target="keep"] button'); await main(); });
await scenario('addedOffline', { answer: { '/keep': 'offline' } }, async ({ add, main }) => { await add(); await main(); });
await scenario('addedFull', { photos: ['/1.jpg', '/2.jpg', '/3.jpg', '/4.jpg', '/5.jpg'] }, async ({ add, main }) => { await add(); await main(); });
await scenario('addedNotMine', { canKeep: false }, async ({ add, main, joins }) => { await add(); await main(); return { note: joins() }; });

// Several at once: one after another, the first one in hand, the rest behind it
const tapPhoto = (name) => `[data-result-picture-target="photos"] .rpe-thumb[value$="${name}.jpg"]`;
await scenario('several', {}, async ({ add, pick, strip, joins, part, sentPhotos, mostSending, element }) => {
    const before = element.querySelector('[data-result-picture-target="styles"] [aria-pressed="true"]').value;
    [open, mostOpen] = [0, 0];
    pick('a', 'b', 'c');
    const atOnce = joins();
    await settle(); await settle(); await settle(); await pass(600);
    const opened = mostOpen;
    const [shown, told, beside, hint] = [strip(), joins(), part('keep').textContent, [...globalThis.messages]];
    const ticks = [...part('photos').querySelectorAll('.rpe-tick')].map((tick) => tick.getAttribute('aria-label'));
    // Tapped twice, the second time while the first photos are still on their way
    part('main').click(); await settle(); part('main').click();
    await settle(); await settle(); await settle(); await settle(); await pass(600);

    return { atOnce, shown, told, beside, hint, ticks, opened, sent: sentPhotos(), mostSending: mostSending(), sameStyle: before === element.querySelector('[data-result-picture-target="styles"] [aria-pressed="true"]').value, after: [strip(), joins(), part('keep').textContent] };
});
await scenario('severalTooMany', { photos: ['/1.jpg', '/2.jpg', '/3.jpg'] }, async ({ pick, main, strip, joins, sentPhotos }) => { pick('broken', 'b', 'broken-too', 'd', 'e', 'f'); const atOnce = joins(); await settle(); await settle(); await settle(); await pass(600); const shown = strip(); await main(); await main(); return { atOnce, shown, sent: sentPhotos() }; });
await scenario('severalFull', { photos: ['/1.jpg', '/2.jpg', '/3.jpg', '/4.jpg', '/5.jpg'] }, async ({ pick, main, strip, joins }) => { pick('a', 'b', 'c'); const atOnce = joins(); await settle(); await settle(); await pass(600); await main(); return { shown: strip(), told: [atOnce, joins()] }; });
await scenario('severalNotMine', { canKeep: false }, async ({ add, main, strip, joins, part }) => { await add('a', 'b', 'c', 'd', 'e', 'f'); await settle(); await main(); return { shown: strip(), told: joins(), note: !part('keep').hidden }; });
await scenario('severalBroken', {}, async ({ add, strip, joins, element }) => { await add('broken', 'broken-too'); return { shown: strip(), told: joins(), waits: element.classList.contains('is-fetching') }; });
await scenario('severalOneFails', { answer: { '/keep': [{}, 'offline', {}] } }, async ({ add, main, sentPhotos }) => {
    await add('a', 'b', 'c'); await main(); await main(); await main();
    const first = [...globalThis.messages];
    await main(); await main();

    return { sent: sentPhotos(), first };
});
await scenario('severalOneRefused', { answer: { '/keep': [{}, { status: 422 }, { status: 503 }, {}] } }, async ({ add, main, strip, sentPhotos }) => { await add('a', 'b', 'c'); for (let i = 0; i < 5; i += 1) { await main(); } return { shown: strip(), sent: sentPhotos() }; });
await scenario('severalChoice', { photos: ['/1.jpg', '/2.jpg'] }, async ({ add, main, strip, click, part, joins, tick, sentPhotos }) => {
    await add('a', 'b', 'c');
    // On the tile itself: the photo in hand stays in hand
    await tick('b');
    const off = [strip(), joins(), part('keep').textContent];
    await click(tapPhoto('b'));
    const inHand = part('keep').textContent;
    // A fourth takes the place, so there is none for the second any more
    await add('d');
    await tick('b');
    const full = strip();
    // The switch beside the photo in hand does the same
    await click('[data-result-picture-target="keep"] button');
    await click(tapPhoto('/1'));
    const told = [strip(), joins(), part('keep').hidden];
    part('joins').click();
    const opens = part('panel') && part('photos') && [...w.document.querySelectorAll('[data-result-picture-target="tab"]')].find((tab) => tab.getAttribute('aria-selected') === 'true').value;
    await main(); await main(); await main();

    return { off, inHand, full, told, opens, sent: sentPhotos() };
});
// Taken back: the photos of that step stay in the strip, but out of the result - also those that were still coming
await scenario('severalUndone', {}, async ({ add, main, strip, joins, click, tick }) => {
    await add('a', 'b');
    await click('[data-result-picture-target="undo"]');
    const undone = [strip(), joins()];
    await main(); await main();
    // Wanted after all
    await tick('a');

    return { undone, after: strip() };
});
await scenario('undoneWhileComing', {}, async ({ pick, part, main, strip, joins }) => {
    pick('a', 'slow-b');
    for (let i = 0; i < 5000 && part('undo').disabled; i += 1) { await new Promise((resolve) => { setImmediate(resolve); }); }
    const before = [strip(), joins()];
    part('undo').click();
    for (let i = 0; i < 12; i += 1) { await settle(); }
    await pass(600); await main();

    return { before, after: [strip(), joins()] };
});
await scenario('undoneAfterSaving', {}, async ({ add, main, click, strip }) => { await add('a'); await main(); await main(); await click('[data-result-picture-target="undo"]'); return { shown: strip() }; });
// Saved and picked again before the first ones are ready
await scenario('severalInAHurry', {}, async ({ pick, part, strip, sentPhotos }) => { pick('a', 'b'); pick('c'); part('main').click(); for (let i = 0; i < 8; i += 1) { await settle(); } await pass(600); return { shown: strip(), sent: sentPhotos() }; });
// Gone from the page while the photos are still being made smaller
const leave = async ({ pick, part, element, sentPhotos }, save) => {
    const opened = () => asked.filter((from) => from.startsWith('blob:') && from.includes('slow')).length;
    pick('a', 'slow-b', 'slow-broken', 'slow-d');
    for (let i = 0; i < 5000 && opened() === 0; i += 1) { await new Promise((resolve) => { setImmediate(resolve); }); }
    if (save) { part('main').click(); await settle(); }
    element.remove();
    await settle();
    const page = element.innerHTML;
    for (let i = 0; i < 40; i += 1) { await settle(); }
    await pass(600);

    return { sent: sentPhotos(), untouched: element.innerHTML === page, opened: opened() };
};
await scenario('leftAfterSaving', {}, (tools) => leave(tools, true));
await scenario('leftWithoutSaving', {}, (tools) => leave(tools, false));
await scenario('severalTogether', { photos: ['/mine.jpg', '/mine-2.jpg'] }, async ({ add, click, part }) => {
    await click('[data-result-picture-target="styles"] button[value="mosaic"]');
    await add('a', 'b');

    return { drawn: (part('canvas').pictures ?? []).map(({ address: from }) => String(from).replace(/^blob:\d+-/, '')).filter((from) => /mine|^[ab]\./.test(from)) };
});

// ---------- where things land: every style with every shape of a picture, the longest time and texts, and no time
// A canvas that keeps its transformation and its clip, and notes where pictures and words come to lie
const engine = await import('../assets/result_picture/engine.js');
await import('../assets/result_picture/styles.js');
w.noCanvas = false;
// The colour of a burning bar of the stopwatch
const LIT = '#ff8078';
const paper = () => {
    let state = { m: [1, 0, 0, 1, 0, 0], clip: null, font: '30px x', textAlign: 'left' };
    let path = null;
    const kept = [];
    const notes = { pictures: [], words: [], lit: 0 };
    const box = (x, y, width, height) => {
        const corners = [[x, y], [x + width, y], [x, y + height], [x + width, y + height]].map(([a, b]) => [state.m[0] * a + state.m[2] * b + state.m[4], state.m[1] * a + state.m[3] * b + state.m[5]]);
        const [xs, ys] = [corners.map(([a]) => a), corners.map(([, b]) => b)];

        // The shape is the thing's own, also when it stands crooked
        const long = (one, other) => Math.hypot(corners[one][0] - corners[other][0], corners[one][1] - corners[other][1]);

        return Object.assign([Math.min(...xs), Math.min(...ys), Math.max(...xs), Math.max(...ys)], { shape: long(0, 1) / long(0, 2) });
    };
    const by = ([a, b, c, d, e, f]) => { const m = state.m; state.m = [m[0] * a + m[2] * b, m[1] * a + m[3] * b, m[0] * c + m[2] * d, m[1] * c + m[3] * d, m[0] * e + m[2] * f + m[4], m[1] * e + m[3] * f + m[5]]; };
    const letters = (text) => letterWidth(text, state.font);
    // Japanese characters are as high as their size, figures are not
    const rises = (text) => (/[\u3040-\u9fff]/.test(text) ? 0.95 : 0.7) * (letters('a') / 0.55);
    const own = {
        save: () => kept.push({ ...state }),
        restore: () => { state = kept.pop(); },
        setTransform: (...m) => { state.m = m; },
        translate: (x, y) => by([1, 0, 0, 1, x, y]),
        scale: (x, y) => by([x, 0, 0, y, 0, 0]),
        rotate: (a) => by([Math.cos(a), Math.sin(a), -Math.sin(a), Math.cos(a), 0, 0]),
        transform: (...m) => by(m),
        beginPath: () => { path = null; },
        fill: () => { notes.lit += state.fillStyle === LIT ? 1 : 0; },
        getImageData: (x, y, width, height) => ({ width, height, data: new Uint8ClampedArray(Math.max(1, Math.round(width) * Math.round(height) * 4)).fill(120) }),
        rect: (...at) => { path ??= box(...at); },
        roundRect: (...at) => { path ??= box(...at); },
        clip: () => { state.clip = path; },
        measureText: (text) => ({ width: letters(text), actualBoundingBoxAscent: rises(text), actualBoundingBoxDescent: 4, actualBoundingBoxLeft: 0, actualBoundingBoxRight: letters(text) }),
        drawImage: (image, ...at) => { if (image.isPicture) notes.pictures.push({ image, at: box(...at), clip: state.clip }); },
        fillText: (text, x, y) => {
            const size = letters('a') / 0.55;
            const width = letters(text);
            notes.words.push({ text: String(text), size, font: state.font, at: box(x - { left: 0, center: width / 2, right: width }[state.textAlign], y - rises(text), width, rises(text)) });
        },
        createLinearGradient: () => ({ addColorStop() {} }),
        createRadialGradient: () => ({ addColorStop() {} }),
    };
    const context = new Proxy(own, {
        get: (target, key) => target[key] ?? state[key] ?? (() => {}),
        set: (target, key, value) => { state[key] = value; return true; },
    });

    return { notes, canvas: { width: 0, height: 0, getContext: () => context } };
};
const shape = (width, height) => Object.assign(w.document.createElement('canvas'), { width, height, isPicture: true });
const within = ([a, b, c, d], [x, y, x2, y2], slack = 1.5) => a >= x - slack && b >= y - slack && c <= x2 + slack && d <= y2 + slack;
const apart = ([a, b, c, d], [x, y, x2, y2], slack = 2) => c <= x + slack || a >= x2 - slack || d <= y + slack || b >= y2 - slack;
const wrong = [];
const all = Object.fromEntries(['time', 'puzzle', 'pieces', 'brand', 'name', 'event', 'round', 'first', 'best', 'team', 'rank', 'ppm', 'prediction', 'date'].map((key) => [key, true]));
const few = { time: true, puzzle: true, pieces: true, brand: true, name: true, best: true };
const EVENT = 'The Grand Harbour Jigsaw Puzzle Weekend 2026';
const TEAM = 'Maximiliana Featherstone-Haugh, Bartholomew Longbottom, Cecilia Montgomery-Smythe, Theodora Winter';
const PROUD = { ...FACTS, facts: { ...FACTS.facts, event: EVENT, round: 'Semifinal B', first: 'First try', date: '14 Dec 2026' }, tiles: { ...FACTS.tiles, event: ['Competition', EVENT], round: ['Semifinal B', 'round'] } };
const BRAND = 'Harbourtown Puzzle Company and Friends';
const LONG = {
    ...PROUD, brand: BRAND, puzzle: 'The Extraordinarily Long Name of a Puzzle by the Sea, Limited Edition', player: 'Maximiliana Featherstone-Haugh of Harbourtown', address: '/@wwmmww88', solvedBy: 'Solved by Maximiliana Featherstone-Haugh of Harbourtown',
    facts: { ...PROUD.facts, team: TEAM }, tiles: { ...PROUD.tiles, team: ['Team of 4', TEAM] }, news: { name: 'The Puzzle News', headline: 'The Extraordinarily Long Name of a Puzzle by the Sea, Limited Edition: solved!' },
};
// The time is in these as figures of light, or of the picture
const OWN_FIGURES = ['timer', 'digits'];
let drawn = 0;

for (const style of Object.keys(engine.STYLES)) {
    for (const fmt of Object.keys(engine.FORMATS)) {
        for (const [width, height] of [[900, 1200], [1200, 900], [1000, 1000], [1600, 500], [500, 1400]]) {
            for (const [facts, seconds, show, caption] of [[PROUD, 43473, few, ''], [PROUD, 43473, all, ''], [PROUD, null, all, ''], [LONG, 43473, all, 'What a lovely evening with good friends and a big pot of tea']]) {
                if (seconds === null && engine.STYLES[style].needsTime) { continue; }

                const [pic, art] = [shape(width, height), Object.assign(shape(1200, 800), { isArt: true })];
                const { notes, canvas } = paper();
                const name = `${style} ${fmt} ${width}x${height} ${seconds ?? 'no time'}${facts === LONG ? ' with long texts' : show.event ? ' with everything' : ''}`;
                const { FORMATS: { [fmt]: [W, H] } } = engine;
                engine.render(canvas, { style, fmt, d: { ...facts, seconds }, show, pic, picKey: name, art, view: {}, caption, ov: {}, more: [pic, shape(1200, 900), shape(700, 1000)] });
                drawn += 1;

                const whole = ({ image, at, clip }) => within(at, [0, 0, W, H]) && (clip === null || within(at, clip)) && Math.abs(Math.log(at.shape / (image.width / image.height))) < 0.02;
                const own = notes.pictures.filter(({ image }) => image === pic);

                // Once whole. "Big time" has it in its figures as well, a blurred one may fill the ground
                if (own.filter(whole).length !== 1 || (style === 'mosaic' && notes.pictures.filter(whole).length !== 3)) { wrong.push(`${name}: the picture is not whole`); }
                if (!OWN_FIGURES.includes(style) && style !== 'faster' && !notes.words.some(({ text }) => text.includes(seconds === null ? 'Done!' : '12:04:33'))) { wrong.push(`${name}: the time is not one line`); }
                // 12:04:33 is 2 + 5 + 6 + 4 + 5 + 5 bars, drawn twice for its glow (the dots are no bars)
                if (style === 'timer' && notes.lit < (seconds === null ? 0 : 54)) { wrong.push(`${name}: the stopwatch shows ${notes.lit} bars`); }

                const ground = notes.pictures.filter(whole).map(({ at }) => at);

                for (const { text, at, size } of notes.words) {
                    if (!within(at, [0, 0, W, H], 4)) { wrong.push(`${name}: "${text}" is cut`); }
                    if (style === 'news' && fmt === 'square' && width <= height && size < 23.9) { wrong.push(`${name}: "${text}" is too small`); }
                    // The instant photo stands crooked, its corners reach further. A label lies on the photo, and so do the words on two pictures; everything else stays beside it
                    if (!style.startsWith('on_') && style !== 'both' && ground.some((picture) => !apart(at, picture, style === 'instant' ? 30 : 2))) { wrong.push(`${name}: "${text}" lies on the picture`); }
                }
            }
        }
    }
}
results.places = { drawn, wrong };

// ---------- the player's own address goes with their name, and never takes the name's room
const signed = (d, changes = {}) => Object.fromEntries(Object.keys(engine.STYLES).map((style) => {
    const { notes, canvas } = paper();
    const pic = shape(900, 1200);
    engine.render(canvas, { style, fmt: 'story', d: { ...PROUD, ...d }, show: { ...few, ...changes }, pic, picKey: style, art: pic, view: {}, caption: '', ov: {}, more: [pic, shape(1200, 900)] });

    return [style, { address: /\/@./.test(notes.words.map(({ text }) => text).join('')), words: notes.words.map(({ text }) => text) }];
}));
const without = (pictures) => Object.keys(pictures).filter((style) => !pictures[style].address);
const longName = signed({ player: LONG.player, address: LONG.address });
results.address = {
    missing: without(signed({})),
    nameOff: Object.values(signed({}, { name: false })).filter(({ address, words }) => address || /anna/i.test(words.join(' '))).length,
    noShortLink: Object.values(signed({ address: null })).filter(({ address }) => address).length,
    // Round the stamp's edge: a puzzle's long name leaves no room for it
    stamp: { full: signed({ puzzle: LONG.puzzle }).on_stamp.address, overlap: !signed({ puzzle: LONG.puzzle }).on_stamp.words.join('').includes('MySpeedPuzzling.com') },
    besideALongName: ['full', 'poster', 'instant', 'on_card'].filter((style) => longName[style].address),
};

// ---------- "Full picture": words lie on a table, never on a puzzle that is as calm as one
const photoOf = (address, width = 900, height = 1200) => Object.assign(shape(width, height), { address });
const full = (pic, fmt, changes = {}) => {
    const { notes, canvas } = paper();
    engine.render(canvas, { style: 'full', fmt, d: { ...PROUD, seconds: 1700 }, show: few, pic, picKey: `full ${pic.address}`, art: pic, view: {}, caption: '', ov: {}, more: [], ...changes });

    return { at: notes.pictures.filter(({ image }) => image === pic).at(-1).at, top: Math.min(...notes.words.map(({ at }) => at[1])), words: notes.words };
};
results.calmFoot = Object.fromEntries(Object.keys(SCENES).map((name) => {
    const { at: [x, y, x2, y2], top } = full(photoOf(name), 'story');

    return [name, { wide: Math.round(x2 - x) === 1080, covered: Math.max(0, Math.round(((y2 - top) / (y2 - y)) * 100) / 100) }];
}));
// An upright photo in a post: beside the words, larger than above them (561 px high there). Told at length too
const besideInPost = [few, all].map((show) => { const { at: [x, y, x2, y2], words } = full(photoOf('snow'), 'post', { show }); return { high: Math.round(y2 - y), beside: words.every(({ at }) => at[0] >= x2), least: Math.min(...words.map(({ size }) => size)) >= 20 }; });
// A very high photo in a square, no time, in Japanese, in every kind of letters: nothing begins above the photo
const JA = { ...FACTS, puzzle: '夕暮れの古い港', seconds: null, words: { ...FACTS.words, done: '完成' } };
const underTheTop = ['modern', 'tall', 'serif', 'hand'].map((type) => { const { at, top } = full(photoOf('sea', 500, 1500), 'square', { type, d: JA }); return top >= at[1] - 0.5; });
results.upright = { besideInPost, underTheTop };

// ---------- the letters: the chosen ones are drawn, the high ones never for small texts, and the next picture starts anew
const family = { tall: 'Bebas Neue', serif: 'Picture Serif', hand: 'Caveat' };
const letters = { wrong: [], leaks: [] };

for (const style of Object.keys(engine.STYLES).filter((key) => engine.STYLES[key].types)) {
    for (const type of Object.keys(family)) {
        const { notes, canvas } = paper();
        const pic = shape(900, 1200);
        engine.render(canvas, { style, fmt: 'post', type, d: PROUD, show: all, pic, picKey: style, art: pic, view: {}, caption: '', ov: {}, more: [pic, shape(1200, 900)] });
        const inIt = notes.words.filter(({ font }) => font.includes(family[type])).map(({ text }) => text);
        const heads = ['28:20', 'Old Harbour'];
        const isHead = (text) => heads.some((head) => text.includes(head)) || text === FACTS.historyTitle;

        if (!inIt.some(isHead)) { letters.wrong.push(`${style} has no ${type} letters`); }
        if (type === 'tall') { inIt.filter((text) => !isHead(text)).forEach((text) => letters.wrong.push(`${style}: "${text}" in high letters`)); }
        if (/Bebas|Serif|Caveat/.test(engine.font(700, 40))) { letters.leaks.push(`${style} ${type}`); }
    }
}
results.lettersDrawn = letters;

// ---------- the chosen photo among the others is never the smallest
const { mosaic } = await import('../assets/result_picture/styles.js');
const small = [];
for (const ratios of [[0.75, 0.75, 1.5], [1.5, 0.75, 0.75], [0.75, 1.5], [1.5, 1.5, 0.6, 0.75], [0.6, 2, 2, 0.75, 1]]) {
    ratios.forEach((_, main) => {
        const areas = mosaic(ratios, 936, 900, 16, main).map(({ w: width, h }) => width * h);
        if (areas[main] <= Math.min(...areas) * 1.001 && Math.max(...areas) > areas[main] * 1.05) { small.push(`${ratios} ${main}`); }
    });
}
results.chosenPhoto = { small };

// The pictures take their time: what the page says of itself meanwhile, and once it is open
for (const [name, options] of Object.entries({
    computer: {},
    phone: { touch: true, share: async () => {} },
    app: { native: ['share', 'image-actions'] },
    oldApp: { native: ['share'] },
    appWithStories: { native: NEW, shell: pictureShell({}), storyApp: '123' },
    appWithoutSave: { native: NEW, shell: pictureShell({ can: { saves: false, stories: false } }) },
    postLastTime: { native: NEW, shell: pictureShell({}), storyApp: '123', remembered: '{"format":"post"}' },
    nonsenseLastTime: { remembered: '{"format":"toString"}' },
})) {
    await scenario(`opens-${name}`, { ...options, photos: ['/slow.jpg'], box: '/slow-box.jpg' }, async ({ element }) => {
        for (let i = 0; i < 20; i += 1) { await settle(); }

        return { broken: element.classList.contains('is-broken') };
    });
}

// templates/result_picture/_room_for_the_bar.html.twig, before anything is drawn: the WebView's version, what it says of the bar
const [, room] = readFileSync(new URL('../templates/result_picture/_room_for_the_bar.html.twig', import.meta.url), 'utf8').match(/<script>([\s\S]*?)<\/script>/);
results.roomAtOnce = Object.fromEntries([['133', '0px'], ['143', '0px'], ['143', '24px'], ['144', '0px'], ['150', '48px'], ['', '0px']].map(([version, paddingBottom]) => {
    const body = w.document.createElement('body');
    const parentElement = body.appendChild(w.document.createElement('section'));
    new Function('document', 'navigator', 'getComputedStyle', room)({ currentScript: { parentElement } }, { userAgent: `Android 16; wv${version && ` Chrome/${version}.0.0.0 Mobile`}` }, () => ({ paddingBottom }));

    const isOver = parentElement.classList.contains('is-over-bar');

    // The windows of the page lie outside the editor: they have the room with it, or both have none
    return [`${version} says ${paddingBottom}`, body.classList.contains('windows-over-bar') === isOver ? isOver : 'the windows differ'];
}));

// The same file on an iPhone: the strip at the bottom is told in another frame than the room for it
const growing = readFileSync(new URL('../templates/result_picture/_room_for_the_bar.html.twig', import.meta.url), 'utf8').split('is_ios()')[1].match(/<script>([\s\S]*?)<\/script>/)[1];
results.growsAfterwards = Object.fromEntries(['0px', '34px'].map((paddingBottom) => {
    const parentElement = w.document.createElement('section');
    let end = null;
    new Function('document', 'window', 'getComputedStyle', 'setTimeout', growing)({ currentScript: { parentElement } }, { innerHeight: 705 }, () => ({ paddingBottom }), (then, ms) => {
        end = [then, ms];
    });
    const state = () => `${parentElement.className} ${parentElement.style.getPropertyValue('--height-at-first')}`.trim();
    const first = state();
    end?.[0]();

    return [paddingBottom, [first, state(), end?.[1] ?? null]];
}));

// More than a pipe holds at once (64 kB): the end only once all of it is read
process.stdout.write(JSON.stringify({ results, failures }), () => process.exit(0));
