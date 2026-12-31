// The scanner's "Puzzle not found" sheet with the real controller in jsdom, for tests/MultiscanRefusalScriptTest.php: what went
// wrong is brought into sight, it opens at its top, and the cursor of the typed code leaves its field for a sheet or a question. The live component is stood in for; jsdom has no layout, so the boxes are said here.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return specifier === '@symfony/ux-live-component'
            ? { url: 'data:text/javascript,export const getComponent = async () => globalThis.theComponent;', format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const sheet = (refusal) => `<div class="multiscan-sheet card"><div class="multiscan-sheet-body">
    ${refusal ? `<div role="alert" data-multiscan-refusal>${refusal}</div>` : ''}
    <input id="multiscan-new-name">
    <div class="multiscan-photo" data-multiscan-photo-for="4005556555550"><input type="file" id="multiscan-new-photo"></div>
    </div><button id="add" data-action="multiscan#createPuzzle">Add puzzle</button></div>`;

const { window } = new JSDOM(`<div data-controller="multiscan" data-multiscan-storage-key-value="k">
    <div data-multiscan-target="tray" data-multiscan-sheet-open="1" data-multiscan-sheet-ean="4005556555550" data-multiscan-eans="4005556555550">${sheet('')}</div>
    <div data-multiscan-target="typedRow"><input id="multiscan-typed-ean" data-multiscan-target="eanInput" data-action="keydown.enter->multiscan#submitTyped"></div></div>`, { url: 'https://msp.test/en/multiscan', pretendToBeVisual: true });

for (const name of Object.getOwnPropertyNames(window)) {
    if (!(name in globalThis)) {
        try {
            globalThis[name] = window[name];
        } catch {
            // read-only in node
        }
    }
}
for (const name of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver']) {
    globalThis[name] = window[name];
}
let mouse = false;
window.matchMedia = () => ({ matches: mouse });
// After a refusal the next try sends the photo itself, from a throw-away file input
globalThis.DataTransfer = class {
    items = { add() {} };
    files = [];
};
Object.defineProperty(window.HTMLInputElement.prototype, 'files', { get: () => [], set() {}, configurable: true });

const heard = {};
const actions = [];
let answer = '';
globalThis.theComponent = {
    on: (name, callback) => { heard[name] = callback; },
    files: () => {},
    action: async (name) => {
        actions.push(name);
        render(answer);
    },
};

const { Application } = await import(stimulusUrl);
const { default: Multiscan } = await import('../assets/controllers/multiscan_controller.js');
const app = Application.start(window.document.documentElement);
app.register('multiscan', Multiscan);
const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });
await settle();
await settle();

const $ = (selector) => window.document.querySelector(selector);
const controller = app.getControllerForElementAndIdentifier($('[data-controller]'), 'multiscan');

// The sheet's part that scrolls is seen from 170 to 600; the error line stands on top of it, the photo at the end. The hidden
// list of actions, always drawn before it, has a part of the same class: nothing of it moves
let scrolled = 0;
const asked = [];
const box = (top, height) => ({ top, bottom: top + height });
window.HTMLElement.prototype.getBoundingClientRect = function () {
    if (this.matches('.multiscan-sheet-body')) {
        return box(170, 430);
    }

    return this.matches('[data-multiscan-refusal]') ? box(186 - scrolled, 60) : box(620 - scrolled, 120);
};
window.HTMLElement.prototype.scrollBy = function ({ top }) {
    asked.push(this.className);
    scrolled += top;
};
Object.defineProperty(window.HTMLElement.prototype, 'scrollTop', {
    get() { return this.closest('.d-none') ? 0 : scrolled; },
    set(top) {
        if (!this.closest('.d-none')) {
            scrolled = top;
        }
    },
});
window.HTMLInputElement.prototype.click = function () {
    actions.push(`click ${this.id}`);
};

function render(refusal) {
    $('[data-multiscan-target=tray]').innerHTML = sheet(refusal);
    heard['render:finished']();
}
const seen = (selector) => {
    const { top, bottom } = $(selector).getBoundingClientRect();

    return top >= 170 && bottom <= 600;
};
const fresh = (photo) => {
    scrolled = 0;
    answer = '';
    render('');
    asked.length = 0;
    actions.length = 0;
    controller.photos.clear();

    if (photo) {
        controller.photos.set('4005556555550', { file: {}, upload: { resumeForSubmit() {}, done: Promise.resolve(), state: 'done', token: 't' } });
    }
};
const add = async () => {
    await settle(); // Stimulus takes up the new markup
    $('#add').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle();
    await settle();
};

const scenarios = {
    async 'refused while scrolled down: the error line comes into sight, and nothing but the sheet scrolls'() {
        fresh(true);
        scrolled = 150;
        answer = 'Name, pieces and brand are needed.';
        await add();
        assert.deepEqual(actions, ['createPuzzle']);
        assert.equal(seen('[data-multiscan-refusal]'), true);
        assert.deepEqual(asked, ['multiscan-sheet-body']);
    },
    async 'the same error a second time is shown again'() {
        fresh(true);
        answer = 'Name, pieces and brand are needed.';
        await add();
        scrolled = 150;
        await add();
        assert.equal(actions.length, 2);
        assert.equal(seen('[data-multiscan-refusal]'), true);
    },
    async 'a field changed afterwards renders the same line: the player stays there'() {
        fresh(true);
        answer = 'Name, pieces and brand are needed.';
        await add();
        scrolled = 150;
        asked.length = 0;
        render(answer);
        assert.deepEqual(asked, []);
        assert.equal(scrolled, 150);
    },
    async 'an error line in sight moves nothing'() {
        fresh(true);
        answer = 'Name, pieces and brand are needed.';
        await add();
        assert.deepEqual(actions, ['createPuzzle']);
        assert.deepEqual(asked, []);
    },
    async 'without a photo: its field comes into sight, the camera opens, nothing is sent'() {
        fresh(false);
        assert.equal(seen('.multiscan-photo'), false);
        await add();
        assert.deepEqual(actions, ['click multiscan-new-photo']);
        assert.equal(seen('.multiscan-photo'), true);
    },
    async 'a photo that cannot be read: the note under it comes into sight'() {
        fresh(false);
        controller.photoUnreadable('4005556555550', 'empty', 'pick', '', null);
        assert.notEqual($('[data-multiscan-photo-unreadable]'), null);
        assert.equal(seen('[data-multiscan-photo-unreadable]'), true);
    },
};

const ACTIONS = '<div class="multiscan-sheet multiscan-action-sheet card d-none"><div class="multiscan-sheet-body"></div></div>';

/** The sheet as the server draws it: closed, the search of a barcode or its form */
const show = (ean, form = false) => {
    const tray = $('[data-multiscan-target=tray]');
    Object.assign(tray.dataset, { multiscanSheetOpen: ean ? '1' : '0', multiscanSheetEan: ean, multiscanQuickAddOpen: form ? '1' : '0' });
    tray.innerHTML = ACTIONS + (ean ? `<div class="multiscan-sheet card"><div class="multiscan-sheet-body" data-multiscan-resolve><input id="${form ? 'multiscan-new-name' : 'multiscan-resolve-query'}"></div></div>` : '');
    heard['render:finished']();
};
Object.assign(scenarios, {
    async 'the sheet opens at its top, its form too, and the next barcode; typing in it moves nothing'() {
        for (const step of [['4005556555550'], ['4005556555550', true], ['4005556555567'], ['4005556555567', true]]) {
            scrolled = 226;
            show(...step);
            assert.equal(scrolled, 0, step.join(' '));
            assert.equal(window.document.activeElement, window.document.body, 'no cursor on a phone');
            scrolled = 90;
            show(...step);
            assert.equal(scrolled, 90, 'the same content drawn again');
        }

        show('');
    },
    async 'with a mouse the search has the cursor, without a scroll'() {
        const how = [];
        const { focus } = window.HTMLElement.prototype;
        window.HTMLElement.prototype.focus = function (options) {
            how.push([this.id, options]);
        };
        mouse = true;
        show('4005556555550');
        show('4005556555550');
        show('4005556555550', true);
        window.HTMLElement.prototype.focus = focus;
        mouse = false;
        assert.deepEqual(how, [['multiscan-resolve-query', { preventScroll: true }]]);
    },
});

/** Safari's part: the page has moved for a field in the sheet and stays there when the keyboard goes */
let page = 0;
Object.defineProperty(window, 'scrollY', { get: () => page });
Object.defineProperty(window.document, 'scrollingElement', { value: { get scrollTop() { return page; }, set scrollTop(top) { page = top; } } });
const wait = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
const phone = async (run) => {
    mouse = true; // every media query answers yes: (pointer: coarse) too
    page = 95;
    show('4005556555550', true);
    const field = $('#multiscan-new-name');
    field.focus();
    page = 496;

    try {
        await run(field);
    } finally {
        window.isNativeApp = false;
        show('');
        mouse = false;
    }
};
Object.assign(scenarios, {
    async 'a field of the sheet is left: the page behind stands where it was, also when the browser moves it once more'() {
        await phone(async (field) => {
            field.blur();
            await wait(200);
            assert.equal(page, 95);
            page = 300;
            await wait(450);
            assert.equal(page, 95);
        });
    },
    async 'on to a button of the sheet it goes back, on to the next field not yet'() {
        await phone(async (field) => {
            const next = field.cloneNode();
            field.after(next);
            next.focus();
            await wait(200);
            assert.equal(page, 496);
            const button = window.document.createElement('button');
            field.after(button);
            button.focus();
            await wait(200);
            assert.equal(page, 95);
        });
    },
    async 'the sheet has closed meanwhile: the page may go to the row that was added'() {
        await phone(async (field) => {
            field.blur();
            await wait(200);
            show('');
            page = 700;
            await wait(450);
            assert.equal(page, 700);
        });
    },
    async 'in the apps nothing: they move their page back themselves'() {
        await phone(async (field) => {
            window.isNativeApp = true;
            field.blur();
            await wait(200);
            assert.equal(page, 496);
        });
    },
});

/** A code typed under the camera, sent with Enter; `answered` draws what the server says to it */
const typed = async (code, answered) => {
    const field = $('#multiscan-typed-ean');
    show('');
    field.focus();
    field.value = code;
    actions.length = 0;
    const { action } = globalThis.theComponent;
    globalThis.theComponent.action = async (name, { ean }) => {
        actions.push(`${name} ${ean}`);
        answered();
    };

    try {
        field.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
        await settle();
        await settle();
    } finally {
        globalThis.theComponent.action = action;
    }

    assert.deepEqual(actions, [`scan ${code}`]);

    return field;
};
const cursor = () => window.document.activeElement.id;
Object.assign(scenarios, {
    async 'a typed code no puzzle has, on a phone: the cursor leaves its field with the sheet, and closing does not bring it back'() {
        for (const form of [false, true]) {
            await typed('4005556555574', () => show('4005556555574', form));
            assert.equal(cursor(), '', 'the sheet is open');
            show('');
            assert.equal(cursor(), '', 'the sheet has closed');
        }
    },
    async 'any other sheet of the tray too'() {
        const field = $('#multiscan-typed-ean');
        show('');
        field.focus();
        $('[data-multiscan-target=tray]').innerHTML = ACTIONS.replace(' d-none', '');
        heard['render:finished']();
        assert.equal(cursor(), '');
    },
    async 'a typed code that is found opens nothing: the cursor stays for the next one'() {
        await typed('4005556555581', () => show(''));
        assert.equal(cursor(), 'multiscan-typed-ean');
    },
    async 'a typed code several puzzles share asks which one: the cursor leaves its field, with a mouse it stays'() {
        const tray = $('[data-multiscan-target=tray]');

        for (const [code, seq] of [['4005556999996', '1'], ['4005556999989', '2']]) {
            mouse = seq === '2';

            try {
                await typed(code, () => {
                    Object.assign(tray.dataset, { multiscanNotice: 'ambiguous', multiscanNoticeSeq: seq });
                    heard['render:finished']();
                });
                assert.equal(cursor(), mouse ? 'multiscan-typed-ean' : '');
            } finally {
                mouse = false;
                delete tray.dataset.multiscanNotice;
                $('#multiscan-typed-ean').blur();
            }
        }
    },
    async 'drawn again, the sheet leaves the cursor in its own field'() {
        await typed('4005556555598', () => show('4005556555598', true));
        $('#multiscan-new-name').focus();
        heard['render:finished']();
        assert.equal(cursor(), 'multiscan-new-name');
        show('');
    },
    async 'with a mouse the search has the cursor, and a sheet without it takes nothing away'() {
        mouse = true;

        try {
            await typed('4005556555604', () => show('4005556555604'));
            assert.equal(cursor(), 'multiscan-resolve-query');
            await typed('4005556555611', () => show('4005556555611', true));
            assert.equal(cursor(), 'multiscan-typed-ean');
        } finally {
            mouse = false;
            show('');
            $('#multiscan-typed-ean').blur();
        }
    },
});

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error && error.message);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
