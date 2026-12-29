// The results desk as it opens: the page the server made (on stdin) in jsdom, its real Stimulus controller connected, then
// "Publish results" tapped - for tests/OnlineAdvance/AdvanceDeskScriptTest.php. Prints what stood in the table and in the
// question, as JSON. Another controller's script never starts here, nothing is asked of a server.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrapStub = 'data:text/javascript,export const Modal = { getOrCreateInstance: (element) => ({ show() { element.dataset.shown = "yes"; }, hide() { delete element.dataset.shown; } }) };';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === 'bootstrap') return { url: bootstrapStub, format: 'module', shortCircuit: true };

        return nextResolve(specifier, context);
    },
});

const errors = [];
const { window } = new JSDOM(readFileSync(0, 'utf8'), { url: 'https://msp.test/en/manage-round-results/r', virtualConsole: new VirtualConsole() });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
window.scrollTo = window.scrollBy = () => {};
window.HTMLElement.prototype.scrollIntoView = () => {};
globalThis.requestAnimationFrame = window.requestAnimationFrame = (task) => setTimeout(task, 0);
globalThis.EventSource = window.EventSource = class { addEventListener() {} removeEventListener() {} close() {} };
globalThis.fetch = window.fetch = () => new Promise(() => {});
window.addEventListener('error', (event) => errors.push(String(event.error ?? event.message)));

const { Application } = await import(stimulusUrl);
const { default: ResultsDeskController } = await import('../assets/controllers/results_desk_controller.js');
const application = new Application();
application.handleError = (error, message) => errors.push(`${message}: ${error?.stack ?? error}`);
application.register('results-desk', ResultsDeskController);
await application.start();
await new Promise((resolve) => setTimeout(resolve, 20));

// What the two ways on look like: the solid one is the one to take
const solid = (root, names) => names.filter((name) => {
    const element = root?.querySelector(`[data-results-desk-target~="${name}"]`);

    return element && !element.hidden && element.classList.contains('btn-primary');
});
const onPage = ['publishButton', 'enterLink'];
const inQuestion = ['publishConfirm', 'publishEnter'];

const desk = window.document.querySelector('[data-controller~="results-desk"]');
const controller = application.getControllerForElementAndIdentifier(desk, 'results-desk');
const initial = { ...controller?.round };
desk.querySelector('[data-publish-action="publish"]').click();
const question = desk.querySelector('[data-results-desk-target~="publishModal"]');
const solidAtFirst = { page: solid(desk, onPage), question: solid(desk, inQuestion) };
// The same round's last change arrives live while its clock runs, and after the end
const live = (stopwatch, more = {}) => {
    controller.onMercure({ detail: { type: 'official_results.round', roundId: controller.round.id, round: { id: controller.round.id, stopwatch, ...more } } });
    const page = solid(desk, onPage);
    desk.querySelector('[data-publish-action="publish"]').click();

    return { page, question: solid(desk, inQuestion) };
};
const startedAt = new Date(Date.now() - 60_000).toISOString();
const longAgo = new Date(Date.now() - 30 * 86_400_000).toISOString();
const buttons = controller === null ? null : {
    first: solidAtFirst,
    running: live({ status: 'running', startedAt, stoppedAt: null }),
    stopped: live({ status: 'stopped', startedAt, stoppedAt: startedAt }),
    published: { page: live({ status: 'stopped', startedAt, stoppedAt: startedAt }, { resultsPublished: true }).page, question: [] },
    timeUp: live({ status: 'running', startedAt: longAgo, stoppedAt: null }, { resultsPublished: false }),
    reset: live({ status: null, startedAt: null, stoppedAt: null }),
};
controller?.updateRound(initial);
controller?.render();
desk.querySelector('[data-publish-action="publish"]').click();
const text = (element) => element?.textContent.replace(/\s+/g, ' ').trim() ?? null;

process.stdout.write(JSON.stringify({
    errors,
    buttons,
    rows: desk.querySelectorAll('[data-results-desk-target~="tbody"] tr').length,
    refs: [...(controller?.entries.keys() ?? [])],
    asked: question?.dataset.shown === 'yes',
    heldEntriesInside: desk.querySelector('[data-advance-held-entries]') !== null,
    held: text(question?.querySelector('[data-publish-held]')),
    missing: text(question?.querySelector('[data-publish-missing]')),
    unchecked: text(question?.querySelector('[data-publish-unchecked]')),
    checkAt: question?.querySelector('[data-publish-unchecked] a')?.getAttribute('href') ?? null,
    confirm: text(desk.querySelector('[data-results-desk-target~="publishConfirm"]')),
    // Solved offline (venue-parts.md §7): the row says it with the shared label, its day and who checked it
    offline: [...desk.querySelectorAll('[data-results-desk-target~="tbody"] tr')].filter((row) => row.querySelector('[data-solved-offline]') !== null).map((row) => ({ name: text(row.querySelector('.results-desk-name')), entered: text(row.querySelector('.is-entered')), line: text(row.querySelector('.results-desk-offline')) })),
    // A result in the extra time after the limit (extra-time.md): the shared label, as the server drew it
    extraTime: [...desk.querySelectorAll('[data-results-desk-target~="tbody"] [data-extra-time]')].map((label) => ({ look: label.className, text: text(label), icon: label.querySelector('i.own-icon') !== null })),
}), () => process.exit(0));
