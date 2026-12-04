// Runs the apps' inline JS error beacon from base.html.twig (handed over by
// tests/Controller/Native/NativeJsErrorScriptTest.php exactly as a page rendered it) in a fake WebView and prints
// what it sent as JSON. The script runs three times in the same window, as Turbo runs it again on every visit; the
// third page leaves, hides and comes back (pagehide / beforeunload / visibilitychange) on a fake clock.

const fs = require('fs');
const vm = require('vm');

const { script } = JSON.parse(fs.readFileSync(0, 'utf8'));

const beacons = [];
const listeners = {};
const documentListeners = {};
let clock = 1000000;

class FakeErrorEvent {
    constructor(init) { Object.assign(this, init); }
}

class FakeBlob {
    constructor(parts, options) { this.parts = parts; this.type = options && options.type; }
}

class FakeDate {
    getTime() { return clock; }
}

const sandbox = {
    JSON, Object, String, parseInt,
    Date: FakeDate,
    ErrorEvent: FakeErrorEvent,
    Blob: FakeBlob,
    navigator: {
        sendBeacon: (url, blob) => {
            beacons.push({ url, type: blob.type, payload: JSON.parse(blob.parts.join('')) });
            return true;
        },
    },
    location: { pathname: '/en/membership', href: 'https://myspeedpuzzling.com/en/membership?plan=yearly' },
    addEventListener: (type, listener) => { (listeners[type] = listeners[type] || []).push(listener); },
    document: {
        visibilityState: 'visible',
        addEventListener: (type, listener) => { (documentListeners[type] = documentListeners[type] || []).push(listener); },
    },
};
sandbox.window = sandbox;
vm.createContext(sandbox);

const fire = (type, event) => (listeners[type] || []).forEach((listener) => listener(event));
const fireOnDocument = (type) => (documentListeners[type] || []).forEach((listener) => listener({ type }));
const visibility = (state) => {
    sandbox.document.visibilityState = state;
    fireOnDocument('visibilitychange');
};
const error = (message, line) => fire('error', new FakeErrorEvent({
    message,
    filename: 'https://myspeedpuzzling.com/build/store_subscription_controller.abc12345.js?v=1#x',
    lineno: line,
    colno: 7,
}));

vm.runInContext(script, sandbox);

// Skipped: a cross-origin script's "Script error.", a ResizeObserver notice, a failed resource load (no ErrorEvent)
fire('error', new FakeErrorEvent({ message: 'Script error.', filename: '', lineno: 0, colno: 0 }));
fire('error', new FakeErrorEvent({ message: 'ResizeObserver loop completed with undelivered notifications.', filename: '', lineno: 0, colno: 0 }));
fire('error', { type: 'error', target: {} });

// The same error twice counts once; then 7 distinct ones - 5 per page in all
error('Uncaught TypeError: a is undefined', 1);
error('Uncaught TypeError: a is undefined', 1);
for (let i = 2; i <= 7; i++) {
    error('Uncaught TypeError: e' + i, i);
}
const firstPage = beacons.length;

// A Turbo visit runs the script again: no second listener, a fresh budget
vm.runInContext(script, sandbox);
const rejection = new Error('Bad answer');
rejection.name = 'SyntaxError';
rejection.stack = 'SyntaxError: Bad answer\n    at parse (https://myspeedpuzzling.com/build/app.0123abcd.js?x=1:12:34)\n    at next (https://myspeedpuzzling.com/build/runtime.js:1:2)';
fire('unhandledrejection', { reason: rejection });
fire('unhandledrejection', { reason: 'plain text' });
const secondPage = beacons.length;

// A lazy chunk's load failing as webpack reports it (an unhandled rejection of a ChunkLoadError)
const chunkLoadError = (id) => {
    const reason = new Error('Loading chunk ' + id + ' failed.\n(error: https://myspeedpuzzling.com/build/' + id + '.7d864b41.js)');
    reason.name = 'ChunkLoadError';
    reason.stack = 'ChunkLoadError: Loading chunk ' + id + ' failed.\n    at r.f.j (https://myspeedpuzzling.com/build/runtime.43465583.js:1:6236)';
    fire('unhandledrejection', { reason });
};

// Third page: the app goes to the background and comes back, the page is left and restored
vm.runInContext(script, sandbox);
visibility('hidden');
error('Uncaught TypeError: in the background', 1);
chunkLoadError(101);
visibility('visible');
error('Uncaught TypeError: back again', 1);
// Hidden without an event (a WebView that is not on screen): other errors are reported, a chunk load is not
sandbox.document.visibilityState = 'hidden';
chunkLoadError(102);
error('Uncaught TypeError: not on screen', 1);
sandbox.document.visibilityState = 'visible';
chunkLoadError(103);
// beforeunload: quiet for 10 s (a download fires it without leaving)
fire('beforeunload', {});
error('Uncaught TypeError: while unloading', 1);
clock += 11000;
error('Uncaught TypeError: the page stayed', 1);
fire('pagehide', {});
chunkLoadError(104);
error('Uncaught TypeError: after pagehide', 1);
fire('pageshow', { persisted: true });
error('Uncaught TypeError: restored', 1);

// A new visit after a pagehide (never reset by pageshow) is reported again
fire('pagehide', {});
vm.runInContext(script, sandbox);
error('Uncaught TypeError: next visit', 1);

process.stdout.write(JSON.stringify({
    firstPage,
    secondPage,
    beacons,
    listeners: {
        error: (listeners.error || []).length,
        unhandledrejection: (listeners.unhandledrejection || []).length,
        pagehide: (listeners.pagehide || []).length,
        pageshow: (listeners.pageshow || []).length,
        beforeunload: (listeners.beforeunload || []).length,
        visibilitychange: (documentListeners.visibilitychange || []).length,
    },
}));
