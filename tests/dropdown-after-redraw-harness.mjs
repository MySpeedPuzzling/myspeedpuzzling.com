// The order of a list over a Live component's answer (assets/dropdown_after_redraw.js) with Bootstrap's own dropdown, the real
// Stimulus and the real live library in jsdom, for tests/DropdownAfterRedrawScriptTest.php, which hands over the line under the
// pills as its templates print it: before, and after with "Clear all" in it. Prints {scenario: "ok" | error}.
// Input on stdin: {before: html, after: html}

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const list = (html) => '<div id="list" data-controller="live" data-live-name-value="List" data-live-url-value="/en/_components/List" '
    + `data-live-props-value='{"@checksum":"c1"}'><button type="button" id="filter-first">First tries</button>${html}</div>`;
// As it was before the wrapper had an id: the live library makes a new one around the old button
const withoutId = (html) => html.replace(/ id="[^"]*-place"/, '');

const { window } = new JSDOM('<!DOCTYPE html><html><body></body></html>', { url: 'https://msp.test/', pretendToBeVisual: true });
const phone = Object.assign(new window.EventTarget(), { matches: false });
window.matchMedia = (query) => (query.includes('575.98') ? phone : Object.assign(new window.EventTarget(), { matches: false }));

for (const name of Object.getOwnPropertyNames(window)) {
    if (!(name in globalThis)) {
        try {
            globalThis[name] = window[name];
        } catch {
            // read-only in node
        }
    }
}

for (const name of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'AbortController', 'AbortSignal']) {
    globalThis[name] = window[name];
}

for (const name of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
    globalThis[name] = window[name].bind(window);
}

globalThis.window = window;
globalThis.document = window.document;
globalThis.IntersectionObserver = window.IntersectionObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
};
// jsdom has no popovers, and Bootstrap's arrows walk over what can be seen
window.HTMLElement.prototype.showPopover = () => {};
Object.defineProperty(window.HTMLElement.prototype, 'popover', { set(value) { this.setAttribute('popover', value); }, configurable: true });
window.HTMLElement.prototype.getClientRects = () => [{}];
window.Response = Response;

let answer = '';
globalThis.fetch = async () => new Response(list(answer), { status: 200, headers: { 'Content-Type': 'application/vnd.live-component+html' } });

const { Dropdown } = require('bootstrap');
const { installActionLists } = await import('../assets/action_list.js');
const { installDropdownAfterRedraw } = await import('../assets/dropdown_after_redraw.js');
installActionLists(Dropdown);
installDropdownAfterRedraw(Dropdown);

const { Application } = await import('../node_modules/@hotwired/stimulus/dist/stimulus.js');
const live = await import('../vendor/symfony/ux-live-component/assets/dist/live_controller.js');
const application = Application.start();
application.register('live', live.default);

const $ = (selector) => document.querySelector(selector);
const button = () => $('#sortingDropdown');
const menu = () => $('.filter-sort > .dropdown-menu');
const press = (element) => {
    element.dispatchEvent(new window.Event('pointerdown', { bubbles: true, cancelable: true }));
    element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
};
const key = (name) => document.activeElement.dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true }));
const isOpen = () => menu().classList.contains('show');

/** The page with its list, its order opened and closed once: from then on Bootstrap knows the list */
async function page(html) {
    const connected = new Promise((resolve) => { document.addEventListener('live:connect', resolve, { once: true }); });
    document.body.innerHTML = list(html);
    await connected;
    press(button());
    assert.equal(isOpen(), true, 'opens on a fresh page');
}

/** The Live component's answer, drawn */
async function redraw(html) {
    answer = html;
    const component = $('#list').__component;
    const drawn = new Promise((resolve) => { component.on('render:finished', resolve); });
    component.render();
    await drawn;
    assert.notEqual($('.filter-clear'), null, '"Clear all" has come');
}

/** A filter's answer: a new wrapper and a new list around the old button. Its pill has the focus - the library keeps what stands around that */
async function redrawnAround() {
    await page(withoutId(input.before));
    press(button());
    const old = { button: button(), menu: menu() };
    $('#filter-first').focus();
    await redraw(withoutId(input.after));
    isTheOldButtonBesideANewList(old);
}

/** The same by another way while the list is open, with the focus in it */
async function redrawnWhileOpen() {
    await page(input.before);
    const old = { button: button(), menu: menu() };
    const fresh = document.createElement('div');
    fresh.innerHTML = input.after;
    fresh.querySelector('#sortingDropdown').replaceWith(old.button);
    $('.filter-row-end').replaceWith(fresh.firstElementChild);
    isTheOldButtonBesideANewList(old);
    // A MutationObserver speaks once the script has ended
    await null;
}

function isTheOldButtonBesideANewList(old) {
    assert.equal(button(), old.button, 'the button stayed');
    assert.notEqual(menu(), old.menu, 'the list beside it is a new one - the case this guards');
}

const scenarios = {
    async 'the first press opens the new list, the second closes it'() {
        await redrawnAround();
        press(button());
        assert.equal(isOpen(), true);
        assert.equal(button().getAttribute('aria-expanded'), 'true');
        press(button());
        assert.equal(isOpen(), false);
        assert.equal(button().getAttribute('aria-expanded'), 'false');
    },

    async 'an arrow key opens the new list at its first line, Escape closes it and the focus comes back'() {
        await redrawnAround();
        button().focus();
        key('ArrowDown');
        assert.equal(isOpen(), true);
        assert.equal(menu().contains(document.activeElement), true);
        key('Escape');
        assert.equal(isOpen(), false);
        assert.equal(document.activeElement, button());
    },

    async 'open while the page is redrawn: closed for everybody, the focus on the button, the next press opens'() {
        const hidden = [];
        const hear = (event) => hidden.push(event.target.id);
        document.addEventListener('hidden.bs.dropdown', hear);
        await redrawnWhileOpen();
        document.removeEventListener('hidden.bs.dropdown', hear);
        assert.deepEqual(hidden, ['sortingDropdown']);
        assert.equal(isOpen(), false);
        assert.equal(button().classList.contains('show'), false);
        assert.equal(button().getAttribute('aria-expanded'), 'false');
        assert.equal(document.activeElement, button());
        press(button());
        assert.equal(isOpen(), true);
    },

    async 'the same on a phone: no shade and no second head stay'() {
        phone.matches = true;
        await redrawnWhileOpen();
        assert.equal($('.action-list-shade, .action-list-head, [popover]'), null);
        press(button());
        assert.equal(isOpen(), true);
        assert.equal(document.querySelectorAll('.action-list-shade').length, 1);
        assert.equal(document.querySelectorAll('.action-list-head').length, 1);
    },

    async 'with its id the wrapper stays, and the list with it'() {
        await page(input.before);
        press(button());
        $('#filter-first').focus();
        const old = [$('.filter-sort'), button(), menu()];
        await redraw(input.after);
        assert.deepEqual([$('.filter-sort'), button(), menu()].map((now, place) => now === old[place]), [true, true, true]);
        press(button());
        assert.equal(isOpen(), true);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    phone.matches = false;

    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
