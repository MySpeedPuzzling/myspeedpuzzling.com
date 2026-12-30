// This phone's permission in Settings → Notifications (assets/controllers/native_push_controller.js, mode `settings`) with the
// real Stimulus in jsdom and a phone that answers what the scenario says, for tests/PushStateRowScriptTest.php: whoever has
// not allowed notifications always finds the button that turns them on. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        const stubs = {
            '@hotwired/stimulus': stimulusUrl,
            '@hotwired/hotwire-native-bridge': 'data:text/javascript,export const BridgeComponent = globalThis.ThePhone;',
            bootstrap: 'data:text/javascript,export const Modal = {};export const Tooltip = {};export const Popover = {};export const Dropdown = {};export const Offcanvas = {};export const Collapse = {};',
        };

        return stubs[specifier] ? { url: stubs[specifier], format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<main></main>', { url: 'https://msp.test/en/notification-settings', pretendToBeVisual: true });

for (const name of ['document', 'localStorage', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'MutationObserver', 'AbortController', 'AbortSignal']) {
    globalThis[name] = window[name];
}
globalThis.window = window;

const visits = [];
window.Turbo = { visit: (url, options) => visits.push([url, options?.action]) };
let serverAnswers = true;
const posted = [];
globalThis.fetch = async (url) => {
    posted.push(url);

    return { ok: serverAnswers };
};

const { Application, Controller } = await import(stimulusUrl);
let phone = {};
const asked = [];
globalThis.ThePhone = class extends Controller {
    enabled = true;

    send(event, data, reply) {
        asked.push(event);
        reply?.({ data: phone[event] ?? phone.status });
    }
};
const { default: Push } = await import('../assets/controllers/native_push_controller.js');
const app = Application.start(window.document.documentElement);
let failed = null;
app.handleError = (error) => {
    failed ??= error;
};
app.register('native-push', Push);

const settle = () => new Promise((resolve) => { setTimeout(resolve, 10); });
const target = (name) => window.document.querySelector(`[data-native-push-target="${name}"]`);
const shown = () => ['undeterminedValue', 'deniedValue', 'grantedValue', 'failed', 'way'].filter((name) => !target(name).hidden);
const ALLOWED = { permission: 'granted', token: 'abc', environment: 'sandbox', installationId: 'one', appVersion: '1.5.0' };

/** The row as push/_settings_macros.html.twig prints it for a phone the server does not know yet */
async function open(answers, { refetch = false } = {}) {
    phone = answers;
    serverAnswers = true;
    visits.length = 0;
    posted.length = 0;
    asked.length = 0;
    window.localStorage.clear();
    // The shell's answer is kept per page, and a page is its <body>
    const body = window.document.createElement('body');
    window.document.body.replaceWith(body);
    body.innerHTML = `<div class="ns-push is-pending" data-controller="native-push" data-native-push-mode-value="settings" data-native-push-register-url-value="/native/push/register"
            data-native-push-csrf-token-value="t" data-native-push-player-id-value="p" data-native-push-registered-value="false" data-native-push-refetch-value="${refetch}">
        <span data-native-push-target="granted" hidden></span><span data-native-push-target="undetermined"></span><span data-native-push-target="denied" hidden></span>
        <span data-native-push-target="failed" hidden></span><span data-native-push-target="grantedValue" hidden></span>
        <button data-native-push-target="undeterminedValue" data-action="native-push#enable"></button>
        <button data-native-push-target="deniedValue" data-action="native-push#openSettings" hidden></button>
        <span data-native-push-target="way" hidden></span></div>`;
    await settle();
}

const scenarios = {
    'not asked yet: the button that turns them on': async () => {
        await open({ status: { permission: 'undetermined' } });
        assert.deepEqual(shown(), ['undeterminedValue']);
        assert.equal(window.document.querySelector('.is-pending'), null, 'the row stayed invisible');
    },
    'an answer nobody understands: the button too': async () => {
        await open({ status: {} });
        assert.deepEqual(shown(), ['undeterminedValue']);
    },
    'said no: the way to the phone\'s settings': async () => {
        await open({ status: { permission: 'denied' } });
        assert.deepEqual(shown(), ['deniedValue']);
        target('deniedValue').click();
        assert.deepEqual(asked, ['status', 'settings']);
    },
    'turned on: allowed, and "Phone" joins the ways': async () => {
        await open({ status: { permission: 'undetermined' }, request: ALLOWED });
        target('undeterminedValue').click();
        await settle();
        assert.deepEqual(shown(), ['grantedValue', 'way']);
        assert.deepEqual(posted, ['/native/push/register']);
        assert.deepEqual(visits, [], 'the first page has everything already');
    },
    'turned on in a topic: its phone switches are fetched, once': async () => {
        await open({ status: { permission: 'undetermined' }, request: ALLOWED }, { refetch: true });
        assert.deepEqual(visits, []);
        target('undeterminedValue').click();
        await settle();
        assert.deepEqual(visits, [['https://msp.test/en/notification-settings', 'replace']]);
    },
    'the server did not take the phone: said so, the button stays, nothing is fetched': async () => {
        await open({ status: { permission: 'undetermined' }, request: ALLOWED }, { refetch: true });
        serverAnswers = false;
        target('undeterminedValue').click();
        await settle();
        assert.deepEqual(shown(), ['undeterminedValue', 'failed']);
        assert.deepEqual(visits, []);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    failed = null;

    try {
        await run();
        results[name] = failed === null ? 'ok' : `in the controller: ${failed.message}`;
    } catch (error) {
        results[name] = String((failed ?? error)?.message);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
