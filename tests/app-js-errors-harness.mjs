// Runs what the apps' error beacon reported in December 2026 (AppJsErrorsScriptTest) - prints {scenario: 'ok' | what went wrong}
import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import vm from 'node:vm';

const require = createRequire(import.meta.url);
registerHooks({
    resolve(specifier, context, nextResolve) {
        // The scenarios bring their own lookup
        const stub = {
            '@symfony/ux-live-component': 'export const getComponent = null',
            '@hotwired/stimulus': 'export class Controller {}',
        }[specifier];

        return stub ? { url: `data:text/javascript,${stub}`, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});
const { JSDOM } = require('jsdom');
const dom = new JSDOM('<!doctype html><html><head></head><body></body></html>', { url: 'https://example.com/' });
for (const name of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MutationObserver']) {
    globalThis[name] = name === 'window' ? dom.window : dom.window[name];
}

const { loadZbarScript, isZbarGlobalReady } = await import('../assets/zbar_scripts.js');
const { readyToZoom } = await import('../assets/viewer_zoom.js');
const { disposeBootstrapInstance } = await import('../assets/left_page_release.js');
const { componentOf } = await import('../assets/live_component_ready.js');

const file = (name) => readFileSync(fileURLToPath(new URL(`../public/barcode-scanner/zbar-wasm-0.9.15/${name}`, import.meta.url)), 'utf8');
const ZBAR = { src: '/zbar-wasm.js', global: 'zbarWasm' };
const POLYFILL = { src: '/barcode-detector-polyfill.js', global: 'barcodeDetectorPolyfill' };
const tags = () => [...document.head.querySelectorAll('script')];

// What viewer_zoom.js asks of a gallery whose open slide has this picture
const viewer = (picture, plugin) => {
    const container = document.createElement('div');

    return { index: 0, plugins: [plugin, {}], $container: { get: () => container }, getSlideItem: () => ({ find: () => ({ first: () => ({ get: picture }) }) }) };
};

const scenarios = {
    // First: afterwards the decoder is there
    async 'the decoder: a failed download is tried again'() {
        const other = { src: '/other.js', global: 'zbarWasm' };
        const first = loadZbarScript(other);
        tags()[0].onerror(new Error('offline'));
        await assert.rejects(first);
        loadZbarScript(other);
        assert.equal(tags().length, 1);
        tags()[0].remove();
    },
    // Two scanners in one document, the second asks while the first one's download is still on its way
    async 'the decoder: the second scanner waits, each script runs once'() {
        const order = [];
        const scanner = async () => { await loadZbarScript(ZBAR); order.push('zbar'); await loadZbarScript(POLYFILL); order.push('polyfill'); };
        const both = [scanner(), scanner()];
        await Promise.resolve();
        assert.equal(tags().length, 1, 'one download of zbar, no polyfill before it');
        assert.deepEqual(order, []);

        // Its real file starts WebAssembly - here something with every name in it; the polyfill below is the real one
        vm.runInThisContext('var zbarWasm = new Proxy({}, { get: (all, name) => name === Symbol.toPrimitive ? () => 1 : zbarWasm });');
        tags()[0].onload();
        await new Promise((resolve) => setTimeout(resolve));
        assert.equal(tags().length, 1, 'one download of the polyfill');
        assert.ok(tags()[0].src.endsWith(POLYFILL.src));

        vm.runInThisContext(file('barcode-detector-polyfill.js'));
        tags()[0].onload();
        await Promise.all(both);
        assert.ok(isZbarGlobalReady('barcodeDetectorPolyfill'));
        assert.equal(tags().length, 0, 'no tag a copy of the page could bring back');
        await scanner();
        assert.equal(tags().length, 0, 'what ran is never run again');
    },
    // A real plugin before its picture loaded: a double tap asks for the measures at once
    async 'the photo viewer: a double tap before the picture loaded'() {
        const { default: Zoom } = await import('lightgallery/plugins/zoom/lg-zoom.es5.js');
        const picture = { getBoundingClientRect: () => ({ width: 5000, height: 10 }), offsetHeight: 10, offsetWidth: 5000 };
        const plugin = Object.create(Zoom.prototype);
        plugin.core = viewer(() => picture, plugin);
        assert.throws(() => plugin.getDragAllowedAxises(1), TypeError, 'lightGallery does it itself now: viewer_zoom.js can go');
        readyToZoom(plugin.core);
        assert.deepEqual(plugin.getDragAllowedAxises(1), { allowX: true, allowY: false });
    },
    // The slide of a picture that failed has none at all; one that is loading has it without a size
    async 'the photo viewer: no zoom before the picture is there, all of it afterwards'() {
        const { default: Zoom } = await import('lightgallery/plugins/zoom/lg-zoom.es5.js');
        const measured = { getBoundingClientRect: () => ({ width: 5000, height: 10 }), offsetHeight: 10, offsetWidth: 5000 };
        let picture;
        let zoomed = 0;
        const plugin = Object.create(Zoom.prototype);
        plugin.core = viewer(() => picture, plugin);
        assert.throws(() => plugin.getDragAllowedAxises(1), /getBoundingClientRect/, 'lightGallery does it itself now');
        plugin.setActualSize = () => { zoomed++; };
        readyToZoom(plugin.core);

        const container = plugin.core.$container.get();
        const item = container.appendChild(document.createElement('div'));
        let heard = 0;
        item.addEventListener('touchstart', () => { heard++; });
        const touch = (fingers) => {
            const event = Object.assign(new Event('touchstart', { bubbles: true, cancelable: true }), { touches: Array.from({ length: fingers }) });
            item.dispatchEvent(event);

            return [heard, event.defaultPrevented];
        };

        assert.deepEqual(plugin.getDragAllowedAxises(1), { allowX: false, allowY: false });

        for (picture of [undefined, { ...measured, complete: false, naturalWidth: 0 }, { ...measured, complete: true, naturalWidth: 0 }]) {
            heard = 0;
            plugin.setActualSize(0);
            assert.equal(zoomed, 0);
            assert.deepEqual(touch(2), [0, true], 'neither the plugin nor the page takes two fingers');
            assert.deepEqual(touch(1), [1, false], 'one finger still swipes to the next photo');
        }

        picture = { ...measured, complete: true, naturalWidth: 800 };
        heard = 0;
        plugin.setActualSize(0);
        assert.equal(zoomed, 1);
        assert.deepEqual(touch(2), [1, false]);
        assert.deepEqual(plugin.getDragAllowedAxises(1), { allowX: true, allowY: false });
    },
    // Left while it opened, closed by its form's answer before the wait was over
    async 'a window: closing when the wait is over'() {
        const timers = [];
        let disposed = 0;
        const instance = {
            _element: document.createElement('div'), _isShown: true, _isTransitioning: true, _showElement() {},
            dispose() { disposed++; this._element = null; },
        };
        disposeBootstrapInstance(instance, (callback) => timers.push(callback));
        instance._isShown = false;
        timers.shift()();
        assert.equal(disposed, 0, 'its last callback would have met an emptied window');
        instance._isTransitioning = false;
        timers.shift()();
        assert.equal(disposed, 1);
        assert.equal(timers.length, 0);
    },
    // The usual case on the add form: the third person's window was never opened
    async 'a window: never opened'() {
        disposeBootstrapInstance(null, () => assert.fail('nothing to wait for'));
    },
    async 'a window: never waits for ever'() {
        const timers = [];
        let disposed = 0;
        const instance = { _element: document.createElement('div'), _isShown: false, _isTransitioning: true, dispose() { disposed++; } };
        disposeBootstrapInstance(instance, (callback) => timers.push(callback));
        for (let round = 0; round < 10 && timers.length > 0; round++) { timers.shift()(); }
        assert.equal(disposed, 1);
    },
    async 'the comparison table: its header strip comes later'() {
        globalThis.ResizeObserver = class { observe() {} disconnect() {} };
        const frames = [];
        globalThis.requestAnimationFrame = (callback) => frames.push(callback);
        const { default: ComparisonTable } = await import('../assets/controllers/comparison_table_controller.js');
        const table = Object.assign(new ComparisonTable(), { hasFloatTarget: false, hasTableTarget: false });
        Object.defineProperty(table, 'floatTarget', { configurable: true, get() { throw new Error('Missing target element "float"'); } });
        table.connect();
        frames.shift()();

        const strip = document.createElement('div');
        table.hasFloatTarget = true;
        Object.defineProperty(table, 'floatTarget', { value: strip });
        table.floatTargetConnected(strip);
        frames.shift()();
        assert.equal(strip.querySelectorAll('table.cmp-table').length, 1);
    },
    async 'the feed: a component that comes late is found'() {
        const element = document.body.appendChild(document.createElement('div'));
        let asked = 0;
        const find = async () => { if (++asked < 3) { throw new Error('Component not found'); } return 'component'; };
        assert.equal(await componentOf(element, find, async () => {}), 'component');
        element.remove();
    },
    async 'the feed: a page that went is no error'() {
        const element = document.body.appendChild(document.createElement('div'));
        const find = async () => { element.remove(); throw new Error('Component not found'); };
        assert.equal(await componentOf(element, find, async () => {}), null);
    },
};

const results = {};
for (const [name, scenario] of Object.entries(scenarios)) {
    // A scenario that failed half way leaves nothing to the next one
    tags().forEach((tag) => tag.remove());
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}
console.log(JSON.stringify(results));
process.exit(0);
