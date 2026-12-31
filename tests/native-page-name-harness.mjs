// Runs the real Stimulus controller of the page's name (assets/controllers/native_page_name_controller.js with
// assets/page_name.js) in jsdom for tests/NativePageNameScriptTest.php. The bridge library is a stand-in that records what
// would be sent. jsdom has no layout: a heading stands at its `data-top` minus the page's scroll and is 40 high, and a
// frame() answers the IntersectionObserver as a browser does - once at the start, then when a heading comes or goes.
//
// By hand: node tests/native-page-name-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bridgeStub = 'data:text/javascript,' + encodeURIComponent(`
    import { Controller } from '${stimulusUrl}';
    export class BridgeComponent extends Controller {
        send(event, data) { (globalThis.__sent ||= []).push([this.constructor.component, event, data.name, data.gone, Object.keys(data).length]); }
    }
`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        const url = { '@hotwired/stimulus': stimulusUrl, '@hotwired/hotwire-native-bridge': bridgeStub }[specifier];

        return url ? { url, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><head><style>b, span { display: inline } .gone-by-script { display: none } .line { display: block }</style></head><body></body></html>', { url: 'https://example.test/en/puzzle' });

for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = window[name];
}
globalThis.window = window;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);

const SCREEN = 600;
let scroll = 0;
const shown = (element) => element.isConnected && element.closest('.gone-by-script') === null;
window.Element.prototype.getClientRects = function () {
    return shown(this) ? [{}] : [];
};
const box = (element) => {
    const top = Number(element.dataset.top ?? 0) - scroll;

    return shown(element) ? { top, bottom: top + 40, width: 300, height: 40 } : { top: 0, bottom: 0, width: 0, height: 0 };
};

const observers = new Set();
globalThis.IntersectionObserver = class {
    constructor(callback, options) {
        const margins = /^0px 0px (\d+)px 0px$/.exec(options?.rootMargin ?? '0px 0px 0px 0px');
        if (margins === null) {
            throw new Error('the page\'s upper edge is the bar\'s edge: no margin there');
        }
        this.end = SCREEN + Number(margins[1]);
        this.callback = callback;
        this.targets = new Map();
        observers.add(this);
    }

    observe(target) { this.targets.set(target, null); }

    disconnect() { this.targets.clear(); }

    frame() {
        const entries = [];
        for (const [target, before] of this.targets) {
            const boundingClientRect = box(target);
            const isIntersecting = boundingClientRect.height > 0 && boundingClientRect.bottom >= 0 && boundingClientRect.top <= this.end;
            if (before !== isIntersecting) {
                this.targets.set(target, isIntersecting);
                entries.push({ target, isIntersecting, boundingClientRect, rootBounds: { top: 0, bottom: this.end } });
            }
        }
        if (entries.length > 0) {
            this.callback(entries);
        }
    }
};
window.addEventListener = new Proxy(window.addEventListener, {
    apply(target, self, args) {
        if (args[0] === 'scroll') {
            throw new Error('no scroll listener');
        }

        return Reflect.apply(target, self, args);
    },
});

const { Application } = await import(stimulusUrl);
const { default: PageName } = await import('../assets/controllers/native_page_name_controller.js');
const application = Application.start(document.documentElement);
application.handleError = (error) => { throw error; };
application.register('native-page-name', PageName);

const settle = () => new Promise((resolve) => setTimeout(resolve, 10));
const frame = async () => {
    await settle();
    observers.forEach((observer) => observer.frame());
    await settle();
};
const said = () => (globalThis.__sent ?? []).splice(0);
const scrollTo = async (y) => {
    scroll = y;
    await frame();

    return said();
};
const open = async (content, at = 0, shortName = '') => {
    document.body.innerHTML = '';
    await settle();
    said();
    document.body.innerHTML = `<main id="main-content">${content}</main><div hidden data-controller="native-page-name"${shortName && ` data-native-page-name-short-value="${shortName}"`}></div>`;
    scroll = 0;
    await settle();
    const beforeTheFirstFrame = said();
    // Turbo puts a restored page to its place before the first frame
    scroll = at;
    await frame();

    return [...beforeTheFirstFrame.map(() => 'too early'), ...said()];
};
const nameOf = async (heading) => (await open(heading))[0]?.[2] ?? null;
const heading = (words, top = 20) => `<h1 data-top="${top}">${words}</h1>`;

const facts = {};
facts.opened = await open(heading('Ravensburger 1000'));
facts.halfUnderTheBar = await scrollTo(40);
facts.gone = await scrollTo(200);
facts.further = await scrollTo(900);
facts.backInSight = await scrollTo(0);

facts.restoredFarDown = await open(heading('Ravensburger 1000'), 900);
facts.belowTheScreen = await open(heading('Far below', 2000));
facts.pastIt = await scrollTo(3000);

// Live pages: a clock ticking beside it, other words, a heading replaced while it is out of sight, one taken away
await open(heading('Round 1') + '<p id="clock">1</p>', 300);
document.getElementById('clock').textContent = '2';
await frame();
facts.clockTicks = said();
document.querySelector('h1').firstChild.data = 'Round 2';
await frame();
facts.otherWords = said();
document.querySelector('h1').outerHTML = heading('Round 3');
await frame();
facts.replaced = said();
document.querySelector('h1').remove();
await frame();
facts.takenAway = said();

await open('<p>Loading</p>');
facts.noHeading = said();
document.querySelector('main').insertAdjacentHTML('beforeend', heading('Came later'));
await frame();
facts.cameLater = said();

await open(heading('Hidden by a script'));
document.querySelector('h1').className = 'gone-by-script';
await frame();
facts.hiddenByAScript = said();

// A short name of the page's own instead of a long heading; the heading still decides when
facts.shortName = await open(heading('Your puzzling, explained'), 0, 'Insights');
facts.shortNameGone = await scrollTo(200);
document.querySelector('h1').textContent = 'Other words';
await frame();
facts.shortNameStays = said();
facts.shortNameNoHeading = await open('<p>No heading</p>', 0, 'Insights');

facts.names = {
    onOneLine: await nameOf(heading('\n   A   puzzle\n of cats  ')),
    linesOfTheirOwn: await nameOf(heading('<span class="line">Flow</span><span class="line">500 pieces</span>')),
    lettersMarked: await nameOf(heading('Pu<b>zz</b>le')),
    labels: await nameOf(heading('My league <span class="label-pill">Pairs</span> <span class="mng-pill">Live</span>')),
    unseen: await nameOf(heading('<span class="lb-avatar"><span aria-hidden="true">J</span></span> Jane <span class="visually-hidden">(player)</span>')),
    longOne: (await nameOf(heading('Long '.repeat(60)))).length,
    markup: await nameOf(heading('Tom &amp; &lt;b&gt;Jerry')),
    onlyForReaders: await nameOf('<h1 class="visually-hidden">Said, not shown</h1>'),
    aWindowsOwn: await nameOf(`<div class="modal"><h1>In a window</h1></div>${heading('The page')}`),
    firstSeen: await nameOf(`<div class="gone-by-script"><h1>Not shown</h1></div>${heading('Shown')}<h1>Second</h1>`),
};

process.stdout.write(JSON.stringify(facts));
process.exit(0);
