// Runs assets/action_list.js with Bootstrap's own dropdown in jsdom, for tests/ActionListScriptTest.php. jsdom has no popovers:
// the two methods are stood in for. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const PAGE = `<div id="row"><a href="/result" id="under">Result</a><div class="dropdown">
    <button id="dots" data-bs-toggle="dropdown" aria-expanded="false">…</button>
    <ul class="dropdown-menu action-list" data-list-title="Camp <b>Sight" data-list-note="00:48:20" data-list-picture="/p.webp" data-list-close="Close">
        <li><a class="dropdown-item" href="#edit" id="edit">Edit</a></li>
        <li id="gap"><hr class="dropdown-divider"></li>
        <li><button class="dropdown-item" id="delete">Delete</button></li>
    </ul></div></div>
    <div class="dropdown"><button id="other" data-bs-toggle="dropdown">Language</button><ul class="dropdown-menu"><li><a class="dropdown-item" href="#cs">Čeština</a></li></ul></div>
    <div id="long-list">${['p1', 'p2'].map((id) => `<div data-puzzle-id="${id}"><a class="puzzle-row-name" href="/puzzle/${id}">Puzzle ${id}</a><div class="puzzle-row-meta">500&nbsp;pieces · Brand</div>
        <div class="dropdown"><a id="dots-${id}" role="button" href="/puzzle/${id}" data-bs-toggle="dropdown" aria-expanded="false">…</a>
        <ul class="dropdown-menu action-list" data-lines="0|1" data-item="i-${id}" data-no-picture><div class="puzzle-dropdown-actions-${id}" style="display: contents;"></div></ul></div></div>`).join('')}</div>
    <template id="row-menu-lines" data-close="Close"><li><a class="dropdown-item" href="/copy/00000000-0000-7000-8000-0000000000a2">Your copy</a></li><li><a class="dropdown-item" href="/add/00000000-0000-7000-8000-0000000000a1">Add</a></li></template>`;

const { window } = new JSDOM(PAGE, { url: 'https://msp.test/', pretendToBeVisual: true });
const phone = Object.assign(new window.EventTarget(), { matches: true });
window.matchMedia = (query) => (query.includes('575.98') ? phone : Object.assign(new window.EventTarget(), { matches: false }));

for (const name of ['document', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'NodeFilter', 'DOMParser', 'getComputedStyle', 'MutationObserver', 'ShadowRoot', 'SVGElement', 'AbortController']) {
    globalThis[name] = window[name];
}

globalThis.window = window;
// The frames of a page nothing holds up, unless a scenario lets them come late
let framesAfter = 0;
globalThis.requestAnimationFrame = (callback) => setTimeout(() => callback(performance.now()), framesAfter);
globalThis.cancelAnimationFrame = (frame) => clearTimeout(frame);
const popovers = (on) => {
    for (const name of ['showPopover', 'hidePopover']) {
        if (on) {
            window.HTMLElement.prototype[name] = () => {};
        } else {
            delete window.HTMLElement.prototype[name];
        }
    }
};
Object.defineProperty(window.HTMLElement.prototype, 'popover', { set(value) { this.setAttribute('popover', value); }, configurable: true });

// Bootstrap's arrows walk over what can be seen
window.HTMLElement.prototype.getClientRects = () => [{}];

const { installActionLists, CLOSING_MS } = await import('../assets/action_list.js');
const { opens } = await import('../assets/action_list.js');
const { Modal } = require('bootstrap');
const { LATEST_MS } = await import('../assets/after_closing.js');
installActionLists(require('bootstrap').Dropdown);

const $ = (selector) => window.document.querySelector(selector);
const list = $('.action-list');
const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const click = (element, detail = 1) => element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail }));
const tap = (element) => {
    element.dispatchEvent(new window.Event('pointerdown', { bubbles: true, cancelable: true }));
    click(element);
};
const key = (name, target = window.document.activeElement) => target.dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }));
// false: the browser follows no link
const tapped = (selector) => click($(selector));
const heard = [];
$('#row').addEventListener('click', (event) => heard.push(event.target.id || event.target.className || event.target.tagName));
$('#under').addEventListener('click', (event) => event.preventDefault());

const scenarios = {
    async 'from the bottom on a phone: name, second line, picture and × on top, the focus on the list'() {
        tap($('#dots'));
        assert.equal(list.classList.contains('show'), true);
        assert.equal(list.getAttribute('popover'), 'manual');
        assert.equal(list.firstElementChild.className, 'action-list-head');
        assert.equal($('.action-list-name b').textContent, 'Camp <b>Sight', 'as text, never as HTML');
        assert.equal($('.action-list-name small').textContent, '00:48:20');
        assert.equal($('.action-list-picture img').getAttribute('src'), '/p.webp');
        assert.equal($('.action-list-head button').getAttribute('aria-label'), 'Close');
        assert.equal(list.nextElementSibling.className, 'action-list-shade');
        assert.equal(window.document.activeElement, list);
    },
    async 'a tap on the name or a gap does nothing, in the list or around it'() {
        tap($('#dots'));
        heard.length = 0;
        tap($('.action-list-name b'));
        tap($('#gap'));
        assert.equal(list.classList.contains('show'), true);
        assert.deepEqual(heard, []);
    },
    async 'a tap beside it closes it and reaches nothing, neither does the second of a double tap'() {
        tap($('#dots'));
        heard.length = 0;
        tap($('.action-list-shade'));
        tap($('#under'));
        assert.equal(list.classList.contains('show'), false);
        assert.deepEqual(heard, []);
        assert.equal(window.document.activeElement, $('#dots'));
        await wait(400);
        tap($('#under'));
        assert.deepEqual(heard, ['under']);
    },
    async 'closed, it is the same list as before'() {
        const before = list.outerHTML;
        tap($('#dots'));
        tap($('.action-list-head button'));
        assert.equal(list.hasAttribute('data-closing'), true);
        await wait(CLOSING_MS + 50);
        assert.equal(list.outerHTML.replace(/ (style|class|data-popper-placement)="[^"]*"/g, ''), before.replace(/ (style|class|data-popper-placement)="[^"]*"/g, ''));
        assert.equal($('.action-list-shade, .action-list-head'), null);
    },
    async 'the strip behind Safari\'s bar lies in the list, only where the page has one and not in the apps'() {
        const root = window.document.documentElement;
        const inTheList = async () => {
            tap($('#dots'));
            const strips = list.querySelectorAll('.bottom-edge').length;
            tap($('.action-list-head button'));
            await wait(CLOSING_MS + 50);
            assert.equal(list.querySelector('.bottom-edge'), null, 'gone with the list');

            return strips;
        };

        assert.equal(await inTheList(), 0, 'the page of an online event');
        window.document.body.insertAdjacentHTML('beforeend', '<div class="bottom-edge" aria-hidden="true"></div>');
        assert.equal(await inTheList(), 1);
        root.classList.add('native-app');
        assert.equal(await inTheList(), 0, 'in the apps');
        root.classList.remove('native-app');
        $('body > .bottom-edge').remove();
    },
    async 'with the keyboard: the first line, the arrows, Escape back to the button'() {
        $('#dots').focus();
        key('Enter');
        click($('#dots'), 0);
        assert.equal(window.document.activeElement.id, 'edit');
        key('ArrowDown');
        assert.equal(window.document.activeElement.id, 'delete');
        key('Escape');
        assert.equal(list.classList.contains('show'), false);
        assert.equal(window.document.activeElement.id, 'dots');
    },
    async 'opened again while it goes down'() {
        tap($('#dots'));
        tap($('#dots'));
        tap($('#dots'));
        await wait(CLOSING_MS + 50);
        assert.equal(list.getAttribute('popover'), 'manual');
        assert.equal(window.document.querySelectorAll('.action-list-head').length, 1);
        assert.equal(window.document.querySelectorAll('.action-list-shade').length, 1);
    },
    async 'the page is kept for Back without it'() {
        tap($('#dots'));
        window.document.dispatchEvent(new window.Event('turbo:before-cache'));
        assert.equal(list.hasAttribute('popover') || list.classList.contains('show'), false);
        assert.equal($('.action-list-shade'), null);
    },
    async 'a wider window closes it'() {
        tap($('#dots'));
        phone.dispatchEvent(new window.Event('change'));
        assert.equal(list.classList.contains('show'), false);
    },
    async 'beside its button on a computer and in a browser without popovers'() {
        phone.matches = false;
        tap($('#dots'));
        assert.equal(list.hasAttribute('popover'), false);
        assert.equal(window.document.activeElement, list);
        tap($('#dots'));
        phone.matches = true;
        popovers(false);
        tap($('#dots'));
        assert.equal(list.classList.contains('show'), true);
        assert.equal(list.hasAttribute('popover'), false);
    },
    async 'a long list opens with the chosen line in sight, by a key at its first line'() {
        // 20 lines of 50 px in a list 300 px high, the chosen one is number 11 and the page has nothing to do with it
        const rect = (top) => ({ top, bottom: top + 50, height: 50 });
        list.getBoundingClientRect = () => ({ top: 100, bottom: 400 });
        Object.defineProperty(list, 'clientHeight', { get: () => parseInt(list.style.maxHeight, 10) || 300, configurable: true });
        Object.defineProperty(list, 'scrollHeight', { value: 1000, configurable: true });
        Object.defineProperty(list, 'offsetHeight', { get: () => list.clientHeight, configurable: true });
        $('#dots').getBoundingClientRect = () => ({ bottom: 96 });
        $('#delete').setAttribute('aria-current', 'true');
        $('#delete').getBoundingClientRect = () => rect(600 - list.scrollTop);
        window.HTMLElement.prototype.scrollIntoView = window.scrollBy = window.scrollTo = () => assert.fail('the page moves');

        tap($('#dots'));
        assert.equal(list.scrollTop, 375, 'in the middle of the list');
        tap($('#dots'));
        list.scrollTop = 0;
        await wait(CLOSING_MS + 50);

        // On a computer the window ends in the middle of the list: it gets as short as the window
        phone.matches = false;
        window.innerHeight = 330;
        tap($('#dots'));
        assert.equal(list.style.maxHeight, '222px');
        assert.equal(list.scrollTop, 414);
        tap($('#dots'));
        assert.equal(list.style.maxHeight, '');
        list.scrollTop = 0;
        window.document.body.classList.add('links-as-before');
        tap($('#dots'));
        assert.deepEqual([list.scrollTop, list.style.maxHeight], [0, ''], 'the pages of online events stay as they are');
        tap($('#dots'));
        window.document.body.classList.remove('links-as-before');
        phone.matches = true;
        window.innerHeight = 768;
        list.scrollTop = 0;

        $('#dots').focus();
        key('Enter');
        click($('#dots'), 0);
        assert.equal(list.scrollTop, 0);
        assert.equal(window.document.activeElement.id, 'edit');

        $('#delete').removeAttribute('aria-current');
        delete list.clientHeight;
        delete list.scrollHeight;
        delete list.offsetHeight;
    },
    async 'a phone that draws late still shows it go down, and one that draws nothing does not keep it'() {
        framesAfter = 300;
        tap($('#dots'));
        tap($('#dots'));
        await wait(framesAfter + CLOSING_MS - 100);
        const lateFrame = $('.action-list-shade') !== null;
        await wait(200);
        const afterIt = $('.action-list-shade');

        framesAfter = 60_000;
        tap($('#dots'));
        tap($('#dots'));
        await wait(LATEST_MS + 100);
        const never = $('.action-list-shade');
        assert.deepEqual([lateFrame, afterIt, never], [true, null, null]);

        window.document.body.classList.add('links-as-before');
        tap($('#dots'));
        tap($('#dots'));
        const goes = $('.action-list-shade') !== null;
        await wait(CLOSING_MS + 50);
        const online = $('.action-list-shade');
        window.document.body.classList.remove('links-as-before');
        framesAfter = 0;
        assert.deepEqual([goes, online], [true, null], 'the pages of online events count from the tap, as before');
    },
    async 'in a long list the lines come when it opens, a link that is a button'() {
        const lines = (id) => [...window.document.querySelectorAll(`[data-puzzle-id="${id}"] .dropdown-item`)].map((line) => line.getAttribute('href'));
        assert.deepEqual(lines('p1'), []);

        // Space presses it, and nobody follows the link
        $('#dots-p1').focus();
        assert.equal(key(' '), false);
        assert.equal($('#dots-p1').getAttribute('aria-expanded'), 'true');
        assert.deepEqual(lines('p1'), ['/copy/i-p1', '/add/p1']);
        assert.equal(window.document.activeElement.getAttribute('href'), '/copy/i-p1', 'the first line, as in every list');
        assert.equal($('[data-puzzle-id="p1"] .action-list-name').textContent, 'Puzzle p1500 pieces · Brand');
        key('Escape');
        await wait(CLOSING_MS + 50);

        // The second time they are there already
        assert.equal(tapped('#dots-p1'), false);
        assert.deepEqual(lines('p1'), ['/copy/i-p1', '/add/p1']);
        tap($('#dots-p1'));
        await wait(CLOSING_MS + 50);

        // A finger held on it: not the browser's menu for links, a mouse has it
        const held = (pointerType) => $('#dots-p2').dispatchEvent(Object.assign(new window.Event('contextmenu', { bubbles: true, cancelable: true }), { pointerType }));
        assert.deepEqual([held('touch'), held('mouse')], [false, true]);

        // A line the page does not have: no list with something missing, the link is followed
        const list2 = $('[data-puzzle-id="p2"] .action-list');
        $('#dots-p2').setAttribute('href', '#puzzle-p2');
        list2.dataset.lines = '0|7';
        tap($('#dots-p2'));
        assert.deepEqual([list2.classList.contains('show'), lines('p2'), window.location.hash], [false, [], '#puzzle-p2']);
        list2.dataset.lines = '0|1';

        // An answer came first: its lines are the newer ones
        $('.puzzle-dropdown-actions-p2').innerHTML = '<li><a class="dropdown-item" href="/move/p2">Move</a></li>';
        $('#dots-p2').focus();
        key('ArrowDown');
        assert.deepEqual(lines('p2'), ['/copy/i-p2', '/move/p2']);
        assert.equal(window.document.activeElement.getAttribute('href'), '/copy/i-p2');
        key('Escape');
    },
    async 'what a line opens'() {
        const box = window.document.createElement('div');
        box.innerHTML = `<a href="/a">page</a><a href="/a" data-turbo-frame="_top">page</a><a href="/a" data-turbo-frame="modal-frame">window</a>
            <button type="button" data-bs-toggle="modal">window</button><form data-turbo-frame="modal-frame"><button>window</button></form>
            <form data-turbo-confirm="Sure?" data-turbo-frame="modal-frame"><button>null</button></form><form><button>null</button></form>
            <a href="/a" data-turbo-confirm="Sure?" data-turbo-frame="modal-frame">null</a><a href="#a">null</a><a href="/a" target="_blank">null</a>
            <button type="button">null</button><turbo-frame id="list"><a href="/a">null</a></turbo-frame><turbo-frame id="list" target="_top"><a href="/a">page</a></turbo-frame>`;

        for (const line of box.querySelectorAll('a, button')) {
            assert.equal(String(opens(line)), line.textContent, line.parentElement.outerHTML);
        }
    },
    async 'one dim from the list to the window its line opens, whichever way it opens'() {
        const { body } = window.document;
        body.insertAdjacentHTML('beforeend', '<div class="modal fade" id="window" tabindex="-1"><div class="modal-dialog"><div class="modal-content"></div></div></div>');
        const dims = () => [window.document.querySelectorAll('.action-list-shade:not([data-closing])').length, window.document.querySelectorAll('.modal-backdrop.show').length];
        const edit = $('#edit');
        const attributes = edit.cloneNode();
        const shown = () => new Promise((resolve) => { $('#window').addEventListener('shown.bs.modal', resolve, { once: true }); });
        const hidden = () => new Promise((resolve) => { $('#window').addEventListener('hidden.bs.modal', resolve, { once: true }); Modal.getInstance($('#window')).hide(); });

        // From the server: the list has gone down long before its window comes
        edit.dataset.turboFrame = 'modal-frame';
        tap($('#dots'));
        tap(edit);
        await wait(CLOSING_MS + 50);
        assert.deepEqual(dims(), [1, 0], 'still dimmed');
        assert.equal(list.hasAttribute('popover'), false, 'the list is closed');
        heard.length = 0;
        tap($('.action-list-shade'));
        assert.deepEqual(heard, [], 'a second tap reaches nothing');
        let ready = shown();
        Modal.getOrCreateInstance($('#window')).show();
        await null;
        assert.deepEqual(dims(), [0, 1], 'one goes as the other comes');
        assert.equal(body.classList.contains('dim-stays'), true);
        await ready;
        await null;
        assert.equal(body.classList.contains('dim-stays'), false);

        // Over an open window the list's own dim goes as before
        assert.equal((await import('../assets/list_dim.js')).keepDim(window.document.createElement('div'), CLOSING_MS), false);
        await hidden();

        // One that stands in the page opens in the very same tap
        delete edit.dataset.turboFrame;
        edit.setAttribute('data-bs-toggle', 'modal');
        edit.setAttribute('href', '#window');
        ready = shown();
        tap($('#dots'));
        tap(edit);
        await null;
        assert.deepEqual(dims(), [0, 1]);
        await ready;
        await hidden();
        [...edit.attributes].forEach(({ name }) => edit.removeAttribute(name));
        [...attributes.attributes].forEach(({ name, value }) => edit.setAttribute(name, value));
        $('#window').remove();
    },
    async 'the dim never stays without a window'() {
        const edit = $('#edit');
        edit.dataset.turboFrame = 'modal-frame';
        const goes = () => $('.action-list-shade') === null || $('.action-list-shade').hasAttribute('data-closing');
        const say = (type, detail) => window.document.dispatchEvent(new window.CustomEvent(type, { detail }));
        const pick = () => { tap($('#dots')); tap(edit); };

        pick();
        say('turbo:before-fetch-response', { fetchResponse: { contentType: 'text/html; charset=utf-8' } });
        assert.equal(goes(), false, 'a window is in this answer');
        say('turbo:before-fetch-response', { fetchResponse: { contentType: 'text/vnd.turbo-stream.html; charset=utf-8' } });
        assert.equal(goes(), true, 'an answer without one');
        await wait(CLOSING_MS + 50);

        pick();
        say('turbo:frame-missing');
        assert.equal(goes(), true, 'a page in its place');
        await wait(CLOSING_MS + 50);

        pick();
        await wait(LATEST_MS - 100);
        assert.equal(goes(), false);
        await wait(CLOSING_MS + 200);
        assert.equal($('.action-list-shade'), null, 'nothing came');

        pick();
        window.document.dispatchEvent(new window.Event('turbo:before-cache'));
        assert.equal($('.action-list-shade'), null, 'the page is kept for Back');

        const stop = (event) => event.preventDefault();
        list.parentElement.addEventListener('click', stop);
        pick();
        list.parentElement.removeEventListener('click', stop);
        assert.equal(goes(), true, 'somebody stopped the tap');
        await wait(CLOSING_MS + 50);

        window.document.body.classList.add('links-as-before');
        pick();
        assert.equal(goes(), true, 'the pages of online events stay as they are');
        window.document.body.classList.remove('links-as-before');
        delete edit.dataset.turboFrame;
    },
    async 'in the apps the list is gone before the page it opens is asked for'() {
        const visits = [];
        const adapter = Object.create({ visitProposedToLocation: (url) => visits.push([url, $('.action-list-shade') === null && !list.hasAttribute('popover')]) });
        const edit = $('#edit');
        window.Turbo = { session: { adapter } };
        edit.setAttribute('href', '/edit');
        // As Turbo: on the window, after everybody else
        const turbo = (event) => {
            if (event.target === edit) {
                event.preventDefault();
                adapter.visitProposedToLocation(edit.getAttribute('href'));
            }
        };
        window.addEventListener('click', turbo);
        const pick = () => { tap($('#dots')); tap(edit); };

        try {
            pick();
            assert.equal(list.hasAttribute('popover'), true, 'the website: it goes down as before');
            assert.equal(visits.splice(0).length, 1);
            await wait(CLOSING_MS + 50);

            for (const app of ['ios', 'android']) {
                window.nativePlatform = app;
                framesAfter = 20;
                pick();
                assert.equal(list.hasAttribute('popover') || $('.action-list-shade') !== null, false, `${app}: gone at once`);
                assert.deepEqual(visits, [], `${app}: not before that is drawn`);
                await wait(150);
                assert.deepEqual(visits.splice(0), [['/edit', true]]);
                assert.equal(Object.hasOwn(adapter, 'visitProposedToLocation'), false, 'the app\'s own way is back');
            }

            // native_kept_answer.js has a way of its own there on Android: it is asked, and stays for the next page
            const kept = (url) => visits.push([url, 'kept']);
            adapter.visitProposedToLocation = kept;
            pick();
            await wait(150);
            assert.deepEqual(visits.splice(0), [['/edit', 'kept']]);
            assert.equal(adapter.visitProposedToLocation, kept);
            delete adapter.visitProposedToLocation;

            // Chromium says when the frame after a tap was shown
            let report;
            window.PerformanceObserver = class {
                static supportedEntryTypes = ['event'];
                constructor(callback) { report = (name) => callback({ getEntries: () => [{ name }] }); }
                observe() {}
                disconnect() { report = null; }
            };
            pick();
            await wait(120);
            report('pointerup');
            await wait(20);
            assert.deepEqual(visits, [], 'the frames came in time, the tap was not shown yet');
            report('click');
            await wait(20);
            assert.equal(visits.splice(0).length, 1);
            assert.equal(report, null, 'and listens no longer');
            pick();
            await wait(350);
            assert.equal(visits.splice(0).length, 1, 'no report of a very quick tap: the link is not dead');
            delete window.PerformanceObserver;

            framesAfter = 70;
            pick();
            await wait(200);
            assert.deepEqual(visits, [], 'two frames are not enough while they come late');
            framesAfter = 15;
            await wait(120);
            assert.equal(visits.splice(0).length, 1, 'the phone keeps up again');

            framesAfter = 60_000;
            pick();
            await wait(400);
            assert.equal(visits.splice(0).length, 1, 'a page that draws nothing: the link is not dead');
            window.nativePlatform = 'ios';
            pick();
            await wait(220);
            assert.equal(visits.splice(0).length, 1, 'sooner on the iPhone');
        } finally {
            framesAfter = 0;
            window.removeEventListener('click', turbo);
            edit.setAttribute('href', '#edit');
            delete window.nativePlatform;
            delete window.Turbo;
        }
    },
    async 'other menus are left alone'() {
        tap($('#other'));
        assert.equal($('[popover], .action-list-head'), null);
        assert.equal(window.document.activeElement, $('#other'));
        tap($('#other'));
    },
    async 'a wide window of the apps: the app draws the list only where it says so'() {
        const sent = [];
        const root = window.document.documentElement;
        window.document.body.insertAdjacentHTML('beforeend', `<div class="dropdown" id="wide"><button id="wide-dots" data-bs-toggle="dropdown">…</button>
            <ul class="dropdown-menu action-list" data-list-title="Camp Sight"><li><button class="dropdown-item"><span class="action-list-words">Edit</span></button></li></ul></div>`);
        window.isNativeApp = true;
        window.HotwireNative = { web: { send: (message) => { sent.push(message); message.callback({ data: { line: null } }); return '1'; } } };
        const opens = async (components, narrow) => {
            sent.length = 0;
            phone.matches = narrow;
            root.dataset.bridgeComponents = components;
            tap($('#wide-dots'));
            await wait(20);
            const inThePage = $('#wide ul').classList.contains('show');

            if (inThePage) {
                key('Escape', $('#wide ul'));
                await wait(CLOSING_MS + 50);
            }

            return [sent.length, inThePage];
        };

        try {
            assert.deepEqual(await opens('share action-list', false), [0, true], 'an Android tablet, 1.5.0 on an iPad');
            assert.deepEqual(await opens('share action-list action-list-wide', false), [1, false], 'the iPad app');
            assert.deepEqual(await opens('share action-list', true), [1, false], 'every phone');
            $('#wide ul').dataset.nativeList = 'page';
            assert.deepEqual(await opens('share action-list action-list-wide', false), [0, true], 'a list no menu can show');
        } finally {
            $('#wide').remove();
            delete window.isNativeApp;
            delete window.HotwireNative;
            delete root.dataset.bridgeComponents;
        }
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    popovers(true);
    phone.matches = true;

    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }

    if (list.classList.contains('show')) {
        key('Escape', list);
    }

    await wait(CLOSING_MS + 50);
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
