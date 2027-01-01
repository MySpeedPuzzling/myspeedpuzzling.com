// Runs assets/native_action_list.js in jsdom with an app that has the component, for tests/NativeActionListScriptTest.php.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const line = (id, words, { more = '', small = '', end = '', attributes = '' } = {}) => `<li><button type="button" class="dropdown-item ${more}" id="${id}" ${attributes}>
    <span class="action-list-icon"><i class="bi bi-x"></i></span><span class="action-list-words">${words}${small && `<small>${small}</small>`}</span>${end && `<span class="action-list-end">${end}</span>`}</button></li>`;
const { window } = new JSDOM(`<html data-bridge-components="share action-list"><body>
    <button id="dots" aria-expanded="false">…</button>
    <ul class="dropdown-menu action-list" id="list" data-list-title="Camp <b>Sight" data-list-row="Camp <b>Sight · 00:48:20" data-list-note="00:48:20" data-list-picture="/p.webp" style="display: none">
        ${line('add', 'Add a\n   solve')}
        ${line('hidden', 'Not for you', { attributes: 'hidden' })}
        <li><hr class="dropdown-divider"></li>
        <li><h6 class="dropdown-header"> Moderation </h6></li>
        ${line('lend', 'Lend', { end: '<svg></svg><span class="visually-hidden">Members only</span>' })}
        ${line('offers', 'Offers', { end: 'New', small: 'Two of them', attributes: 'data-list-note-spare' })}
        <li><hr class="dropdown-divider"></li>
        <li><form><input type="hidden" name="_token" value="t">${line('delete', 'Delete', { more: 'action-list-danger' })}</form></li>
    </ul>
    <ul class="action-list" id="order">
        <li><button class="dropdown-item" aria-current="true"><span class="action-list-icon"><i class="bi bi-check-lg"></i></span><span class="action-list-words">Newest</span></button></li>
        <li><button class="dropdown-item"><span class="action-list-icon"></span><span class="action-list-words">Oldest</span></button></li>
    </ul></body></html>`, { url: 'https://msp.test/', virtualConsole: new (createRequire(import.meta.url)('jsdom').VirtualConsole)() });

globalThis.window = window;
globalThis.document = window.document;
Object.defineProperty(globalThis, 'navigator', { value: window.navigator, configurable: true });
window.isNativeApp = true;

const sent = [];
window.HotwireNative = { web: { send: (message) => { sent.push(message); return String(sent.length); } } };

const { openNativeList, linesOf } = await import('../assets/native_action_list.js');
const $ = (selector) => window.document.querySelector(selector);
const wait = (ms = 0) => new Promise((resolve) => { setTimeout(resolve, ms); });
const clicked = [];
window.document.addEventListener('click', (event) => clicked.push(event.target.id));

const open = async () => {
    const opened = openNativeList($('#dots'), $('#list'));
    await wait(20);

    return opened;
};

const scenarios = {
    async 'the lines go to the app as words, in their groups'() {
        assert.equal(await open(), true);
        const [{ component, event, data }] = sent;
        assert.deepEqual([component, event], ['action-list', 'open']);
        assert.deepEqual([data.title, data.row, data.note, data.picture], ['Camp <b>Sight', 'Camp <b>Sight · 00:48:20', '00:48:20', '/p.webp']);
        assert.deepEqual(data.lines.map(({ label }) => label), ['Add a solve', 'Lend', 'Offers', 'Delete']);
        assert.equal(new Set(data.lines.map(({ group }) => group)).size, 3);
        assert.deepEqual(data.lines.map(({ heading }) => heading), [null, 'Moderation', null, null]);
        assert.deepEqual(data.lines.map(({ members }) => members), [null, 'Members only', null, null]);
        assert.deepEqual(data.lines.map(({ end }) => end), [null, null, 'New', null]);
        assert.deepEqual([data.lines[2].note, data.lines[2].spare], ['Two of them', true]);
        assert.deepEqual(data.lines.map(({ danger }) => danger), [false, false, false, true]);
        assert.equal($('#dots').getAttribute('aria-expanded'), 'true');
    },
    async 'a second tap on the way asks once'() {
        assert.equal(await open(), true);
        assert.equal(sent.length, 1);
    },
    async 'the tapped line is clicked for real'() {
        sent[0].callback({ data: { line: 3 } });
        assert.deepEqual(clicked, ['delete']);
        assert.equal($('#dots').getAttribute('aria-expanded'), 'false');
    },
    async 'closed without a choice, nothing is clicked and it opens again'() {
        await open();
        sent[1].callback({ data: { line: null } });
        assert.deepEqual(clicked, ['delete']);
        await open();
        assert.equal(sent.length, 3);
        sent[2].callback({ data: { line: null } });
    },
    async 'an app that never answers holds nothing for long'() {
        await open();
        await wait(1050);
        await open();
        assert.equal(sent.length, 5);
        sent[4].callback({ data: { line: null } });
    },
    async 'a line that is gone from the page by then is not clicked'() {
        await open();
        $('#add').parentElement.remove();
        sent[5].callback({ data: { line: 0 } });
        assert.deepEqual(clicked, ['delete']);
    },
    async 'where one thing is chosen: a tick, no icons'() {
        const lines = linesOf($('#order'));
        assert.deepEqual(lines.map(({ chosen, icon }) => [chosen, icon === null]), [[true, true], [false, true]]);
    },
    async 'a list the phone cannot show stays the page\'s own'() {
        const list = $('#list');
        list.dataset.nativeList = 'page';
        assert.equal(await open(), false);
        delete list.dataset.nativeList;
        window.document.body.classList.add('links-as-before');
        assert.equal(await open(), false);
        window.document.body.classList.remove('links-as-before');
        list.insertAdjacentHTML('beforeend', '<li><input type="search"></li>');
        assert.equal(await open(), false);
        list.lastElementChild.innerHTML = '<a class="dropdown-item">Two faces</a>';
        assert.equal(await open(), false);
        list.lastElementChild.remove();
    },
    async 'so does every list in an app without the component, and on the web'() {
        window.document.documentElement.dataset.bridgeComponents = 'share';
        assert.equal(await open(), false);
        window.document.documentElement.dataset.bridgeComponents = 'share action-list';
        window.isNativeApp = false;
        assert.equal(await open(), false);
        window.isNativeApp = true;
        assert.equal(sent.length, 6);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
