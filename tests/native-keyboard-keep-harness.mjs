// The iOS app's composers above the keyboard (assets/controllers/native_keyboard_fields_controller.js with
// assets/native_keyboard_keep.js, the real Stimulus in jsdom) for tests/NativeKeyboardKeepScriptTest.php -
// docs/features/mobile-apps/keyboard.md "Composers under the accessory bar". jsdom has no layout: a fake visual
// viewport (the keyboard = a shorter one) and boxes computed from where each element sits on the page minus the
// window's scroll. Also the comment composer's Post tap keeping the field focused, and Turbo's stream morph keeping that
// same field focused and emptied (the real Turbo 8). Input on stdin: {scenario}; prints the observed facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const input = JSON.parse(readFileSync(0, 'utf8'));

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

if (input.scenario === 'list-end') {
    const { listEnd } = await import('../assets/native_keyboard_keep.js');
    process.stdout.write(JSON.stringify({ ends: input.lists.map(({ room, rows, card }) => {
        const all = Array.from({ length: rows }, (_, at) => ({ top: 5 + 44 * at, bottom: 49 + 44 * at, last: false }));

        return listEnd(room, card ? [...all, { top: 14 + 44 * rows, bottom: 52 + 44 * rows, last: true }] : all);
    }) }));
    process.exit(0);
}

// The page: a result's comments with the composer last (result_comments/_composer.html.twig), the answer composer
// (puzzle_qa/_composer.html.twig), a form of another kind and a web modal holding a composer
const html = '<!doctype html><html><body><main>'
    + '<section id="comments-t" data-controller="result-comments">'
    + '<form class="rc-composer" id="rc-composer-t" data-result-comments-target="form"><div class="rc-input">'
    + '<textarea id="rc-field-t" name="text" data-result-comments-target="field">typed</textarea>'
    + '<button type="submit" class="rc-post" data-result-comments-target="submit">Post</button></div></form></section>'
    + '<form class="qa-composer" id="qa"><textarea id="qa-field"></textarea><div class="qa-composer-foot"><button type="submit" id="qa-submit">Answer</button></div></form>'
    + '<form class="keyboard-keep"><input type="text" id="code-field"><button type="submit" id="code-submit">Turn on</button></form>'
    // The add form's picker: its words stand over it
    + '<label for="page-picker-input" id="page-picker-label">Artist</label><div class="ts-wrapper dropdown-active" id="page-picker"><input type="text" id="page-picker-input"><div class="ts-dropdown" id="page-picker-list"><div class="ts-dropdown-content" id="page-picker-content"></div></div></div>'
    + '<form class="other-form"><input type="text" id="other-field"><textarea id="page-text"></textarea><button type="submit">Save</button></form>'
    + '<div data-native-keyboard-dock><textarea id="dock-text"></textarea></div><textarea class="conversation-input" id="chat-text"></textarea>'
    + '<div class="modal show" id="sheet"><form class="rc-composer"><textarea id="modal-field"></textarea><button type="submit">Post</button></form>'
    + '<div class="ts-wrapper dropdown-active" id="picker"><input type="text" id="picker-input"><div class="ts-dropdown" id="picker-list"><div class="ts-dropdown-content" id="picker-content"></div></div></div></div>'
    + '</main>'
    // The multiscan tray's "Puzzle not found" sheet (MultiscanTray.html.twig): fixed to the page's bottom, no modal
    + '<div class="multiscan-sheet card" id="ms-sheet"><div class="card-header">Puzzle not found</div>'
    + '<div class="card-body multiscan-sheet-body" id="ms-body"><input type="search" id="ms-field"></div></div>'
    // A person of the participants sheet on a phone (person_editor.js): a full-screen <dialog>, no .modal
    + '<dialog class="sheet-person is-modal" id="person" open><div id="person-body"><input type="text" id="person-field"></div></dialog>'
    + `<div hidden data-controller="native-keyboard-fields"${input.keep ? ' data-native-keyboard-fields-keep-value="true"' : ''}></div>`
    + '</body></html>';
const dom = new JSDOM(html, { url: 'https://msp.test/en/result/t', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'requestAnimationFrame']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
globalThis.CSS = window.CSS?.escape ? window.CSS : { escape: (value) => String(value).replace(/[^a-zA-Z0-9_-]/g, (c) => `\\${c}`) };
globalThis.getComputedStyle = window.getComputedStyle.bind(window);

// The iPhone's numbers (keyboard.md): a 675 px layout viewport, 362 px left above the keyboard and its accessory bar
const [LAYOUT, SEEN] = input.size ?? [675, 362];
Object.defineProperty(window, 'innerHeight', { configurable: true, get: () => LAYOUT });
const viewport = new window.EventTarget();
viewport.height = LAYOUT;
viewport.offsetTop = 0;
viewport.scale = 1;
window.visualViewport = viewport;

// Where each element sits on the page (document coordinates); the box = that minus the window's scroll
let scrollY = 0;
Object.defineProperty(window, 'scrollY', { configurable: true, get: () => scrollY });
const scrolls = [];
window.scrollBy = (options) => {
    scrolls.push(options.top);
    scrollY += options.top;
};
const putBack = [];
window.scrollTo = (options) => {
    putBack.push(options.top);
    scrollY = options.top;
};
const placed = {
    'rc-field-t': [560, 600],
    'rc-post': [565, 597],
    'qa-field': [480, 560],
    'qa-submit': [572, 610],
    'code-field': [574, 618],
    'code-submit': [634, 678],
    'other-field': [600, 640],
    'modal-field': [600, 640],
    'page-picker-label': [470, 490],
    'page-picker': [496, 546],
    'page-picker-list': [550, 870],
};
window.HTMLElement.prototype.getBoundingClientRect = function () {
    const key = this.id || this.className;
    const [top, bottom] = placed[key] ?? [0, 0];

    return { top: top - scrollY, bottom: bottom - scrollY, left: 0, right: 100, width: 100, height: bottom - top };
};

const { Application } = await import('@hotwired/stimulus');
const { default: KeyboardFieldsController } = await import('../assets/controllers/native_keyboard_fields_controller.js');
const { default: ResultCommentsController } = await import('../assets/controllers/result_comments_controller.js');
const application = Application.start(window.document.documentElement);
application.register('native-keyboard-fields', KeyboardFieldsController);
application.register('result-comments', ResultCommentsController);

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
// An element that scrolls, as in WebKit on iOS 26: a scrollBy() without animation moves it twice (measured in the app)
const scrollerOf = (element, read, write) => {
    Object.defineProperty(element, 'scrollTop', { configurable: true, get: read, set: write });
    element.scrollBy = ({ top }) => write(read() + 2 * top);
};
const room = () => {
    const block = window.document.querySelector('[data-native-keyboard-room]');

    return block === null ? null : parseInt(block.style.height, 10);
};
const keyboard = async (up) => {
    viewport.height = up ? SEEN : LAYOUT;
    viewport.dispatchEvent(new window.Event('resize'));
    await wait(500);
};
const focus = async (id) => {
    window.document.getElementById(id).focus();
    await wait(10);
};

await wait(20);
const facts = { scenario: input.scenario };

if (input.scenario === 'composer') {
    await focus('rc-field-t');
    await keyboard(true);
    facts.scrolls = [...scrolls];
    facts.roomWithKeyboard = room();
    // Typing a second line: looked at again, nothing more to do
    window.document.getElementById('rc-field-t').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.scrollsAfterTyping = [...scrolls];
    await keyboard(false);
    facts.roomAfterKeyboard = room();
} else if (input.scenario === 'page-behind') {
    // iOS moves the page behind a sheet up for the keyboard, and never back (simulator, iOS 27.2, 2026-12-28)
    const moved = async (to) => {
        scrollY = to;
        viewport.dispatchEvent(new window.Event('scroll'));
        await wait(10);
    };
    // The scanner's sheet on a page read down to 40; the keyboard goes with its tick, the sheet stays
    scrollY = 40;
    await focus('ms-field');
    await keyboard(true);
    await moved(208);
    facts.withKeyboard = [...putBack];
    window.document.getElementById('ms-field').blur();
    await keyboard(false);
    facts.keyboardAway = putBack.splice(0);
    // A window: from one field to the next with the keyboard up, then the window closes with the keyboard still there
    await focus('modal-field');
    await keyboard(true);
    await moved(100);
    await focus('picker-input');
    await moved(180);
    window.document.getElementById('sheet').remove();
    // The focus goes back to the button that opened it
    await focus('qa-submit');
    await keyboard(false);
    facts.windowClosed = putBack.splice(0);
    // Saved with the keyboard up: the sheet goes and the scanner scrolls to the new row - that place stays
    await focus('ms-field');
    await keyboard(true);
    await moved(208);
    window.document.getElementById('ms-sheet').remove();
    await moved(320);
    await keyboard(false);
    facts.newRowInView = putBack.splice(0);
    // A field of the page itself, with more page below it
    Object.defineProperty(window.document, 'scrollingElement', { value: { scrollHeight: 3000 } });
    scrollY = 0;
    await focus('other-field');
    await keyboard(true);
    await moved(150);
    await keyboard(false);
    facts.fieldOfThePage = putBack.splice(0);
} else if (input.scenario === 'code') {
    // The code field has the focus on arrival (autofocus) - without a keyboard, so the tap brings only the resize
    await focus('code-field');
    facts.scrollsWithoutKeyboard = [...scrolls];
    await keyboard(true);
    facts.scrolls = [...scrolls];
    facts.room = room();
} else if (input.scenario === 'posted') {
    await focus('rc-field-t');
    await keyboard(true);
    // The stream puts the new comment above the composer: 60 px further down, the field still focused
    placed['rc-field-t'] = [620, 660];
    placed['rc-post'] = [625, 657];
    window.document.dispatchEvent(new window.CustomEvent('turbo:submit-end', { detail: { success: true } }));
    await wait(500);
    facts.scrolls = [...scrolls];
} else if (input.scenario === 'posted-panned') {
    // What WKWebView reports once iOS has panned the page for the keyboard (simulator, iOS 27.2, 2026-12-19): the boxes
    // are measured from the window's scroll and the scroll IS the visual viewport's top (pageTop === scrollY), while
    // offsetTop still says how far the page was panned. Added on top, the composer looked visible 246 px too low
    Object.defineProperty(viewport, 'pageTop', { configurable: true, get: () => scrollY });
    await focus('rc-field-t');
    viewport.offsetTop = 246;
    await keyboard(true);
    facts.scrollsOnFocus = [...scrolls];
    // The posted comment pushes the composer 80 px down (the walk: field 308 -> 388, its end 80 px under the bar)
    placed['rc-field-t'] = [640, 680];
    placed['rc-post'] = [645, 677];
    window.document.dispatchEvent(new window.CustomEvent('turbo:submit-end', { detail: { success: true } }));
    await wait(500);
    facts.scrolls = [...scrolls];
    viewport.offsetTop = 0;
    delete viewport.pageTop;
} else if (input.scenario === 'posted-late') {
    await focus('rc-field-t');
    await keyboard(true);
    let scrollIntoViewCalls = 0;
    window.HTMLElement.prototype.scrollIntoView = () => { scrollIntoViewCalls += 1; };
    // submit-end first, the stream's comment only later (a slow answer): nothing has moved yet at submit-end
    window.document.dispatchEvent(new window.CustomEvent('turbo:submit-end', { detail: { success: true } }));
    await wait(700);
    const detail = { render: async () => {
        placed['rc-field-t'] = [620, 660];
        placed['rc-post'] = [625, 657];
    } };
    window.document.dispatchEvent(new window.CustomEvent('turbo:before-stream-render', { detail }));
    await detail.render(window.document.createElement('turbo-stream'));
    await wait(500);
    facts.scrolls = [...scrolls];
    facts.scrollIntoViewCalls = scrollIntoViewCalls;
} else if (input.scenario === 'answer') {
    // The field's top already near the top of what is left: its top wins over the button
    placed['qa-field'] = [100, 300];
    placed['qa-submit'] = [312, 350];
    await focus('qa-field');
    await keyboard(true);
    const first = [...scrolls];
    // A long field: the button cannot come up without the field's top going away - the top wins
    scrollY = 0;
    scrolls.length = 0;
    placed['qa-field'] = [40, 500];
    placed['qa-submit'] = [512, 550];
    window.document.getElementById('qa-field').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.scrolls = { first, longField: [...scrolls] };
} else if (input.scenario === 'ignored') {
    // The page goes on far below the field: WebKit brings it up by itself
    Object.defineProperty(window.document, 'scrollingElement', { value: { scrollHeight: 3000 } });
    for (const id of ['other-field', 'modal-field']) {
        await focus(id);
        await keyboard(true);
        await keyboard(false);
    }
    facts.scrolls = [...scrolls];
    facts.room = room();
} else if (input.scenario === 'sheet') {
    // A bottom sheet, 675 px high with its field at 535 (measured, "Move 2 puzzles"); the style rule of
    // `native-keyboard-up` is played here: the sheet is as high as what is left, its field 120 px under its end
    const root = window.document.documentElement;
    const up = () => root.classList.contains('native-keyboard-up');
    const sheet = window.document.getElementById('sheet');
    const sheetScrolls = [];
    let sheetScroll = 0;
    sheet.style.overflowY = 'auto';
    Object.defineProperty(sheet, 'scrollHeight', { value: 900 });
    Object.defineProperty(sheet, 'clientHeight', { value: 362 });
    scrollerOf(sheet, () => sheetScroll, (to) => { sheetScrolls.push(to - sheetScroll); sheetScroll = to; });
    const box = (top, bottom) => ({ top, bottom, left: 0, right: 100, width: 100, height: bottom - top });
    sheet.getBoundingClientRect = () => (up() ? box(0, 362) : box(0, LAYOUT));
    const field = window.document.getElementById('modal-field');
    field.getBoundingClientRect = () => box(440 - sheetScroll, 482 - sheetScroll);

    facts.before = up();
    await focus('modal-field');
    facts.focusedWithoutKeyboard = up();
    viewport.pageTop = 300;
    await keyboard(true);
    facts.up = up();
    facts.height = root.style.getPropertyValue('--native-viewport-height');
    facts.pageBottom = root.style.getPropertyValue('--native-viewport-page-bottom');
    facts.sheetScrolls = [...sheetScrolls];
    facts.pageScrolls = [...scrolls];
    // ↑ on the keyboard's bar: another field, no resize - the one above the sheet's visible part comes down
    field.blur();
    sheetScroll = 500;
    sheetScrolls.length = 0;
    await focus('modal-field');
    await wait(500);
    facts.scrollsToAFieldAbove = [...sheetScrolls];

    // A picker in the sheet: its list ends with the sheet, not where iOS' panned page would put it
    const picker = window.document.getElementById('picker');
    viewport.offsetTop = 130;
    Object.defineProperty(window.document.getElementById('picker-content'), 'scrollHeight', { value: 600 });
    picker.getBoundingClientRect = () => box(100, 150);
    window.document.getElementById('picker-list').getBoundingClientRect = () => box(154, 354);
    picker.scrollIntoView = () => {};
    await focus('picker-input');
    await wait(500);
    facts.listHeight = window.document.getElementById('picker-content').style.maxHeight;
    viewport.offsetTop = 0;

    // The scanner's "Puzzle not found" sheet (a player's video, 2026-12-22): sized by the same class, its search field
    // 50 px under the end of the sheet's scrolling body comes up inside the body - never the page
    const msBody = window.document.getElementById('ms-body');
    const msScrolls = [];
    let msScroll = 0;
    msBody.style.overflowY = 'auto';
    Object.defineProperty(msBody, 'scrollHeight', { value: 700 });
    Object.defineProperty(msBody, 'clientHeight', { value: 250 });
    scrollerOf(msBody, () => msScroll, (to) => { msScrolls.push(to - msScroll); msScroll = to; });
    window.document.getElementById('ms-sheet').getBoundingClientRect = () => box(12, 362);
    msBody.getBoundingClientRect = () => box(60, 310);
    window.document.getElementById('ms-field').getBoundingClientRect = () => box(330 - msScroll, 360 - msScroll);
    scrolls.length = 0;
    await focus('ms-field');
    await wait(500);
    facts.scannerSheetScrolls = [...msScrolls];
    facts.scannerPageScrolls = [...scrolls];

    // The person's panel: a field in it comes up inside its body
    const person = window.document.getElementById('person-body');
    const personScrolls = [];
    let personScroll = 0;
    person.style.overflowY = 'auto';
    Object.defineProperty(person, 'scrollHeight', { value: 900 });
    Object.defineProperty(person, 'clientHeight', { value: 256 });
    scrollerOf(person, () => personScroll, (to) => { personScrolls.push(to - personScroll); personScroll = to; });
    window.document.getElementById('person').getBoundingClientRect = () => box(0, 362);
    person.getBoundingClientRect = () => box(106, 362);
    window.document.getElementById('person-field').getBoundingClientRect = () => box(579 - personScroll, 627 - personScroll);
    await focus('person-field');
    await wait(500);
    facts.personScrolls = [...personScrolls];
    // A search asks for the room of the results that open under it
    window.document.getElementById('person-field').blur();
    personScroll = 0;
    personScrolls.length = 0;
    window.document.getElementById('person-field').style.scrollMarginBottom = '100px';
    await focus('person-field');
    await wait(500);
    facts.personSearchScrolls = [...personScrolls];

    // A pinch zoom is not a keyboard
    await keyboard(false);
    facts.down = up();
    viewport.scale = 2;
    await keyboard(true);
    facts.zoomed = up();
    viewport.scale = 1;
    await keyboard(true);
    window.document.dispatchEvent(new window.Event('turbo:before-cache'));
    facts.cached = up();
} else if (input.scenario === 'page-picker') {
    // iOS has panned the page by 246 px: boxes start at the visible part, `offsetTop` still tells the pan
    const picker = window.document.getElementById('page-picker');
    const content = window.document.getElementById('page-picker-content');
    Object.defineProperty(content, 'scrollHeight', { value: 1500 });
    Object.defineProperty(window.document.getElementById('page-picker-label'), 'offsetHeight', { value: 20 });
    if (input.help) {
        content.insertAdjacentHTML('afterend', '<div class="ts-list-help"></div>');
        Object.defineProperty(content.nextElementSibling, 'offsetHeight', { value: input.help });
    }
    if (input.fills) {
        // LISTS_TO_KEYBOARD: eight rows of 56 px
        window.document.body.classList.add('lists-to-keyboard');
        window.document.body.dataset.listClose = 'Close';
        for (let at = 0; at < 8; at++) {
            const row = window.document.createElement('div');
            row.className = 'option';
            row.getBoundingClientRect = () => { const { top } = content.getBoundingClientRect(); return { top: top + 56 * at, bottom: top + 56 * (at + 1) }; };
            content.append(row);
        }
    }
    const margins = [];
    picker.scrollIntoView = () => {
        margins.push(picker.style.scrollMarginTop);
        scrollY = placed['page-picker'][0] - parseInt(picker.style.scrollMarginTop.split('+')[1], 10);
        viewport.pageTop = scrollY;
    };
    scrollY = 300;
    viewport.pageTop = 300;
    viewport.offsetTop = input.keep ? 246 : 0;
    await keyboard(true);
    await focus('page-picker-input');
    await wait(500);
    window.document.getElementById('page-picker-input').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.margins = [...margins];
    facts.listHeight = content.style.maxHeight;
    facts.closes = [...picker.querySelectorAll('.ts-list-close')].map((button) => button.getAttribute('aria-label'));
    // A field high with chosen people: the list keeps the room, not the words
    placed['page-picker'] = [496, 700];
    placed['page-picker-list'] = [704, 1024];
    margins.length = 0;
    scrollY = 300;
    viewport.pageTop = 300;
    window.document.getElementById('page-picker-input').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.marginsOfAHighField = margins;
    facts.closesOfAHighField = picker.querySelectorAll('.ts-list-close').length;
} else if (input.scenario === 'awaits-letters') {
    // "Somebody else?": its list opens from the second letter on
    const picker = window.document.getElementById('page-picker');
    const content = window.document.getElementById('page-picker-content');
    const field = window.document.getElementById('page-picker-input');
    const label = window.document.getElementById('page-picker-label');
    const control = window.document.createElement('div');
    control.className = 'ts-control';
    field.replaceWith(control);
    control.append(field);
    Object.defineProperty(content, 'scrollHeight', { value: 1500 });
    Object.defineProperty(label, 'offsetHeight', { value: 20 });
    // Tom Select puts its wrapper after the field it stands for
    label.tomselect = { settings: { openOnFocus: false }, options: {}, items: [], inputState: () => {} };
    window.document.body.classList.toggle('lists-to-keyboard', input.fills);
    window.document.body.dataset.listClose = 'Close';
    picker.classList.remove('dropdown-active');
    const margins = [];
    picker.scrollIntoView = () => {
        margins.push(picker.style.scrollMarginTop);
        scrollY = placed['page-picker'][0] - parseInt(picker.style.scrollMarginTop.split('+')[1], 10);
        viewport.pageTop = scrollY;
    };
    const closes = () => picker.querySelectorAll('.ts-list-close').length;
    const start = () => { scrollY = 300; viewport.pageTop = 300; };
    start();
    await focus('page-picker-input');
    await keyboard(true);
    facts.focusedByTheForm = margins.length;
    field.click();
    await wait(500);
    facts.tapped = [...margins];
    facts.closesWithoutAList = closes();
    field.value = 'an';
    picker.classList.add('dropdown-active');
    field.dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.typed = margins.length;
    facts.closes = closes();
    // Chosen: the list is closed and the field empty, somebody scrolls on
    field.value = '';
    picker.classList.remove('dropdown-active');
    start();
    await keyboard(true);
    facts.chosen = margins.length;
} else if (input.scenario === 'words-left-out') {
    // The keyboard came with a bar of suggestions, which went: the field is up without its words already
    const picker = window.document.getElementById('page-picker');
    Object.defineProperty(window.document.getElementById('page-picker-content'), 'scrollHeight', { value: 1500 });
    Object.defineProperty(window.document.getElementById('page-picker-label'), 'offsetHeight', { value: 20 });
    window.document.body.classList.add('lists-to-keyboard');
    const margins = [];
    picker.scrollIntoView = () => {
        margins.push(picker.style.scrollMarginTop);
        scrollY = placed['page-picker'][0] - parseInt(picker.style.scrollMarginTop.split('+')[1], 10);
        viewport.pageTop = scrollY;
    };
    scrollY = 300;
    viewport.pageTop = 300;
    // Up already before the field has the focus: a slow computer must not measure the page without it
    viewport.height = 205;
    await focus('page-picker-input');
    viewport.dispatchEvent(new window.Event('resize'));
    await wait(500);
    viewport.height = 240;
    viewport.dispatchEvent(new window.Event('resize'));
    await wait(500);

    facts.margins = margins;
    facts.closes = picker.querySelectorAll('.ts-list-close').length;
} else if (input.scenario === 'open-tap') {
    // The real Tom Select, as the forms' pickers have it: × in the entry, a row for a new name
    for (const name of ['navigator', 'KeyboardEvent', 'MouseEvent', 'FocusEvent']) {
        Object.defineProperty(globalThis, name, { value: window[name], configurable: true, writable: true });
    }
    // jsdom: false as soon as no field has the focus; in a browser the page still has it
    window.document.hasFocus = () => true;
    const TomSelect = require('tom-select');
    // It opens and takes the focus in timers of 0 ms, one after another
    const settled = async () => {
        for (let step = 0; step < 3; step++) await wait(0);
    };
    const picker = (settings) => {
        const field = window.document.createElement('input');
        field.type = 'text';
        window.document.querySelector('main').append(field);

        return new TomSelect(field, {
            plugins: { remove_button: {} }, valueField: 'id', labelField: 'name', searchField: ['name'], create: true,
            options: [{ id: 'a', name: 'Harbour' }, { id: 'b', name: 'Lighthouse' }], ...settings,
        });
    };
    // What a finger does, in the browser's order: pressed, focused unless the page prevents it, clicked
    const tap = async (element) => {
        const pressed = element.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true, composed: true }));
        if (pressed && element.matches('input')) element.focus();
        element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, composed: true }));
        await settled();
    };
    const state = (tom) => `${tom.isOpen ? 'open' : 'closed'}, ${window.document.activeElement === tom.control_input ? 'focus' : 'no focus'}${tom.items.length ? `, ${tom.items.join('+')}` : ''}`;
    const step = async (name, tom, element) => {
        await tap(element);
        facts[name] = state(tom);
    };
    const row = (tom, index) => tom.dropdown_content.querySelectorAll('[data-selectable]')[index];

    const one = picker({ maxItems: 1 });
    // As the add form does it once a brand is chosen
    one.refreshOptions(true);
    await settled();
    facts.openedByTheForm = state(one);
    await step('tapped', one, one.control_input);
    await step('tappedAgain', one, one.control_input);
    await step('besideTheField', one, one.control);
    await step('tappedClosed', one, one.control_input);
    await step('elsewhere', one, window.document.getElementById('other-field'));
    await tap(one.control_input);
    await step('rowChosen', one, row(one, 1));
    one.blur();
    await step('entryTapped', one, one.control.querySelector('.item'));
    await step('fieldTappedWithAnEntry', one, one.control_input);
    await step('cross', one, one.control.querySelector('.remove'));
    // What VoiceOver's double tap or a script sends: a click alone
    one.blur();
    one.control_input.focus();
    await settled();
    one.control_input.click();
    await settled();
    facts.clickAlone = state(one);
    one.blur();

    const empty = picker({ maxItems: 1, options: [], create: false, load: () => {}, shouldLoad: () => true });
    await tap(empty.control_input);
    facts.emptyTapped = state(empty);
    await step('emptyTappedAgain', empty, empty.control_input);
    empty.wrapper.classList.add('loading');
    empty.open();
    await settled();
    await step('loadingTapped', empty, empty.control_input);
    empty.blur();

    const several = picker({ maxItems: 5, items: ['a'] });
    await tap(several.control_input);
    await tap(several.control.querySelector('.item'));
    facts.marked = several.control.querySelectorAll('.item.active').length;
    await tap(several.control_input);
    facts.markedAfterTheFieldsTap = several.control.querySelectorAll('.item.active').length;
    facts.severalOpen = state(several);
    several.blur();

    // Without a text field: like a plain select, the second tap closes
    const plain = picker({ maxItems: 1, controlInput: null, create: false });
    await tap(plain.control);
    facts.plainOpen = plain.isOpen;
    await tap(plain.control);
    facts.plainTappedAgain = plain.isOpen;
} else if (input.scenario === 'late-list') {
    // The list is asked for with the first tap and its answer comes after the last look: 53 px of "loading" fitted
    const picker = window.document.getElementById('page-picker');
    const content = window.document.getElementById('page-picker-content');
    let height = 53;
    Object.defineProperty(content, 'scrollHeight', { get: () => height });
    let moves = 0;
    picker.scrollIntoView = () => {
        moves += 1;
        scrollY = placed['page-picker'][0] - parseInt(picker.style.scrollMarginTop.split('+')[1], 10);
        viewport.pageTop = scrollY;
    };
    scrollY = 286;
    viewport.pageTop = 286;
    await keyboard(true);
    await focus('page-picker-input');
    await wait(500);
    facts.whileLoading = moves;
    height = 320;
    content.append(window.document.createElement('div'));
    await wait(0);
    facts.answered = moves;
    facts.listHeight = content.style.maxHeight;
    window.document.getElementById('page-picker-input').dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(500);
    facts.typed = moves;
    window.document.getElementById('page-picker-input').blur();
    scrollY = 286;
    content.append(window.document.createElement('div'));
    await wait(0);
    facts.left = moves;
} else if (input.scenario === 'end-of-page') {
    // The add form's Collection, measured in Chrome with the app's user agent: the page ends 345 px under the field, so
    // it could not be scrolled to where its list fits. The page scrolls only as far as it goes
    const NATURAL = 1023;
    const { document } = window;
    const picker = document.getElementById('page-picker');
    const list = document.getElementById('page-picker-list');
    const content = document.getElementById('page-picker-content');
    const field = document.getElementById('page-picker-input');
    let rows = 90;
    let measured = true;
    const jumps = [];
    const end = () => Math.max(0, NATURAL + (room() ?? 0) - LAYOUT);
    const go = (to) => {
        scrollY = Math.max(0, Math.min(to, end()));
        window.dispatchEvent(new window.Event('scroll'));
    };
    Object.defineProperty(document, 'scrollingElement', { get: () => { if (!measured) throw new Error('not measured'); return { scrollHeight: NATURAL + (room() ?? 0) }; } });
    window.scrollTo = ({ top, behavior }) => { jumps.push([Math.round(top), behavior]); go(top); };
    Object.defineProperty(content, 'scrollHeight', { get: () => rows });
    placed['page-picker'] = [626, 678];
    placed['page-picker-label'] = [600, 620];
    Object.defineProperty(document.getElementById('page-picker-label'), 'offsetHeight', { value: 20 });
    list.getBoundingClientRect = () => ({ top: 681 - scrollY, bottom: 681 - scrollY + Math.min(rows, parseInt(content.style.maxHeight, 10) || 200) + 12 });
    picker.scrollIntoView = () => go(626 - parseInt(picker.style.scrollMarginTop.split('+')[1], 10));
    const seen = () => ({ field: 626 - scrollY, listEnds: list.getBoundingClientRect().bottom, room: room(), scrollY });
    const type = async () => { field.dispatchEvent(new window.Event('input', { bubbles: true })); await wait(500); };
    const open = async () => { picker.classList.add('dropdown-active'); await wait(500); };

    go(LAYOUT === 700 ? 323 : 420);
    facts.before = scrollY;
    await focus('page-picker-input');
    await keyboard(true);
    facts.opened = seen();
    // A new name: one row, "Add as a new collection"
    rows = 68;
    await type();
    facts.newName = seen();
    // Chosen: the list closes, the cursor and the keyboard stay
    picker.classList.remove('dropdown-active');
    await wait(20);
    facts.chosen = seen();
    // Scrolled back by hand: nothing holds the room any more
    go(facts.before);
    facts.scrolledBack = seen();
    // Opened once more, then the keyboard goes
    await open();
    await type();
    facts.again = seen();
    picker.classList.remove('dropdown-active');
    await wait(20);
    jumps.length = 0;
    await keyboard(false);
    facts.keyboardGone = { ...seen(), jumps: [...jumps] };
    // The next page is on its way, that closes the keyboard: no glide that would still run on the next page
    const visit = () => document.dispatchEvent(new window.Event('turbo:visit'));
    await open();
    await keyboard(true);
    jumps.length = 0;
    visit();
    await keyboard(false);
    facts.left = { jumps: [...jumps], room: room(), scrollY };
    // It did not come. Tapped again and the keyboard put away: the glide runs when a visit starts
    document.getElementById('page-picker-input').blur();
    go(facts.before);
    await focus('page-picker-input');
    await keyboard(true);
    const glide = window.scrollTo;
    window.scrollTo = ({ top, behavior }) => jumps.push([Math.round(top), behavior]);
    jumps.length = 0;
    viewport.height = LAYOUT;
    viewport.dispatchEvent(new window.Event('resize'));
    visit();
    facts.leftWhileGliding = { jumps: [...jumps], scrollY };
    window.scrollTo = glide;
    await wait(700);
    // A copy of the page for Back
    document.getElementById('page-picker-input').blur();
    go(facts.before);
    await focus('page-picker-input');
    await keyboard(true);
    facts.roomBeforeTheCopy = room() !== null;
    document.dispatchEvent(new window.Event('turbo:before-cache'));
    facts.roomInTheCopy = room();
    // Nothing can be measured: as without the room
    await keyboard(false);
    go(facts.before);
    measured = false;
    await keyboard(true);
    await type();
    facts.notMeasured = seen();
    measured = true;
    // A long page needs none
    await keyboard(false);
    go(0);
    placed['page-picker'] = [300, 352];
    picker.scrollIntoView = () => go(292);
    await keyboard(true);
    await type();
    facts.enoughPage = room();
} else if (input.scenario === 'last-field') {
    // "Add to the puzzle database": the page ends soon after its last field and is scrolled to its end already
    const NATURAL = 1000;
    const END = NATURAL - LAYOUT;
    Object.defineProperty(window.document, 'scrollingElement', { get: () => ({ scrollHeight: NATURAL + (room() ?? 0) }) });
    const at = async (id, from) => {
        window.document.activeElement?.blur();
        scrollY = from;
        scrolls.length = 0;
        await focus(id);
        await keyboard(true);
        const seen = { scrolls: [...scrolls], bottom: placed[id][1] - scrollY, room: room() };
        putBack.length = 0;
        await keyboard(false);

        return { ...seen, glides: [...putBack], roomAfter: room() };
    };
    placed['other-field'] = [880, 928];
    facts.last = await at('other-field', END);
    // With the sentence under it; one that is not shown has no place
    const words = window.document.createElement('div');
    words.id = 'other-field_error1';
    window.document.body.append(words);
    window.document.getElementById('other-field').setAttribute('aria-describedby', 'other-field_help other-field_error1');
    facts.wordsNotShown = await at('other-field', END);
    placed['other-field_error1'] = [932, 953];
    facts.words = await at('other-field', END);
    // A busy phone: the visual viewport still tells the place from before the scroll at the next looks
    viewport.pageTop = END;
    facts.lateViewport = await at('other-field', END);
    delete viewport.pageTop;
    // Words longer than what is left: the field's top stays in sight
    placed['other-field'] = [640, 688];
    placed['other-field_error1'] = [692, 995];
    facts.longWords = await at('other-field', END);
    window.document.getElementById('other-field').removeAttribute('aria-describedby');
    // Higher up the page is long enough: WebKit does it
    placed['other-field'] = [500, 548];
    facts.higher = await at('other-field', 100);
    // What the page does not hold: a dialog of its own, a fixed bar, a picker
    placed['other-field'] = [880, 928];
    const field = window.document.getElementById('other-field');
    field.parentElement.style.position = 'fixed';
    facts.fixed = await at('other-field', END);
    field.parentElement.style.position = '';
    const dialog = window.document.createElement('dialog');
    window.document.body.append(dialog);
    dialog.append(field.parentElement);
    facts.dialog = await at('other-field', END);
} else if (input.scenario === 'text') {
    // "Additional info" of a result, a field of several lines on a page of its own: WebKit left its lower edge 14 px under the bar
    placed['page-text'] = [560, 632];
    placed['dock-text'] = [560, 632];
    placed['chat-text'] = [560, 632];
    scrollY = 256;
    Object.defineProperty(viewport, 'pageTop', { get: () => scrollY });
    await keyboard(true);
    await focus('page-text');
    await wait(500);
    facts.scrolls = [...scrolls];
    scrolls.length = 0;
    scrollY = 256;
    for (const id of ['dock-text', 'chat-text']) {
        await focus(id);
        await wait(500);
    }
    facts.docked = [...scrolls];
} else if (input.scenario === 'sheet-posted') {
    // The result detail as a web modal in the iOS app: the keyboard up, the field kept focused on Post, the streamed
    // comment pushes the composer under the sheet's end - nothing but the stream tells about it
    const sheet = window.document.getElementById('sheet');
    const sheetScrolls = [];
    let sheetScroll = 0;
    let fieldTop = 300;
    sheet.style.overflowY = 'auto';
    Object.defineProperty(sheet, 'scrollHeight', { value: 900 });
    Object.defineProperty(sheet, 'clientHeight', { value: 362 });
    scrollerOf(sheet, () => sheetScroll, (to) => { sheetScrolls.push(to - sheetScroll); sheetScroll = to; });
    const box = (top, bottom) => ({ top, bottom, left: 0, right: 100, width: 100, height: bottom - top });
    sheet.getBoundingClientRect = () => box(0, 362);
    const field = window.document.getElementById('modal-field');
    field.getBoundingClientRect = () => box(fieldTop - sheetScroll, fieldTop + 42 - sheetScroll);
    await focus('modal-field');
    await keyboard(true);
    facts.onFocus = [...sheetScrolls];
    window.document.dispatchEvent(new window.CustomEvent('turbo:submit-end', { detail: { success: true } }));
    await wait(700);
    const detail = { render: async () => { fieldTop = 380; } };
    window.document.dispatchEvent(new window.CustomEvent('turbo:before-stream-render', { detail }));
    await detail.render(window.document.createElement('turbo-stream'));
    await wait(600);
    facts.sheetScrolls = [...sheetScrolls];
    facts.pageScrolls = [...scrolls];
} else if (input.scenario === 'cache') {
    await focus('rc-field-t');
    await keyboard(true);
    facts.roomBefore = room();
    window.document.dispatchEvent(new window.Event('turbo:before-cache'));
    facts.roomAfter = room();
} else if (input.scenario === 'post-tap') {
    const field = window.document.getElementById('rc-field-t');
    const post = window.document.querySelector('.rc-post');
    const tap = () => {
        const event = new window.MouseEvent('mousedown', { bubbles: true, cancelable: true });
        post.dispatchEvent(event);

        return event.defaultPrevented;
    };
    field.focus();
    facts.focusedTapKeepsFocus = tap();
    field.blur();
    facts.unfocusedTapUntouched = tap() === false;
} else if (input.scenario === 'morph') {
    // The answer of a posted comment (result_comments/_answer.stream.html.twig): the thread morphed in place, the
    // composer emptied - the focused field must stay the same, focused node
    for (const key of Object.getOwnPropertyNames(window)) {
        if (!(key in globalThis)) {
            try {
                globalThis[key] = window[key];
            } catch {
                // read-only in node
            }
        }
    }
    for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException']) {
        globalThis[key] = window[key];
    }
    for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'cancelAnimationFrame']) {
        globalThis[key] = window[key].bind(window);
    }
    const Turbo = await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
    const field = window.document.getElementById('rc-field-t');
    field.focus();
    Turbo.renderStreamMessage('<turbo-stream action="replace" method="morph" target="comments-t"><template>'
        + '<section id="comments-t" data-controller="result-comments"><article id="comment-1">typed</article>'
        + '<form class="rc-composer" id="rc-composer-t" data-result-comments-target="form"><div class="rc-input">'
        + '<textarea id="rc-field-t" name="text" data-result-comments-target="field"></textarea>'
        + '<button type="submit" class="rc-post" data-result-comments-target="submit" disabled>Post</button></div></form></section>'
        + '</template></turbo-stream>');
    await wait(100);
    const after = window.document.getElementById('rc-field-t');
    facts.commentAppended = window.document.getElementById('comment-1') !== null;
    facts.sameField = after === field;
    facts.stillFocused = window.document.activeElement === after;
    facts.emptied = after.value === '';
}

process.stdout.write(JSON.stringify(facts));
process.exit(0);
