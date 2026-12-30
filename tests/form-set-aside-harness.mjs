// Back to the add form finds what was typed (assets/form_set_aside.js): the real Turbo with its own browser history, the
// real Stimulus and the form's real controllers that hold something while the form is away (the photo row, Save, the pace
// question, the artists, solo / pair / team) in jsdom. tests/FormSetAsideScriptTest.php runs it with `--serve`
// (tests/harness-serve.mjs). By hand: echo '{"scenario":"back"}' | node tests/form-set-aside-harness.mjs
//
// The server is a stand-in: every GET of the form is a fresh one with an id and a token of its own, as the real one.
// Every scenario gets a fresh window and fresh copies of the modules, on a virtual clock (tests/harness-clock.mjs).

import { existsSync, readFileSync, realpathSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';
import { serve } from './harness-serve.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const realPrefix = (relative) => {
    const directory = fileURLToPath(new URL(relative, import.meta.url)).replace(/\/$/, '');

    return `${pathToFileURL(existsSync(directory) ? realpathSync(directory) : directory).href}/`;
};
const freshModules = ['../assets/', '../node_modules/@hotwired/', '../node_modules/tom-select/'].map(realPrefix);
// The package's `main` is another file: a second Turbo
const turbo = `${freshModules[1]}turbo/dist/turbo.es2017-esm.js`;
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
// The question about the pace is only counted: Bootstrap itself is not what is tried here
const bootstrap = 'data:text/javascript,' + encodeURIComponent(`
class Modal {
    show() { globalThis.asked = (globalThis.asked ?? 0) + 1; }
    hide() {}
    dispose() {}
    static getInstance() { return null; }
    static getOrCreateInstance() { return new Modal(); }
}
export { Modal };
`);
let generation = 0;
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier.endsWith('.css')) {
            return { url: 'data:text/javascript,', shortCircuit: true };
        }
        if (specifier === 'bootstrap') {
            return { url: bootstrap, shortCircuit: true };
        }
        const resolved = nextResolve({ '@hotwired/stimulus': stimulus, '@hotwired/turbo': turbo }[specifier] ?? specifier, context);
        if (resolved.url.startsWith('file:') && !resolved.url.includes('?') && freshModules.some((prefix) => resolved.url.startsWith(prefix))) {
            return { ...resolved, url: `${resolved.url}?generation=${generation}` };
        }

        return resolved;
    },
});

// The device's own day (datepicker_locale.js#startOnOwnDay asks `new Date()`), the same on every day the tests run
let ownDay = 27;
const RealDate = Date;
globalThis.Date = class extends RealDate {
    constructor(...args) {
        super(...(args.length > 0 ? args : [2026, 11, ownDay, 12]));
    }
};

const clock = createVirtualClock();
installVirtualClock(clock);
let windowKeys = null;
let previousWindow = null;

async function run(input) {
    generation++;
    clock.reset();
    ownDay = 27;
    previousWindow?.close();
    globalThis.asked = 0;

    // What the next page of the form says about itself; `made` counts the fresh forms
    const server = { mark: 'regular', today: '27.12.2026', lang: 'en', viewer: null, made: 0, prefilled: '', broken: false, save: 'redirect', saves: [], lists: 0 };

    const page = (body) => `<!DOCTYPE html><html lang="${server.lang}"><head><meta name="turbo-cache-control" content="no-cache">`
        + (server.viewer === null ? '' : `<meta name="msp-native-auth" content="in" data-msp-viewer="${server.viewer}">`)
        + `</head><body data-controller="datepicker">${body}</body></html>`;
    const form = ({ refused = false, name = server.prefilled } = {}) => {
        const id = ++server.made;

        return page(`<h1>Add</h1><div id="block" data-form-set-aside="${server.mark}"${refused ? ' data-form-refused' : ''}>
            <form id="form" action="/en/puzzle-add" method="post" data-controller="submit-prevention ppm-validator${server.broken ? ' broken' : ''}"
                  data-submit-prevention-upload-url-value="/upload" data-submit-prevention-upload-csrf-token-value="upload-${id}">
                ${refused ? '<p id="refusal">Please pick a puzzle</p>' : ''}
                <input type="hidden" name="time_id" value="id-${id}">
                <input type="hidden" name="puzzle_add_form[_token]" value="token-${id}">
                <input type="hidden" name="mode" value="speed_puzzling" data-ppm-validator-target="modeInput">
                <input name="comment" value="${name}">
                <input name="hours" value="" data-ppm-validator-target="timeHours">
                <input name="minutes" value="" data-ppm-validator-target="timeMinutes">
                <label for="day">Date completed</label>
                <input class="date-picker" id="day" data-datepicker-options='{"altInput":true,"dateFormat":"d.m.Y"}' name="day" value="${server.today}" data-starts-today="${server.today}">
                <input type="hidden" name="pieces" value="500" data-ppm-validator-target="puzzlePiecesCount">
                <div data-controller="artist-picker" data-artist-picker-url-value="/artists" data-artist-picker-texts-value="{}">
                    <select multiple name="artists[]" data-artist-picker-target="select"></select>
                </div>
                <div data-controller="result-photos" data-result-photos-upload-url-value="/upload">
                    <ul data-result-photos-target="list"><li data-result-photos-target="addTile"></li></ul>
                    <input type="file" multiple data-result-photos-target="input"><div data-result-photos-target="dropzone"></div><p data-result-photos-target="status"></p>
                    <p data-result-photos-target="error"></p><div data-result-photos-target="refs"></div>
                </div>
                <div class="modal" id="pace" data-ppm-validator-target="modal"><p data-ppm-validator-target="warningMessage"></p></div>
                <button data-submit-prevention-target="submit"><span data-submit-prevention-target="label">Save</span></button>
            </form>
        </div><a id="away" href="/en/messages">Messages</a>`);
    };

    const dom = new JSDOM(form(), { url: 'https://msp.test/en/puzzle-add', pretendToBeVisual: true });
    const w = dom.window;
    previousWindow = w;
    windowKeys ??= Object.getOwnPropertyNames(w).filter((key) => !(key in globalThis));
    for (const key of windowKeys) {
        try {
            globalThis[key] = w[key];
        } catch {
            // read-only in node
        }
    }
    for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'File', 'Blob', 'FormData']) {
        globalThis[key] = w[key];
    }
    for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
        globalThis[key] = w[key].bind(w);
    }
    installVirtualClock(clock, [w]);
    w.scrollTo = () => {};
    globalThis.scrollTo = () => {};
    globalThis.window = w;
    globalThis.document = w.document;
    const revoked = [];
    w.URL.createObjectURL = () => 'blob:photo';
    w.URL.revokeObjectURL = (url) => revoked.push(url);
    globalThis.URL.createObjectURL = w.URL.createObjectURL;
    globalThis.URL.revokeObjectURL = w.URL.revokeObjectURL;
    w.Element.prototype.scrollIntoView = () => {};

    // The server
    const answer = (html, { status = 200, url = null } = {}) => {
        const response = new Response(html, { status, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        if (url !== null) {
            Object.defineProperties(response, { redirected: { value: true }, url: { value: url } });
        }

        return response;
    };
    const fetchStub = async (request, options = {}) => {
        const target = new URL(String(request.url ?? request), 'https://msp.test');
        if ((options.method ?? 'GET').toUpperCase() === 'POST' && target.pathname === '/en/puzzle-add') {
            server.saves.push(Object.fromEntries(options.body));
            if (server.save === 'lost') {
                throw new TypeError('Failed to fetch');
            }
            if (server.save === 'never') {
                return new Promise((resolve, reject) => options.signal?.addEventListener('abort', () => reject(new w.DOMException('left', 'AbortError'))));
            }
            if (server.save === 'refused') {
                return answer(form({ refused: true, name: Object.fromEntries(options.body).comment }), { status: 422 });
            }

            return answer(page('<h1>Saved</h1><a id="again" href="/en/puzzle-add">Add another</a>'), { url: 'https://msp.test/en/time-added/1' });
        }
        if (server.offline) {
            return answer(page('<h1>Offline</h1>'), { status: 503 });
        }
        if (target.pathname.startsWith('/en/puzzle-add')) {
            return answer(form());
        }
        if (target.pathname === '/upload') {
            return new Promise(() => {});
        }

        server.lists += target.pathname === '/en/player-results' ? 1 : 0;

        return answer(page(`<h1>${target.pathname}</h1>`));
    };
    globalThis.fetch = fetchStub;
    w.fetch = fetchStub;

    const Turbo = await import('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js');
    const { Application, Controller } = await import('@hotwired/stimulus');
    const setAside = await import('../assets/form_set_aside.js');
    const application = Application.start(w.document.documentElement);
    const errors = [];
    application.handleError = (error) => errors.push(error.message);
    for (const [identifier, file] of [['datepicker', 'datepicker'], ['submit-prevention', 'submit_prevention'], ['ppm-validator', 'ppm_validator'], ['artist-picker', 'artist_picker'], ['result-photos', 'result_photos']]) {
        application.register(identifier, (await import(`../assets/controllers/${file}_controller.js`)).default);
    }
    // Connects the first time and fails when it comes back
    application.register('broken', class extends Controller {
        connect() {
            if (this.again) {
                throw new Error('does not survive it');
            }
            this.again = true;
        }
    });
    setAside.installFormSetAside(Turbo.session, application, w);
    (await import('../assets/stay_in_place.js')).installStayInPlace(Turbo.session, w);
    Turbo.start();

    const settle = (ms = 200) => clock.advance(ms);
    const $ = (selector) => w.document.querySelector(selector);
    const field = (name) => $(`[name="${name}"]`);
    const touch = (element) => element.dispatchEvent(new w.Event('pointerdown', { bubbles: true }));
    const type = (name, value) => {
        touch(field(name));
        field(name).value = value;
        field(name).dispatchEvent(new w.Event('input', { bubbles: true }));
        field(name).dispatchEvent(new w.Event('change', { bubbles: true }));
    };
    const go = async (address, options = {}) => {
        Turbo.visit(address, options);
        await settle();
    };
    const back = async () => {
        w.history.back();
        await settle();
    };
    // A result saved in the window over a list: the list loads again where it is (_refresh_in_place_stream.html.twig)
    const editAResult = async (list) => {
        if (list !== null) {
            await go(list);
        }
        const entries = w.history.length;
        const entry = () => w.history.state.turbo.restorationIdentifier;
        const before = entry();
        const asked = server.lists;
        // "Show all" of a list in the page
        const { RowsInSteps } = await import('../assets/rows_in_steps.js');
        new RowsInSteps(null).raise(Infinity);
        const loaded = new Promise((resolve) => w.document.addEventListener('turbo:load', () => resolve(true), { once: true }));
        w.document.body.insertAdjacentHTML('beforeend', '<turbo-stream action="refresh" scroll="preserve"></turbo-stream>');
        await settle(1000);

        return { again: await Promise.race([loaded, Promise.resolve(false)]), title: $('h1').textContent, added: w.history.length - entries, sameEntry: entry() === before, requests: server.lists - asked, allRows: new RowsInSteps(null).limit === Infinity };
    };
    const save = async (ms = 200) => {
        $('#form button').click();
        await settle(ms);
    };
    const now = () => ({
        title: $('h1')?.textContent ?? null,
        comment: field('comment')?.value ?? null,
        id: field('time_id')?.value ?? null,
        token: field('puzzle_add_form[_token]')?.value ?? null,
        uploadToken: $('#form')?.getAttribute('data-submit-prevention-upload-csrf-token-value') ?? null,
        day: field('day')?.value ?? null,
        forms: w.document.querySelectorAll('form').length,
    });
    const controller = (selector, identifier) => application.getControllerForElementAndIdentifier($(selector), identifier);

    await settle();

    const scenarios = {
        async back() {
            type('comment', 'typed');
            await go('/en/messages');
            const away = now();
            await back();

            return { away, back: now(), errors };
        },
        async 'back twice'() {
            type('comment', 'typed');
            await go('/en/messages');
            await back();
            await go('/en/notifications');
            await back();

            return { back: now() };
        },
        async 'nothing changed'() {
            touch(field('comment'));
            await go('/en/messages');
            await back();

            return { back: now() };
        },
        async 'never touched'() {
            // A script of the page fills something in: not the player
            field('comment').value = 'from a script';
            await go('/en/messages');
            await back();

            return { back: now() };
        },
        async 'opened fresh'() {
            type('comment', 'typed');
            await go('/en/messages');
            await go('/en/puzzle-add');
            const fresh = now();
            await back();
            await back();

            return { fresh, first: now() };
        },
        async 'another address'() {
            type('comment', 'typed');
            await go('/en/messages');
            await go('/en/puzzle-add/some-puzzle');

            return { fresh: now() };
        },
        async 'only the newest'() {
            type('comment', 'first');
            await go('/en/puzzle-add/some-puzzle');
            type('comment', 'second');
            await go('/en/messages');
            await back();
            const second = now();
            await back();

            return { second, first: now() };
        },
        async 'back after saving'() {
            type('comment', 'typed');
            await save();
            const saved = now();
            await back();

            return { saved, back: now(), saves: server.saves.length };
        },
        async 'a result edited on the way'() {
            type('comment', 'typed');
            const edited = await editAResult('/en/player-results');
            await back();

            return { edited, back: now(), saves: server.saves.length };
        },
        // hotwire-native's own adapter (turbo.js of both shells): it never leaves a refresh of the page on screen to the app
        async 'a result edited in an app'() {
            await go('/en/player-results');
            const proposed = [];
            Turbo.session.registerAdapter({
                visitProposedToLocation(location, options) {
                    if (Turbo.session.navigator.location?.href === location.href) {
                        Turbo.session.navigator.startVisit(location, Turbo.session.navigator.restorationIdentifier, options);
                    } else {
                        proposed.push(location.pathname);
                    }
                },
                visitStarted(visit) {
                    visit.issueRequest();
                    visit.changeHistory();
                    visit.loadCachedSnapshot();
                },
                visitRequestCompleted: (visit) => visit.loadResponse(),
                visitRequestStarted() {}, visitRequestFailedWithStatusCode() {}, visitRequestFinished() {}, visitRendered() {},
                visitCompleted() {}, visitFailed() {}, pageInvalidated() {}, formSubmissionStarted() {}, formSubmissionFinished() {}, linkPrefetchingIsEnabledForLocation: () => false,
            });

            return { edited: await editAResult(null), proposed };
        },
        async 'saved, then a result edited'() {
            type('comment', 'typed');
            await save();
            const edited = await editAResult('/en/player-results');
            await back();
            const saved = now();
            await back();

            return { edited, saved, back: now(), saves: server.saves.length };
        },
        async 'back after saving a form that came back'() {
            type('comment', 'typed');
            await go('/en/messages');
            await back();
            await save();
            const saved = now();
            await back();

            return { saved, back: now(), saves: server.saves.map(({ time_id: id, comment }) => [id, comment]) };
        },
        async 'save and add another'() {
            type('comment', 'typed');
            await save();
            $('#again').click();
            await settle();
            const another = now();
            await back();
            await back();

            return { another, back: now() };
        },
        async 'left while saving'() {
            server.save = 'never';
            type('comment', 'typed');
            await save();
            await go('/en/messages');
            await back();

            return { back: now(), saves: server.saves.length };
        },
        async 'lost save'() {
            server.save = 'lost';
            type('comment', 'typed');
            await save();
            // Save tries once more by itself after 2.5 s: until then the form is on its way
            await settle(10000);
            await go('/en/messages');
            await back();
            await settle(10000);

            return { back: now(), saves: server.saves.length };
        },
        async 'left before the second try'() {
            server.save = 'lost';
            type('comment', 'typed');
            await save();
            await go('/en/messages');
            await back();
            await settle(10000);

            return { back: now(), saves: server.saves.length };
        },
        async 'refused save'() {
            server.save = 'refused';
            type('comment', 'typed');
            await save();
            const refused = { ...now(), refusal: $('#refusal') !== null };
            await go('/en/messages');
            await back();

            return { refused, back: { ...now(), refusal: $('#refusal') !== null } };
        },
        async 'offline page'() {
            type('comment', 'typed');
            server.offline = true;
            await go('/en/messages');
            const offline = now();
            server.offline = false;
            await back();

            return { offline, back: now() };
        },
        async 'visit that never answers'() {
            type('comment', 'typed');
            const answerLater = w.fetch;
            w.fetch = globalThis.fetch = () => new Promise(() => {});
            await go('/en/messages');
            const waiting = now();
            w.fetch = globalThis.fetch = answerLater;

            return { waiting };
        },
        // What the server says about the page changed meanwhile: another player, membership or language, a new release
        async 'another mark'() {
            type('comment', 'typed');
            await go('/en/messages');
            server.mark = 'member';
            await back();

            return { back: now(), errors };
        },
        async 'no mark any more'() {
            type('comment', 'typed');
            await go('/en/messages');
            const { made } = server;
            const plain = w.fetch;
            w.fetch = globalThis.fetch = async (...request) => {
                const response = await plain(...request);

                return answer((await response.text()).replace(/ data-form-set-aside="[^"]*"/, ''));
            };
            await back();

            return { back: now(), fresh: `id-${made + 1}`, errors };
        },
        async 'signed out and in again'() {
            type('comment', 'typed');
            await go('/en/messages');
            w.document.cookie = 'msp_signed_out=1798416000';
            await go('/en/login');
            await back();
            await back();

            return { back: now() };
        },
        async 'signed out from the form itself'() {
            type('comment', 'typed');
            w.document.cookie = 'msp_signed_out=1798416000';
            await go('/en/');
            await back();

            return { back: now() };
        },
        async 'another account in the app'() {
            server.viewer = 'p1';
            await go('/en/puzzle-add?tab');
            type('comment', 'typed');
            server.viewer = 'p2';
            await go('/en/messages');
            server.viewer = 'p1';
            await back();
            const other = now();
            type('comment', 'typed again');
            await go('/en/messages');
            await back();

            return { back: other, same: now() };
        },
        async 'another language on the way'() {
            type('comment', 'typed');
            await go('/en/messages');
            server.lang = 'cs';
            await go('/zpravy');
            server.lang = 'en';
            await back();
            await back();
            const later = now();
            type('comment', 'typed');
            server.lang = 'cs';
            await go('/zpravy');
            server.lang = 'en';
            await back();

            return { back: later, atOnce: now() };
        },
        async 'after two hours'() {
            type('comment', 'typed');
            await go('/en/messages');
            await settle(setAside.KEPT_FOR_MS + 1000);
            await back();

            return { back: now() };
        },
        async 'within two hours'() {
            type('comment', 'typed');
            await go('/en/messages');
            await settle(setAside.KEPT_FOR_MS - 60000);
            await back();

            return { back: now() };
        },
        async 'past midnight'() {
            type('comment', 'typed');
            await go('/en/messages');
            server.today = '28.12.2026';
            ownDay = 28;
            await back();

            return { back: { ...now(), startsToday: field('day').dataset.startsToday } };
        },
        async 'an evening west of the server'() {
            // Tomorrow for the server, still today on the device
            server.today = '28.12.2026';
            await go('/en/puzzle-add?evening');
            await settle();
            const first = field('day').value;
            type('comment', 'typed');
            await go('/en/messages');
            await back();
            await settle();

            return { first, back: { ...now(), startsToday: field('day').dataset.startsToday } };
        },
        async 'past midnight with a chosen day'() {
            type('day', '20.12.2026');
            delete field('day').dataset.startsToday;
            await go('/en/messages');
            server.today = '28.12.2026';
            ownDay = 28;
            await back();

            return { back: now() };
        },
        async 'a controller that does not survive'() {
            server.broken = true;
            await go('/en/puzzle-add?broken');
            type('comment', 'typed');
            await go('/en/messages');
            const { made } = server;
            await back();
            const first = now();
            await save();

            return { back: first, fresh: `id-${made + 1}`, errors, saves: server.saves.length };
        },
        async 'a render that never ended'() {
            const { handleError } = application;
            const isPlain = () => application.handleError === handleError;
            const hold = (event) => event.stopImmediatePropagation();
            type('comment', 'typed');
            await go('/en/messages');
            // The form is in the next page already, and nobody hears that the page was drawn
            w.addEventListener('turbo:render', hold, true);
            await back();
            w.removeEventListener('turbo:render', hold, true);
            const listening = !isPlain();
            await go('/en/messages');
            const after = isPlain();
            await back();

            return { listening, after, plain: isPlain(), back: now(), errors };
        },
        async 'a window left open'() {
            type('comment', 'typed');
            $('#pace').classList.add('show');
            $('#pace').style.display = 'block';
            await go('/en/messages');
            await back();

            return { back: now(), open: $('#pace').classList.contains('show'), display: $('#pace').style.display };
        },
        // The pace question asks once and its yes counts, also on a form that was away twice
        async 'the pace question'() {
            type('comment', 'typed');
            type('hours', '9');
            for (const address of ['/en/messages', '/en/notifications']) {
                await go(address);
                await back();
            }
            await save();
            const asked = globalThis.asked;
            controller('#form', 'ppm-validator').confirmSubmit();
            await settle();

            return { asked, askedAfterYes: globalThis.asked, saves: server.saves.length, title: now().title };
        },
        async calendar() {
            await settle();
            touch(field('day'));
            field('day')._flatpickr.setDate('20.12.2026', true, 'd.m.Y');
            const calendars = () => w.document.querySelectorAll('.flatpickr-calendar').length;
            const before = calendars();
            await go('/en/messages');
            const away = calendars();
            await back();
            await settle();
            const again = field('day')._flatpickr;

            return {
                before, away, back: now(), calendars: calendars(),
                chosen: again?.selectedDates.map((date) => date.getDate()),
                shown: w.document.querySelectorAll('.flatpickr-alt').length,
            };
        },
        async artists() {
            await settle();
            touch($('select'));
            const { tomSelect } = controller('.artist-picker, [data-controller="artist-picker"]', 'artist-picker');
            for (const [value, text] of [['a2', 'Second Artist'], ['a1', 'First Artist'], ['new:New One', 'New One']]) {
                tomSelect.addOption({ value, text });
                tomSelect.addItem(value);
            }
            await go('/en/messages');
            await back();
            await settle();

            return {
                sent: [...$('select').selectedOptions].map((option) => [option.value, option.textContent]),
                shown: controller('[data-controller="artist-picker"]', 'artist-picker').tomSelect.items,
            };
        },
        async photos() {
            const row = () => controller('[data-controller="result-photos"]', 'result-photos');
            touch($('input[type="file"]'));
            row().addFiles([new w.File(['one'], 'one.gif', { type: 'image/gif' }), new w.File(['two'], 'two.gif', { type: 'image/gif' })]);
            await settle();
            const before = row();
            const uploads = before.tiles.map((tile) => tile.upload);
            const states = () => uploads.map((upload) => upload.state);
            await go('/en/messages');
            const away = { states: states(), revoked: revoked.length };
            await back();
            const after = { same: row() === before, tiles: w.document.querySelectorAll('.result-photos-tile').length, kept: row().tiles.length, states: states(), revoked: revoked.length };
            row().addFiles([new w.File(['three'], 'three.gif', { type: 'image/gif' })]);
            await settle();
            after.added = row().tiles.length;
            // Opened fresh: what was set aside lets go of its photos
            await go('/en/messages');
            await go('/en/puzzle-add');

            return { away, after, gone: { states: states(), revoked: revoked.length, tiles: w.document.querySelectorAll('.result-photos-tile').length } };
        },
    };

    return scenarios[input.scenario]();
}

if (process.argv.includes('--serve')) {
    await serve(run, { tolerate: (input, error) => /Failed to fetch|left/.test(String(error?.message)) });
} else {
    process.stdout.write(JSON.stringify(await run(JSON.parse(readFileSync(0, 'utf8'))), null, 1) + '\n');
}
