// Runs the real assets/tom_select_default_option.js for tests/CollectionPickerDefaultScriptTest.php: what it makes of a
// picker's options before Tom Select starts. The pickers on stdin as JSON: [{default, options: [...]}].
import { readFileSync } from 'node:fs';
import { installDefaultOptionBadges } from '../assets/tom_select_default_option.js';

const listeners = {};
installDefaultOptionBadges({ addEventListener: (name, listener) => { listeners[name] = listener; } });
const escape = (text) => String(text).replaceAll('<', '&lt;');

process.stdout.write(JSON.stringify(JSON.parse(readFileSync(0, 'utf8')).map((picker) => {
    const options = { options: picker.options.map((value) => ({ value, text: value, icon: 'bi bi-star', color: '#123456' })) };
    listeners['autocomplete:pre-connect']({ target: { dataset: picker.default ? { defaultCollection: picker.default, defaultLabel: 'Default' } : {} }, detail: { options } });

    return options.options.map((option) => option.value + (options.render.option(option, escape).includes('>Default<') ? ' (Default)' : ''));
})));
