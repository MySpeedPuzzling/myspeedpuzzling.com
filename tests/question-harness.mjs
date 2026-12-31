// Runs the real Turbo and assets/question.js in jsdom, for tests/QuestionScriptTest.php: the site's own question instead of
// the browser's box. Virtual time (harness-clock.mjs). jsdom knows no showModal(): the dialog's opening and closing are
// stubbed, so the focus and what lies above what were looked at in a browser. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const RED = 'data-native-confirm-style="destructive" data-native-confirm-button="Delete"';
const page = (title) => `<!DOCTYPE html><html><head><title>${title}</title></head><body>
    <form id="delete" action="/delete" method="post" data-turbo-confirm="Delete “What?” from the list? Its photos go with it." ${RED}><button>x</button></form>
    <form id="onbutton" action="/discard" method="post"><button name="a" value="b" data-turbo-confirm="Discard it?" data-native-confirm-button="Discard">x</button></form>
    <form id="plain" action="/plain" method="post" data-turbo-confirm="Organiser?"><button>x</button></form>
    <form id="apart" action="/apart" method="post" data-turbo-confirm="Delete the result?" ${RED}></form><p id="outside"><button form="apart">x</button></p>
    <p id="live"><button data-turbo-confirm="Delete Row A?" ${RED}>x</button></p>
    <form id="off" action="/off" method="post" data-turbo="false" data-turbo-confirm="Leave?" data-native-confirm-button="Leave"><button>x</button></form>
    <dialog id="question"><div>
        <h2 data-question-title></h2><p data-question-text></p><p data-question-failed hidden>failed</p>
        <button type="button" data-question-no="Cancel" data-question-close="Close">Cancel</button>
        <button type="button" class="btn btn-primary" data-question-yes></button>
    </div></dialog></body></html>`;
const { window } = new JSDOM(page('Page'), { url: 'https://msp.test/page', pretendToBeVisual: true });

for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) {
        globalThis[key] = window[key];
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal']) {
    globalThis[key] = window[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'getComputedStyle']) {
    globalThis[key] = window[key].bind(window);
}
window.scrollTo = globalThis.scrollTo = () => {};
globalThis.window = window;
globalThis.document = window.document;
window.Range.prototype.getClientRects = () => [{ left: 40, right: 90, top: 10, bottom: 30, width: 50, height: 20 }];
window.HTMLDialogElement.prototype.showModal = function () { this.setAttribute('open', ''); };
window.HTMLDialogElement.prototype.close = function () { this.removeAttribute('open'); this.dispatchEvent(new window.Event('close')); };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

// Turbo throws a failed request again after it has said so: a browser writes it to the console
process.on('unhandledRejection', (error) => {
    if (error?.message !== 'Failed to fetch') {
        throw error;
    }
});

const server = { got: [], down: false, takes: 0 };
globalThis.fetch = window.fetch = async (url, options = {}) => {
    const to = new URL(String(url.url ?? url));
    server.got.push([to.pathname, String(options.body ?? '')]);
    await new Promise((resolve) => { setTimeout(resolve, server.takes); });
    if (server.down) {
        throw new TypeError('Failed to fetch');
    }
    const response = new Response(page('Done'), { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    Object.defineProperties(response, { redirected: { value: true }, url: { value: 'https://msp.test/page?done' } });

    return response;
};

const turbo = await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
const { ask, askFirst, askFirstOnClick, installQuestion, splitQuestion, DOUBLE_CLICK_MS, SLOW_MS } = await import('../assets/question.js');
installQuestion(turbo);

const browser = { asked: [], answer: false };
window.confirm = (question) => {
    browser.asked.push(question);

    return browser.answer;
};

const $ = (selector) => document.querySelector(selector);
const part = (name) => $(`#question [data-question-${name}]`);
const isOpen = () => $('#question').hasAttribute('open');
const press = (element, detail = 1) => element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail }));
const send = async (id, wait = DOUBLE_CLICK_MS) => {
    press($(`#${id} button`));
    await clock.advance(wait);
};
const sent = () => server.got.map(([address]) => address);

async function open() {
    if (isOpen()) {
        $('#question').close();
    }
    await clock.advance(SLOW_MS);
    clock.reset();
    document.documentElement.innerHTML = new window.DOMParser().parseFromString(page('Page'), 'text/html').documentElement.innerHTML;
    window.history.replaceState(window.history.state, '', '/page');
    Object.assign(server, { got: [], down: false, takes: 0 });
    Object.assign(browser, { asked: [], answer: false });
    window.isNativeApp = false;
    document.querySelector('#off').addEventListener('submit', (event) => {
        if (!askFirst(event)) {
            event.preventDefault();
        } else {
            // The browser sends it
            event.preventDefault();
            server.got.push(['/off', '']);
        }
    });
}

const scenarios = {
    async 'the question is the title, the rest the text; a "?" in a name stays in it'() {
        assert.deepEqual(splitQuestion('Delete “What?” from the list? Its photos go with it.'), { title: 'Delete “What?” from the list?', text: 'Its photos go with it.' });
        assert.deepEqual(splitQuestion('削除しますか？元に戻せません。'), { title: '削除しますか？', text: '元に戻せません。' });
        assert.deepEqual(splitQuestion('破棄しますか?ファイルは削除されます。'), { title: '破棄しますか?', text: 'ファイルは削除されます。' });
        assert.equal(splitQuestion('ブロックしますか?MySpeedPuzzling に表示されません。').title, 'ブロックしますか?');
        assert.deepEqual(splitQuestion('Supprimer ce commentaire ?'), { title: 'Supprimer ce commentaire ?', text: '' });
        assert.deepEqual(splitQuestion('No question'), { title: 'No question', text: '' });
    },
    async 'our question with its verb, in red words where something is gone'() {
        await open();
        await send('delete');
        assert.deepEqual([isOpen(), part('title').textContent, part('text').textContent, part('yes').textContent], [true, 'Delete “What?” from the list?', 'Its photos go with it.', 'Delete']);
        assert.deepEqual([...part('yes').classList], ['btn', 'btn-delete']);
        assert.equal(document.activeElement, part('no'), 'Enter does not delete');
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        await send('onbutton');
        assert.equal(document.activeElement, part('yes'), 'Enter answers a harmless one');
        assert.deepEqual([part('title').textContent, part('text').hidden, part('yes').textContent, part('yes').className], ['Discard it?', true, 'Discard', 'btn btn-primary']);
        assert.deepEqual([browser.asked, server.got], [[], []]);
    },
    async 'the other button says "Keep it" where the place asks for it, and Cancel again at the next question'() {
        await open();
        $('#delete').setAttribute('data-question-no-words', 'Keep it');
        await send('delete');
        assert.equal(part('no').textContent, 'Keep it');
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        assert.deepEqual([isOpen(), sent()], [false, []]);
        await send('onbutton');
        assert.equal(part('no').textContent, 'Cancel');
    },
    async 'a place that names no verb keeps the browser\'s box'() {
        await open();
        await send('plain');
        assert.deepEqual([browser.asked, isOpen(), sent()], [['Organiser?'], false, []]);
        browser.answer = true;
        await send('plain');
        assert.deepEqual(sent(), ['/plain']);
    },
    async 'yes sends once, also at a double click, and the question waits for the answer'() {
        await open();
        server.takes = 1000;
        await send('delete');
        press(part('yes'), 1);
        press(part('yes'), 2);
        await clock.advance(500);
        assert.deepEqual([sent(), isOpen(), part('yes').disabled, part('no').disabled], [['/delete'], true, true, true]);
        press(part('no'));
        $('#question').dispatchEvent(new window.Event('cancel', { cancelable: true }));
        assert.equal(isOpen(), true, 'nothing takes back what is on its way');
        const escape = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        document.body.dispatchEvent(escape);
        assert.equal(escape.defaultPrevented, true, 'a browser closes at the second Escape otherwise');
        await clock.advance(1000);
        assert.deepEqual([sent(), document.title, isOpen()], [['/delete'], 'Done', false]);
    },
    async 'while it is sent a ring turns in the verb, on an online event\'s page in its middle as before'() {
        const ring = () => part('yes').querySelector('.btn-ring');
        for (const before of [false, true]) {
            await open();
            document.body.classList.toggle('links-as-before', before);
            server.takes = 5000;
            await send('delete');
            press(part('yes'));
            await clock.advance(390);
            assert.equal(ring(), null);
            await clock.advance(20);
            assert.deepEqual([ring() !== null, part('yes').classList.contains('is-only-ring'), part('yes').textContent], [true, before, 'Delete']);
            $('#question').close();
            assert.deepEqual([ring(), part('yes').classList.contains('is-only-ring')], [null, false]);
        }
        document.body.classList.remove('links-as-before');
        assert.deepEqual(clock.errors, []);
    },
    async 'the button\'s own name and value go with it'() {
        await open();
        await send('onbutton');
        press(part('yes'));
        await clock.advance(100);
        assert.deepEqual(server.got, [['/discard', 'a=b']]);
    },
    async 'Cancel, Escape and a press beside the card send nothing'() {
        for (const no of [
            () => press(part('no')),
            () => press($('#question')),
            () => $('#question').dispatchEvent(new window.Event('cancel', { cancelable: true })),
            () => $('#question').close(),
        ]) {
            await open();
            await send('delete');
            press(part('title'));
            assert.equal(isOpen(), true, 'a press on the card is no answer');
            no();
            await clock.advance(1000);
            assert.deepEqual([isOpen(), sent(), document.title], [false, [], 'Page']);
        }
    },
    async 'the second click of a double click on the opening button is no answer'() {
        await open();
        await send('delete', 100);
        press(part('yes'), 2);
        press($('#question'), 2);
        await clock.advance(1000);
        assert.deepEqual([isOpen(), sent()], [true, []]);
    },
    async 'the second click on Cancel does not reach the page under it'() {
        await open();
        await send('delete');
        press(part('no'));
        press($('#onbutton button'), 2);
        await clock.advance(DOUBLE_CLICK_MS);
        assert.equal(isOpen(), false);
        await send('onbutton');
        assert.equal(isOpen(), true, 'a later press works');
    },
    async 'Escape is not heard by the window under the question'() {
        await open();
        const heard = [];
        const listener = (event) => heard.push(event.key);
        document.addEventListener('keydown', listener);
        const escape = (target) => target.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
        await send('delete');
        escape(part('no'));
        escape(document.body);
        assert.deepEqual(heard, []);
        press(part('no'));
        escape(document.body);
        assert.deepEqual(heard, ['Escape']);
        document.removeEventListener('keydown', listener);
    },
    async 'the focus goes back to what asked, from a closed menu to its button'() {
        await open();
        await send('delete');
        assert.equal(document.activeElement, part('no'));
        press(part('no'));
        assert.equal(document.activeElement, $('#delete button'));
        const menu = document.createElement('div');
        menu.innerHTML = '<button data-bs-toggle="dropdown" id="dots"></button><div class="dropdown-menu"></div>';
        document.body.append(menu);
        menu.querySelector('.dropdown-menu').append($('#delete'));
        $('#delete button').checkVisibility = () => false;
        await clock.advance(DOUBLE_CLICK_MS);
        await send('delete');
        press(part('no'));
        assert.equal(document.activeElement.id, 'dots');
    },
    async 'after a tap the button with the focus looks as always, a key brings its focus look back'() {
        await open();
        window.dispatchEvent(new window.Event('pointerdown'));
        await send('delete');
        assert.equal($('#question').hasAttribute('data-tapped'), true);
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
        assert.equal($('#question').hasAttribute('data-tapped'), false);
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        await send('delete');
        assert.equal($('#question').hasAttribute('data-tapped'), false);
        press(part('no'));
    },
    async 'a lost connection is said, and the verb sends once more without asking again'() {
        await open();
        server.down = true;
        await send('delete');
        press(part('yes'));
        await clock.advance(1000);
        assert.deepEqual([isOpen(), part('failed').hidden, part('yes').disabled, sent()], [true, false, false, ['/delete']]);
        server.down = false;
        press(part('yes'));
        await clock.advance(1000);
        assert.deepEqual([sent(), document.title, isOpen()], [['/delete', '/delete'], 'Done', false]);
    },
    async 'no answer for long: Cancel becomes Close, the next question starts fresh'() {
        await open();
        server.takes = SLOW_MS * 3;
        await send('delete');
        press(part('yes'));
        await clock.advance(SLOW_MS + 1);
        assert.deepEqual([part('no').disabled, part('no').textContent, part('yes').disabled], [false, 'Close', true]);
        press(part('no'));
        assert.equal(isOpen(), false);
        await clock.advance(DOUBLE_CLICK_MS);
        await send('onbutton');
        assert.deepEqual([part('no').textContent, part('yes').disabled], ['Cancel', false]);
    },
    async 'a form with Turbo off asks the same way and is sent once'() {
        await open();
        await send('off');
        assert.deepEqual([isOpen(), sent()], [true, []]);
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        assert.deepEqual(sent(), []);
        await send('off');
        press(part('yes'));
        await clock.advance(100);
        assert.deepEqual([sent(), isOpen(), browser.asked], [['/off'], true, []], 'open until the next page is there');
    },
    async 'the question is gone before the answer is drawn'() {
        await open();
        const seen = [];
        const listener = () => seen.push(isOpen());
        document.addEventListener('turbo:before-fetch-response', listener);
        await send('delete');
        press(part('yes'));
        await clock.advance(1000);
        document.removeEventListener('turbo:before-fetch-response', listener);
        assert.deepEqual([seen, sent()], [[false], ['/delete']]);
    },
    async 'the page is left with the question open: closed before Turbo keeps a copy, nothing sent'() {
        await open();
        await send('delete');
        document.dispatchEvent(new window.CustomEvent('turbo:before-cache', { bubbles: true }));
        assert.equal(isOpen(), false);
        await clock.advance(1000);
        assert.deepEqual(sent(), []);
    },
    async 'a script asks and gets its answer'() {
        await open();
        const answers = [];
        ask('Delete it?', { yes: 'Delete', danger: true }).then((yes) => answers.push(yes));
        await clock.advance(DOUBLE_CLICK_MS);
        $('#question').dispatchEvent(new window.Event('close'));
        assert.equal(isOpen(), true, 'the late close event of an earlier question');
        ask('Another?', { yes: 'Yes' }).then((yes) => answers.push(yes));
        press(part('yes'));
        await clock.advance(DOUBLE_CLICK_MS);
        assert.deepEqual([answers, isOpen()], [[false, true], false], 'one question at a time');
    },
    async 'leaving: the answer that stays is the main button and the last one, the next question looks as always'() {
        await open();
        const answers = [];
        const looks = () => [...$('#question').querySelectorAll('button')].map((button) => [button.textContent, ['btn-delete', 'btn-primary', 'btn-outline-secondary', 'question-no'].filter((name) => button.classList.contains(name))]);
        const asked = () => ask('Leave the page? Photos are still uploading.', { yes: 'Leave', no: 'Stay here', leaving: true }).then((yes) => answers.push(yes));
        asked();
        assert.deepEqual(looks(), [['Leave', ['btn-delete']], ['Stay here', ['btn-primary']]]);
        assert.equal(document.activeElement.textContent, 'Stay here');
        press(part('yes'));
        await clock.advance(DOUBLE_CLICK_MS);
        asked();
        await clock.advance(DOUBLE_CLICK_MS);
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        ask('Delete it?', { yes: 'Delete', danger: true }).then((yes) => answers.push(yes));
        assert.deepEqual(looks(), [['Cancel', ['btn-outline-secondary', 'question-no']], ['Delete', ['btn-delete']]]);
        await clock.advance(DOUBLE_CLICK_MS);
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        assert.deepEqual(answers, [false, true, false], 'Stay here, Leave, Cancel');
    },
    async 'a button a script listens to waits for the answer, then is pressed once'() {
        await open();
        const button = $('#live button');
        let pressed = 0;
        button.addEventListener('click', askFirstOnClick);
        button.addEventListener('click', () => { pressed++; });
        await send('live');
        assert.deepEqual([pressed, isOpen(), document.activeElement === part('no')], [0, true, true]);
        press(part('no'));
        await clock.advance(DOUBLE_CLICK_MS);
        await send('live');
        press(part('yes'), 1);
        press(part('yes'), 2);
        await clock.advance(DOUBLE_CLICK_MS);
        assert.deepEqual([pressed, isOpen()], [1, false]);
        await send('live');
        button.remove();
        press(part('yes'));
        await clock.advance(DOUBLE_CLICK_MS);
        assert.equal(pressed, 1, 'gone meanwhile: nothing to press');
        await open();
        window.isNativeApp = true;
        browser.answer = true;
        const inApp = $('#live button');
        inApp.addEventListener('click', askFirstOnClick);
        inApp.addEventListener('click', () => { pressed++; });
        await send('live');
        assert.deepEqual([browser.asked, pressed, isOpen()], [['Delete Row A?'], 2, false]);
    },
    async 'the apps keep the system\'s box and its text to the letter'() {
        await open();
        window.isNativeApp = true;
        const untouched = { config: { forms: {} } };
        installQuestion(untouched);
        assert.deepEqual(untouched.config.forms, {}, 'Turbo asks with confirm()');
        browser.answer = true;
        assert.equal(await ask('Delete it? Gone.', { yes: 'Delete' }), true);
        await send('off');
        assert.deepEqual([browser.asked, sent(), isOpen()], [['Delete it? Gone.', 'Leave?'], ['/off'], false]);
    },
    // Android: the page stands still while the box is open, so the verb has to be with the app before confirm()
    async 'an app that takes the verb has it before its box opens'() {
        await open();
        window.isNativeApp = true;
        document.documentElement.dataset.bridgeComponents = 'question-button';
        const order = [];
        window.HotwireNative = { web: { send: ({ component, event, data }) => order.push([component, event, data.question, data.button]) } };
        const confirm = window.confirm;
        window.confirm = (question) => { order.push(['box', question]); return true; };

        try {
            installQuestion({ config: { forms: {} } });
            await clock.advance(0);
            // Turbo asks by itself: a stand-in for its confirm(), as late as a browser sends the form after the tap
            const button = $('#onbutton button');
            button.addEventListener('click', (event) => { event.preventDefault(); setTimeout(() => window.confirm('Discard it?'), 0); });
            press(button);
            await clock.advance(1);
            const outside = $('#outside button');
            outside.addEventListener('click', (event) => event.preventDefault());
            press(outside);
            await clock.advance(1);
            await ask('Reset it?', { yes: 'Reset' });
            await ask('Sure?');
            assert.deepEqual(order, [
                ['question-button', 'asks', 'Discard it?', 'Discard'],
                ['box', 'Discard it?'],
                // A button that stands outside its form, as on the page to edit a result
                ['question-button', 'asks', 'Delete the result?', 'Delete'],
                ['question-button', 'asks', 'Reset it?', 'Reset'],
                ['box', 'Reset it?'],
                ['box', 'Sure?'],
            ]);
        } finally {
            window.confirm = confirm;
            delete window.HotwireNative;
            delete document.documentElement.dataset.bridgeComponents;
        }
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
