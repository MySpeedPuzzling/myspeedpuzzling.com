// The three time fields of the add and edit result form in jsdom, with the `onfocus` of the form types, for
// tests/TimeFieldsScriptTest.php. Selecting a field moves the cursor into it, as Chrome and Safari do (jsdom does not).
// Time is virtual (tests/harness-clock.mjs). The handlers of hours, minutes and seconds come on stdin as a JSON list; what
// happened is printed.
//
// By hand: echo '["this.select()", "this.select()", "this.select()"]' | node tests/time-fields-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const { JSDOM } = createRequire(import.meta.url)('jsdom');

const handlers = JSON.parse(readFileSync(0, 'utf8'));
const { window } = new JSDOM('<!doctype html><html><body><form></form></body></html>', { runScripts: 'dangerously', pretendToBeVisual: true });
const clock = createVirtualClock();
installVirtualClock(clock, [window]);

let selected = [];
window.HTMLInputElement.prototype.select = function () {
    selected.push(this.id);
    this.focus();
};

const form = window.document.querySelector('form');

for (const [index, id] of ['hours', 'minutes', 'seconds'].entries()) {
    const input = window.document.createElement('input');
    input.id = id;
    input.type = 'number';
    input.setAttribute('onfocus', handlers[index]);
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

    return { cursor: window.document.activeElement.id, selected };
}

process.stdout.write(JSON.stringify({
    calm: await walk(['hours', 'minutes', 'seconds'], 300),
    fast: await walk(['hours', 'minutes', 'seconds'], 20),
    away: await walk(['seconds', 'event'], 20),
}));
