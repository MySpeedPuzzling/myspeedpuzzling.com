// Runs assets/native_unsaved_work.js in jsdom for tests/NativeUnsavedWorkScriptTest.php: one page per scenario, its steps,
// then the question the shells ask (`window.mspHasUnsavedWork()`).
//
// By hand: echo '[{"body":"<form method=\"post\"><input id=\"field\"></form>","steps":[["type","field"]]}]' | node tests/native-unsaved-work-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const { installNativeUnsavedWork } = await import(new URL('../assets/native_unsaved_work.js', import.meta.url).href);
const { createReloadGuard } = await import(new URL('../assets/data_import_reload_guard.js', import.meta.url).href);

const answers = JSON.parse(readFileSync(0, 'utf8')).map(({ body, steps = [], formPage = false }) => {
    const win = new JSDOM('<!doctype html><html><head></head><body></body></html>').window;
    const doc = win.document;
    const fire = (target, name, detail) => target.dispatchEvent(new win.CustomEvent(name, { bubbles: true, detail }));
    const put = (html) => {
        doc.head.innerHTML = `<meta name="msp-language" content="en"${formPage ? ' data-keeps-page' : ''}>`;
        doc.body.innerHTML = html;
    };
    installNativeUnsavedWork(win);
    const importGuard = createReloadGuard({ doc, win });
    put(body);
    fire(doc, 'turbo:load');

    const field = (id) => doc.getElementById(id);
    const run = {
        type: (id, value = 'typed') => { fire(field(id), 'pointerdown'); field(id).value = value; fire(field(id), 'input'); },
        tabInto: (id, value = 'typed') => { fire(field(id), 'focusin'); field(id).value = value; fire(field(id), 'input'); },
        choose: (id, index) => { fire(field(id), 'pointerdown'); field(id).selectedIndex = index; fire(field(id), 'change'); },
        file: (id) => { fire(field(id), 'pointerdown'); Object.defineProperty(field(id), 'files', { value: [{}] }); fire(field(id), 'change'); },
        // A date picker, a Live Component: no action of the player
        script: (id) => { field(id).value = 'filled'; },
        tap: (id) => fire(field(id), 'pointerdown'),
        guard: () => win.addEventListener('beforeunload', (event) => event.preventDefault()),
        submitted: (id, success, html = null) => {
            fire(field(id), 'turbo:submit-end', { success });
            if (html !== null) put(html);
        },
        autosaved: (id) => fire(field(id), 'msp:settled'),
        load: (html) => { put(html); fire(doc, 'turbo:load'); },
        close: (id) => field(id).classList.remove('show'),
    };
    steps.forEach(([step, ...values]) => run[step](...values));

    return { unsaved: win.mspHasUnsavedWork(), importLeaving: importGuard.leaving };
});

process.stdout.write(JSON.stringify(answers));
