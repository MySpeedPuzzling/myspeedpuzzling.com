// Runs the real compare page script (assets/controllers/comparison_page_controller.js) in jsdom for
// tests/ComparisonFocusScriptTest.php: where the focus goes when somebody leaves the line-up or comes back with Undo. The Live
// component is a stand-in that draws a new line-up between its two events. Facts on stdout.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const liveUrl = 'data:text/javascript,export const getComponent = (root) => Promise.resolve(root.component);';

registerHooks({
    resolve: (specifier, context, next) => {
        const url = { '@hotwired/stimulus': stimulusUrl, '@symfony/ux-live-component': liveUrl }[specifier];

        return url ? { url, format: 'module', shortCircuit: true } : next(specifier, context);
    },
});

const chips = (ids) => ids.map((id) => `<button id="${id}" data-testid="comparison-chip-remove"></button>`).join('');
const dom = new JSDOM(`<!doctype html><body><div id="root" data-controller="comparison-page"><button id="add" data-testid="comparison-add"></button>
    <div id="chips">${chips(['anna', 'ben', 'cleo'])}</div><button id="clear"></button></div><button id="undo"></button></body>`, { url: 'https://example.com/en/compare' });
const { window } = dom;

for (const name of ['window', 'document', 'history', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const listeners = { 'render:started': [], 'render:finished': [] };
const by = (id) => document.getElementById(id);
by('root').component = {
    on: (name, listener) => listeners[name].push(listener),
    off: (name, listener) => { listeners[name] = listeners[name].filter((one) => one !== listener); },
};

const draw = (ids) => {
    listeners['render:started'].forEach((listener) => listener());
    by('chips').innerHTML = chips(ids);
    listeners['render:finished'].forEach((listener) => listener());

    return document.activeElement.id || 'nowhere';
};

const { Application } = await import('@hotwired/stimulus');
const { default: ComparisonPage } = await import('../assets/controllers/comparison_page_controller.js');
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));
const application = Application.start();
application.register('comparison-page', ComparisonPage);
await settle();

const facts = {};
by('ben').focus();
facts.next = draw(['anna', 'cleo']);
facts.before = draw(['anna']);
facts.nobodyLeft = draw([]);

// Undo stood in the message, which is gone by the time the line-up is drawn
document.activeElement.blur();
facts.back = draw(['anna']);

// Drawn again for another reason, by somebody who is in no field
document.activeElement.blur();
facts.untouched = draw(['anna']);

// Somebody is busy elsewhere
by('undo').focus();
facts.elsewhere = draw(['anna', 'ben']);

by('root').remove();
await settle();
facts.listening = listeners['render:started'].length + listeners['render:finished'].length;

console.log(JSON.stringify(facts));
