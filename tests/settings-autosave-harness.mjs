// Notification settings' autosave (assets/controllers/settings_autosave_controller.js, the real Stimulus in jsdom) for
// tests/SettingsAutosaveScriptTest.php: "Saved" only when the server said so, a failure puts the control back and keeps
// saying so, and the page's sections save one after another. Prints {scenarios: {name: "ok" | reason}} as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// Two forms with the rows of the settings pages (switches, a select, radios) and the page's status line
const html = `<!doctype html><html><body>
<form id="in-app" name="notification_settings_in_app" method="post" action="/en/notification-settings" data-controller="settings-autosave">
    <input type="checkbox" id="reactions" name="notification_settings_in_app[notifyReactions]" value="1" checked>
    <input type="hidden" name="notification_settings_in_app[_token]" value="t1">
    <input type="hidden" name="action" value="followers">
</form>
<form id="email" name="notification_settings_email" method="post" action="/en/notification-settings" data-controller="settings-autosave">
    <input type="checkbox" id="newsletter" name="notification_settings_email[newsletterEnabled]" value="1" checked>
    <select id="frequency" name="notification_settings_email[emailNotificationFrequency]"><option value="24_hours" selected>24</option><option value="1_week">week</option></select>
    <input type="radio" id="fr-all" name="notification_settings_email[featureRequestEmails]" value="all">
    <input type="radio" id="fr-upvoted" name="notification_settings_email[featureRequestEmails]" value="upvoted" checked>
    <input type="hidden" name="notification_settings_email[_token]" value="t2">
</form>
<form id="rows" name="rows" method="post" action="/en/notification-settings" data-controller="settings-autosave">
    <div class="ns-row" id="long-row"><label class="ns-row-main" for="long"><span class="ns-row-label">A long name</span></label><span class="ns-switch"><input type="checkbox" id="long" name="rows[long]" value="1" checked></span></div>
    <div class="ns-row" id="choice-row"><label class="ns-row-main" for="choice"><span class="ns-row-label">A long choice</span></label><select id="choice" name="rows[choice]"><option selected>a</option><option>b</option></select></div>
    <div class="ns-row" id="short-row"><label class="ns-row-main" for="short"><span class="ns-row-label">Name</span></label><input type="checkbox" id="short" name="rows[short]" value="1" checked></div>
</form>
<div class="settings-said" role="status"><span data-said="saved" hidden><i></i>Saved</span><span data-said="failed" hidden>Failed</span></div>
<div id="toast-container"></div>
<template id="floating-message-template"><div data-kind="done"><p data-floating-message-text></p></div><div data-kind="trouble"><p data-floating-message-text></p></div></template>
</body></html>`;

const dom = new JSDOM(html, { url: 'https://msp.test/en/notification-settings' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// The server: each request waits until the scenario answers it
const requests = [];
const answer = (request, { ok = true, status = 200, redirected = false, body = { saved: true }, offline = false } = {}) => {
    if (offline) {
        request.reject(new TypeError('Failed to fetch'));

        return;
    }

    request.resolve({ ok, status, redirected, json: async () => (typeof body === 'string' ? JSON.parse(body) : body) });
};
globalThis.fetch = window.fetch = (url, options) => new Promise((resolve, reject) => {
    requests.push({ url, options, resolve, reject, form: [...options.body.entries()], answered: false });
});

const { Application } = await import('@hotwired/stimulus');
const { default: SettingsAutosaveController } = await import('../assets/controllers/settings_autosave_controller.js');
const application = Application.start(window.document.documentElement);
application.register('settings-autosave', SettingsAutosaveController);

const tick = (ms = 5) => new Promise((resolve) => setTimeout(resolve, ms));
await tick(20);

const $ = (id) => window.document.getElementById(id);
const line = window.document.querySelector('.settings-said');
const said = (which) => !line.querySelector(`[data-said="${which}"]`).hidden;
const floating = () => [...window.document.querySelectorAll('#toast-container [data-kind]')];
// These controls have no row: a failure stands at the end of its form, "Saved" floats and is read out from there
const failedShown = () => said('failed') && window.document.querySelectorAll('form > .ns-row-failed').length === 1;
const savedShown = () => !said('failed') && !said('saved') && floating().length === 1 && floating()[0].dataset.kind === 'done'
    && floating()[0].textContent === 'Saved' && window.document.querySelector('.ns-row-failed') === null;

const flip = (id) => {
    floating().forEach((message) => message.remove());
    const control = $(id);
    control.checked = !control.checked;
    control.dispatchEvent(new window.Event('change', { bubbles: true }));
};
const choose = (id, value) => {
    const control = $(id);
    control.value = value;
    control.dispatchEvent(new window.Event('change', { bubbles: true }));
};

const scenarios = {};
const check = async (name, run) => {
    try {
        const failure = await run();
        scenarios[name] = failure === undefined ? 'ok' : failure;
    } catch (error) {
        scenarios[name] = `threw: ${error.message}`;
    }
};

const told = [];
window.document.addEventListener('msp:settled', (event) => told.push(event.target.id));

await check('a confirmed save says Saved and keeps the new position', async () => {
    flip('reactions');
    await tick();
    if (requests.length !== 1) return `expected 1 request, got ${requests.length}`;
    const request = requests[0];
    // The form has a field named "action" (organization_collection/manage.html.twig)
    if (request.url !== '/en/notification-settings') return `sent to ${request.url}`;
    if (request.options.headers['X-Settings-Autosave'] !== '1') return 'no autosave header';
    if (!request.form.some(([name]) => name === 'notification_settings_in_app[_token]')) return 'the form\'s token was not sent';
    answer(request);
    await tick();
    if ($('reactions').checked !== false) return 'the switch moved back after a save';
    if (!savedShown()) return 'no "Saved"';
    if (told.join() !== 'in-app') return 'the page was not told (native_unsaved_work.js)';
});

await check('a redirect (signed out → sign-in page, 200) is a failure and puts the switch back', async () => {
    flip('reactions');
    await tick();
    answer(requests.at(-1), { ok: true, status: 200, redirected: true, body: '{}' });
    await tick();
    if ($('reactions').checked !== false) return 'the switch kept a value that was not stored';
    if (!failedShown()) return 'no failure shown';
    if (told.length !== 1) return 'a failed save was told as saved';
});

await check('a failure stays on screen until the next save succeeds', async () => {
    await tick(1800);
    if (!failedShown()) return 'the failure went away on its own';
    flip('reactions');
    await tick();
    answer(requests.at(-1));
    await tick();
    if (!savedShown() || failedShown()) return 'a later success did not replace the failure';
    flip('reactions');
    await tick();
    answer(requests.at(-1));
    await tick();
});

await check('a 200 without {"saved": true} is a failure', async () => {
    flip('newsletter');
    await tick();
    answer(requests.at(-1), { body: { saved: false } });
    await tick();
    if ($('newsletter').checked !== true) return 'the switch kept a value that was not stored';
    if (!failedShown()) return 'no failure shown';
});

await check('a 422 puts the switch back', async () => {
    const before = $('newsletter').checked;
    flip('newsletter');
    await tick();
    answer(requests.at(-1), { ok: false, status: 422, body: { saved: false } });
    await tick();
    if ($('newsletter').checked !== before) return 'the switch kept a value that was not stored';
    if (!failedShown()) return 'no failure shown';
});

await check('a 500 puts the select back', async () => {
    choose('frequency', '1_week');
    await tick();
    answer(requests.at(-1), { ok: false, status: 500, body: '<html>' });
    await tick();
    if ($('frequency').value !== '24_hours') return `the select shows ${$('frequency').value}, never stored`;
    if (!failedShown()) return 'no failure shown';
});

await check('offline puts the radios back', async () => {
    const all = $('fr-all');
    all.checked = true;
    all.dispatchEvent(new window.Event('change', { bubbles: true }));
    await tick();
    answer(requests.at(-1), { offline: true });
    await tick();
    if ($('fr-upvoted').checked !== true || $('fr-all').checked !== false) return 'the radios show a choice that was not stored';
    if (!failedShown()) return 'no failure shown';
});

await check('putting a control back is not saved again', async () => {
    const before = requests.length;
    await tick(20);
    if (requests.length !== before) return `${requests.length - before} extra request(s) after a revert`;
});

await check('two quick saves in different sections run one after another', async () => {
    const before = requests.length;
    flip('reactions');
    flip('newsletter');
    await tick();
    if (requests.length !== before + 1) return `${requests.length - before} requests at once - they overlap`;
    if (!requests.at(-1).form.some(([name]) => name.startsWith('notification_settings_in_app'))) return 'the first change did not go first';
    answer(requests.at(-1));
    await tick();
    if (requests.length !== before + 2) return 'the second section was not sent after the first';
    if (!requests.at(-1).form.some(([name]) => name.startsWith('notification_settings_email'))) return 'the second request is not the e-mail section';
    answer(requests.at(-1));
    await tick();
    if ($('reactions').checked !== true || $('newsletter').checked !== false) return 'a saved value moved';
});

await check('changes waiting in the queue ride with one request of their form', async () => {
    const before = requests.length;
    flip('reactions');
    flip('newsletter');
    flip('newsletter');
    flip('newsletter');
    await tick();
    answer(requests.at(-1));
    await tick();
    answer(requests.at(-1));
    await tick();
    if (requests.length !== before + 2) return `${requests.length - before} requests for two sections`;
    const sent = requests.at(-1).form.find(([name]) => name === 'notification_settings_email[newsletterEnabled]');
    if (sent === undefined) return 'the last state (on) was not sent';
});

await check('beside a name without room only the tick stands, the row never grows', async () => {
    // No layout here: "Saved" makes the long row a line higher
    Object.defineProperty($('long-row'), 'offsetHeight', { get: () => ($('long-row').textContent.includes('Saved') ? 80 : 60) });
    Object.defineProperty($('short-row'), 'offsetHeight', { get: () => 60 });

    Object.defineProperty($('choice-row'), 'offsetHeight', { get: () => ($('choice-row').textContent.includes('Saved') ? 80 : 60) });

    // The tick stands in the place kept free before the switch; a row without one has it behind the name
    for (const [id, words, place] of [['short', 'Saved', 'ns-row-label'], ['long', '', 'ns-switch'], ['choice', '', 'ns-row-label']]) {
        id === 'choice' ? choose(id, 'b') : flip(id);
        await tick();
        answer(requests.at(-1));
        await tick();
        const notes = window.document.querySelectorAll('.ns-row-saved');
        if (notes.length !== 1 || notes[0].closest('.ns-row').id !== `${id}-row`) return `${id}: not beside its name`;
        if (!notes[0].parentElement.classList.contains(place)) return `${id}: stands in ${notes[0].parentElement.className}`;
        if (notes[0].textContent !== words || notes[0].querySelector('i') === null) return `${id}: "${notes[0].textContent}"`;
        if (notes[0].classList.contains('is-tick') !== (words === '')) return `${id}: takes the wrong room`;
        if (!said('saved')) return `${id}: "Saved" is not read out`;
    }
});

process.stdout.write(JSON.stringify({ scenarios }));
process.exit(0);
