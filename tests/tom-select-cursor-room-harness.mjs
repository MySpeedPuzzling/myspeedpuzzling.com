// Starts the real Tom Select in jsdom with the options assets/tom_select_cursor_room.js leaves it, for
// tests/TomSelectCursorRoomScriptTest.php: the plugins of each picker and the width of its input before, while and after
// something is typed. jsdom has no layout, so a letter is 10px wide here.
import { createRequire } from 'node:module';
import { installCursorRoom } from '../assets/tom_select_cursor_room.js';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'HTMLElement', 'Element', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CustomEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? dom.window : dom.window[name], configurable: true, writable: true });
}

Object.defineProperty(dom.window.Element.prototype, 'clientWidth', { get() { return this.textContent.length * 10; } });

const TomSelect = require('tom-select');
installCursorRoom();

const PICKERS = {
    'an input for one': ['<input type="text">', { maxItems: 1, create: true }],
    'a select for one': ['<select><option value="">-</option><option value="a">A</option></select>', { plugins: { clear_button: { title: '' } } }],
    'an input for more': ['<input type="text">', { maxItems: 10 }],
    'a select for more': ['<select multiple><option value="a">A</option></select>', {}],
    'an input for one on a page that stays as it is': ['<input type="text">', { maxItems: 1 }, 'links-as-before'],
};

const result = Object.fromEntries(Object.entries(PICKERS).map(([name, [html, options, bodyClass = '']]) => {
    document.body.className = bodyClass;
    document.body.innerHTML = html;
    const field = document.body.firstElementChild;
    field.dispatchEvent(new CustomEvent('autocomplete:pre-connect', { bubbles: true, detail: { options } }));

    const tom = new TomSelect(field, options);
    const widths = [tom.control_input.style.width];

    if (options.create) {
        tom.createItem('A brand with a long name');
        tom.control_input.value = 'New';
        tom.control_input.dispatchEvent(new Event('input', { bubbles: true }));
        widths.push(tom.control_input.style.width);
        tom.createItem('New');
        widths.push(tom.control_input.style.width);
    }

    return [name, { plugins: tom.plugins.names.filter((plugin) => plugin !== undefined), widths }];
}));

process.stdout.write(JSON.stringify(result));
dom.window.close();
process.exit(0);
