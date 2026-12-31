// Runs the real Turbo and assets/organizer_leave_guard.js in jsdom, for tests/OrganizerLeaveGuardScriptTest.php: a page with
// two long forms, each with its guard, saved, refused and left. Turbo takes over every submit (preventDefault), which must
// never read as "not saved". Prints {scenario: "ok" | error}. Another guard file to try: GUARD=<path>.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// What the apps' shell asks before it goes back (native_leave_guard_controller.js): on every page of the apps
const page = (title) => `<!DOCTYPE html><html><head><title>${title}</title></head><body>
    <div id="back" data-controller="native-leave-guard" data-native-leave-guard-windows-value="true"></div>
    <form id="a" action="/save-a" method="post" data-controller="organizer-edit-form"><input name="a"><button>Save</button></form>
    <form id="b" action="/save-b" method="post" data-controller="organizer-edit-form"><input name="b"><button>Save</button></form>
    <a id="link" href="/elsewhere">Elsewhere</a></body></html>`;
const { window } = new JSDOM(page('Event'), { url: 'https://msp.test/event', pretendToBeVisual: true });

for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) {
        globalThis[key] = window[key];
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal']) {
    globalThis[key] = window[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
    globalThis[key] = window[key].bind(window);
}
window.scrollTo = () => {};
globalThis.scrollTo = () => {};
globalThis.window = window;
globalThis.document = window.document;

// Turbo throws a failed request again after it has said so: a browser writes it to the console
process.on('unhandledRejection', (error) => {
    if (error?.message !== 'Failed to fetch') {
        throw error;
    }
});

// The server: what each address was sent, how a save ends, and the title of the last page it answered with
const server = { saved: [], status: 303, down: false, answered: null };
globalThis.fetch = window.fetch = async (url, options = {}) => {
    const to = new URL(String(url.url ?? url));
    const html = { 'Content-Type': 'text/html; charset=utf-8' };
    // The answer comes in a later task, as over a network: what the page does right after sending (the tab closing) happens
    // while the form is on its way
    await new Promise((resolve) => { setTimeout(resolve, 0); });

    if ((options.method ?? 'GET').toUpperCase() !== 'POST') {
        server.answered = 'Elsewhere';

        return new Response(page('Elsewhere'), { status: 200, headers: html });
    }
    if (server.down) {
        throw new TypeError('Failed to fetch');
    }
    server.saved.push(to.pathname);

    server.answered = server.status === 303 ? 'Saved' : 'Refused';

    const response = new Response(page(server.answered), { status: server.status === 303 ? 200 : server.status, headers: html });
    Object.defineProperties(response, {
        redirected: { value: server.status === 303 },
        url: { value: server.status === 303 ? 'https://msp.test/event?saved' : to.href },
    });

    return response;
};

const GUARD = process.env.GUARD ? pathToFileURL(path.resolve(process.env.GUARD)).href : '../assets/organizer_leave_guard.js';
const { LeaveGuard } = await import(GUARD);
await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);

const asked = [];
let answer = true;
window.confirm = (question) => {
    asked.push(question);

    return answer;
};

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

// What Turbo has still to do, from what it says on the document - never from how long it has taken (a 60 ms pause read a
// save that a busy CI runner had not sent yet as "nothing sent", 2026-12-22). Turbo starts a request within the submit or
// the click itself (turbo:before-fetch-request is dispatched synchronously), so right after the action it is known whether
// anything is on its way, and each way ends with an event of its own.
const pending = [];
let changed = () => {};
const heard = (name) => {
    const at = pending.indexOf(name);

    if (at !== -1) {
        pending.splice(at, 1);
        changed();
    }
};
document.addEventListener('turbo:before-fetch-request', (event) => {
    // A save ends with turbo:submit-end (and what it brings, below), a link's visit when its page is shown
    pending.push(event.target instanceof window.HTMLFormElement ? 'turbo:submit-end' : 'turbo:load');
});
document.addEventListener('turbo:submit-end', (event) => {
    if (event.detail.success) {
        // The page the save was redirected to: a visit with the answer Turbo already has
        pending.push('turbo:load');
    } else if (event.detail.fetchResponse) {
        // A refused form, shown again without a visit
        pending.push('turbo:render');
    }
    heard('turbo:submit-end');
});
document.addEventListener('turbo:render', () => heard('turbo:render'));
document.addEventListener('turbo:load', () => heard('turbo:load'));

// Until everything the last action set going has ended, however busy the machine is; the watchdog only ends a run in which
// Turbo never finishes (that scenario fails with what is missing)
const settle = async () => {
    await pause(0);

    if (pending.length > 0) {
        await new Promise((resolve, reject) => {
            const watchdog = setTimeout(() => {
                changed = () => {};
                reject(new Error(`Turbo never ended: ${pending.splice(0).join(', ')}`));
            }, 10000);
            changed = () => {
                if (pending.length === 0) {
                    clearTimeout(watchdog);
                    changed = () => {};
                    resolve();
                }
            };
        });
    }
    // What listens to the same last event
    await pause(0);
};
const $ = (id) => document.getElementById(id);
const save = async (id) => {
    $(id).requestSubmit($(id).querySelector('button'));
    await settle();
};
const closing = () => !window.dispatchEvent(new window.Event('beforeunload', { cancelable: true }));
const left = () => document.title;
const held = () => $('back').getAttribute('data-native-leave-guard-held-value') === 'true';

let guards = {};

// A fresh page at /event; `typed` = the forms with something unsaved. The page a save or a link brings has guards of its own
async function open(...typed) {
    await settle();
    Object.values(guards).forEach((guard) => guard.stop());
    document.documentElement.innerHTML = new window.DOMParser().parseFromString(page('Event'), 'text/html').documentElement.innerHTML;
    window.history.replaceState(window.history.state, '', '/event');
    Object.assign(server, { saved: [], status: 303, down: false, answered: null });
    answer = true;
    guards = Object.fromEntries(['a', 'b'].map((id) => {
        const form = $(id);

        return [id, new LeaveGuard(form, () => form.isConnected && typed.includes(id), `leave ${id}?`, window, `lose ${id}?`)];
    }));
    asked.length = 0;
    await pause(0);
}

const visit = async () => {
    $('link').click();
    await settle();
};

const scenarios = {
    async 'a change and its own Save: no question, saved, the next page shown'() {
        await open('a');
        await save('a');
        assert.deepEqual([asked, server.saved, left()], [[], ['/save-a'], 'Saved']);
    },
    async 'the tab may close while the form is on its way'() {
        await open('a');
        $('a').requestSubmit();
        await pause(0);
        assert.equal(closing(), false);
        await settle();
    },
    async 'two forms unsaved, one saved, "Cancel": nothing is sent, both stay guarded'() {
        for (const [saved, other] of [['a', 'b'], ['b', 'a']]) {
            await open('a', 'b');
            answer = false;
            await save(saved);
            assert.deepEqual([asked, server.saved, left()], [[`lose ${other}?`], [], 'Event'], saved);
            assert.deepEqual([guards.a.unsaved(), guards.b.unsaved(), closing()], [true, true, true], saved);
            asked.length = 0;
            await visit();
            assert.deepEqual([asked.length, left()], [1, 'Event'], 'a link still asks, once');
            answer = true;
            await save(saved);
            assert.deepEqual([server.saved, left()], [[`/save-${saved}`], 'Saved'], 'and the Save works after all');
        }
    },
    async 'two forms unsaved, one saved, "OK": asked once, saved'() {
        for (const [saved, other] of [['a', 'b'], ['b', 'a']]) {
            await open('a', 'b');
            await save(saved);
            assert.deepEqual([asked, server.saved, left()], [[`lose ${other}?`], [`/save-${saved}`], 'Saved'], saved);
        }
    },
    async 'a refused answer (422): the form that came back asks'() {
        await open('a');
        server.status = 422;
        await save('a');
        assert.deepEqual([asked, left(), guards.a.leaving], [[], 'Refused', false]);
    },
    async 'nothing reached the server: both forms are still there and guarded'() {
        await open('a', 'b');
        server.down = true;
        await save('a');
        assert.deepEqual([server.saved, left()], [[], 'Event']);
        assert.deepEqual([guards.a.unsaved(), guards.b.unsaved(), closing()], [true, true, true]);
    },
    async 'a link: "Cancel" stays, "OK" leaves; nothing typed, nothing asked'() {
        await open('b');
        answer = false;
        await visit();
        assert.deepEqual([asked, left(), closing()], [['leave b?'], 'Event', true]);
        answer = true;
        await visit();
        assert.deepEqual([asked, left()], [['leave b?', 'leave b?'], 'Elsewhere']);
        await open();
        await visit();
        assert.deepEqual([asked, left()], [[], 'Elsewhere']);
    },
    async 'the apps hold Back while something is unsaved, never over a Save'() {
        await open('a');
        assert.equal(held(), true);
        $('a').requestSubmit();
        await pause(0);
        assert.equal(held(), false, 'on its way');
        await settle();
        assert.deepEqual([asked, left(), held()], [[], 'Saved', false]);
    },
    async 'the apps, a Save that failed: Back is held again, the next Save asks nothing'() {
        await open('a');
        server.down = true;
        await save('a');
        assert.deepEqual([held(), left()], [true, 'Event']);
        server.down = false;
        await save('a');
        assert.deepEqual([asked, left(), held()], [[], 'Saved', false]);
    },
    async 'the apps, a refused answer (422): the form that came back holds Back, its Save asks nothing'() {
        await open('a');
        server.status = 422;
        await save('a');
        // As the form's controllers do with the page Turbo brought: the old guards end, the refused form gets one of its own
        Object.values(guards).forEach((guard) => guard.stop());
        const form = $('a');
        guards = { a: new LeaveGuard(form, () => form.isConnected, 'leave a?', window) };
        await pause(0);
        assert.deepEqual([held(), asked, left()], [true, [], 'Refused']);
        server.status = 303;
        await save('a');
        assert.deepEqual([asked, left(), held()], [[], 'Saved', false]);
    },
    async 'the apps, a link: "Cancel" keeps the hold, "OK" ends it before the visit'() {
        await open('a');
        answer = false;
        await visit();
        assert.equal(held(), true);
        answer = true;
        let atVisit = null;
        window.addEventListener('turbo:before-visit', () => { atVisit = held(); }, { once: true });
        await visit();
        assert.deepEqual([atVisit, left()], [false, 'Elsewhere']);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
