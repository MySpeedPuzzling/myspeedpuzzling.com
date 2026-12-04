// Runs the apps' inline JS error beacon from base.html.twig (handed over by
// tests/Controller/Native/NativeJsErrorScriptTest.php exactly as a page rendered it) in a fake WebView and prints
// what it sent as JSON. The script runs twice in the same window, as Turbo runs it again on every visit.

const fs = require('fs');
const vm = require('vm');

const { script } = JSON.parse(fs.readFileSync(0, 'utf8'));

const beacons = [];
const listeners = {};

class FakeErrorEvent {
    constructor(init) { Object.assign(this, init); }
}

class FakeBlob {
    constructor(parts, options) { this.parts = parts; this.type = options && options.type; }
}

const sandbox = {
    JSON, Object, String, parseInt,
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
};
sandbox.window = sandbox;
vm.createContext(sandbox);

const fire = (type, event) => (listeners[type] || []).forEach((listener) => listener(event));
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

process.stdout.write(JSON.stringify({
    firstPage,
    beacons,
    listeners: { error: (listeners.error || []).length, unhandledrejection: (listeners.unhandledrejection || []).length },
}));
