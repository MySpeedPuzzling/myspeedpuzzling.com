// Runs the inline asset-failure script from base.html.twig (handed over by
// tests/AssetFailureScriptTest.php exactly as a page rendered it) in a fake
// browser, one page load after another, and prints what each load did as JSON.
// The script fails open by design, so a mistake in it would otherwise be silent
// forever - or, worse, reload a page in a loop.
//
// A scenario is a list of page loads. Each load says how it was reached
// ('navigate' starts a new history entry, 'reload' keeps it) and which /build
// files fail on it: 'error' fires an error event on the element, 'sweep' leaves
// a stylesheet without a sheet for the load-time sweep, 'both' does both.
//
// A file's answer in `network` may be a list: one answer per refetch, the last
// one stays ('after' holds an answer back that many ms). `events` of a load are
// what the window tells the page later on: [{ type, after }], `after` in ms, or
// [{ type, afterRefetches }] right after that many refetches have begun.

const fs = require('fs');
const vm = require('vm');
const nodeCrypto = require('crypto');

const { script, scenarios } = JSON.parse(fs.readFileSync(0, 'utf8'));

function integrityOf(body) {
    return 'sha384-' + nodeCrypto.createHash('sha384').update(body).digest('base64');
}

async function run(scenario) {
    const storage = {};
    let historyState = null;
    const loads = [];

    for (const load of scenario.loads) {
        if (load.via === 'navigate') historyState = null;
        if (load.via === 'reload' && scenario.storage === 'wiped on reload') {
            for (const key of Object.keys(storage)) delete storage[key];
        }

        const did = { via: load.via, beacons: [], reloads: 0, refetches: [], cacheDeletes: [] };
        const listeners = { error: [], load: [], beforeunload: [], pagehide: [], pageshow: [] };
        const failing = load.failing || [];
        const network = scenario.network || {};
        const answersOf = (url) => [].concat(network[url] || []);
        const stalls = Object.keys(network).some((url) => answersOf(url).some((answer) => answer.status === 'stalled'));
        const bodyOf = (url) => (answersOf(url).find((answer) => typeof answer.body === 'string' && answer.status === 200) || {}).body;
        const askedFor = {};

        const element = (asset) => {
            const isScript = asset.url.endsWith('.js');
            const integrity = asset.integrity === 'auto' && bodyOf(asset.url) !== undefined
                ? integrityOf(bodyOf(asset.url))
                : (asset.integrity && asset.integrity !== 'auto' ? asset.integrity : null);

            return {
                tagName: isScript ? 'SCRIPT' : 'LINK',
                src: isScript ? asset.url : '',
                href: isScript ? '' : asset.url,
                getAttribute: (name) => (name === 'integrity' ? integrity : null),
            };
        };

        const sessionStorage = {
            getItem: (key) => {
                if (scenario.storage === 'unavailable') throw new Error('SecurityError');
                return key in storage ? storage[key] : null;
            },
            setItem: (key, value) => {
                if (scenario.storage === 'unavailable') throw new Error('SecurityError');
                storage[key] = String(value);
            },
        };

        const sandbox = {
            JSON, Promise, Object, String, parseInt, Uint8Array,
            // Time runs fast here. The script's 10 s refetch deadline fires after 20 ms only where a download is
            // meant to stall; elsewhere it gets 2 s, so a refetch that hashes its bytes on a loaded CI runner is
            // not cut off as a timeout (the flake of 2026-11: 'refetch' => 'timeout' instead of 'intact').
            // Its own waits before it asks again (1.5, 3, 12 and 30 s) take 20 ms.
            setTimeout: (callback, delay) => setTimeout(callback, Math.min(delay, delay === 10000 && !stalls ? 2000 : 20)).unref(),
            clearTimeout: (timer) => clearTimeout(timer),
            btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
            crypto: { subtle: nodeCrypto.webcrypto.subtle },
            navigator: {
                serviceWorker: scenario.controlled ? { controller: {} } : {},
                webdriver: scenario.webdriver === true,
                sendBeacon: (url, body) => { did.beacons.push({ url, payload: JSON.parse(body) }); return true; },
            },
            document: {
                querySelector: (selector) => (selector === 'meta[name="msp-rendered-at"]'
                    ? { getAttribute: () => String(scenario.renderedAt) }
                    : null),
                querySelectorAll: () => (load.stylesheets || []).map((url) => {
                    const asset = failing.find((candidate) => candidate.url === url);
                    const broken = asset !== undefined && asset.via !== 'error';
                    return { ...element(asset || { url }), sheet: broken ? null : { cssRules: { length: 12 } } };
                }),
            },
            history: {
                get state() { return historyState; },
                replaceState: (state) => { historyState = JSON.parse(JSON.stringify(state)); },
            },
            sessionStorage,
            caches: {
                keys: () => Promise.resolve(['static-v7', 'images-v7']),
                open: (cacheName) => Promise.resolve({
                    keys: () => Promise.resolve([
                        ...(scenario.cached || []).map((url) => ({ url })),
                        { url: 'https://myspeedpuzzling.com/build/app.css' },
                        { url: 'https://myspeedpuzzling.com/fonts/rubik/rubik-latin.woff2' },
                    ]),
                    delete: (request) => { did.cacheDeletes.push(cacheName + ' ' + request.url); return Promise.resolve(true); },
                }),
            },
            fetch: (url, options) => {
                did.refetches.push({ url, cache: options.cache });
                const answers = answersOf(url);
                askedFor[url] = (askedFor[url] || 0) + 1;
                const answer = answers[Math.min(askedFor[url], answers.length) - 1];
                if (!answer || answer.status === 0) return Promise.reject(new TypeError('Failed to fetch'));
                if (answer.status === 'stalled') return new Promise(() => {});
                const bytes = Buffer.from(answer.body || '');

                const response = {
                    ok: answer.status >= 200 && answer.status < 300,
                    status: answer.status,
                    arrayBuffer: () => Promise.resolve(bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.length)),
                };

                return new Promise((resolve) => (answer.after ? setTimeout(() => resolve(response), answer.after) : resolve(response)));
            },
            location: {
                pathname: '/en/hub',
                reload: () => { did.reloads++; },
            },
            addEventListener: (type, listener) => { if (listeners[type]) listeners[type].push(listener); },
        };
        sandbox.window = sandbox;

        vm.runInNewContext(script, sandbox);

        for (const asset of failing) {
            if (asset.via === 'sweep') continue;
            for (const listener of listeners.error) listener({ target: element(asset) });
        }
        await new Promise((resolve) => setTimeout(resolve, 10));
        for (const listener of listeners.load) listener({});
        for (const event of load.events || []) {
            if (event.afterRefetches !== undefined) {
                const giveUpAt = Date.now() + 3000;
                while (did.refetches.length < event.afterRefetches && Date.now() < giveUpAt) await new Promise((resolve) => setTimeout(resolve, 1));
            } else {
                await new Promise((resolve) => setTimeout(resolve, event.after));
            }
            for (const listener of listeners[event.type]) listener({ persisted: event.persisted === true });
        }
        // Wait until the script has gone quiet (nothing new for 60 ms), at most 3 s - a fixed 50 ms was not
        // enough on a loaded runner.
        const signature = () => JSON.stringify([did.beacons.length, did.reloads, did.refetches.length, did.cacheDeletes.length, storage]);
        let last = signature();
        let quietSince = Date.now();
        const startedAt = Date.now();
        while (Date.now() - quietSince < 60 && Date.now() - startedAt < 3000) {
            await new Promise((resolve) => setTimeout(resolve, 10));
            const now = signature();
            if (now !== last) { last = now; quietSince = Date.now(); }
        }

        did.historyMarked = !!(historyState && historyState.mspAssetHeal);
        loads.push(did);
    }

    return { name: scenario.name, loads };
}

(async () => {
    const results = [];

    for (const scenario of scenarios) {
        results.push(await run(scenario));
    }

    process.stdout.write(JSON.stringify(results));
})().catch((error) => {
    process.stderr.write(String(error && error.stack || error));
    process.exit(1);
});
