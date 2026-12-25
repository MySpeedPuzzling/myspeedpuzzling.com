// The three time fields of the add and edit result form in jsdom, with their real `onfocus`, for
// tests/TimeFieldsScriptTest.php. What jsdom does not do is added as browsers do it: selecting a field moves the cursor
// into it, the Tab key marks the field's number, and a typed digit replaces what is marked. Time is virtual
// (tests/harness-clock.mjs). The handler comes on stdin as a JSON string; what happened is printed.
//
// By hand: echo '"setTimeout(() => this.select(), 100)"' | node tests/time-fields-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');

const handler = JSON.parse(readFileSync(0, 'utf8'));
const { window } = new JSDOM('<!doctype html><html><body><form></form></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true });
const clock = createVirtualClock();
installVirtualClock(clock, [window]);

let selected = [];
let marked = null;
window.HTMLInputElement.prototype.select = function () {
    selected.push(this.id);
    marked = this;
    this.focus();
};

const form = window.document.querySelector('form');

for (const id of ['hours', 'minutes', 'seconds']) {
    const input = window.document.createElement('input');
    input.id = id;
    input.type = 'number';
    input.setAttribute('onfocus', handler);
    form.append(input);
}

form.insertAdjacentHTML('beforeend', '<input id="event" type="text">');

// Enters the fields one after another, `pause` ms apart, and looks a second later
async function walk(ids, pause) {
    clock.reset();
    window.document.activeElement.blur();
    selected = [];

    for (const id of ids) {
        window.document.getElementById(id).focus();
        await clock.advance(pause);
    }

    await clock.advance(1000);

    return { cursor: window.document.activeElement.id, selected: [...selected] };
}

function press(key) {
    if (key === 'Tab') {
        marked = window.document.activeElement.nextElementSibling;
        marked.focus();

        return;
    }

    const input = window.document.activeElement;
    input.value = marked === input ? key : input.value + key;
    marked = null;
    input.dispatchEvent(new window.Event('input', { bubbles: true }));
}

// A tap into the hours, then the keys, `pause` ms apart, over the numbers that stood there
async function type(keys, pause, before) {
    clock.reset();
    window.document.activeElement.blur();
    [...form.querySelectorAll('[type=number]')].forEach((input, index) => {
        input.value = before[index];
    });
    marked = null;
    window.document.getElementById('hours').focus();
    await clock.advance(300);

    for (const key of keys) {
        press(key);
        await clock.advance(pause);
    }

    await clock.advance(1000);

    return [...form.querySelectorAll('[type=number]')].map((input) => input.value).join(':');
}

const keys = ['1', 'Tab', '1', '2', 'Tab', '1', '4'];

process.stdout.write(JSON.stringify({
    calm: await walk(['hours', 'minutes', 'seconds'], 300),
    fast: await walk(['hours', 'minutes', 'seconds'], 20),
    away: await walk(['seconds', 'event'], 20),
    typed: {
        empty: await type(keys, 80, ['', '', '']),
        over: await type(keys, 80, ['3', '20', '30']),
        // The first digit is the number that stood there: the value alone does not tell that something was typed
        same: await type(keys, 80, ['1', '1', '1']),
        slow: await type(keys, 200, ['3', '20', '30']),
    },
}));
