// Runs the live stream's controller (assets/controllers/mercure_hub_controller.js, real @hotwired/stimulus) in jsdom for
// tests/MercureHubScriptTest.php with a recording EventSource and Turbo's stream source registry stubbed: the stream
// survives Turbo visits that ask for the same topics, closes on a page without it, opens a new one for other topics, and
// waits instead of reconnecting every 3 s when a network path cuts it right after it opens. Timers of 10 s and longer
// are recorded, never run (the backoff). Scenario names on stdin as JSON, one fact object per scenario on stdout.
//
// By hand: echo '["sameTopicsKeepTheStream"]' | node tests/mercure-hub-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboStub = 'data:text/javascript,' + encodeURIComponent(`
export function connectStreamSource(source) { globalThis.streamSources.add(source); source.addEventListener('message', (event) => globalThis.streamed.push(event.data)); }
export function disconnectStreamSource(source) { globalThis.streamSources.delete(source); }`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/turbo') {
            return { url: turboStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/hub', pretendToBeVisual: true });
const { window } = dom;

// Every EventSource the controller opens, with what the hub would do to it
class RecordingEventSource extends window.EventTarget {
    static CONNECTING = 0;
    static OPEN = 1;
    static CLOSED = 2;

    constructor(url) {
        super();
        this.url = String(url);
        this.readyState = RecordingEventSource.CONNECTING;
        globalThis.opened.push(this);
    }

    close() {
        this.readyState = RecordingEventSource.CLOSED;
    }

    // The hub answers: the stream is open
    hubOpens() {
        this.readyState = RecordingEventSource.OPEN;
        this.dispatchEvent(new window.Event('open'));
    }

    // The connection dropped: the browser will reconnect by itself (CONNECTING)
    drops() {
        this.readyState = RecordingEventSource.CONNECTING;
        this.dispatchEvent(new window.Event('error'));
    }

    sends(data) {
        this.dispatchEvent(new window.MessageEvent('message', { data }));
    }
}

window.EventSource = RecordingEventSource;
const nativeSetTimeout = window.setTimeout.bind(window);
globalThis.longTimers = [];
window.setTimeout = (callback, ms = 0) => {
    if (ms >= 10000) {
        globalThis.longTimers.push({ callback, ms });
        return -1;
    }
    return nativeSetTimeout(callback, ms);
};

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MessageEvent', 'EventSource']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.opened = [];
globalThis.streamSources = new Set();
globalThis.streamed = [];

const { Application } = await import(stimulusUrl);
const { default: MercureHubController, RELEASE_GRACE_MS, QUICK_FAILURE_MS } = await import('../assets/controllers/mercure_hub_controller.js');

const application = Application.start(document.documentElement);
application.register('mercure-hub', MercureHubController);

const settle = (ms = 20) => new Promise((resolve) => nativeSetTimeout(resolve, ms));
const HUB = 'https://example.test/.well-known/mercure';
const player = (topics = ['/unread-count/p1', '/conversations/p1']) => `<div data-controller="mercure-hub" data-mercure-hub-mercure-url-value="${HUB}" data-mercure-hub-topics-value='${JSON.stringify(topics)}' style="display: none;"></div>`;

// A Turbo visit as the document sees it: the new <body> in place, its controllers connected, then turbo:load
async function visit(html) {
    const body = document.createElement('body');
    body.innerHTML = `<main>Page</main>${html}`;
    document.body.replaceWith(body);
    await settle();
    document.dispatchEvent(new Event('turbo:load'));
    await settle(0);
}

// Three quick failures in a row: the stream closed, a backoff waiting
function cutThreeTimes(source) {
    for (let i = 0; i < 3; i++) {
        source.hubOpens();
        source.drops();
    }
}

const live = () => globalThis.opened.filter((source) => source.readyState !== RecordingEventSource.CLOSED);
const setVisibility = (state) => {
    Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });
    document.dispatchEvent(new Event('visibilitychange'));
};

async function reset() {
    await visit('');
    await settle(RELEASE_GRACE_MS + 50);
    globalThis.opened = [];
    globalThis.streamed = [];
    globalThis.longTimers = [];
}

const scenarios = {
    // Ten visits of a signed-in player: one stream, never closed, one stream source for Turbo
    async sameTopicsKeepTheStream() {
        await reset();
        for (let i = 0; i < 10; i++) {
            await visit(player());
        }
        await settle(RELEASE_GRACE_MS + 50);

        return { opened: globalThis.opened.length, live: live().length, streamSources: globalThis.streamSources.size };
    },

    // A page with a topic of its own opens a stream for it and closes the other; a signed-out page closes it once loaded
    async otherTopicsAndSignOut() {
        await reset();
        await visit(player());
        await visit(player(['/unread-count/p1', '/conversations/p1', '/conversation/c9']));
        const afterOtherTopics = { opened: globalThis.opened.length, live: live().length, url: live()[0]?.url ?? null };
        await visit('');
        const duringGrace = live().length;
        await settle(RELEASE_GRACE_MS + 50);

        return { afterOtherTopics, duringGrace, afterGrace: live().length, streamSources: globalThis.streamSources.size };
    },

    // Turbo Streams go to Turbo, JSON to `mercure:message` on the document - also after visits
    async messagesAreRouted() {
        await reset();
        await visit(player());
        await visit(player());
        const json = [];
        document.addEventListener('mercure:message', (event) => json.push(event.detail));
        const source = live()[0];
        source.hubOpens();
        source.sends('<turbo-stream action="replace" target="notifications-unread-count"><template>3</template></turbo-stream>');
        source.sends('{"type":"progress","done":5}');

        return { streamed: globalThis.streamed.length, json };
    },

    // A path that cuts the stream right after it opens: no reconnect every 3 s - it waits, longer each time, and tries at
    // once when the page is shown again; a stream that lived long is no quick failure
    async quickFailuresBackOff() {
        await reset();
        await visit(player());
        const source = live()[0];
        for (let i = 0; i < 3; i++) {
            source.hubOpens();
            source.drops();
        }
        const afterThree = { closed: source.readyState === RecordingEventSource.CLOSED, waits: globalThis.longTimers.map((timer) => timer.ms) };

        // The wait ends: a new stream, which fails quickly again - a longer wait
        globalThis.longTimers.shift().callback();
        const second = live()[0];
        second.hubOpens();
        second.drops();
        const waits = globalThis.longTimers.map((timer) => timer.ms);

        setVisibility('hidden');
        setVisibility('visible');
        const reopenedOnShow = live().length === 1 && globalThis.opened.length === 3;

        // A healthy stream that drops once (the hub's own timeout, a network change) is left to the browser
        const third = live()[0];
        const realNow = Date.now;
        third.hubOpens();
        Date.now = () => realNow() + QUICK_FAILURE_MS + 1000;
        third.drops();
        Date.now = realNow;

        return { afterThree, waits, reopenedOnShow, healthyDropKept: third.readyState !== RecordingEventSource.CLOSED };
    },

    // The hub answered with an error and the browser gave up (CLOSED): the next visit opens it again
    async closedByAnErrorThenAVisit() {
        await reset();
        await visit(player());
        const first = live()[0];
        first.readyState = RecordingEventSource.CLOSED;
        first.dispatchEvent(new Event('error'));
        await visit(player());

        return { opened: globalThis.opened.length, live: live().length };
    },

    // iOS hands back a closed stream after the background: shown again, it opens anew
    async closedStreamReopensWhenShown() {
        await reset();
        await visit(player());
        live()[0].close();
        setVisibility('hidden');
        setVisibility('visible');

        return { opened: globalThis.opened.length, live: live().length };
    },

    // Offline for a while puts the stream in a backoff; the network back (`online`) opens it at once, the count anew
    async networkBackDuringBackoff() {
        await reset();
        await visit(player());
        cutThreeTimes(live()[0]);
        const waiting = { live: live().length, waits: globalThis.longTimers.length };
        window.dispatchEvent(new Event('online'));
        const reopened = { opened: globalThis.opened.length, live: live().length };
        // The count started over: one quick failure is left to the browser's own retry
        live()[0].hubOpens();
        live()[0].drops();

        return { waiting, reopened, leftToTheBrowser: live().length === 1 };
    },

    // The Android shell's "shown again" (its WebViews always report visible) during a backoff: open at once
    async shownAgainDuringBackoff() {
        await reset();
        await visit(player());
        cutThreeTimes(live()[0]);
        document.dispatchEvent(new Event('msp:shown-again'));

        return { opened: globalThis.opened.length, live: live().length };
    },

    // A visit during a backoff opens at once but keeps the count: a path that still cuts the stream costs one connection
    // a visit, never the browser's retries every 3 s
    async visitDuringBackoff() {
        await reset();
        await visit(player());
        cutThreeTimes(live()[0]);
        await visit(player());
        const reopened = { opened: globalThis.opened.length, live: live().length };
        live()[0].hubOpens();
        live()[0].drops();

        return { reopened, backToTheBackoff: live().length === 0, waits: globalThis.longTimers.map((timer) => timer.ms) };
    },

    // An open stream is never reopened by these signals
    async openStreamLeftAlone() {
        await reset();
        await visit(player());
        live()[0].hubOpens();
        window.dispatchEvent(new Event('online'));
        document.dispatchEvent(new Event('msp:shown-again'));
        setVisibility('visible');
        await visit(player());

        return { opened: globalThis.opened.length };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const answers = [];

for (const name of names) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: String(error && error.stack ? error.stack : error) });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
