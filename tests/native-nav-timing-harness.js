// Runs the apps' inline navigation timing script from base.html.twig (handed over by
// tests/Controller/Native/NativeNavTimingScriptTest.php exactly as a page rendered it) in a fake WebView on a fake clock
// and prints what it sent as JSON. Turbo's events carry what Turbo 8 puts in them (turbo:visit's action, turbo:load's
// timing from new Date().getTime()).

const fs = require('fs');
const vm = require('vm');

const { script } = JSON.parse(fs.readFileSync(0, 'utf8'));

function webView({ path, navigationName, visibility }) {
    const beacons = [];
    const listeners = {};
    const documentListeners = {};
    const timers = [];
    const attributes = {};
    const state = { clock: 1000 };
    const navigation = { name: navigationName, type: 'navigate', responseStart: 120.4, domContentLoadedEventEnd: 0 };
    const paints = [];

    class FakeDate {
        getTime() { return state.clock; }
    }

    class FakeBlob {
        constructor(parts, options) { this.parts = parts; this.type = options && options.type; }
    }

    const sandbox = {
        JSON, Object, String, Math,
        Date: FakeDate,
        Blob: FakeBlob,
        navigator: {
            sendBeacon: (url, blob) => {
                beacons.push({ url, type: blob.type, payload: JSON.parse(blob.parts.join('')) });
                return true;
            },
        },
        location: { pathname: path },
        performance: {
            getEntriesByType: (type) => (type === 'navigation' ? [navigation] : []),
            getEntriesByName: (name) => paints.filter((paint) => paint.name === name),
        },
        setTimeout: (callback, delay) => { timers.push({ callback, delay }); return timers.length; },
        clearTimeout: (id) => { if (timers[id - 1]) { timers[id - 1].callback = null; } },
        addEventListener: (type, listener) => { (listeners[type] = listeners[type] || []).push(listener); },
        document: {
            visibilityState: visibility,
            documentElement: { hasAttribute: (name) => attributes[name] === true },
            addEventListener: (type, listener) => { (documentListeners[type] = documentListeners[type] || []).push(listener); },
        },
    };
    sandbox.window = sandbox;
    vm.createContext(sandbox);

    return {
        beacons, state, navigation, paints, attributes, sandbox,
        run: () => vm.runInContext(script, sandbox),
        at: (time) => { state.clock = time; },
        fire: (type, event) => (listeners[type] || []).forEach((listener) => listener(event || { type })),
        fireOnDocument: (type, detail) => (documentListeners[type] || []).forEach((listener) => listener({ type, detail })),
        runTimers: () => timers.splice(0).forEach((timer) => timer.callback && timer.callback()),
        listenerCounts: () => {
            const counts = {};
            Object.keys(listeners).forEach((type) => { counts[type] = listeners[type].length; });
            Object.keys(documentListeners).forEach((type) => { counts[`document:${type}`] = documentListeners[type].length; });
            return counts;
        },
    };
}

const app = webView({ path: '/en/hub', navigationName: 'https://myspeedpuzzling.com/en/hub', visibility: 'visible' });
app.run();
app.run(); // Turbo runs the body's scripts again on every visit

// The first page: loaded, painted, its own turbo:load without timing
app.navigation.domContentLoadedEventEnd = 480.2;
app.paints.push({ name: 'first-contentful-paint', startTime: 510.7 });
app.navigation.loadEventEnd = 600;
app.fire('load');
app.runTimers();
app.fireOnDocument('turbo:load', { url: 'https://myspeedpuzzling.com/en/hub', timing: {} });

const visitTo = (pathname) => { app.sandbox.location.pathname = pathname; };

// 1. A tapped link
app.at(10000); app.fireOnDocument('turbo:click', {});
app.at(10050); app.fireOnDocument('turbo:visit', { action: 'advance' });
visitTo('/en/puzzle/018d0002-0000-0000-0000-000000000001');
app.at(10400); app.fireOnDocument('turbo:load', { timing: { visitStart: 10050, requestStart: 10052, requestEnd: 10300, visitEnd: 10400 } });

// 2. Back - a restore visit, never timed from an earlier tap
app.at(19990); app.fireOnDocument('turbo:click', {});
app.at(20000); app.fireOnDocument('turbo:visit', { action: 'restore' });
visitTo('/en/hub');
app.at(20260); app.fireOnDocument('turbo:load', { timing: { visitStart: 20000, requestStart: 20001, requestEnd: 20200, visitEnd: 20260 } });

// 3. A submitted form, Turbo visiting its redirect with the response it already has
app.at(30000); app.fireOnDocument('turbo:submit-start', {});
app.at(30500); app.fireOnDocument('turbo:submit-end', {});
app.at(30600); app.fireOnDocument('turbo:visit', { action: 'advance' });
visitTo('/en/added-time-recap/0190aaaa');
app.at(30700); app.fireOnDocument('turbo:load', { timing: { visitStart: 30600, requestStart: 30601, requestEnd: 30601, visitEnd: 30700 } });

// 4. A tapped link whose page redirects: Turbo completes the first visit without turbo:load and follows with a replace
app.at(40000); app.fireOnDocument('turbo:click', {});
app.at(40010); app.fireOnDocument('turbo:visit', { action: 'advance' });
app.at(40300); app.fireOnDocument('turbo:visit', { action: 'replace' });
visitTo('/en/puzzle/018d0002-0000-0000-0000-000000000002');
app.at(40400); app.fireOnDocument('turbo:load', { timing: { visitStart: 40300, requestStart: 40301, requestEnd: 40301, visitEnd: 40400 } });

const hide = () => { app.sandbox.document.visibilityState = 'hidden'; app.fireOnDocument('visibilitychange'); };
const show = () => { app.sandbox.document.visibilityState = 'visible'; app.fireOnDocument('visibilitychange'); };

// 5. A shell hiding the web view for a moment while it moves it to the pushed screen: nothing is sent for it, the
// visit is timed and says how long it was hidden
app.at(50000); app.fireOnDocument('turbo:click', {});
app.at(50010); app.fireOnDocument('turbo:visit', { action: 'advance' });
app.at(50020); hide();
app.at(50060); show();
app.runTimers();
app.at(50400); app.fireOnDocument('turbo:load', { timing: { visitStart: 50010, requestStart: 50011, requestEnd: 50300, visitEnd: 50400 } });
const afterFlip = app.beacons.length;

// 6. The app goes to the background mid-visit: 3 s later what was gathered is sent; the visit says it was hidden
app.at(55000); app.fireOnDocument('turbo:visit', { action: 'advance' });
app.at(55100); hide();
app.at(58100); app.runTimers();
const afterBackground = app.beacons.length;
app.at(59000); show();
app.at(59500); app.fireOnDocument('turbo:load', { timing: { visitStart: 55000, requestStart: 55001, requestEnd: 59000, visitEnd: 59500 } });

// 7. A form in a frame (no visit follows), then a tap: a tap
app.at(59600); app.fireOnDocument('turbo:submit-start', {});
app.at(59700); app.fireOnDocument('turbo:submit-end', {});
app.at(59800); app.fireOnDocument('turbo:click', {});
app.at(59810); app.fireOnDocument('turbo:visit', { action: 'advance' });
app.at(59900); app.fireOnDocument('turbo:load', { timing: { visitStart: 59810, requestStart: 59811, requestEnd: 59880, visitEnd: 59900 } });

// 8. A snapshot shown first (a preview render), the fresh page after it
app.at(60000); app.fireOnDocument('turbo:click', {});
app.at(60010); app.fireOnDocument('turbo:visit', { action: 'advance' });
app.attributes['data-turbo-preview'] = true;
app.at(60025); app.fireOnDocument('turbo:render', {});
app.attributes['data-turbo-preview'] = false;
app.at(60300); app.fireOnDocument('turbo:render', {});
app.at(60301); app.fireOnDocument('turbo:load', { timing: { visitStart: 60010, requestStart: 60011, requestEnd: 60250, visitEnd: 60301 } });

// 9. Seven more: a batch of 10 goes 2 s later, the rest when the page is left
for (let i = 0; i < 7; i++) {
    const start = 70000 + i * 1000;
    app.at(start); app.fireOnDocument('turbo:visit', { action: 'advance' });
    app.at(start + 100); app.fireOnDocument('turbo:load', { timing: { visitStart: start, requestStart: start + 1, requestEnd: start + 80, visitEnd: start + 100 } });
}
const beforeTimer = app.beacons.length;
app.runTimers();
const afterTimer = app.beacons.length;
app.fire('pagehide');
const afterPagehide = app.beacons.length;

// 10. A long session: at most 100 samples in a web view's life
for (let i = 0; i < 150; i++) {
    const start = 100000 + i * 1000;
    app.at(start); app.fireOnDocument('turbo:visit', { action: 'advance' });
    app.at(start + 100); app.fireOnDocument('turbo:load', { timing: { visitStart: start, requestStart: start + 1, requestEnd: start + 80, visitEnd: start + 100 } });
}
app.runTimers();
app.fire('pagehide');

// A tab loaded in the background (iOS preloads tabs): its cold sample says it was hidden. A document first loaded at
// another page: no cold sample
const background = webView({ path: '/en/puzzle', navigationName: 'https://myspeedpuzzling.com/en/puzzle', visibility: 'hidden' });
background.run();
background.paints.push({ name: 'first-contentful-paint', startTime: 700 });
background.at(2500);
background.fire('load');
background.runTimers();
background.fire('pagehide');

const elsewhere = webView({ path: '/en/puzzle', navigationName: 'https://myspeedpuzzling.com/native/tab/puzzles?x=1', visibility: 'visible' });
elsewhere.run();
elsewhere.fire('load');
elsewhere.runTimers();
elsewhere.fire('pagehide');

// A first paint reported only after the load: the cold sample waits for it; a WebView that never reports one: 5 s
const latePaint = webView({ path: '/en/hub', navigationName: 'https://myspeedpuzzling.com/en/hub', visibility: 'visible' });
latePaint.run();
latePaint.navigation.domContentLoadedEventEnd = 300;
latePaint.fire('load');
latePaint.runTimers();
latePaint.runTimers();
latePaint.paints.push({ name: 'first-contentful-paint', startTime: 900 });
latePaint.runTimers();
latePaint.fire('pagehide');

const neverPaints = webView({ path: '/en/hub', navigationName: 'https://myspeedpuzzling.com/en/hub', visibility: 'visible' });
neverPaints.run();
neverPaints.navigation.domContentLoadedEventEnd = 300;
neverPaints.fire('load');
for (let i = 0; i < 10; i++) { neverPaints.runTimers(); }
const neverPaintsBeforeLastTry = neverPaints.beacons.length;
neverPaints.runTimers();
neverPaints.fire('pagehide');

process.stdout.write(JSON.stringify({
    listeners: app.listenerCounts(),
    beacons: app.beacons,
    afterFlip,
    afterBackground,
    beforeTimer,
    afterTimer,
    afterPagehide,
    samplesInAll: app.beacons.reduce((sum, beacon) => sum + beacon.payload.samples.length, 0),
    largestBatch: Math.max(...app.beacons.map((beacon) => beacon.payload.samples.length)),
    backgroundBeacons: background.beacons,
    elsewhereBeacons: elsewhere.beacons,
    latePaintSamples: latePaint.beacons.map((beacon) => beacon.payload.samples),
    neverPaintsBeforeLastTry,
    neverPaintsSamples: neverPaints.beacons.map((beacon) => beacon.payload.samples),
}));
