// Runs the real Turbo, assets/frame_lost.js, assets/sending.js and assets/frame_more.js in jsdom, for tests/FrameLostScriptTest.php:
// frames whose content is another one after a choice or a letter typed, and whose answer does not come. Virtual time
// (harness-clock.mjs), nothing is waited for by the real one. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const table = (part) => `<nav class="parts"><a id="a" href="/league?table=a" data-turbo-frame="table">A</a> <a id="b" href="/league?table=b" data-turbo-frame="table">B</a></nav><p class="rows">${part}</p>`;
const found = (word) => `<ul class="rows"><li>${word} <form id="add" action="/add" method="post"><button>Add</button></form></li></ul>`;
const page = `<!DOCTYPE html><html><head><title>Page</title></head><body>
    <turbo-frame id="table" data-says-lost=".parts">${table('of A')}</turbo-frame>
    <form id="search" action="/search" method="get" data-turbo-frame="results"><input name="q"></form>
    <turbo-frame id="results" data-says-lost>${found('first')}</turbo-frame>
    <turbo-frame id="other"><a id="plain" href="/other">Other</a><p class="rows">other</p></turbo-frame>
    <div id="toast-container" data-not-sent="Not sent" data-lost-action="Check if it worked" data-lost-view="It did not load." data-again-text="Try again"></div>
    <template id="floating-message-template"><div data-kind="trouble"><p data-floating-message-text></p></div></template>
    </body></html>`;
const { window } = new JSDOM(page, { url: 'https://msp.test/here', pretendToBeVisual: true });

for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) {
        globalThis[key] = window[key];
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal']) {
    globalThis[key] = window[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'getComputedStyle']) {
    globalThis[key] = window[key].bind(window);
}
window.scrollTo = globalThis.scrollTo = () => {};
globalThis.window = window;
globalThis.document = window.document;


const clock = createVirtualClock();
installVirtualClock(clock, [window]);

// Turbo throws a failed request, and a missing frame nobody dealt with, again: a browser writes it to the console
const thrown = [];
process.on('unhandledRejection', (error) => thrown.push(error?.name));
console.error = () => {};

// path + search → how it ends: 'lost', {status, type, body}, or what the page then holds. `holds`: answered when the scenario says so
const server = { got: [], answers: {}, holds: null };
globalThis.fetch = window.fetch = async (url, options = {}) => {
    const to = new URL(String(url.url ?? url));
    const asked = to.pathname + to.search;
    server.got.push(asked);

    if (server.holds !== null) {
        await new Promise((resolve, reject) => {
            server.holds.push(resolve);
            options.signal?.addEventListener('abort', () => reject(Object.assign(new Error('Stopped'), { name: 'AbortError' })));
        });
    }

    const answer = server.answers[asked] ?? server.answers.all;

    if (answer === 'lost') {
        throw new TypeError('Failed to fetch');
    }

    const response = typeof answer === 'string'
        ? new Response(`<!DOCTYPE html><title>Page</title>${answer}`, { headers: { 'Content-Type': 'text/html' } })
        : new Response(answer.body ?? '<!DOCTYPE html><title>Error</title><p>An error page</p>', { status: answer.status ?? 200, headers: { 'Content-Type': answer.type ?? 'text/html' } });
    Object.defineProperty(response, 'url', { value: to.href });

    return response;
};
globalThis.CSS = window.CSS = { escape: (text) => text };
globalThis.IntersectionObserver = window.IntersectionObserver = class { observe() {} unobserve() {} disconnect() {} };
await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
(await import('../assets/sending.js')).installSending();
(await import('../assets/frame_more.js')).installFrameMore();
(await import('../assets/frame_lost.js')).installFrameLost();

const $ = (selector) => document.querySelector(selector);
const press = async (selector) => {
    $(selector).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
    await clock.advance(50);
};
const search = async (word) => {
    $('#search input').value = word;
    $('#search').requestSubmit();
    await clock.advance(50);
};
const answer = (id, content) => `<turbo-frame id="${id}">${content}</turbo-frame>`;
const state = (id) => ({
    rows: $(`#${id} .rows`)?.textContent.replace(' Add', '') ?? null,
    words: $(`#${id} > .ls-words`)?.textContent ?? null,
    said: [...document.querySelectorAll('#toast-container [data-floating-message-text]')].map((text) => text.textContent),
});
const LOST = { rows: null, words: 'It did not load.Try again', said: [] };
const FAILURES = ['lost', { status: 500 }, { status: 503, type: 'text/plain', body: 'Busy' }, { status: 502, body: '' }, { status: 200 }];

async function open(answers = {}) {
    await clock.advance(30000);
    clock.reset();
    document.documentElement.innerHTML = new window.DOMParser().parseFromString(page, 'text/html').documentElement.innerHTML;
    Object.assign(server, { got: [], answers, holds: null });
    thrown.length = 0;
}

const scenarios = {
    async 'a choice that does not load: the choice stays, its words stand under it, again brings it'() {
        for (const failure of FAILURES) {
            await open({ all: failure });
            const asked = [];
            $('#table').addEventListener('frame-lost', ({ detail }) => asked.push(new URL(detail.url, 'https://msp.test').search));
            const parts = $('.parts');
            await press('#b');
            assert.deepEqual([state('table'), asked, $('.parts') === parts], [LOST, ['?table=b'], true], JSON.stringify(failure));
            const line = $('#table > .ls-words');
            await press('#table .ls-again');
            assert.deepEqual([state('table'), $('#table > .ls-words') === line, server.got], [LOST, true, ['/league?table=b', '/league?table=b']], 'again in vain: nothing blinks');
            server.answers = { all: answer('table', table('of B')) };
            await press('#table .ls-again');
            assert.deepEqual([state('table'), server.got.length], [{ rows: 'of B', words: null, said: [] }, 3]);
            assert.equal(thrown.includes('TurboFrameMissingError'), false);
        }
    },
    async 'another choice after a failure works as always'() {
        await open({ '/league?table=b': { status: 500 }, '/league?table=a': answer('table', table('of A')) });
        await press('#b');
        await press('#a');
        assert.deepEqual([state('table'), server.got], [{ rows: 'of A', words: null, said: [] }, ['/league?table=b', '/league?table=a']]);
    },
    async 'a search that does not load: once in the list, no message beside it; again asks what is typed by now'() {
        for (const failure of FAILURES) {
            await open({ all: failure });
            await search('river');
            assert.deepEqual(state('results'), LOST, JSON.stringify(failure));
            $('#search input').value = 'lake';
            $('#results .ls-again').focus();
            server.answers = { all: answer('results', found('lake')) };
            await press('#results .ls-again');
            assert.deepEqual([state('results'), server.got.at(-1), document.activeElement.id], [{ rows: 'lake', words: null, said: [] }, '/search?q=lake', 'results'], 'the focus is not lost with the button');
        }
    },
    async 'the latest question wins'() {
        await open({ '/search?q=river': 'lost', '/search?q=lake': answer('results', found('lake')) });
        server.holds = [];
        await search('river');
        await search('lake');
        server.holds[1]();
        await clock.advance(50);
        server.holds[0]();
        await clock.advance(50);
        assert.deepEqual(state('results'), { rows: 'lake', words: null, said: [] });
    },
    async 'something changed in the list that fails: the rows stay, a message says it'() {
        for (const [failure, says] of [['lost', 'Check if it worked'], [{ status: 500 }, 'Check if it worked']]) {
            await open({ all: failure });
            await press('#add button');
            assert.deepEqual(state('results'), { rows: 'first', words: null, said: [says] }, JSON.stringify(failure));
        }
    },
    async 'the words in a copy of the page kept for Back still work'() {
        await open({ all: { status: 500 } });
        await press('#b');
        await search('river');
        document.body.replaceWith(document.body.cloneNode(true));
        server.answers = { '/league?table=b': answer('table', table('of B')), '/search?q=river': answer('results', found('river')) };
        await clock.advance(50);

        for (const [id, rows] of [['table', 'of B'], ['results', 'river']]) {
            if ($(`#${id} .ls-again`) !== null) {
                await press(`#${id} .ls-again`);
            }

            assert.deepEqual(state(id), { rows, words: null, said: [] });
        }
    },
    async 'any other frame, and the pages of online events, are as before'() {
        await open({ all: 'lost' });
        await press('#plain');
        assert.deepEqual(state('other'), { rows: 'other', words: null, said: [] });
        await open({ all: 'lost' });
        document.body.classList.add('links-as-before');
        await press('#b');
        assert.deepEqual(state('table'), { rows: 'of A', words: null, said: [] });
    },
};

const results = {};
for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = clock.errors.length === 0 ? 'ok' : String(clock.errors.splice(0)[0]?.stack);
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
