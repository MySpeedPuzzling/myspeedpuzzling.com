// The puzzle page's one Solo · Pair · Team switch (assets/controllers/puzzle_kind_switch_controller.js, the real Stimulus) in
// jsdom for tests/PuzzleKindSwitchScriptTest.php: the times follow a card that answers with another kind, a tap (which
// already re-renders the times by itself) and other frames ask for nothing, a page refreshed in place asks for the card
// again, and a page left hears nothing. Prints what happened as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@symfony/ux-live-component') {
            return { url: 'data:text/javascript,export const getComponent = async () => globalThis.liveComponent;', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const html = `<!doctype html><html lang="en"><body>
<div id="times" data-controller="puzzle-kind-switch" data-puzzle-kind-switch-kind-value="solo" data-puzzle-kind-switch-card-url-value="/en/puzzle/p1/estimate-card"
     data-action="turbo:submit-start->puzzle-kind-switch#tapped turbo:submit-end->puzzle-kind-switch#answered turbo:frame-load->puzzle-kind-switch#follow turbo:frame-missing->puzzle-kind-switch#keep">
    <form class="puzzle-category-form"><button name="tab" value="solo"></button><button name="tab" value="pair"></button></form>
    <form id="other"><button name="tab" value="team"></button></form>
    <div id="puzzle-estimate"><turbo-frame id="estimate-card"><section data-tab="solo"></section></turbo-frame></div>
    <turbo-frame id="another"></turbo-frame>
</div></body></html>`;
const dom = new JSDOM(html, { url: 'https://msp.test/en/puzzle/p1?estimates_team=t1', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const actions = [];
globalThis.liveComponent = { action: (name, args) => actions.push([name, args.category]) };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const { default: Controller } = await import('../assets/controllers/puzzle_kind_switch_controller.js');
const application = new Application(window.document.documentElement);
application.register('puzzle-kind-switch', Controller);
await application.start();

const wait = (ms = 20) => clock.advance(ms);
const $ = (selector) => window.document.querySelector(selector);
const frame = $('#estimate-card');
let reloads = 0;
frame.reload = () => reloads++;
Object.defineProperty(frame, 'src', { set: (value) => frame.setAttribute('src', value) });
const submit = (form, submitter) => form.dispatchEvent(new window.CustomEvent('turbo:submit-start', { bubbles: true, detail: { formSubmission: { submitter } } }));
const load = async (kind, target = frame) => {
    if (kind) {
        frame.innerHTML = `<section data-tab="${kind}"></section>`;
    }

    target.dispatchEvent(new window.Event('turbo:frame-load', { bubbles: true }));
    await wait();

    return actions.splice(0);
};
await wait();

// A tap: the button's own Live action renders the times, the card that comes is the one asked for
submit($('.puzzle-category-form'), $('.puzzle-category-form [value="pair"]'));
const afterATap = await load('pair');

// "Choose people…" on Pair answered with a team, then with the same team again
const afterATeamWasChosen = await load('team');
const afterTheSameKind = await load('team');

// Another form inside, another frame inside
submit($('#other'), $('#other button'));
const afterAnotherFrame = await load(null, $('#another'));

// A tap whose card does not come (the team's stays): "Content missing" never replaces it, the times go back to the team
submit($('.puzzle-category-form'), $('.puzzle-category-form [value="pair"]'));
const missing = new window.CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true });
frame.dispatchEvent(missing);
$('.puzzle-category-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
await wait();
const afterAFailure = { cardKept: missing.defaultPrevented, times: actions.splice(0) };

// Refreshed in place: the page's own card gets an address (with the line-up the page asked for), a changed one reloads
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
const firstRefresh = { src: frame.getAttribute('src'), quiet: frame.classList.contains('est-card-frame--quiet') };
const afterTheRefresh = await load('team');
const quietAfterwards = frame.classList.contains('est-card-frame--quiet');
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
const reloaded = reloads;

// Without kinds (the lock) there is nothing to refresh
const switchForm = $('.puzzle-category-form');
switchForm.className = '';
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));
const reloadedWithoutKinds = reloads - reloaded;
switchForm.className = 'puzzle-category-form';

// The page is left
$('#times').remove();
await wait();
window.document.dispatchEvent(new window.Event('msp:page-refreshed'));

process.stdout.write(JSON.stringify({
    afterATap, afterATeamWasChosen, afterTheSameKind, afterAnotherFrame, afterAFailure, firstRefresh, afterTheRefresh, quietAfterwards, reloaded, reloadedWithoutKinds, reloadedOnALeftPage: reloads - reloaded,
}));
process.exit(0);
