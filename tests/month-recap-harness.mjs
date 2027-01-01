// The month recap's editor (assets/controllers/month_recap_controller.js with the real carousel) and the card on Home
// (month_card_controller.js) with the real Stimulus in jsdom, for tests/MonthRecapScriptTest.php. A canvas that remembers the
// words written on it stands for the real one; pictures come, fail or stay away by their address. Each scenario is a page of
// its own, one after another, on a clock moved by hand. Prints what each did as JSON.

import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { pictureShell } from './picture-share-shell.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '../floating_message.js') {
            return { url: `data:text/javascript,${encodeURIComponent('export const say = (message, type = "success") => globalThis.messages.push(`${type}: ${message}`);')}`, shortCircuit: true };
        }

        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: `data:text/javascript,${encodeURIComponent("window.HotwireNative = { web: { send(message) { globalThis.shell.receive(message); return 'id'; } } };")}`, shortCircuit: true };
        }

        return next(specifier, context);
    },
});

const w = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/en/my-month/2026-12', pretendToBeVisual: true }).window;
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent', 'FormData', 'File', 'Blob', 'DOMException', 'getComputedStyle', 'FileReader', 'localStorage']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
w.matchMedia = (query) => ({ matches: query.includes('coarse') && w.touch === true });
globalThis.matchMedia = w.matchMedia;
globalThis.ResizeObserver = class { observe() {} disconnect() {} };
globalThis.URL.createObjectURL = (file) => { globalThis.lastFile = file; return 'blob:photo'; };
globalThis.URL.revokeObjectURL = () => {};
w.document.fonts = { load: () => Promise.resolve([]) };
w.Element.prototype.scrollTo = () => {};
w.Blob.prototype.arrayBuffer ??= function () {
    return new Promise((resolve) => { const reader = new w.FileReader(); reader.onload = () => resolve(reader.result); reader.readAsArrayBuffer(this); });
};
Object.defineProperty(w.HTMLElement.prototype, 'clientWidth', { get: () => 390 });
Object.defineProperty(w.HTMLElement.prototype, 'clientHeight', { get: () => 420 });

// ---------- the clock and the frames, moved by hand
let timers = new Map();
let last = 0;
globalThis.setTimeout = (run, delay = 0) => { timers.set(++last, { run, delay }); return last; };
globalThis.clearTimeout = (id) => timers.delete(id);
globalThis.requestAnimationFrame = (run) => globalThis.setTimeout(run, 0);
globalThis.cancelAnimationFrame = globalThis.clearTimeout;
const settle = async () => { for (let i = 0; i < 12; i += 1) { await new Promise((resolve) => { setImmediate(resolve); }); } };
const pass = async (time) => {
    for (let round = 0; round < 80; round += 1) {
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
const contexts = new WeakMap();
const drawn = [];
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
            fillText: (text) => { words.push(String(text)); drawn.push(String(text)); },
            measureText: (text) => ({ width: String(text).length * 18, actualBoundingBoxAscent: 20, actualBoundingBoxDescent: 4, actualBoundingBoxLeft: 0, actualBoundingBoxRight: String(text).length * 18 }),
            getImageData: (x, y, width, height) => pixels(width, height),
            createLinearGradient: () => ({ addColorStop() {} }),
            createRadialGradient: () => ({ addColorStop() {} }),
            clearRect: () => { words.length = 0; },
        };
        contexts.set(this, new Proxy(own, { get: (target, key) => target[key] ?? (() => {}), set: (target, key, value) => { target[key] = value; return true; } }));
    }

    return contexts.get(this);
};
w.HTMLCanvasElement.prototype.toBlob = function (done, type) { w.made?.push((this.words ?? []).join(' ')); done(w.noBlob ? null : new w.Blob(['picture'], { type })); };

// ---------- pictures: good ones come, broken ones fail, late ones wait to be let in
let late = [];
w.Image = class {
    set src(address) {
        this.address = address;
        this.width = this.naturalWidth = 800;
        this.height = this.naturalHeight = 600;
        w.asked.push(address);
        w.underWay += 1;
        w.most = Math.max(w.most, w.underWay);
        const done = (come) => { w.underWay -= 1; come?.call(this); };

        if (address.includes('late')) {
            late.push(() => done(address.includes('broken') ? this.onerror : this.onload));
        } else {
            setImmediate(() => done(address.includes('broken') ? this.onerror : this.onload));
        }
    }

    get src() { return this.address; }
};
globalThis.Image = w.Image;

const failures = [];
process.on('unhandledRejection', (error) => failures.push(String(error?.stack ?? error)));
w.reportError = () => { w.reported += 1; };

const { Application } = await import('@hotwired/stimulus');
const app = Application.start();
app.handleError = (error) => failures.push(String(error?.stack ?? error));
app.register('month-recap', (await import('../assets/controllers/month_recap_controller.js')).default);
app.register('month-card', (await import('../assets/controllers/month_card_controller.js')).default);
const carousel = await import('../assets/result_picture/carousel.js');

// ---------- what the server sends: every word marked, so one the script would add itself is seen at once
const stat = (key, value) => ({ name: `«name ${key}»`, value: `«${value}»`, label: `«label ${key}»`, line: `«line ${key}»` });
const solve = (i) => ({ puzzle: `«P${i}»`, brand: `«B${i}»`, pieces: `«500»`, seconds: 3000 + i, pace: i === 1 ? 9 : 6 + i / 100, day: (i % 28) + 1 });
const picture = (name, i, kind = '') => ({ small: `/small/${kind}${name}${i}.jpg`, large: `/large/${name}${i}.jpg`, ratio: 1.4, solve: i });
const facts = (count, { covers = count, photos = 0, kind = '', kindOf = (i) => (i === 1 ? kind : '') } = {}) => ({
    month: '«Month»', title: '«Title»', word: 'MAY', player: '«Anna»', address: '/@anna', private: false,
    solves: Array.from({ length: count }, (_, i) => solve(i)),
    covers: Array.from({ length: covers }, (_, i) => picture('cover', i, kindOf(i))),
    photos: Array.from({ length: photos }, (_, i) => picture('photo', i)),
    calendar: { offset: 2, days: 31, weekdays: ['«m»', '«t»', '«w»', '«h»', '«f»', '«s»', '«u»'] },
    stats: Object.fromEntries(['puzzles', 'pieces', 'hours', 'days', 'streak', 'firsts', 'bests', 'fastest'].map((key, i) => [key, stat(key, i)])),
    moments: count < 4 ? [] : [0, 1, 2].map((i) => ({ big: `«big${i}»`, text: `«text${i}»`, solve: i, time: i === 0 })),
    words: Object.fromEntries(['inPuzzles', 'numbers', 'moments', 'favourite', 'mine', 'tough', 'next'].map((key) => [key, `«${key}»`])),
    receipt: Object.fromEntries(['title', 'puzzler', 'puzzles', 'pieces', 'refunds', 'thanks'].map((key) => [key, `«r-${key}»`])),
    post: 'post',
});
const texts = new Proxy({}, { get: () => undefined });
const named = (keys) => Object.fromEntries(keys.map((key) => [key, key]));
const counted = (word) => Array.from({ length: 10 }, (_, i) => `${word} ${i + 1}`);
const TEXTS = {
    ...named(['colour', 'name', 'times', 'surprise', 'statistics', 'pictures', 'choose', 'words', 'addTitle', 'addPage', 'earlier', 'later', 'remove', 'full', 'keepPage', 'keepOne', 'ready', 'loading', 'failed', 'downloaded', 'stays', 'textCopied', 'close']),
    sets: named(Object.keys(carousel.SETS)), looks: named(Object.keys(carousel.LOOKS)), flows: named(Object.keys(carousel.LOOKS)), colours: named(carousel.THEMES),
    pages: named(Object.keys(carousel.PAGES)), notes: {}, pageOf: '%page% of %pages%', statisticsHint: counted('hint'), fits: counted('fits'), share: counted('share'), save: counted('save'), saved: counted('saved'), denied: 'denied',
    picker: { one: 'one', many: 'many', mine: 'mine', covers: 'covers', use: counted('use') }, photo: { add: 'add', failed: 'photo failed' },
};
void texts;

const target = (name, tag = 'div', rest = '', inside = '') => `<${tag} data-month-recap-target="${name}" ${rest}>${inside}</${tag}>`;
const markup = `${['post', 'story'].map((format) => target('format', 'button', `value="${format}" data-action="month-recap#pickFormat"`)).join('')}
    ${target('undo', 'button', 'data-action="month-recap#undo"')}
    <div data-month-recap-target="work">${target('strip', 'div', 'data-action="scroll->month-recap#scrolled keydown->month-recap#step"')}${target('dots')}
    ${['sets', 'design', 'page', 'pages'].map((tab) => target('tab', 'button', `value="${tab}" data-action="month-recap#openTab"`)).join('')}${target('panel')}
    <div class="rpe-actions is-untold" data-month-recap-target="actions">${target('main', 'button', 'data-action="month-recap#lead"', `<i></i>${target('mainText', 'span')}`)}${target('one', 'button', 'data-action="month-recap#saveThis"')}${target('save', 'button', 'data-action="month-recap#saveAll"')}</div></div>
    ${target('file', 'input', 'type="file" data-action="change->month-recap#addPhotos"')}${target('fallback', 'div', 'hidden')}${target('sheet', 'div', 'hidden', target('sheetBody'))}`;

const $ = (selector) => w.document.querySelector(selector);
const all = (selector) => [...w.document.querySelectorAll(selector)];
const click = async (selector) => { const element = typeof selector === 'string' ? $(selector) : selector; element.dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true })); await pass(700); };
const pagesShown = () => all('.mre-page canvas').map((canvas) => canvas.getAttribute('aria-label'));
const words = () => all('.mre-page canvas').flatMap((canvas) => canvas.words ?? []);
const editor = () => app.getControllerForElementAndIdentifier($('.rpe'), 'month-recap');

async function open(given, { share, refuse, touch = false, shell = null } = {}) {
    globalThis.shell = shell;
    w.isNativeApp = shell !== null;
    Object.assign(w, { touch, asked: [], underWay: 0, most: 0, reported: 0 });
    late = [];
    timers = new Map();
    globalThis.messages = [];
    globalThis.posts = [];
    globalThis.shared = [];
    globalThis.downloads = [];
    globalThis.fetch = async (url, { body }) => { globalThis.posts.push([url, body.get('_token')]); return { ok: refuse !== true, status: refuse ? 500 : 204 }; };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { userAgent: shell === null ? 'Test' : 'Hotwire Native iOS; bridge-components: [share picture-share]', maxTouchPoints: touch ? 5 : 0, canShare: touch ? () => true : undefined, share: share ?? (async ({ files }) => { globalThis.shared.push(files.map((file) => file.name)); }) } });
    w.HTMLAnchorElement.prototype.click = function () { globalThis.downloads.push(this.download); };
    const section = w.document.createElement('section');
    section.className = 'rpe is-loading';
    section.dataset.controller = 'month-recap';
    for (const [name, value] of Object.entries({ facts: JSON.stringify(given), texts: JSON.stringify(TEXTS), logo: '/logo.png', month: '2026-12', 'shared-url': '/shared', token: 'token' })) {
        section.setAttribute(`data-month-recap-${name}-value`, value);
    }
    section.innerHTML = markup;
    w.document.body.replaceChildren(section);
    await settle();
    await pass(0);
}
const state = () => ({ loading: $('.rpe').classList.contains('is-loading'), broken: $('.rpe').classList.contains('is-broken'), fallback: !$('[data-month-recap-target=fallback]').hidden, pages: pagesShown(), main: $('[data-month-recap-target=mainText]').textContent, reported: w.reported });

const results = {};
const scenario = async (name, run) => { results[name] = { ...(await run()), failures: failures.splice(0) }; };

await scenario('months', async () => {
    const opened = {};
    for (const [name, given] of Object.entries({ one: facts(1), oneWithPhoto: facts(1, { photos: 1 }), two: facts(2), eight: facts(8), noPicture: facts(5, { covers: 0 }) })) {
        await open(given);
        opened[name] = { ...state() };
    }

    return { opened };
});

// Every page in every look, theme and format, for a month of every size: only the server's words, the names and the figures
await scenario('everyPage', async () => {
    const strange = new Set();
    let count = 0;
    for (const given of [facts(1), facts(8, { photos: 2 }), facts(40), facts(5, { covers: 0 })]) {
        await open(given);
        const { lib } = editor();
        for (const look of Object.keys(carousel.LOOKS)) {
            for (const type of Object.keys(carousel.PAGES).filter((one) => carousel.usable(one, given, lib))) {
                const format = count % 2 ? 'story' : 'post';
                const set = { look, theme: carousel.THEMES[count % carousel.THEMES.length], flow: count % 3 !== 0, format, show: { name: true, times: count % 4 !== 0 }, pages: [carousel.makePage(type), carousel.makePage('cover')] };
                drawn.length = 0;
                carousel.renderPage(w.document.createElement('canvas'), set, 0, given, lib, 1);
                count += 1;
                // A line may be broken anywhere: what is left beside the marked words are figures and the site's name
                drawn.join('').replaceAll('MySpeedPuzzling.com', '').replaceAll('/@anna', '').replace(/«[^»]*»/g, '').split(/[\d:·+… MAY]+/).filter(Boolean).forEach((word) => strange.add(word));
            }
        }
    }

    return { strange: [...strange], count };
});

// The player's own address goes with their name: on every page, or on none
await scenario('address', async () => {
    const given = facts(8);
    await open(given);
    const on = (name, of = given) => Object.keys(carousel.LOOKS).map((look) => {
        drawn.length = 0;
        carousel.renderPage(w.document.createElement('canvas'), { look, theme: 'night', flow: false, format: 'post', show: { name, times: true }, pages: [carousel.makePage('cover')] }, 0, of, editor().lib, 1);

        return drawn.includes('/@anna') && drawn.includes('MySpeedPuzzling.com');
    });

    return { named: on(true).every(Boolean), unnamed: on(false).some(Boolean), old: on(true, { ...given, address: null }).some(Boolean) };
});

await scenario('pictures', async () => {
    await open(facts(8));
    const tough = [editor().lib.tough];
    await open(facts(8, { kind: 'broken' }));
    const withoutOne = { ...state(), covers: editor().covers };
    tough.push(editor().lib.tough);
    await open({ ...facts(8), solves: facts(8).solves.map((one, i) => ({ ...one, pace: i ? null : 6 })) });
    const relaxed = pagesShown();
    await open(facts(8, { kind: 'late' }));
    const before = state();
    // Waits for the first pictures 2.5 s at most, then opens with a grey place for the late one
    await pass(2500);
    const opened = state();
    late.forEach((come) => come());
    await pass(900);

    return { withoutOne, tough, relaxed, before: before.loading, opened: opened.loading, large: w.asked.filter((address) => address.startsWith('/large/')).length, small: w.asked.filter((address) => address.startsWith('/small/')).length };
});

// The album shows its pictures large: a server with a hundred editors open on 1 January has to keep up
await scenario('atOnce', async () => {
    await open(facts(40, { photos: 20 }));
    w.asked = [];
    w.most = 0;
    await click('[data-action="month-recap#pickSet"][value=album]');
    await click('[data-month-recap-target=main]');

    return { large: w.asked.filter((address) => address.startsWith('/large/')).length, most: w.most };
});

await scenario('noCanvas', async () => { w.noCanvas = true; await open(facts(3)); w.noCanvas = false; return state(); });

await scenario('changes', async () => {
    await open(facts(8, { photos: 1 }));
    const steps = {};
    await click('[data-action="month-recap#pickSet"][value=story]');
    steps.set = pagesShown();
    await click('button[value=page]');
    await click('[data-action="month-recap#openPicker"]');
    await click('.mre-pick button[value=c4]');
    await click('[data-action="month-recap#usePicked"]');
    steps.pictures = editor().state.set.pages[0].pictures;
    await click('[data-month-recap-target=undo]');
    steps.undone = editor().state.set.pages[0].pictures ?? null;
    const input = $('.rpe-caption');
    input.dispatchEvent(new w.Event('focus'));
    input.value = '<b>Mine</b>';
    input.dispatchEvent(new w.Event('input', { bubbles: true }));
    await pass(700);
    steps.words = words().join('').includes('<b>Mine</b>');
    steps.markup = all('.mre-page b').length;
    await click('button[value=pages]');
    await click('[data-action="month-recap#movePage"][value="1"]');
    steps.moved = pagesShown();
    await click('[data-action="month-recap#openAdder"]');
    await click('[data-action="month-recap#addPage"][value=receipt]');
    steps.added = pagesShown();
    for (let i = 0; i < 8; i += 1) {
        await click('[data-action="month-recap#removePage"]');
    }
    steps.left = pagesShown().length;
    steps.kept = globalThis.messages;
    // Every change can be taken back, to the first page of the first set
    for (let i = 0; i < 20; i += 1) {
        await click('[data-month-recap-target=undo]');
    }
    steps.first = pagesShown();
    await click('button[value=design]');
    await click('[data-action="month-recap#toggle"][value=name]');
    steps.nameGone = words().join('').includes('«Anna»') === false;

    return steps;
});

// The field belongs to its page: another page swiped into view never gets its words
await scenario('typing', async () => {
    await open(facts(8, { kindOf: (i) => (i === 7 ? 'late' : '') }));
    await pass(2500);
    await click('button[value=page]');
    const field = () => $('.rpe-caption');
    const write = (input, text) => { input.value = text; input.dispatchEvent(new w.Event('input', { bubbles: true })); };
    const first = field();
    first.focus();
    // A picture that comes now leaves the field alone, though nothing is written yet
    late.forEach((come) => come());
    await pass(900);
    const kept = field() === first && w.document.activeElement === first;
    write(first, 'one');
    await pass(700);
    const strip = $('[data-month-recap-target=strip]');
    [...strip.children].forEach((page, i) => Object.defineProperty(page, 'offsetLeft', { value: i * 300 }));
    strip.scrollLeft = 105;
    strip.dispatchEvent(new w.Event('scroll'));
    write(first, 'one more');
    await pass(700);
    const second = field();
    const left = [editor().state.current, second !== first, w.document.activeElement !== first, second.value];
    second.focus();
    write(second, 'two');
    await pass(700);

    return { kept, left, texts: editor().state.set.pages.map((page) => page.text ?? null) };
});

// "My times" off: no page, look or list of numbers has one left
await scenario('timesOff', async () => {
    const given = facts(8);
    const times = [given.stats.hours.value, given.stats.hours.line, given.stats.fastest.value, given.stats.fastest.line, given.moments[0].big, '50:00', '50:01', '50:03', '50:07'];
    await open(given);
    const seen = (show) => {
        drawn.length = 0;
        for (const look of Object.keys(carousel.LOOKS)) {
            for (const type of Object.keys(carousel.PAGES)) {
                for (const stats of [undefined, ['hours', 'fastest'], ['fastest', 'pieces']]) {
                    const set = { look, theme: 'light', flow: false, format: 'post', show: { name: true, times: show }, pages: [{ type, stats }] };
                    carousel.renderPage(w.document.createElement('canvas'), set, 0, given, editor().lib, 1);
                }
            }
        }

        return times.filter((time) => drawn.some((word) => word.includes(time)));
    };
    const on = seen(true);
    const off = seen(false);
    await click('button[value=design]');
    await click('[data-action="month-recap#toggle"][value=times]');
    editor().go(1, false);
    await click('button[value=page]');

    return { on: on.length, off, offered: all('[data-action="month-recap#toggleStat"]').map((button) => button.value) };
});

// A month of 40 on a slow line: the pages go out when THEIR pictures are here, whatever the others do
await scenario('slow', async () => {
    const main = () => $('[data-month-recap-target=mainText]').textContent;
    await open(facts(40, { kindOf: (i) => (i >= 25 ? 'late' : '') }));
    const unused = w.asked.filter((address) => address.includes('late')).length;
    await click('[data-month-recap-target=main]');
    const others = [late.length > 0, globalThis.downloads.length, main()];

    // One the pages do show: said while it is waited for, then left out
    await open(facts(40, { kindOf: (i) => (i === 2 ? 'late' : '') }));
    await pass(2500);
    await click('[data-month-recap-target=main]');
    const waiting = [globalThis.downloads.length, main()];
    await pass(8000);
    const without = [globalThis.downloads.length, main(), [...globalThis.messages], editor().whole];
    late.forEach((come) => come());
    await pass(900);
    await click('[data-month-recap-target=main]');
    const whole = [globalThis.downloads.length, editor().whole];

    // The same, and it comes in time
    await open(facts(40, { kindOf: (i) => (i === 2 ? 'late' : '') }));
    await pass(2500);
    await click('[data-month-recap-target=main]');
    late.forEach((come) => come());
    await pass(0);

    return { unused, others, waiting, without, whole, inTime: [globalThis.downloads.length, editor().whole, main()] };
});

// The buttons while the first pictures are on their way: the words and the buttons they have once the month is open
await scenario('actions', async () => {
    const row = () => [!$('.rpe-actions').classList.contains('is-untold'), $('[data-month-recap-target=mainText]').textContent, $('[data-month-recap-target=main] i').className, !$('[data-month-recap-target=one]').hidden, !$('[data-month-recap-target=save]').hidden];
    const month = facts(8, { kindOf: () => 'late' });
    const seen = {};

    for (const [name, options] of Object.entries({ computer: {}, phone: { touch: true }, app: { shell: pictureShell({}) }, appWithoutSave: { shell: pictureShell({ can: { saves: false } }) } })) {
        await open(month, options);
        const opening = [state().loading, ...row()];
        await pass(2500);
        seen[name] = { opening, opened: [state().loading, ...row()], pages: pagesShown().length };
    }

    // None of its pictures comes: a page that shows only pictures goes, never all but one
    seen.failed = {};

    for (const [name, count] of [['one', 1], ['two', 2], ['three', 3], ['eight', 8]]) {
        await open(facts(count, { kindOf: () => 'latebroken' }));
        const opening = row();
        late.forEach((come) => come());
        await pass(2500);
        seen.failed[name] = [opening, row()];
    }

    return seen;
});

// Autocorrect writes its word in the moment Share is tapped: the old pages, made ahead, must not go
await scenario('typedAndShared', async () => {
    w.made = [];
    const went = [];
    await open(facts(8), { touch: true, share: async ({ files }) => { went.push(w.made.slice(-files.length)); } });
    await pass(1200);
    const ahead = editor().ready?.length;
    await click('button[value=page]');
    await pass(1200);
    const input = $('.rpe-caption');
    input.value = 'corrected';
    input.dispatchEvent(new w.Event('input', { bubbles: true }));
    $('[data-month-recap-target=main]').dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true }));
    await pass(0);
    await pass(1200);
    w.made = null;

    return { ahead, went: went.map((pages) => [pages.length, pages[0].includes('corrected')]) };
});

await scenario('without', async () => {
    // Not one cover came: the wall goes out without them
    await open(facts(8, { kindOf: () => 'late' }));
    await pass(2500);
    await click('[data-action="month-recap#pickSet"][value=one]');
    await click('[data-month-recap-target=main]');
    const before = globalThis.downloads.length;
    await pass(8000);
    const wall = [before, pagesShown(), globalThis.downloads, [...globalThis.messages], w.reported];

    await open(facts(8));
    const page = { type: 'favourite', pictures: ['c2'] };
    const { covers } = editor();
    const pick = () => carousel.picturesOf(page, editor().library({ covers: covers.filter((ref) => editor().pictures.get(ref).small_image), photos: [] }));
    const chosen = [pick()];
    editor().pictures.get('c2').small_image = null;
    chosen.push(pick());

    return { wall, chosen };
});

// As many pictures as a month can have, in every look and shape: how many of them stand on the wall, large enough to be seen and no larger than their share of it
await scenario('fullWall', async () => {
    await open(facts(120));
    const walls = {};

    for (const look of Object.keys(carousel.LOOKS)) {
        for (const format of ['story', 'post', 'square']) {
            const canvas = w.document.createElement('canvas');
            const places = [];
            canvas.getContext('2d').rect = (x, y, width, height) => places.push([width, height]);
            carousel.renderPage(canvas, { ...editor().make('one', format), look }, 0, editor().facts, editor().lib);
            walls[`${look} ${format}`] = places.filter((sides) => sides.every((side) => side > 20 && side < 200)).length;
        }
    }

    return walls;
});

// A change while the pictures are waited for: it counts at once, and the wait does not begin again
await scenario('changedWhileWaiting', async () => {
    const limit = () => [...timers].filter(([, timer]) => timer.delay === 8000).map(([id]) => id);
    await open(facts(40, { photos: 20, kindOf: (i) => (i === 2 ? 'late' : '') }));
    await pass(2500);
    await click('button[value=page]');
    await click('[data-month-recap-target=main]');
    const first = limit();
    const input = $('.rpe-caption');
    for (const text of ['a', 'ab', 'abc', 'abcd', 'abcde', 'abcdef', 'abcdefg']) {
        input.value = text;
        input.dispatchEvent(new w.Event('input', { bubbles: true }));
        await pass(700);
    }
    const typed = [limit().length, limit()[0] === first[0], globalThis.downloads.length, [...globalThis.messages]];
    // These pages do not show the late one
    await click('button[value=sets]');
    await click('[data-action="month-recap#pickSet"][value=album]');

    return { typed, then: [globalThis.downloads.length, limit().length, $('[data-month-recap-target=mainText]').textContent] };
});

await scenario('favourite', async () => {
    const pick = async (given) => { await open(given); const { lib, state: { set } } = editor(); return [set.pages.find((page) => page.type === 'favourite'), lib.tough].map((one) => (typeof one === 'object' ? carousel.picturesOf(one, lib)[0] : one)); };
    const tough = (count, slow) => ({ ...facts(count), solves: facts(count).solves.map((one, i) => ({ ...one, pace: i === slow ? 9 : 6 })) });
    // c3 and c4 are the same puzzle, solved twice
    const twice = tough(8, 3);
    twice.solves[4].puzzle = twice.solves[3].puzzle;

    return { another: await pick(tough(8, 3)), twice: await pick(twice), other: await pick(tough(8, 1)) };
});

await scenario('told', async () => {
    const tell = async (refuse) => { await open(facts(3), { refuse }); await click('[data-month-recap-target=main]'); await click('[data-month-recap-target=main]'); return globalThis.posts.length; };

    return { kept: await tell(false), refused: await tell(true) };
});

await scenario('private', async () => { await open({ ...facts(4), private: true }); return { name: words().join('').includes('«Anna»') }; });

const out = () => ({ shared: globalThis.shared, downloads: globalThis.downloads, posts: globalThis.posts, messages: globalThis.messages });
await scenario('phone', async () => { await open(facts(8), { touch: true }); await click('[data-month-recap-target=main]'); return { ...state(), ...out() }; });
await scenario('phoneTooLate', async () => { await open(facts(3), { touch: true, share: async () => { throw new w.DOMException('late', 'NotAllowedError'); } }); await click('[data-month-recap-target=main]'); return out(); });
await scenario('phoneChangedTheirMind', async () => { await open(facts(3), { touch: true, share: async () => { throw new w.DOMException('no', 'AbortError'); } }); await click('[data-month-recap-target=main]'); return out(); });
await scenario('computer', async () => {
    await open(facts(8));
    await click('[data-month-recap-target=main]');
    const bytes = Buffer.from(await globalThis.lastFile.arrayBuffer());
    await click('[data-month-recap-target=one]');

    return { ...state(), ...out(), zip: bytes.toString('base64') };
});
await scenario('noBlob', async () => { w.noBlob = true; await open(facts(3)); await click('[data-month-recap-target=main]'); w.noBlob = false; return out(); });

// An app from 1.2.0 takes all the pages, in their order
const inApp = async (name, says, run, left = false) => scenario(`app-${name}`, async () => {
    const shell = pictureShell(says);
    await open(facts(8), { shell, touch: true });
    localStorage.clear();
    const value = await run(shell);
    await settle();

    if (left) {
        return value;
    }

    return { ...value, ...out(), main: state().main, busy: $('[data-month-recap-target=main]').disabled, one: !$('[data-month-recap-target=one]').hidden, save: !$('[data-month-recap-target=save]').hidden, asked: shell.asked.map(([event, pictures]) => [event, pictures.length, pictures[0]?.[0]]), told: localStorage.getItem('msp-month-shared') !== null };
});
const shareIt = () => click('[data-month-recap-target=main]');
const saveIt = () => click('[data-month-recap-target=save]');
await inApp('completed', {}, async (shell) => { await shareIt(); const open = [globalThis.posts.length, $('[data-month-recap-target=main]').disabled]; shell.later[0](); return { open }; });
await inApp('cancelled', { share: ['opened', 'cancelled'] }, async (shell) => { await shareIt(); shell.later[0](); });
await inApp('android', { share: ['opened'], tells: false }, shareIt);
await inApp('failed', { share: ['failed'] }, shareIt);
await inApp('silent', { share: [null] }, async () => { await shareIt(); await pass(10000); });
await inApp('refused', { picture: () => 'refused' }, shareIt);
// Two ways out right after each other: the second waits for the app's word to the first
const soonAfter = (one, other, wait = 0) => async (shell) => {
    for (const name of [one, other]) { $(`[data-month-recap-target=${name}]`).click(); }
    for (let i = 0; i < 12; i += 1) { await settle(); }
    const before = shell.asked.length;
    if (wait > 0) { await pass(wait); }
    for (let i = 0; i < 12; i += 1) { await settle(); }

    return { before, mixed: shell.mixed, free: !$('[data-month-recap-target=save]').disabled };
};
await inApp('shareThenSave', {}, soonAfter('main', 'save'));
await inApp('saveThenShare', {}, soonAfter('save', 'main'));
await inApp('failedThenSave', { share: ['failed'] }, soonAfter('main', 'save'));
await inApp('silentThenSave', { share: [null] }, soonAfter('main', 'save', 10000));
await inApp('silentSaveThenShare', { save: [null] }, soonAfter('save', 'main', 30000));
await inApp('leftWaiting', { save: [null] }, async () => { $('[data-month-recap-target=save]').click(); for (let i = 0; i < 12; i += 1) { await settle(); } $('[data-controller~="month-recap"]').remove(); await settle(); return {}; }, true);
await inApp('afterLeft', {}, async () => { await shareIt(); for (let i = 0; i < 6; i += 1) { await settle(); } });
await inApp('saved', {}, saveIt);
await inApp('denied', { save: ['denied'] }, saveIt);
await inApp('cannotSave', { can: { saves: false } }, async () => {});

// ---------- the card on Home
const card = async (inside, options = {}) => {
    await open(facts(1), options);
    w.document.body.innerHTML = `<div class="month-card" data-controller="month-card" data-month-card-month-value="2026-12" data-month-card-url-value="/hidden" data-month-card-token-value="token" data-month-card-hidden-text-value="hidden" data-month-card-failed-text-value="failed" data-action="turbo:frame-missing->month-card#without"><a href="/month">Title</a><turbo-frame>${inside}</turbo-frame><button data-action="month-card#hide"></button></div>`;
    await pass(0);
};
const letters = (pictures, colours) => `<canvas data-month-card-target="letters" data-word="MAY" data-pictures='${JSON.stringify(pictures)}' data-colours="${colours}"></canvas>`;
await scenario('card', async () => {
    await card(letters(['/a.jpg', '/broken.jpg'], '/a.jpg'));
    const cardDrawn = [$('canvas').classList.contains('is-drawn'), $('.month-card').style.getPropertyValue('--month-card-ground') !== ''];
    await card(letters([], ''));
    const bare = [$('canvas').classList.contains('is-drawn'), $('.month-card').style.getPropertyValue('--month-card-ground') !== ''];
    const missing = new w.CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true });
    $('turbo-frame').dispatchEvent(missing);
    const without = [missing.defaultPrevented, $('turbo-frame') === null, $('.month-card a') !== null];
    await click('button');
    const hidden = [$('.month-card') === null, globalThis.posts, globalThis.messages];
    await card('', { refuse: true });
    await click('button');
    const notKept = [$('.month-card').hidden, globalThis.messages];
    // Shared in the editor over this page
    await card('');
    const { tellMonthShared } = await import('../assets/result_picture/joined.js');
    tellMonthShared('2026-11');
    const other = $('.month-card') !== null;
    tellMonthShared('2026-12');

    return { drawn: cardDrawn, bare, without, hidden, notKept, shared: [other, $('.month-card') === null] };
});

process.stdout.write(JSON.stringify(results));
process.exit(0);
