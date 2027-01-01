// "Leave without saving?" (assets/controllers/leave_question_controller.js) in jsdom, for tests/LeaveQuestionScriptTest.php:
// the form on its page and in the shared window, with the real Stimulus and Bootstrap; what Turbo says is said by hand.
// Prints {scenario: "ok" | error}. Another file to try: LEAVE_QUESTION=<path>.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const modules = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
};

// The app of the leave guard: keeps what the page tells it
modules['@hotwired/hotwire-native-bridge'] = `data:text/javascript,${encodeURIComponent(`
    import { Controller } from '${modules['@hotwired/stimulus']}';
    export class BridgeComponent extends Controller {
        send(event, data = {}, callback) { globalThis.shell.push({ event, ...data, callback }); }
    }
`)}`;
globalThis.shell = [];

registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://msp.test/en/edit/1', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'AbortController', 'AbortSignal', 'getComputedStyle', 'requestAnimationFrame', 'cancelAnimationFrame', 'history']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name[0] === name[0].toLowerCase() ? value.bind(window) : value, configurable: true, writable: true });
}

// What Turbo would be asked for; its place in the history
const visits = [];
const went = [];
window.Turbo = { visit: (to) => visits.push(to), session: { history: { currentIndex: 3 } } };
window.history.go = (steps) => went.push(steps);

const { Application } = await import(modules['@hotwired/stimulus']);
const { Modal } = await import('bootstrap');
const { default: DynamicModalController } = await import('../assets/controllers/dynamic_modal_controller.js');
const { default: LeaveQuestionController } = await import(process.env.LEAVE_QUESTION ? pathToFileURL(path.resolve(process.env.LEAVE_QUESTION)).href : '../assets/controllers/leave_question_controller.js');
const { default: RoundChoiceController } = await import('../assets/controllers/round_choice_controller.js');
const { default: NativeLeaveGuardController } = await import('../assets/controllers/native_leave_guard_controller.js');
const application = Application.start(document.documentElement);
application.register('dynamic-modal', DynamicModalController);
application.register('leave-question', LeaveQuestionController);
application.register('native-leave-guard', NativeLeaveGuardController);
application.register('round-choice', RoundChoiceController);

const until = async (done, what) => {
    const start = Date.now();
    while (!done()) {
        assert.ok(Date.now() - start < 5000, `never: ${what}`);
        await new Promise((resolve) => setTimeout(resolve, 5));
    }
};
// What must not happen gets a moment to happen
const aMoment = () => new Promise((resolve) => setTimeout(resolve, 40));

const QUESTION = `<template data-leave-question-target="question"><div class="modal fade" tabindex="-1" data-testid="leave-question">
    <div class="modal-dialog"><div class="modal-content"><button data-leave-question-discard>Discard</button><button data-leave-question-keep>Keep editing</button></div></div></div></template>`;
const FORM = `<form id="form" method="post" action="/save"><input id="price" name="price" value="10"><input type="checkbox" id="shown" name="shown" value="1" checked>
    <div id="people"><span><input type="hidden" name="people[]" value="#EMMA"><button type="button" id="less">×</button></span></div>
    <button id="save">Save</button></form>`;
const DELETE = '<form id="delete" method="post" action="/delete" data-turbo-confirm="Delete?"></form>';

const question = () => document.querySelector('[data-testid="leave-question"]');
const shared = () => document.getElementById('dynamic-modal-container');
const element = () => document.querySelector('[data-controller~="leave-question"]');
const field = (id) => document.getElementById(id);
const say = (on, name, detail = {}) => {
    const event = new CustomEvent(name, { bubbles: true, cancelable: true, detail });
    on.dispatchEvent(event);

    return event;
};
const click = (on) => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true });
    on.dispatchEvent(event);

    return event;
};
const type = (value, id = 'price') => {
    field(id).dispatchEvent(new Event('pointerdown', { bubbles: true }));
    field(id).dispatchEvent(new Event('focusin', { bubbles: true }));
    field(id).value = value;
    field(id).dispatchEvent(new Event('input', { bubbles: true }));
};
const visit = (url = 'https://msp.test/en/elsewhere') => say(document.documentElement, 'turbo:before-visit', { url });
const leavesTab = () => {
    const event = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(event);

    return event.defaultPrevented;
};
const back = (index) => {
    const event = new window.PopStateEvent('popstate', { state: { turbo: { restorationIndex: index } } });
    window.dispatchEvent(event);
};
const shown = async () => {
    await until(() => question()?.classList.contains('show') && question().getAttribute('aria-modal') === 'true', 'the question');
    // Bootstrap closes nothing that still opens
    await aMoment();
};
const quiet = async () => {
    await aMoment();
    assert.equal(question(), null, 'nobody is asked');
};
const answer = async (which) => {
    // Longer than a double click, which must not answer
    await new Promise((resolve) => setTimeout(resolve, 360));
    click(question().querySelector(`[data-leave-question-${which}]`));
    await until(() => question() === null, 'the question gone');
};

const onPage = async ({ refused = false, body = '' } = {}) => {
    visits.length = 0;
    went.length = 0;
    document.body.className = body;
    document.body.innerHTML = `<a id="plain" href="/en/result" data-turbo="false">Back</a><a id="here" href="#price" data-turbo="false">To the field</a>
        <div data-controller="leave-question"${refused ? ' data-leave-question-refused-value="true"' : ''}>${QUESTION}${FORM}</div>${DELETE}`;
    await until(() => element().hasAttribute('data-native-leave-guard-held-value'), 'the script');
};
// "Your rounds" with the bar's own script: one round theirs, one ticked by the e-mail's link or not, one free
const onRounds = async ({ linkTicks }) => {
    visits.length = 0;
    went.length = 0;
    document.body.className = '';
    const plural = (word) => ({ message: `{1}1 ${word}|[0,Inf[%count% ${word}s`, locale: 'en' });
    const texts = JSON.stringify({ places: plural('spot'), waitlists: plural('waitlist'), rounds: plural('round'), giveUp: 'You give up: %rounds%', adds: 'Not saved yet: %rounds%' });
    const row = (id, had, checked) => `<label data-round-choice-target="row"><input type="checkbox" id="${id}" name="rounds[]" value="${id}" data-round-choice-target="box" data-had="${had}" data-paid="false" data-full="false" data-name="${id}"${checked ? ' checked' : ''}><span data-round-note hidden></span></label>`;
    document.body.innerHTML = `<div data-controller="leave-question">
        <form id="form" method="post" action="/rounds" data-controller="round-choice" data-action="change->round-choice#update" data-round-choice-texts-value='${texts}'>
            ${row('first', true, true)}${row('second', false, linkTicks)}${row('third', false, false)}
            <span id="bar" data-round-choice-target="summary">Tick a round.</span><button id="save" data-round-choice-target="submit">Save</button>
        </form>${QUESTION}</div>`;
    await until(() => element().hasAttribute('data-native-leave-guard-held-value') && field('save').disabled !== linkTicks, 'both scripts');
};
// The personal link of a guest: every part of the page has a Save of its own
const onParts = async () => {
    visits.length = 0;
    went.length = 0;
    document.body.className = '';
    const part = (name) => `<div data-controller="leave-question">${QUESTION}${QUESTION.replace('"question"', '"partQuestion"').replace('<div class="modal fade"', `<div data-words="${name}" class="modal fade"`)}
        <form id="form-${name}" method="post" action="/link" data-saves-part><input id="${name}" name="${name}" value=""><button id="save-${name}">Save</button></form></div>`;
    document.body.innerHTML = `<main>${part('one')}${part('two')}<form id="form-end" method="post" action="/link"><button id="cancel">Cancel my registration</button></form></main>`;
    const sent = [];
    document.querySelector('main').addEventListener('submit', (event) => {
        event.preventDefault();
        sent.push(`${event.target.id.slice(5)} by ${event.submitter?.id}`);
    });
    await until(() => [...document.querySelectorAll('[data-controller]')].every((guard) => guard.hasAttribute('data-native-leave-guard-held-value')), 'both guards');

    return sent;
};
const tick = (id) => {
    field(id).dispatchEvent(new Event('pointerdown', { bubbles: true }));
    field(id).click();
};
const inWindow = async () => {
    document.body.className = '';
    document.body.innerHTML = `<div id="dynamic-modal-container" class="modal fade" tabindex="-1" data-controller="dynamic-modal">
        <div class="modal-dialog"><div class="modal-content">
            <div data-dynamic-modal-target="loading" hidden></div><div data-dynamic-modal-target="error" hidden></div>
            <turbo-frame id="modal-frame" data-dynamic-modal-target="frame"></turbo-frame></div></div></div>`;
    await until(() => Modal.getInstance(shared()) !== null, 'the shared window');
    const frame = field('modal-frame');
    say(frame, 'turbo:before-fetch-request', { url: '/en/edit/1' });
    frame.innerHTML = `<div data-modal-size="" data-controller="leave-question"><button id="cross" data-bs-dismiss="modal">×</button>${QUESTION}${FORM}</div>${DELETE}`;
    let open = false;
    shared().addEventListener('shown.bs.modal', () => { open = true; }, { once: true });
    frame.dispatchEvent(new Event('turbo:frame-load'));
    await until(() => open && element().hasAttribute('data-native-leave-guard-held-value'), 'the form in its window');
};
const isClosed = () => until(() => !shared().classList.contains('show') && field('modal-frame').innerHTML === '' && document.querySelector('.modal-backdrop') === null, 'the window closed');

const scenarios = {
    async 'nothing changed: nobody is asked'() {
        await onPage();
        field('price').dispatchEvent(new Event('focusin', { bubbles: true }));
        assert.equal(visit().defaultPrevented, false);
        assert.equal(leavesTab(), false);
        type('12');
        type('10');
        assert.equal(visit().defaultPrevented, false, 'typed and taken back');
        await quiet();
    },
    async 'what a script fills in before the first touch is no change'() {
        await onPage();
        field('price').value = '12.00';
        field('price').dispatchEvent(new Event('change', { bubbles: true }));
        assert.equal(visit().defaultPrevented, false);
        await quiet();
    },
    async 'a link asks; keep editing stays, discard follows it'() {
        await onPage();
        type('12');
        assert.equal(visit().defaultPrevented, true);
        await shown();
        await answer('keep');
        assert.deepEqual(visits, []);
        assert.equal(field('price').value, '12');
        assert.equal(visit().defaultPrevented, true, 'asked again');
        await shown();
        await answer('discard');
        assert.deepEqual(visits, ['https://msp.test/en/elsewhere']);
        assert.equal(visit().defaultPrevented, false, 'the visit itself goes through');
        assert.equal(leavesTab(), false, 'and the browser does not ask once more');
        type('13');
        assert.equal(visit().defaultPrevented, true, 'edited on after all: asked again');
        await shown();
        await answer('keep');
    },
    async 'a switch and a person count too'() {
        await onPage();
        field('shown').dispatchEvent(new Event('focusin', { bubbles: true }));
        field('shown').checked = false;
        assert.equal(leavesTab(), true);
        await onPage();
        field('less').dispatchEvent(new Event('pointerdown', { bubbles: true }));
        field('less').parentElement.remove();
        assert.equal(leavesTab(), true);
    },
    async 'a link Turbo leaves alone asks, a place on the page does not'() {
        await onPage();
        assert.equal(click(field('plain')).defaultPrevented, false);
        type('12');
        assert.equal(click(field('here')).defaultPrevented, false);
        assert.equal(click(field('plain')).defaultPrevented, true);
        await shown();
        await answer('keep');
    },
    async 'back: the page comes back first, then it asks'() {
        await onPage();
        back(2);
        assert.deepEqual(went, []);
        type('12');
        back(2);
        assert.deepEqual(went, [1]);
        back(3);
        await shown();
        assert.deepEqual(went, [1], 'the way back in is not asked about');
        await answer('discard');
        assert.deepEqual(went, [1, -1]);
        back(2);
        await quiet();
    },
    async 'the apps hold their back only while something is not saved'() {
        await onPage();
        const held = () => element().getAttribute('data-native-leave-guard-held-value');
        assert.equal(held(), 'false');
        type('12');
        assert.equal(held(), 'true');
        type('10');
        assert.equal(held(), 'false');
        type('12');
        let left = 0;
        application.getControllerForElementAndIdentifier(element(), 'leave-question').askBeforeNativeBack({ detail: { leave: () => { left += 1; } } });
        await shown();
        await answer('discard');
        assert.equal(left, 1);
        assert.equal(held(), 'false');
        // The next page is still coming in: a photo that is ready only now
        field('price').value = '13';
        field('price').dispatchEvent(new Event('change', { bubbles: true }));
        assert.equal(held(), 'false', 'its back would be held');
    },
    async 'the iPhone: every way out says "Back is free" first and leaves with the answer of the app'() {
        const web = window.Turbo;
        const root = document.documentElement;
        const left = [];
        const inThePicture = [];
        // The app's adapter has its methods on the prototype; Turbo asks the page, then hands the visit over at once
        const adapter = Object.create({ visitProposedToLocation: (to) => left.push(to) });
        window.Turbo = { visit: (to) => { if (!visit(to).defaultPrevented) { inThePicture.push(question() !== null); adapter.visitProposedToLocation(to); } }, session: { ...web.session, adapter } };
        window.HotwireNative = { web: { send: (message) => { shell.push(message); return String(shell.length); }, removeCallbackFor: () => {} } };
        window.nativePlatform = 'ios';
        window.isNativeApp = true;
        root.dataset.bridgeComponents = 'leave-guard image-actions';
        const discard = async (leave) => {
            leave();
            await shown();
            shell.length = 0;
            await answer('discard');
        };
        const ways = {
            'a link': () => discard(() => window.Turbo.visit('https://msp.test/en/result')),
            'a link Turbo leaves alone': () => discard(() => click(field('plain'))),
            async Save() {
                shell.length = 0;
                say(field('form'), 'turbo:submit-start');
                await aMoment();
                say(field('form'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: true } });
                window.Turbo.visit('https://msp.test/en/result');
            },
        };

        try {
            for (const [way, go] of Object.entries(ways)) {
                await onPage();
                // The form's own guard; the page-wide one for open windows (base.html.twig) may stand beside it
                document.body.insertAdjacentHTML('beforeend', '<div hidden data-controller="native-leave-guard" data-native-leave-guard-windows-value="true"></div>');
                element().setAttribute('data-controller', 'leave-question native-leave-guard');
                await until(() => application.getControllerForElementAndIdentifier(element(), 'native-leave-guard') !== null, 'the guard');
                type('12');
                await until(() => shell.at(-1)?.held === true, 'the hold');
                await go();
                await aMoment();
                assert.deepEqual(left, [], `${way}: left before the app answered`);
                // The guards may say "free" again; the one question comes after the first
                const said = [...new Set(shell.map(({ event, component, held }) => component ?? `${event} ${held}`))];
                assert.deepEqual(said, ['change false', 'image-actions'], way);
                const [question, ...more] = shell.filter(({ component }) => component);
                assert.equal(more.length, 0, `${way}: one question`);
                question.callback({ data: { result: 'failed' } });
                await aMoment();
                assert.deepEqual(left.splice(0), ['https://msp.test/en/result'], way);
                assert.deepEqual(inThePicture.splice(0), [false], `${way}: the question is not in the picture the app keeps`);
            }
        } finally {
            delete root.dataset.bridgeComponents;
            delete window.nativePlatform;
            delete window.HotwireNative;
            window.isNativeApp = false;
            window.Turbo = web;
        }
    },
    async 'saving asks nothing, a save that failed does'() {
        await onPage();
        type('12');
        say(field('form'), 'turbo:submit-start');
        assert.equal(visit().defaultPrevented, false, 'on its way');
        say(field('form'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: true } });
        assert.equal(visit().defaultPrevented, false, 'saved');
        for (const failed of [{ success: false }, { error: new Error('offline') }, {}]) {
            say(field('form'), 'turbo:submit-start');
            say(field('form'), 'turbo:submit-end', failed);
            assert.equal(leavesTab(), true, JSON.stringify(failed));
        }
    },
    async 'a form Turbo does not send: its own Save leaves without the box of the browser'() {
        await onPage();
        field('form').dataset.turbo = 'false';
        type('12');
        const stopped = (event) => event.preventDefault();
        field('form').addEventListener('submit', stopped);
        field('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        assert.equal(leavesTab(), true, 'a check of the form stopped it');
        field('form').removeEventListener('submit', stopped);
        field('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        assert.equal(leavesTab(), false);
    },
    async 'delete has a question of its own'() {
        await onPage();
        type('12');
        say(field('delete'), 'turbo:submit-start');
        assert.equal(visit().defaultPrevented, false);
        say(field('delete'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: true } });
        assert.equal(visit().defaultPrevented, false, 'its answer leads away');
        await onPage();
        type('12');
        say(field('delete'), 'turbo:submit-start');
        say(field('delete'), 'turbo:submit-end', { success: false });
        assert.equal(leavesTab(), true, 'not deleted');
    },
    async 'a form beside it that is done in place says nothing about this one'() {
        await onPage();
        type('12');
        say(field('delete'), 'turbo:submit-start');
        say(field('delete'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: false } });
        field('delete').remove();
        assert.equal(visit().defaultPrevented, true, 'a suggestion taken back: what is typed is still not sent');
        await shown();
        await answer('keep');
    },
    async 'a search on the page does not let go of the form'() {
        await onPage();
        document.body.insertAdjacentHTML('beforeend', '<form id="search" action="/find"></form>');
        type('12');
        say(field('search'), 'turbo:submit-start');
        assert.equal(visit().defaultPrevented, true);
        await shown();
        await answer('keep');
    },
    async 'a refused form is not saved, touched or not'() {
        await onPage({ refused: true });
        assert.equal(element().getAttribute('data-native-leave-guard-held-value'), 'true');
        assert.equal(visit().defaultPrevented, true);
        await shown();
        await answer('discard');
    },
    async 'rounds: what the link of the e-mail ticked is no change'() {
        await onRounds({ linkTicks: true });
        assert.equal(field('bar').textContent, 'Not saved yet: 1 spot');
        field('second').dispatchEvent(new Event('pointerdown', { bubbles: true }));
        assert.equal(visit().defaultPrevented, false);
        assert.equal(leavesTab(), false);
        await quiet();
    },
    async 'rounds: a tick of their own asks, taken back it does not'() {
        for (const linkTicks of [true, false]) {
            await onRounds({ linkTicks });
            tick('third');
            assert.equal(field('bar').textContent, `Not saved yet: ${linkTicks ? '2 spots' : '1 spot'}`);
            assert.equal(leavesTab(), true);
            assert.equal(visit().defaultPrevented, true);
            await shown();
            await answer('keep');
            assert.equal(field('third').checked, true);
            tick('third');
            assert.equal(visit().defaultPrevented, false);
            await quiet();
        }
    },
    async 'rounds: saved, nobody is asked'() {
        await onRounds({ linkTicks: true });
        tick('third');
        say(field('form'), 'turbo:submit-start');
        assert.equal(leavesTab(), false);
        say(field('form'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: true } });
        assert.equal(visit().defaultPrevented, false);
        await quiet();
    },
    async 'the Save of another part of the page asks first'() {
        const sent = await onParts();
        type('Riverside', 'one');
        click(field('save-two'));
        await shown();
        assert.equal(question().dataset.words, 'one', 'in the words of the part that is not saved');
        assert.deepEqual(sent, []);
        await answer('keep');
        assert.deepEqual(sent, []);
        assert.equal(field('one').value, 'Riverside');
        click(field('save-two'));
        await shown();
        await answer('discard');
        assert.deepEqual(sent, ['two by save-two']);
    },
    async 'the Save of another part: nothing changed, its own Save and the way out of a registration ask nothing'() {
        const sent = await onParts();
        click(field('save-two'));
        type('Riverside', 'one');
        click(field('save-one'));
        click(field('cancel'));
        await quiet();
        assert.deepEqual(sent, ['two by save-two', 'one by save-one', 'end by cancel']);
    },
    async 'two parts not saved: leaving asks once'() {
        await onParts();
        type('Riverside', 'one');
        type('Hilltop', 'two');
        assert.equal(visit().defaultPrevented, true);
        await shown();
        await answer('discard');
        assert.deepEqual(visits, ['https://msp.test/en/elsewhere']);
        assert.equal(visit().defaultPrevented, false);
        assert.equal(leavesTab(), false);
    },
    async 'a window over a page that asks too: its Discard is only about the window'() {
        await inWindow();
        document.body.insertAdjacentHTML('beforeend', `<div id="page" data-controller="leave-question">${QUESTION}<input id="under" name="under" value=""></div>`);
        await until(() => field('page').hasAttribute('data-native-leave-guard-held-value'), 'the guard of the page');
        type('Riverside', 'under');
        type('12');
        click(field('cross'));
        await shown();
        await answer('discard');
        await isClosed();
        assert.equal(field('page').getAttribute('data-native-leave-guard-held-value'), 'true', 'the apps still hold their back');
        assert.equal(leavesTab(), true, 'what is typed on the page is not saved');
        assert.equal(visit().defaultPrevented, true);
        await shown();
        await answer('keep');
        assert.equal(field('under').value, 'Riverside');
    },
    async 'the pages of online events stay as they are'() {
        await onPage({ body: 'links-as-before' });
        type('12');
        assert.equal(visit().defaultPrevented, false);
        assert.equal(leavesTab(), false);
        await quiet();
    },
    async 'the window: closed at once when nothing changed'() {
        await inWindow();
        click(field('cross'));
        await isClosed();
        await quiet();
    },
    async 'the window: ×, Escape and a tap beside it ask, everything typed stays'() {
        await inWindow();
        type('12');
        const ways = {
            cross: () => click(field('cross')),
            escape: () => field('price').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true })),
            beside: () => ['mousedown', 'click'].forEach((name) => shared().dispatchEvent(new MouseEvent(name, { bubbles: true, cancelable: true }))),
        };
        for (const [way, leave] of Object.entries(ways)) {
            leave();
            await shown();
            assert.equal(document.querySelectorAll('[data-testid="leave-question"]').length, 1, way);
            assert.equal(question().parentElement, shared(), 'in the window it dims, outside the frame that is emptied');
            await answer('keep');
            assert.ok(shared().classList.contains('show'), way);
            assert.equal(field('price').value, '12', way);
            assert.equal(document.querySelectorAll('.modal-backdrop').length, 1, way);
            assert.ok(document.body.classList.contains('modal-open'), way);
        }
        click(field('cross'));
        await shown();
        await answer('discard');
        await isClosed();
    },
    async 'the window: after "Keep editing" the focus is back on ×, its ring only for the keyboard'() {
        await inWindow();
        type('12');
        const cross = field('cross');
        const focused = [];
        cross.addEventListener('focus', () => focused.push('focus'));
        const { focus } = window.HTMLElement.prototype;
        cross.focus = (options) => { focused.push(options); focus.call(cross, options); };
        const presses = {
            tap: { press: (on) => on.dispatchEvent(new Event('pointerdown', { bubbles: true })), options: { preventScroll: true, focusVisible: false } },
            key: { press: (on) => on.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true })), options: { preventScroll: true } },
        };
        for (const [by, { press, options }] of Object.entries(presses)) {
            focus.call(cross);
            press(cross);
            click(cross);
            await shown();
            focus.call(question().querySelector('[data-leave-question-keep]'));
            focused.length = 0;
            press(document.activeElement);
            await answer('keep');
            assert.equal(document.activeElement, cross, by);
            assert.deepEqual(focused, [options, 'focus'], by);
        }
    },
    async 'the window: back closes the question, not the form'() {
        await inWindow();
        type('12');
        click(field('cross'));
        await shown();
        Modal.getInstance([...document.querySelectorAll('.modal.show')].pop()).hide();
        await until(() => question() === null, 'the question gone');
        assert.ok(shared().classList.contains('show'));
        assert.equal(field('price').value, '12');
    },
    async 'the window: a connection lost after "keep editing" keeps the form'() {
        await inWindow();
        type('12');
        click(field('cross'));
        await shown();
        await answer('keep');
        say(field('form'), 'turbo:submit-start');
        say(field('modal-frame'), 'turbo:before-fetch-request', { url: '/save', fetchOptions: { method: 'POST' } });
        say(field('modal-frame'), 'turbo:fetch-request-error');
        say(field('form'), 'turbo:submit-end', { error: new Error('offline') });
        await aMoment();
        assert.ok(shared().classList.contains('show'));
        assert.equal(field('price').value, '12');
        await quiet();
    },
    async 'the window: saved or deleted, it closes by itself'() {
        for (const id of ['form', 'delete']) {
            await inWindow();
            type('12');
            say(field(id), 'turbo:submit-start');
            say(field(id), 'turbo:submit-end', { success: true, fetchResponse: { redirected: false } });
            assert.equal(leavesTab(), id === 'delete', 'saved, though the window is still there');
            field('modal-frame').innerHTML = '';
            await isClosed();
            await quiet();
        }
    },
    async 'the window: a link that fills it with something else asks, one out of it is left to the visit'() {
        await inWindow();
        element().insertAdjacentHTML('beforeend', '<a id="cancel" href="/en/result">Cancel</a><a id="out" href="/en/fields" data-turbo-frame="_top">My fields</a>');
        document.body.insertAdjacentHTML('beforeend', '<a id="beside" href="/en/other">Another page</a>');
        assert.equal(click(field('cancel')).defaultPrevented, false, 'nothing changed');
        type('12');
        for (const other of ['out', 'beside']) {
            assert.equal(click(field(other)).defaultPrevented, false, `${other}: asked at the visit`);
        }
        await quiet();
        let followed = 0;
        field('modal-frame').addEventListener('click', ({ target }) => setTimeout(() => { followed += target.id === 'cancel' ? 1 : 0; }));
        assert.equal(click(field('cancel')).defaultPrevented, true);
        await shown();
        await answer('keep');
        assert.equal(field('price').value, '12');
        assert.equal(click(field('cancel')).defaultPrevented, true, 'asked again');
        await shown();
        assert.equal(followed, 2, 'the two taps');
        await answer('discard');
        await aMoment();
        assert.equal(followed, 3, 'the link is followed, once');
        assert.equal(shared().classList.contains('show'), true, 'the window stays for what comes into it');
    },
    async 'a window that is a <dialog>: Escape, × and the apps\' Back ask, Back closes the open question first'() {
        document.body.className = '';
        document.body.innerHTML = `<dialog class="modal" id="dialog" open><div data-controller="leave-question">${QUESTION}${FORM}<input type="file" id="file"></div></dialog>`;
        await until(() => element().hasAttribute('data-native-leave-guard-held-value'), 'the script');
        const dialog = field('dialog');
        dialog.close = () => dialog.removeAttribute('open');
        const asksToClose = (name, on = dialog) => {
            const event = new CustomEvent(name, { cancelable: true, bubbles: on !== dialog });
            on.dispatchEvent(event);

            return event.defaultPrevented;
        };

        assert.equal(asksToClose('cancel'), false, 'nothing changed');
        type('12');
        assert.equal(asksToClose('cancel', field('file')), false, 'the list of files');
        const escape = async () => {
            const event = new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
            (question() ?? field('price')).dispatchEvent(event);
            await until(() => question() === null || question().getAttribute('aria-modal') === 'true', 'asked or closed');
            await aMoment();

            return event.defaultPrevented;
        };
        for (const turn of [1, 2, 3, 4]) {
            assert.equal(await escape(), true, `Escape ${turn}: never the browser's own, it closes at the second one`);
            await until(() => (question() !== null) === (turn % 2 === 1), `Escape ${turn}`);
        }
        for (const name of ['cancel', 'msp:close-dialog']) {
            assert.equal(asksToClose(name), true, name);
            await shown();
            await answer('keep');
        }
        assert.equal(asksToClose('msp:close-dialog'), true);
        await shown();
        assert.equal(asksToClose('msp:close-dialog'), true, 'Back again');
        await until(() => question() === null, 'the question gone');
        assert.equal(dialog.hasAttribute('open'), true, 'the window stays');
        asksToClose('cancel');
        await shown();
        await answer('discard');
        assert.equal(dialog.hasAttribute('open'), false);
    },
    async '"Your copy": the photos in it save at once and are no change, the typed words, the number outside the form and a caption are'() {
        document.body.className = '';
        document.body.innerHTML = `<div data-controller="leave-question" data-leave-question-form-value="form">${QUESTION}
            <input id="copies" name="copies" form="form" value="1">
            <section id="photos"><form id="photo" method="post" action="/photo"><input type="hidden" name="_token" value="a"><input type="file" name="photo"></form>
                <form id="caption-form" method="post" action="/caption"><input id="caption" name="caption" value="Box" data-leave-question-saved="Box"></form></section>
            ${FORM}</div>`;
        await until(() => element().hasAttribute('data-native-leave-guard-held-value'), 'the script');
        const held = () => element().getAttribute('data-native-leave-guard-held-value');

        say(field('photos'), 'focusin');
        field('photo').insertAdjacentHTML('beforebegin', '<form method="post" action="/move"><input type="hidden" name="direction" value="left"></form>');
        field('photo').querySelector('[name="_token"]').value = 'b';
        click(field('photos'));
        await aMoment();
        assert.equal(held(), 'false', 'a photo came');
        assert.equal(visit().defaultPrevented, false);

        type('2', 'copies');
        assert.equal(held(), 'true', 'the number of copies');
        say(field('photo'), 'turbo:submit-start');
        say(field('photo'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: false } });
        assert.equal(held(), 'true', 'a saved photo saves nothing else');
        type('1', 'copies');
        assert.equal(held(), 'false', 'as it was');

        type('The box', 'caption');
        assert.equal(visit().defaultPrevented, true, 'a caption nobody saved');
        await shown();
        await answer('keep');
        field('caption-form').outerHTML = '<form id="caption-form" method="post" action="/caption"><input id="caption" name="caption" value="The box" data-leave-question-saved="The box"></form>';
        assert.equal(visit().defaultPrevented, false, 'the saved one came in');

        type('12');
        say(field('form'), 'turbo:submit-start');
        say(field('form'), 'turbo:submit-end', { success: true, fetchResponse: { redirected: false } });
        assert.equal(visit().defaultPrevented, false, 'its own Save');
    },
    async 'a double tap on the way out does not answer the question'() {
        await inWindow();
        type('12');
        click(field('cross'));
        const second = new MouseEvent('click', { bubbles: true, cancelable: true, detail: 2 });
        question().querySelector('[data-leave-question-discard]').dispatchEvent(second);
        await shown();
        assert.ok(shared().classList.contains('show'));
        await answer('discard');
        await isClosed();
    },
};

const results = {};
for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = error.stack ?? String(error);
        document.body.innerHTML = '';
    }
}
process.stdout.write(JSON.stringify(results));
process.exit(0);
