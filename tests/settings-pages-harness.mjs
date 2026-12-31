// The settings pages' scripts (assets/controllers/settings_page|settings_ask|settings_autosave|profile_form_controller.js,
// the real Stimulus in jsdom, Bootstrap's Modal replaced by a recorder) for tests/SettingsPagesScriptTest.php.
// Prints {scenarios: {name: "ok" | reason}} as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const modalStub = `data:text/javascript,${encodeURIComponent(`
    const instances = new Map();
    export class Modal {
        constructor(element) { this._element = element; this.open = false; instances.set(element, this); }
        static getInstance(element) { return instances.get(element) ?? null; }
        static getOrCreateInstance(element) { return instances.get(element) ?? new Modal(element); }
        show() { this.open = true; }
        hide() { this.open = false; }
        dispose() { instances.delete(this._element); this._element = null; }
    }
`)}`;
// The app of a leave guard: keeps what the page tells it, Back answers the last `change`
const bridgeStub = `data:text/javascript,${encodeURIComponent(`
    import { Controller } from '${stimulusUrl}';
    export class BridgeComponent extends Controller {
        send(event, data = {}, callback) { globalThis.shell.push({ event, ...data, callback }); }
    }
`)}`;
globalThis.shell = [];

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: modalStub, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: bridgeStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// A row as settings/_rows.html.twig renders it
const row = (id, name, checked, extra = '') => `<div class="ns-row ns-row-switch" id="row-${id}" ${extra}>
    <div class="ns-row-main"><div class="ns-row-head"><label class="ns-row-label" for="${id}">${id}</label>
        <button type="button" id="info-${id}" data-action="settings-page#toggleMore" aria-expanded="false" aria-controls="more-${id}">i</button></div>
        <span class="ns-row-help" data-ns-when="on" ${checked ? '' : 'hidden'}>is on</span><span class="ns-row-help" data-ns-when="off" ${checked ? 'hidden' : ''}>is off</span>
        <p id="more-${id}" hidden>more</p></div>
    <input type="checkbox" id="${id}" name="${name}" value="1" ${checked ? 'checked' : ''}></div>`;

const html = `<!doctype html><html><body>
<div id="page" data-controller="settings-page" data-settings-page-moved-value='{"danger-zone": "/en/settings/delete-account"}'>
    <div data-controller="settings-ask" id="ask">
        <form id="privacy" method="post" action="/en/settings/privacy" data-controller="settings-autosave">${row('private', 'v[private]', false, 'data-ns-failed-on="still public"')}</form>
        <div id="ask-dialog" data-settings-ask-target="dialog">
            <button id="ask-no" data-action="settings-ask#no"></button><button id="ask-yes" data-action="settings-ask#yes"></button>
        </div>
    </div>
    <form id="features" method="post" action="/en/settings/features" data-controller="settings-autosave">${row('streak', 'f[streak]', true)}</form>
    <form id="reloading" method="post" action="/en/settings/privacy" data-controller="settings-autosave" data-settings-autosave-reload-value="true">${row('ended', 'v[ended]', true)}</form>
    <div class="settings-said"><span data-said="saved" hidden><i></i>Saved</span><span data-said="failed" hidden><i></i>Failed</span></div>
    <div id="toast-container"></div>
</div>
<div data-controller="native-leave-guard" data-native-leave-guard-windows-value="true"></div>
<div id="profile" data-controller="profile-form native-leave-guard" data-action="native-leave-guard:back->profile-form#askBeforeNativeBack" data-profile-form-code-value="#EMMA" data-profile-form-refused-value="false">
    <form id="profile-form" data-profile-form-target="form" method="post" action="/en/edit-profile">
        <input id="name" name="p[name]" value="Emma" data-profile-form-target="name">
        <input id="city" name="p[city]" value="Brno" data-profile-form-target="city">
        <select id="country" name="p[country]" data-profile-country-target="select"><option value=""></option><option value="cz" selected>Czechia</option><option value="de">Germany</option></select>
        <textarea id="bio" name="p[bio]" data-profile-form-target="bio">Hi</textarea>
        <input id="instagram" name="p[instagram]" value="" data-profile-form-target="social" data-icon="bi-instagram">
        <div id="bar" data-profile-form-target="bar"><span id="state" data-profile-form-target="state" data-text="Not saved yet"></span>
            <button type="button" id="discard" data-profile-form-target="discard" data-action="profile-form#discard" hidden></button></div>
    </form>
    <strong id="preview-name" data-profile-form-target="previewName"></strong><span id="preview-place" data-profile-form-target="previewPlace"></span>
    <p data-profile-form-target="previewBio"></p><span id="preview-social" data-profile-form-target="previewSocial"></span>
    <div id="leave-dialog" data-profile-form-target="dialog"><button id="leave" data-action="profile-form#no"></button><button id="stay" data-action="profile-form#yes"></button></div>
</div>
</body></html>`;

const dom = new JSDOM(html, { url: 'https://msp.test/en/settings/features#row-streak' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FormData', 'URL']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// Time moves only when a scenario says so: no wait here ever loses against a slow machine
const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const visits = [];
// Turbo listens to the browser's Back before any controller does; browsers call the window's listeners in that order
let heard = 0;
const turboHears = () => { heard += 1; };
const turboHistory = {
    currentIndex: 5,
    start: () => window.addEventListener('popstate', turboHears),
    stop: () => window.removeEventListener('popstate', turboHears),
};
turboHistory.start();
window.Turbo = { visit: (url, options) => visits.push({ url, ...options }), session: { history: turboHistory } };

const requests = [];
globalThis.fetch = window.fetch = (url, options) => new Promise((resolve) => {
    requests.push({ url, form: [...options.body.entries()], answer: (saved) => resolve({ ok: saved, status: saved ? 200 : 500, redirected: false, json: async () => ({ saved }) }) });
});

const { Application } = await import('@hotwired/stimulus');
const { Modal } = await import('bootstrap');
const load = async (name) => (await import(`../assets/controllers/${name}_controller.js`)).default;
const application = new Application(window.document.documentElement);
await application.start();
for (const name of ['settings_page', 'settings_ask', 'settings_autosave', 'profile_form', 'native_leave_guard']) {
    application.register(name.replaceAll('_', '-'), await load(name));
}

const tick = (ms = 5) => clock.advance(ms);
// More than the two animation frames a closed question leaves the app's picture in (question_gone.js), far less than anybody's patience
const FRAMES_MS = 50;
await tick(20);

const $ = (id) => window.document.getElementById(id);
const flip = (id) => {
    $(id).checked = !$(id).checked;
    $(id).dispatchEvent(new window.Event('change', { bubbles: true }));
};
const type = (id, value) => {
    $(id).value = value;
    $(id).dispatchEvent(new window.Event('input', { bubbles: true }));
};
const isOpen = (id) => Modal.getInstance($(id))?.open === true;
const helpOf = (id) => [...$(`row-${id}`).querySelectorAll('[data-ns-when]')].filter((help) => !help.hidden).map((help) => help.dataset.nsWhen).join();
const beforeVisit = () => {
    const event = new window.CustomEvent('turbo:before-visit', { bubbles: true, cancelable: true, detail: { url: 'https://msp.test/en/puzzle' } });
    window.document.dispatchEvent(event);

    // The page stays in this test
    if (!event.defaultPrevented) {
        queueMicrotask(() => window.document.dispatchEvent(new window.CustomEvent('turbo:load', { bubbles: true })));
    }

    return !event.defaultPrevented;
};
const unloads = () => {
    const event = new window.Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return !event.defaultPrevented;
};

const scenarios = {};
const check = async (name, run) => {
    try {
        scenarios[name] = (await run()) ?? 'ok';
    } catch (error) {
        scenarios[name] = `threw: ${error.message}`;
    }
};

await check('the row a link leads to is highlighted', async () => {
    if (!$('row-streak').classList.contains('is-linked')) return 'not highlighted';
});

await check('the info button opens and closes the long text', async () => {
    $('info-streak').click();
    if ($('more-streak').hidden || $('info-streak').getAttribute('aria-expanded') !== 'true') return 'not opened';
    $('info-streak').click();
    if (!$('more-streak').hidden || $('info-streak').getAttribute('aria-expanded') !== 'false') return 'not closed';
});

await check('"Saved" stands next to the switch and the help follows it', async () => {
    flip('streak');
    if (helpOf('streak') !== 'off') return 'the help still speaks of the old position';
    await tick();
    const named = requests.at(-1).form.filter(([name]) => name === 'changed[]').map(([, value]) => value).join();
    if (named !== 'f[streak]') return `named as changed: ${named}`;
    requests.at(-1).answer(true);
    await tick();
    if ($('row-streak').querySelector('.ns-row-head .ns-row-saved')?.textContent !== 'Saved') return 'no "Saved" in the row';
    if (window.document.querySelector('[data-said="saved"]').hidden) return 'not read out';
    if (window.document.getElementById('toast-container').childElementCount !== 0) return 'said twice';
    await tick(1850);
    if ($('row-streak').querySelector('.ns-row-saved')) return '"Saved" never goes';
});

await check('a failure stands in the row, the switch and its help go back', async () => {
    flip('streak');
    await tick();
    requests.at(-1).answer(false);
    await tick();
    if ($('streak').checked || helpOf('streak') !== 'off') return 'not put back';
    if ($('row-streak').querySelector('.ns-row-failed')?.textContent !== 'Failed') return 'no failure in the row';
});

await check('making the profile private asks first and saves nothing yet', async () => {
    const before = requests.length;
    flip('private');
    await tick();
    if (!isOpen('ask-dialog')) return 'no question';
    if ($('private').checked || helpOf('private') !== 'off') return 'the switch moved without an answer';
    if (requests.length !== before) return 'saved without an answer';
    $('ask-no').click();
    await tick();
    if (isOpen('ask-dialog') || $('private').checked || requests.length !== before) return 'Cancel changed something';
});

await check('a failed private profile says it is still public and asks nothing again', async () => {
    flip('private');
    $('ask-yes').click();
    await tick();
    if (!$('private').checked) return 'yes did not turn the switch';
    if (!requests.at(-1).form.some(([name]) => name === 'v[private]')) return 'private was not sent';
    requests.at(-1).answer(false);
    await tick();
    if ($('private').checked) return 'shown as private while it is not';
    if ($('row-private').querySelector('.ns-row-failed')?.textContent !== 'still public') return 'the wrong words';
    if (isOpen('ask-dialog')) return 'asked again by itself';
});

await check('yes makes it private, turning it off does not ask', async () => {
    flip('private');
    $('ask-yes').click();
    await tick();
    requests.at(-1).answer(true);
    await tick();
    if (!$('private').checked || helpOf('private') !== 'on') return 'not private';
    flip('private');
    await tick();
    if (isOpen('ask-dialog')) return 'asked before making it public';
    if (requests.at(-1).form.some(([name]) => name === 'v[private]')) return 'public was not sent';
    requests.at(-1).answer(true);
    await tick();
});

await check('a form that changes the page shows it again after a save only', async () => {
    flip('ended');
    await tick();
    requests.at(-1).answer(false);
    await tick();
    if (visits.length !== 0) return 'reloaded after a failure';
    flip('ended');
    await tick();
    requests.at(-1).answer(true);
    await tick();
    if (visits.pop()?.action !== 'replace') return 'not reloaded';
});

await check('an untouched profile leaves freely', async () => {
    if ($('bar').classList.contains('is-stuck') || !$('discard').hidden) return 'shown as changed';
    if (!beforeVisit() || !unloads()) return 'the way out was held';
});

await check('typing says "Not saved yet" and the card follows', async () => {
    type('name', 'Emma Clarke');
    type('instagram', 'emma.puzzles');
    if (!$('bar').classList.contains('is-stuck') || $('discard').hidden || $('state').textContent !== 'Not saved yet') return 'not shown as changed';
    if ($('preview-name').textContent !== 'Emma Clarke') return 'the card kept the old name';
    if ($('preview-place').textContent !== 'Czechia · Brno') return `the card says ${$('preview-place').textContent}`;
    if ($('preview-social').children.length !== 1) return 'no icon on the card';
    type('name', '');
    if ($('preview-name').textContent !== '#EMMA') return 'a player without a name is not shown by the code';
});

await check('leaving with changes asks, Keep editing stays', async () => {
    if (unloads()) return 'a reload was not held';
    if (beforeVisit()) return 'the visit was not held';
    if (!isOpen('leave-dialog')) return 'no question';
    $('stay').click();
    if (isOpen('leave-dialog') || visits.length !== 0) return 'left anyway';
});

await check('Discard in the dialog goes where the player was going', async () => {
    beforeVisit();
    $('leave').click();
    if (visits.pop()?.url !== 'https://msp.test/en/puzzle') return 'did not leave';
    if (!beforeVisit()) return 'asked again on the way';
    $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
});

await check('the browser\'s Back asks before Turbo hears of it, the address stays', async () => {
    const { history } = window;
    const page = window.location.pathname;
    history.replaceState({ turbo: { restorationIndex: 4 } }, '', '/en/settings');
    history.pushState({ turbo: { restorationIndex: 5 } }, '', page);

    history.back();
    await tick(60);
    if (heard !== 0) return 'Turbo fetches the other page';
    if (window.location.pathname !== page) return `the address stayed at ${window.location.pathname}`;
    if (!isOpen('leave-dialog')) return 'no question';
    $('stay').click();
    await tick(60);
    if (heard !== 0 || window.location.pathname !== page) return 'Keep editing left';

    history.back();
    await tick(60);
    $('leave').click();
    await tick(60);
    if (window.location.pathname !== '/en/settings' || heard !== 1) return 'Discard did not go back';
    history.forward();
    await tick(60);
    $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
});

await check('the question waits until an open window is closed', async () => {
    const other = window.document.createElement('div');
    other.className = 'modal show';
    window.document.body.append(other);
    Modal.getOrCreateInstance(other).show();
    beforeVisit();
    if (isOpen('leave-dialog')) return 'asked behind the open window';
    if (Modal.getInstance(other).open) return 'the open window stayed';
    other.dispatchEvent(new window.CustomEvent('hidden.bs.modal'));
    if (!isOpen('leave-dialog')) return 'no question';
    $('stay').click();
    other.remove();
});

await check('the app holds its Back while something is unsaved, the page asks and the app leaves', async () => {
    const held = () => shell.findLast(({ event }) => event === 'change');
    const said = (event) => shell.filter((message) => message.event === event).length;
    await tick();
    if (shell[0]?.held !== false) return 'an untouched page was held';
    if (held().held !== true) return 'not held with unsaved text';

    held().callback();
    if (said('asked') !== 1) return 'the app was not answered at once';
    if (!isOpen('leave-dialog') || said('leave') !== 0) return 'no question';
    $('stay').click();
    if (said('leave') !== 0 || held().held !== true) return 'Keep editing left';

    held().callback();
    $('leave').click();
    await tick();
    if (said('leave') !== 1) return 'Discard did not leave';
    if (held().held !== false || !beforeVisit()) return 'asked again on the way';
    $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
    await tick();
    if (held().held !== true) return 'a failed save is not held';
});

await check('Discard puts every field back', async () => {
    $('discard').click();
    if ($('name').value !== 'Emma' || $('instagram').value !== '') return 'a field kept the change';
    if ($('bar').classList.contains('is-stuck') || !beforeVisit()) return 'still shown as changed';
    await tick();
    if (shell.findLast(({ event }) => event === 'change').held) return 'the app still holds its Back';
});

await check('a guess of a script is no change, a change of the player stays one', async () => {
    $('country').value = 'de';
    $('country').dispatchEvent(new window.CustomEvent('msp:settled', { bubbles: true }));
    if (!beforeVisit()) return 'the guess counts as a change';
    type('city', 'Praha');
    $('country').dispatchEvent(new window.CustomEvent('msp:settled', { bubbles: true }));
    if (beforeVisit()) return 'the player\'s change was taken for saved';
    $('stay').click();
});

await check('the iPhone: "Back is free" goes first, the visit waits for the app\'s answer; never dead, never twice', async () => {
    const root = document.documentElement;
    const web = window.Turbo;
    const asked = [];
    // The app's adapter has its methods on the prototype; Turbo asks the page first and hands the visit over at once
    const adapter = Object.create({ visitProposedToLocation: (url, options) => visits.push({ url, ...options }) });
    window.Turbo = { visit: (url, options) => beforeVisit() && window.Turbo.session.adapter.visitProposedToLocation(url, options), session: { ...web.session, adapter } };
    window.HotwireNative = { web: { send: (message) => { asked.push(message); shell.push(message); return String(asked.length); }, removeCallbackFor: () => {} } };
    window.nativePlatform = 'ios';
    window.isNativeApp = true;
    root.dataset.bridgeComponents = 'leave-guard image-actions';
    let withQuestion = 0;
    const discard = async (name) => {
        $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
        type('name', name);
        await tick();
        beforeVisit();
        asked.length = 0;
        $('leave').click();
        await tick();
        withQuestion += visits.length;
        $('leave-dialog').dispatchEvent(new window.CustomEvent('hidden.bs.modal'));
        await tick(FRAMES_MS);

        return visits.length;
    };

    try {
        await discard('Emma M.');
        if (visits.length !== 0) return 'left before the app answered';
        if (asked.length !== 1 || asked[0].component !== 'image-actions' || asked[0].data.imageUrl !== undefined) return 'not one harmless question';
        const question = shell.lastIndexOf(asked[0]);
        if (shell[question - 1].event !== 'change' || shell[question - 1].held !== false) return 'asked before Back was free';
        if (shell.slice(question).some(({ held }) => held === true)) return 'held again before the visit';
        asked[0].callback({ data: { result: 'failed' } });
        await tick();
        const [visit] = visits.splice(0);
        if (visit?.url !== 'https://msp.test/en/puzzle' || visit.action !== 'advance') return 'not the visit that was asked for';
        await tick(1100);
        if (visits.length !== 0 || Object.hasOwn(adapter, 'visitProposedToLocation')) return 'left twice, or the app\'s own way is not back';

        await discard('Emma N.');
        await tick(1100);
        if (visits.splice(0).length !== 1) return 'an app that does not answer: the link is dead';

        root.dataset.bridgeComponents = 'leave-guard';
        await discard('Emma O.');
        if (asked.length !== 0) return 'asked a part the app does not have';
        await tick(1100);
        if (visits.splice(0).length !== 1) return 'an app without the answer: the link is dead';
        root.dataset.bridgeComponents = 'leave-guard image-actions';

        await discard('Emma P.');
        window.Turbo.visit('https://msp.test/en/hub', { action: 'advance' });
        asked[0].callback({ data: {} });
        await tick();
        if (visits.splice(0).map(({ url }) => url).join() !== 'https://msp.test/en/hub') return 'not the link tapped last';

        window.nativePlatform = 'android';
        if (await discard('Emma Q.') !== 1 || asked.length !== 0) return 'Android waits';
        await tick(1100);
        if (visits.length !== 1) return 'Android left twice';
        visits.length = 0;

        window.nativePlatform = 'ios';
        document.body.classList.add('links-as-before');
        if (await discard('Emma R.') !== 1 || asked.length !== 0) return 'a page of an online event waits';
        await tick(1100);
        if (visits.length !== 1) return 'a page of an online event left twice';
        visits.length = 0;
        if (withQuestion !== 0) return 'left with the question still in the picture the app keeps';
    } finally {
        $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } }));
        document.body.classList.remove('links-as-before');
        delete root.dataset.bridgeComponents;
        window.isNativeApp = false;
        delete window.nativePlatform;
        delete window.HotwireNative;
        window.Turbo = web;
    }
});

await check('a refused save is still unsaved, a successful one leaves freely', async () => {
    const end = (success) => {
        $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-start', { bubbles: true }));
        $('profile-form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success } }));
    };
    end(false);
    if (beforeVisit()) return 'a refused save let go';
    $('stay').click();
    end(true);
    if (!beforeVisit() || !unloads()) return 'a saved form still holds';
});

await check('an address that moved away goes to its new place', async () => {
    dom.reconfigure({ url: 'https://msp.test/en/edit-profile#danger-zone' });
    $('page').replaceWith($('page').cloneNode(true));
    await tick(20);
    const visit = visits.pop();
    if (visit?.url !== '/en/settings/delete-account' || visit.action !== 'replace') return 'not forwarded';
});

await check('no timer of a script failed', async () => clock.errors[0]?.message);

// Last: it changes the address
await check('a link to a whole list marks nothing', async () => {
    window.location.hash = '#whole-list';
    window.document.body.insertAdjacentHTML('beforeend', '<div data-controller="settings-page"><div id="whole-list" data-unmarked><div class="ns-row">one</div><div class="ns-row">two</div></div></div>');
    await tick(20);
    const marked = [...window.document.querySelectorAll('.is-linked')].map((element) => element.id).join();
    $('whole-list').parentElement.remove();
    if (marked !== 'row-streak') return `marked: ${marked}`;
});

process.stdout.write(JSON.stringify({ scenarios }));
process.exit(0);
