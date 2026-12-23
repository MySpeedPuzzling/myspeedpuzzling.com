// "Add your photo" on the result page (assets/controllers/result_photo_controller.js) with the real Stimulus in jsdom, for
// tests/ResultPageScriptTest.php. Each scenario is a page of its own in one document. Prints what happened as JSON.

import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
const fake = (source) => ({ url: `data:text/javascript,${encodeURIComponent(source)}`, shortCircuit: true });
registerHooks({
    resolve: (specifier, context, next) => ({
        '@hotwired/stimulus': () => ({ url: stimulusUrl, format: 'module', shortCircuit: true }),
        '../image_compression.js': () => fake('export const compressImage = async (file) => { if (file.name === "broken") throw new Error("broken"); return file; };'),
        '../floating_message.js': () => fake('export const say = (message, type = "success") => globalThis.toasts.push([message, type]);'),
    }[specifier]?.() ?? next(specifier, context)),
});

const texts = JSON.stringify({ first: 'add', more: 'more', adding: 'adding', added: 'added', partial: '%added%/%count% partial', full: '%added%/%count% full', failed: 'failed', unreadable: 'unreadable', alt: 'mine', close: 'x' });
const page = (id, room = 5, has = false) => `<section id="${id}" data-controller="result-photo" data-result-photo-url-value="/${id}" data-result-photo-token-value="csrf"
    data-result-photo-room-value="${room}" data-result-photo-has-photo-value="${has}" data-result-photo-texts-value='${texts}'>
    <div class="${has ? '' : 'is-empty'}" data-result-photo-target="picture"><img class="rp-picture__image" src="old.jpg"></div>
    <a href="/edit" data-result-photo-target="button" data-action="result-photo#choose"><span data-result-photo-target="label">${has ? 'more' : 'add'}</span></a>
    <button hidden data-result-photo-target="take" data-action="result-photo#take"></button>
    <input type="file" hidden data-result-photo-target="file" data-action="change->result-photo#add"></section>`;
const dom = new JSDOM(`<!DOCTYPE html><body>${page('fine')}${page('full', 1, true)}${page('lost')}${page('refused')}${page('broken')}${page('mixed')}${page('some')}</body>`, { url: 'https://msp.test/en/time-added/1' });
const w = dom.window;
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
globalThis.localStorage = w.localStorage;
globalThis.toasts = [];
let cleared = 0;
w.Turbo = { cache: { clear: () => { cleared += 1; } } };
URL.createObjectURL = (file) => `blob:${file.name}`;
globalThis.FormData = class extends Map { append(key, value) { this.set(key, value); } };
w.HTMLInputElement.prototype.click = function () { this.dataset.opened = 'yes'; };

const sent = [];
const busy = [];
globalThis.fetch = async (url, { body }) => {
    sent.push([url, body.get('photo').name, body.get('photo_token')]);
    busy.push(w.document.querySelector(`#${url.slice(1)} span`).textContent);
    if (url === '/lost' && sent.filter(([to]) => to === url).length === 1) {
        throw new TypeError('offline');
    }

    const refused = url === '/refused' || (url === '/some' && body.get('photo').name === 'b' && sent.filter(([to]) => to === url).length < 4);

    return { ok: !refused, status: refused ? 422 : 200 };
};

const failures = [];
process.on('unhandledRejection', (error) => failures.push(String(error)));
const { Application } = await import('@hotwired/stimulus');
const app = Application.start();
app.handleError = (error) => failures.push(String(error));
app.register('result-photo', (await import('../assets/controllers/result_photo_controller.js')).default);
const settle = async () => { for (let i = 0; i < 20; i += 1) await new Promise(setImmediate); };
await settle();

const result = {};
for (const [id, names] of [['fine', ['a', 'b']], ['full', ['a', 'b']], ['lost', ['a']], ['refused', ['a']], ['broken', ['broken']], ['mixed', ['broken', 'b']]]) {
    const section = w.document.getElementById(id);
    const link = section.querySelector('a');
    const input = section.querySelector('input');
    const click = new w.MouseEvent('click', { bubbles: true, cancelable: true });
    link.dispatchEvent(click);
    Object.defineProperty(input, 'files', { value: names.map((name) => ({ name })) });
    input.dispatchEvent(new w.Event('change', { bubbles: true }));
    await settle();
    const own = sent.filter(([to]) => to === `/${id}`);
    result[id] = {
        stays: click.defaultPrevented && input.dataset.opened === 'yes',
        sent: own.map(([, name]) => name),
        tokens: new Set(own.map(([, , token]) => token)).size,
        picture: section.querySelector('img').getAttribute('src'),
        button: link.hidden ? 'gone' : section.querySelector('span').textContent,
        toast: toasts.splice(0)[0],
    };
}

// One of three is refused, then all three are chosen again: only that one goes out, as the same photo
const again = [];
for (let i = 0; i < 2; i += 1) {
    const input = w.document.querySelector('#some input');
    Object.defineProperty(input, 'files', { configurable: true, value: ['a', 'b', 'c'].map((name) => ({ name })) });
    input.dispatchEvent(new w.Event('change', { bubbles: true }));
    await settle();
    again.push(toasts.splice(0)[0]);
}
const some = sent.filter(([to]) => to === '/some');
result.some = { sent: some.map(([, name]) => name), tokens: new Set(some.map(([, , token]) => token)).size, toasts: again };

// A photo joined in the picture editor over this page: its top is fetched once, when the page is seen, and nothing else moves
const visits = [];
w.Turbo.visit = (to) => visits.push(to);
globalThis.DOMParser = w.DOMParser;
globalThis.Image = class { decode() { return Promise.resolve(); } };
let answer = null;
const post = globalThis.fetch;
globalThis.fetch = async (url, options) => {
    if (options.method === 'POST') return post(url, options);
    visits.push('fetch');

    return { ok: answer !== null, redirected: false, text: async () => `<!DOCTYPE html><body>${answer}</body>` };
};
const see = (hidden) => { Object.defineProperty(w.document, 'hidden', { configurable: true, value: hidden }); w.document.dispatchEvent(new w.Event('visibilitychange')); };
const tell = async (address, hidden = false) => {
    see(hidden);
    w.localStorage.setItem('msp-result-photo-joined', JSON.stringify({ address, at: 1 + visits.length + Math.random() }));
    w.dispatchEvent(new w.Event('storage'));
    await settle();

    return visits.splice(0).length;
};
const shown = () => w.document.getElementById('refused').querySelector('img').getAttribute('src');
const fresh = page('refused', 4, true).replace('<section', '<section data-testid="result-hero"').replace('old.jpg', 'new.jpg').replace('</section>', '<script>globalThis.ranAgain = true; window.ranAgain = true;</script></section>');
result.joinedInEditor = { another: await tell('/another'), hidden: await tell('/refused', true) };
see(false); see(false);
await settle();
result.joinedInEditor.seen = [visits.splice(0), shown()];
await tell('/refused');
result.joinedInEditor.failed = shown();
// Waiting ended with the failed one: the page as it would be opened again
const reopen = async () => { const old = w.document.getElementById('refused'); old.replaceWith(Object.assign(w.document.createElement('div'), { innerHTML: page('refused') }).firstChild); await settle(); };
await reopen();
answer = fresh;
w.document.querySelector('#refused a').dispatchEvent(new w.MouseEvent('click', { bubbles: true, cancelable: true }));
await tell('/refused');
result.joinedInEditor.picking = shown();
await reopen();
await tell('/refused');
// Another one joined before the first answer was there
await reopen();
const slow = globalThis.fetch;
let asked = 0;
globalThis.fetch = async (url, options) => {
    if ((asked += 1) === 1) { w.localStorage.setItem('msp-result-photo-joined', JSON.stringify({ address: '/refused', at: 'second' })); w.dispatchEvent(new w.Event('storage')); }

    return slow(url, options);
};
await tell('/refused');
result.joinedInEditor.twice = [asked, shown()];
result.joinedInEditor.swapped = [shown(), w.document.querySelector('#refused span').textContent, w.ranAgain ?? false];

console.log(JSON.stringify({ failures, result, busy: [...new Set(busy)], cleared }));
