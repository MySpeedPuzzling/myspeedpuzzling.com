// Runs the round's screens of the compete page (venue-parts.md §2 "As built: screens") in jsdom for
// tests/OnlineRoundScreensScriptTest.php and prints {scenario: "ok" | error} as JSON:
// - "While I puzzle" (settings_panel.js, round_settings.js): the switches' defaults and what they keep on the device,
//   which device sees them (deviceLook()), folded on the lobby, the microphone test (mic_level.js) - opened, a level,
//   closed, nothing sent;
// - the lobby (lobby_panel.js): "96 of 150 people are ready" from the board's answer, read at once and every 20 s;
// - the practice (practice_panel.js, compete_flow.js practice*()): the four steps, the robots in its own list only, "I
//   tapped by mistake", the lounge's microphone, "You are ready" - and never a request, a storage write or a state
//   change; it closes on the real countdown (practiceEndsNow());
// - the window after Done (result_panel.js): its order and content per state (just tapped, undo, waits for the host,
//   final, the time-lapse ready), closed by Back (the dialog's close) / Escape / the iOS back swipe and opened again by
//   "My result", the lent elements going home;
// - every text of these panels in all six locales, rendered by the page's Twig: no `%` left anywhere.
// The texts come on stdin ({locale: {page, settings, lobby, practice, result}}, rendered by the PHP test). Fake timers,
// no waits.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/compete/x', pretendToBeVisual: true });
const { window } = dom;

// jsdom has no <dialog> behaviour: show() / close() as the browsers do it
window.HTMLDialogElement.prototype.show = function show() {
    this.setAttribute('open', '');
};
window.HTMLDialogElement.prototype.close = function close() {
    if (!this.hasAttribute('open')) {
        return;
    }

    this.removeAttribute('open');
    this.dispatchEvent(new window.Event('close'));
};
Object.defineProperty(window.HTMLDialogElement.prototype, 'open', {
    get() {
        return this.hasAttribute('open');
    },
    configurable: true,
});

for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'CustomEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// Anything that would leave the page: counted, never done
const leaks = { fetch: 0, beacon: 0, storageWrites: [] };
globalThis.fetch = () => {
    leaks.fetch++;

    return Promise.reject(new Error('no requests here'));
};
const realSetItem = window.Storage.prototype.setItem;
window.Storage.prototype.setItem = function setItem(key, value) {
    leaks.storageWrites.push(key);

    return realSetItem.call(this, key, value);
};

const { deviceStorage, SETTINGS, saveSetting, settingOn, startBeepsHere, watchSettings } = await import('../assets/online/round_settings.js');
const { createSettingsPanel, showsSettings } = await import('../assets/online/settings_panel.js');
const { createLobbyPanel, readyCount, readyUnit, SELF_SETTLE_MS, saysBeeps, shownCount } = await import('../assets/online/lobby_panel.js');
const { createOptionsPanel, GUARD_ATTRIBUTE: OPTIONS_GUARD, SWIPE_CLOSE_PX } = await import('../assets/online/options_panel.js');
const { createPracticePanel } = await import('../assets/online/practice_panel.js');
const { createResultPanel, GUARD_ATTRIBUTE, LENT, OPEN_GUARD_MS, resultStatus, TALK_ATTRIBUTE, TALK_EVENT, TOP_LINE } = await import('../assets/online/result_panel.js');
const { createBoardPanel, createBoardShare, liveResultsOn } = await import('../assets/online/board_panel.js');
const { createMessagesPanel } = await import('../assets/online/messages_panel.js');
const { openMicLevel, MIC_TEST_MS } = await import('../assets/online/mic_level.js');
const flow = await import('../assets/online/compete_flow.js');
const { panelTexts, registeredPanels } = await import('../assets/online/panels.js');
const { chooseTranslation } = await import('../assets/translation_choice.js');

const texts = JSON.parse(readFileSync(0, 'utf8'));
const LOCALES = Object.keys(texts);

// ---- fakes

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            const id = next++;
            tasks.set(id, { at: now + Math.max(0, ms), task });

            return id;
        },
        clear: (id) => tasks.delete(id),
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (due === undefined) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
                await flush();
            }

            now = until;
            await flush();
        },
    };
}

async function flush() {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
    }
}

function memoryStorage() {
    const values = new Map();

    return {
        getItem: (key) => (values.has(key) ? values.get(key) : null),
        setItem: (key, value) => values.set(key, String(value)),
        removeItem: (key) => values.delete(key),
        values,
    };
}

// The microphone: a stream whose tracks say when they were stopped, an AudioContext whose analyser gives `level`
function fakeMedia({ refuse = null } = {}) {
    const media = { asked: 0, stopped: 0, closed: 0, level: 0.5, resumedBeforeAsk: 0 };
    media.getUserMedia = async () => {
        media.asked++;

        if (refuse !== null) {
            const error = new Error(refuse);
            error.name = refuse;
            throw error;
        }

        return { getTracks: () => [{ stop: () => media.stopped++ }] };
    };
    media.AudioContext = class {
        resume() {
            if (media.asked === 0) {
                media.resumedBeforeAsk++;
            }

            return Promise.resolve();
        }

        createMediaStreamSource() {
            return { connect() {} };
        }

        createAnalyser() {
            return {
                fftSize: 512,
                getByteTimeDomainData(samples) {
                    samples.fill(128);
                    samples[0] = 128 + Math.round(media.level * 64);
                },
            };
        }

        close() {
            media.closed++;
        }
    };

    return media;
}

const PAGE = () => document.body;

function mountElement(name, attributes = {}) {
    const element = document.createElement('div');
    element.className = 'compete-panel';
    element.setAttribute('data-compete-panel', name);

    for (const [key, value] of Object.entries(attributes)) {
        element.setAttribute(key, value);
    }

    PAGE().append(element);

    return element;
}

function contextFor(locale, panel, extra = {}) {
    const { t, tc } = panelTexts(texts[locale][panel], () => texts[locale].page, { fill: flow.fill, choose: chooseTranslation });
    const calls = { api: 0, refresh: 0, notify: 0 };
    const api = new Proxy({}, {
        get: (target, name) => (...args) => {
            calls.api++;

            return extra.api?.[name]?.(...args) ?? Promise.resolve({ kind: 'failed' });
        },
    });

    return {
        calls,
        context: {
            api,
            clock: extra.clock ?? { serverNow: () => 0 },
            t,
            tc,
            notify: () => calls.notify++,
            refresh: () => calls.refresh++,
            participantId: 'p-own',
            preview: false,
            people: () => null,
            streamLive: () => false,
            video: () => null,
            ...extra.context,
        },
    };
}

const text = (element) => element.textContent.replace(/\s+/g, ' ').trim();
// The lobby's count line (its card "Keep this page open…" stands beside it in the same element)
const ready = (element) => text(element.querySelector('.compete-lobby__ready') ?? element);
const visible = (node) => {
    for (let at = node; at !== null && at !== document.body; at = at.parentElement) {
        if (at.hidden) {
            return false;
        }
    }

    return true;
};
// Every text a person reads in an element (shown parts, labels, the accessible names)
function readable(element) {
    const parts = [element.textContent];
    element.querySelectorAll('[aria-label]').forEach((node) => parts.push(node.getAttribute('aria-label')));

    return parts.join(' ');
}

// ---- scenarios

const scenarios = {
    'settings: defaults - live results on, hear the talk off, beeps on; kept on the device': async () => {
        const storage = memoryStorage();
        assert.equal(settingOn(storage, 'liveResults'), true);
        assert.equal(settingOn(storage, 'hearTalk'), false);
        assert.equal(settingOn(storage, 'startBeeps'), true);
        assert.throws(() => settingOn(storage, 'nonsense'));

        const element = mountElement('settings');
        const panel = createSettingsPanel({ storage, mic: () => ({ stop() {} }) });
        const { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });

        const switches = [...element.querySelectorAll('input[role="switch"]')];
        assert.deepEqual(switches.map((input) => input.checked), [true, false, true]);
        assert.match(text(element), /Live results/);
        assert.match(text(element), /Hear the stage/);
        assert.match(text(element), /Never the Lounge/);
        assert.match(text(element), /Beeps before the start/);
        assert.doesNotMatch(text(element), /profile/i, 'no "Add my result to my profile" before part B');

        switches[0].checked = false;
        switches[0].dispatchEvent(new window.Event('change'));
        switches[1].checked = true;
        switches[1].dispatchEvent(new window.Event('change'));
        assert.equal(storage.getItem(SETTINGS.liveResults.key), 'off');
        assert.equal(storage.getItem(SETTINGS.hearTalk.key), 'on');
        // The board reads the same switch
        assert.equal(liveResultsOn(storage), false);

        panel.unmount();
        element.remove();
    },

    'settings: the beeps play only with the switch on, on the device that has the sound': async () => {
        const storage = memoryStorage();
        assert.equal(startBeepsHere(storage, true), true);
        assert.equal(startBeepsHere(storage, false), false);
        saveSetting(storage, 'startBeeps', false);
        assert.equal(startBeepsHere(storage, true), false);
        assert.equal(startBeepsHere(null, true), true, 'no storage = the default');
    },

    'settings: the device rules - not on a device that only films': async () => {
        assert.equal(showsSettings({ look: 'camera' }), false);
        assert.equal(showsSettings({ look: 'controls' }), true);
        assert.equal(showsSettings({ look: 'both' }), true);

        for (const [look, shown] of [['camera', false], ['controls', true], ['both', true]]) {
            const element = mountElement('settings');
            const panel = createSettingsPanel({ storage: memoryStorage(), mic: () => ({ stop() {} }) });
            const { context } = contextFor('en', 'settings', { context: { device: () => ({ look, sound: look !== 'camera' }) } });
            panel.mount(element, context);
            panel.update({}, { screen: 'checklist' });
            assert.equal(element.querySelectorAll('input[role="switch"]').length, shown ? 3 : 0, look);
            panel.unmount();
            element.remove();
        }

        // The simple timer: compete_flow.js deviceLook() says `both` - the switches, no camera
        const simpleTimer = { round: { settings: { camera: flow.CAMERA_NONE } } };
        assert.equal(flow.deviceLook({ mode: 'camera', state: simpleTimer, deviceId: 'd1' }).look, 'both');
        assert.equal(showsSettings(flow.deviceLook({ mode: 'camera', state: simpleTimer, deviceId: 'd1' })), true);
    },

    'settings: no fold of its own - the "More options" sheet is the fold (options_panel.js)': async () => {
        const element = mountElement('settings');
        const panel = createSettingsPanel({ storage: memoryStorage(), mic: () => ({ stop() {} }) });
        const { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
        panel.mount(element, context);

        for (const screen of ['checklist', 'waiting']) {
            panel.update({}, { screen });
            assert.equal(element.querySelector('.compete-settings__toggle'), null, screen);
            assert.equal(element.querySelector('.compete-settings__body').hidden, false, screen);
            assert.equal(element.querySelectorAll('input[role="switch"]').length, 3, screen);
            assert.match(text(element), /^While I puzzle/, screen);
        }

        panel.unmount();
        element.remove();
    },

    'settings: a switch changed is heard on the page (watchSettings) - the lobby\'s beeps line follows it': async () => {
        const storage = memoryStorage();
        const heard = [];
        const stop = watchSettings((name, on) => heard.push([name, on]));
        saveSetting(storage, 'startBeeps', false);
        saveSetting(storage, 'liveResults', true);
        stop();
        saveSetting(storage, 'startBeeps', true);
        assert.deepEqual(heard, [['startBeeps', false], ['liveResults', true]], 'nothing after stop()');

        // A watcher that throws stops neither the others nor the switch
        const quiet = [];
        const stopBad = watchSettings(() => {
            throw new Error('x');
        });
        const stopGood = watchSettings((name) => quiet.push(name));
        saveSetting(storage, 'hearTalk', true);
        stopBad();
        stopGood();
        assert.deepEqual(quiet, ['hearTalk']);
        assert.equal(settingOn(storage, 'hearTalk'), true);

        // The card's rule: Beeps on and the device has the sound (a device not known yet: has it)
        assert.equal(saysBeeps(storage, { sound: true }), true);
        assert.equal(saysBeeps(storage, null), true);
        assert.equal(saysBeeps(storage, { sound: false }), false, 'the other device of a pairing has the sound');
        saveSetting(storage, 'startBeeps', false);
        assert.equal(saysBeeps(storage, { sound: true }), false);
    },

    'options: Get ready lends the switches, the profile, how to set up and the second device into its sheet; "Try it first" stands beside the link': async () => {
        const page = document.createElement('div');
        page.className = 'compete';
        page.innerHTML = `
            <section data-compete-screen="checklist"><details class="compete-setup" data-compete-options-item></details><p class="compete-camera-seen" data-compete-options-item></p><div class="compete-practice-entry" id="practice-checklist"></div></section>
            <section data-compete-screen="waiting"><div class="compete-practice-entry" id="practice-waiting"></div></section>
            <div class="compete-main"><div class="compete-panel" data-compete-panel="options"></div><div class="compete-panel" data-compete-panel="profile"></div><div class="compete-panel" data-compete-panel="settings"></div><div class="compete-panel" data-compete-panel="timelapse"></div></div>
            <details class="compete-devices"></details>`;
        PAGE().append(page);
        const element = page.querySelector('[data-compete-panel="options"]');
        const homes = new Map([...page.querySelectorAll('[data-compete-panel]:not([data-compete-panel="options"]), .compete-devices, [data-compete-options-item], .compete-practice-entry')].map((node) => [node, node.parentElement]));
        const panel = createOptionsPanel();
        const { context } = contextFor('en', 'options');
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });

        const sheet = element.querySelector('dialog.compete-sheet');
        const open = element.querySelector('.compete-options__open');
        assert.equal(text(open), 'More options');
        assert.equal(sheet.open, false, 'closed until tapped');
        const body = sheet.querySelector('.compete-sheet__body');
        const order = [...body.querySelectorAll('[data-compete-panel], [data-compete-options-item], .compete-devices, .compete-practice-entry')].map((node) => node.dataset.competePanel ?? node.className);
        assert.deepEqual(order, ['settings', 'profile', 'compete-setup', 'compete-camera-seen', 'compete-devices'], 'in the sheet\'s order');
        assert.equal(element.querySelector('.compete-options__beside #practice-checklist') !== null, true, '"Try it first" beside "More options"');
        assert.equal(page.querySelector('#practice-waiting').parentElement.dataset.competeScreen, 'waiting', 'the lobby\'s practice stays home on Get ready');

        // A look again moves nothing
        const before = body.innerHTML;
        panel.update({}, { screen: 'checklist' });
        assert.equal(body.innerHTML, before);

        // Opened: the title says it, toggle told (Android's Back), focus on the title; ✕ named "Close"
        let toggles = 0;
        sheet.addEventListener('toggle', () => toggles++);
        open.click();
        assert.equal(sheet.open, true);
        assert.equal(toggles, 1);
        assert.equal(text(sheet.querySelector('.compete-sheet__title')), 'More options');
        assert.equal(document.activeElement, sheet.querySelector('.compete-sheet__title'));
        assert.equal(element.querySelector('.compete-sheet-backdrop').hidden, false);
        const close = sheet.querySelector('.compete-sheet__close');
        assert.equal(close.getAttribute('aria-label'), 'Close');
        close.click();
        assert.equal(sheet.open, false);
        assert.equal(element.querySelector('.compete-sheet-backdrop').hidden, true);

        // The backdrop and Escape close it too
        open.click();
        element.querySelector('.compete-sheet-backdrop').click();
        assert.equal(sheet.open, false);
        open.click();
        document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        assert.equal(sheet.open, false);

        // The lobby: "Change my settings", Get ready's own parts home, the lobby's practice in the sheet
        open.click();
        panel.update({}, { screen: 'waiting' });
        assert.equal(sheet.open, false, 'a new screen starts closed');
        assert.equal(text(open), 'Change my settings');
        assert.equal(page.querySelector('.compete-setup').parentElement.dataset.competeScreen, 'checklist');
        assert.equal(page.querySelector('#practice-checklist').parentElement.dataset.competeScreen, 'checklist');
        assert.ok(body.contains(page.querySelector('#practice-waiting')));
        assert.ok(body.contains(page.querySelector('[data-compete-panel="settings"]')));
        assert.ok(body.contains(page.querySelector('[data-compete-panel="timelapse"]')), 'the answer to the time-lapse is changed here - Get ready asks for it itself');

        // The countdown (unmount): closed, everything home where it stood
        open.click();
        panel.unmount();
        for (const [node, home] of homes) {
            assert.equal(node.parentElement, home, node.dataset.competePanel ?? node.className ?? node.id);
        }
        assert.equal(element.children.length, 0);
        page.remove();
    },

    'options: swipe down closes the sheet on a phone; a short pull springs back; in the iOS app Back closes it, never leaves the round': async () => {
        let now = 0;
        const element = mountElement('options', { [OPTIONS_GUARD]: '1' });
        const panel = createOptionsPanel({ now: () => now });
        const { context } = contextFor('en', 'options');
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        const sheet = element.querySelector('dialog.compete-sheet');
        const grab = sheet.querySelector('.compete-sheet__grab');
        const guard = element.querySelector('[data-controller="native-leave-guard"]');
        const pointer = (target, type, y) => target.dispatchEvent(Object.assign(new window.Event(type, { bubbles: true }), { pointerId: 1, clientY: y, button: 0 }));
        element.querySelector('.compete-options__open').click();
        assert.equal(guard.getAttribute('data-native-leave-guard-held-value'), 'true', 'held while open');

        pointer(grab, 'pointerdown', 100);
        now = 400;
        pointer(window, 'pointermove', 140);
        assert.equal(sheet.style.transform, 'translateY(40px)', 'follows the finger');
        pointer(window, 'pointerup', 140);
        assert.equal(sheet.open, true, 'a short, slow pull springs back');
        assert.equal(sheet.style.transform, '');

        now = 1000;
        pointer(grab, 'pointerdown', 100);
        now = 1400;
        pointer(window, 'pointermove', 100 + SWIPE_CLOSE_PX);
        pointer(window, 'pointerup', 100 + SWIPE_CLOSE_PX);
        assert.equal(sheet.open, false, 'pulled far enough');
        assert.equal(guard.getAttribute('data-native-leave-guard-held-value'), 'false');

        // A flick: short but fast
        element.querySelector('.compete-options__open').click();
        now = 2000;
        pointer(grab, 'pointerdown', 100);
        now = 2040;
        pointer(window, 'pointermove', 140);
        pointer(window, 'pointerup', 140);
        assert.equal(sheet.open, false, 'a flick closes');

        // iOS Back
        element.querySelector('.compete-options__open').click();
        let left = 0;
        guard.dispatchEvent(new window.CustomEvent('native-leave-guard:back', { detail: { leave: () => left++ } }));
        assert.equal(sheet.open, false);
        assert.equal(left, 0);

        // The page behind an open sheet is inert (Tab stays in the sheet), its backdrop is not; closed = as before
        const behind = mountElement('behind');
        const alreadyInert = mountElement('kept');
        alreadyInert.inert = true;
        // A host's message stands above the sheet (its OK must work, also when it comes while the sheet is open)
        const messages = mountElement('messages');
        messages.innerHTML = '<section class="compete-messages__notice" role="alertdialog" hidden><button>OK</button></section><div class="compete-messages__box"></div>';
        element.querySelector('.compete-options__open').click();
        assert.equal(behind.inert, true, 'the page behind');
        assert.equal(messages.querySelector('[role="alertdialog"]').inert ?? false, false, 'a host\'s message stays live');
        assert.equal(messages.inert ?? false, false);
        assert.equal(messages.querySelector('.compete-messages__box').inert, true, 'the rest of its panel is behind');
        // A notice drawn only once the sheet is open is live too
        const late = document.createElement('section');
        late.setAttribute('role', 'alertdialog');
        messages.append(late);
        const inertAbove = (node) => {
            for (let one = node; one !== null; one = one.parentElement) {
                if (one.inert === true) {
                    return true;
                }
            }

            return false;
        };
        assert.equal(inertAbove(late), false, 'a host\'s message that comes while the sheet is open');
        late.remove();
        assert.equal(element.querySelector('.compete-sheet-backdrop').inert ?? false, false, 'the backdrop still closes it');
        assert.equal(sheet.inert ?? false, false);
        element.querySelector('.compete-sheet__close').click();
        assert.equal(behind.inert, false, 'let go on close');
        assert.equal(messages.querySelector('.compete-messages__box').inert, false);
        assert.equal(alreadyInert.inert, true, 'what was inert before stays');
        messages.remove();

        // Unmounted mid-drag: no pointer listener stays on the window, nothing stays inert
        element.querySelector('.compete-options__open').click();
        pointer(grab, 'pointerdown', 100);
        const removed = [];
        const remove = window.removeEventListener.bind(window);
        window.removeEventListener = (type, listener) => {
            removed.push(type);
            remove(type, listener);
        };
        panel.unmount();
        window.removeEventListener = remove;
        assert.deepEqual(['pointermove', 'pointerup', 'pointercancel'].every((type) => removed.includes(type)), true, 'the drag\'s listeners gone');
        assert.equal(behind.inert, false);
        behind.remove();
        alreadyInert.remove();
        element.remove();

        // The web and Android: no guard
        const web = mountElement('options');
        const webPanel = createOptionsPanel();
        webPanel.mount(web, contextFor('en', 'options').context);
        assert.equal(web.querySelector('[data-controller="native-leave-guard"]'), null);
        webPanel.unmount();
        web.remove();
    },

    'lobby: the count goes after "until the start", the card under it, the stage to the top - all given back on unmount; the beeps follow the switch': async () => {
        const page = document.createElement('div');
        page.className = 'compete';
        page.innerHTML = `
            <div data-compete-lobby-top><div data-compete-lobby-top-slot></div></div>
            <section data-compete-screen="waiting"><p id="compete-waiting-line"><span data-compete-field="lobbyLine">until the start</span><span data-compete-lobby-count></span></p><div data-compete-lobby-slot></div></section>
            <div class="compete-main" id="main"><div class="compete-panel" data-compete-panel="stage"><section class="compete-live-stage"></section></div><div class="compete-panel" data-compete-panel="lobby"></div></div>`;
        PAGE().append(page);
        const element = page.querySelector('[data-compete-panel="lobby"]');
        const stage = page.querySelector('[data-compete-panel="stage"]');
        const storage = memoryStorage();
        const timers = fakeTimers();
        let sound = true;
        const panel = createLobbyPanel({ storage, readerOptions: { timers, random: () => 0, now: timers.now } });
        const { context } = contextFor('en', 'lobby', {
            api: { board: async () => ({ kind: 'ok', data: { counts: { total: 150, ready: 96 }, unit: 'people', rows: [] } }) },
            context: { device: () => ({ look: 'both', sound }) },
        });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1', settings: { asksReady: true } } }, { screen: 'waiting' });
        await timers.advance(0);

        assert.equal(text(page.querySelector('#compete-waiting-line')), 'until the start96 of 150 people are ready', 'on the caption\'s line (" · " by CSS)');
        assert.equal(element.parentElement, page.querySelector('[data-compete-lobby-slot]'), 'the card under the caption');
        assert.equal(stage.parentElement, page.querySelector('[data-compete-lobby-top-slot]'), 'the stage on the top');
        assert.equal(text(element), 'Keep this page open. You\'ll hear 3 beeps, then GO.');

        // Beeps off in the sheet: the sentence goes at once, back with the switch
        const beeps = element.querySelector('.compete-lobby__beeps');
        saveSetting(storage, 'startBeeps', false);
        assert.equal(beeps.hidden, true);
        saveSetting(storage, 'startBeeps', true);
        assert.equal(beeps.hidden, false);
        // The sound moved to the other device of a pairing
        sound = false;
        panel.update({ round: { id: 'r1', settings: { asksReady: true } } }, { screen: 'waiting' });
        assert.equal(beeps.hidden, true);
        sound = true;

        panel.unmount();
        assert.equal(element.parentElement.id, 'main', 'its element home');
        assert.equal(stage.parentElement.id, 'main', 'the stage home, before its own screens after the lobby');
        assert.equal(page.querySelector('[data-compete-lobby-count]').children.length, 0, 'no count left behind');
        assert.equal(element.children.length, 0);
        saveSetting(storage, 'startBeeps', false);

        // A device that only films gets no stage (the stage panel never shows there either): it stays home
        const filming = createLobbyPanel({ storage, readerOptions: { timers, random: () => 0, now: timers.now } });
        let look = 'camera';
        const camera = contextFor('en', 'lobby', {
            api: { board: async () => ({ kind: 'ok', data: { counts: { total: 150, ready: 96 }, unit: 'people', rows: [] } }) },
            context: { device: () => ({ look, sound: false }) },
        });
        filming.mount(element, camera.context);
        assert.equal(stage.parentElement.id, 'main', 'no stage on the filming device');
        assert.equal(element.parentElement, page.querySelector('[data-compete-lobby-slot]'), 'the card still under the caption');
        // "Use only this device" mid-lobby: it does everything now, the stage comes
        look = 'both';
        filming.update({ round: { id: 'r1', settings: { asksReady: true } } }, { screen: 'waiting' });
        assert.equal(stage.parentElement, page.querySelector('[data-compete-lobby-top-slot]'), 'the stage once it stops only filming');
        filming.unmount();
        assert.equal(stage.parentElement.id, 'main');
        page.remove();
    },

    'settings: the microphone test opens it, shows a level for 10 s, closes it and sends nothing': async () => {
        const timers = fakeTimers();
        const media = fakeMedia();
        const before = { ...leaks, storageWrites: leaks.storageWrites.length };
        const element = mountElement('settings');
        const panel = createSettingsPanel({
            storage: memoryStorage(),
            mic: (options) => openMicLevel({ ...options, getUserMedia: media.getUserMedia, AudioContext: media.AudioContext, timers }),
        });
        const { context, calls } = contextFor('en', 'settings', { context: { device: () => ({ look: 'controls', sound: true }) } });
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        const button = element.querySelector('.compete-settings__mic-button');
        const level = element.querySelector('.compete-level');
        assert.equal(text(button), 'Test my microphone');
        assert.equal(level.hidden, true);

        button.click();
        await flush();
        assert.equal(media.asked, 1, 'the tap asks for the microphone (and the system permission)');
        assert.equal(media.resumedBeforeAsk, 1, 'the audio context starts in the tap itself (iOS)');
        assert.equal(level.hidden, false);
        await timers.advance(500);
        assert.equal(element.querySelector('.compete-level__bar').style.width, '50%');
        assert.equal(text(button), 'Stop the test');

        await timers.advance(MIC_TEST_MS);
        assert.equal(media.stopped, 1, 'the track is stopped');
        assert.equal(media.closed, 1, 'the audio context is closed');
        assert.equal(level.hidden, true);
        assert.match(text(element), /Your microphone works\. Nothing was sent\./);
        assert.equal(calls.api, 0);
        assert.equal(leaks.fetch, before.fetch);
        assert.equal(leaks.storageWrites.length, before.storageWrites);

        panel.unmount();
        element.remove();
    },

    'the microphone test tells the audio session: open before the browser is asked, closed whichever way it ends': async () => {
        const told = (options = {}) => {
            const timers = fakeTimers();
            const media = fakeMedia(options);
            const log = [];
            const handle = openMicLevel({
                AudioContext: media.AudioContext,
                getUserMedia: (constraints) => { log.push('asked'); return media.getUserMedia(constraints); },
                onLevel: () => {},
                session: { microphoneOpen: (open) => log.push(open) },
                timers,
            });

            return { timers, log, handle };
        };

        const done = told();
        await flush();
        assert.deepEqual(done.log, [true, 'asked']);
        await done.timers.advance(MIC_TEST_MS);
        assert.deepEqual(done.log, [true, 'asked', false], 'its time ran out');

        const refused = told({ refuse: 'NotAllowedError' });
        await flush();
        assert.equal(refused.log.at(-1), false, 'refused');

        // Stopped while the system still asks: what it gives after that is stopped too - only then it is closed
        const early = told();
        early.handle.stop();
        assert.deepEqual(early.log, [true, 'asked']);
        await flush();
        assert.deepEqual(early.log, [true, 'asked', false]);
    },

    'settings: a refused microphone says how to allow it; leaving the screen stops a running test': async () => {
        const timers = fakeTimers();
        const refused = fakeMedia({ refuse: 'NotAllowedError' });
        const element = mountElement('settings');
        let panel = createSettingsPanel({
            storage: memoryStorage(),
            mic: (options) => openMicLevel({ ...options, getUserMedia: refused.getUserMedia, AudioContext: refused.AudioContext, timers }),
        });
        let { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        element.querySelector('.compete-settings__mic-button').click();
        await flush();
        assert.match(text(element), /The microphone is not allowed/);
        panel.unmount();

        const media = fakeMedia();
        panel = createSettingsPanel({
            storage: memoryStorage(),
            mic: (options) => openMicLevel({ ...options, getUserMedia: media.getUserMedia, AudioContext: media.AudioContext, timers }),
        });
        ({ context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } }));
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        element.querySelector('.compete-settings__mic-button').click();
        await flush();
        panel.update({}, { screen: 'waiting' });
        assert.equal(media.stopped, 1, 'the lobby folds the card and closes the microphone');
        assert.equal(media.closed, 1);
        panel.unmount();
        element.remove();
    },

    'lobby: right after the "I\'m ready" tap the own phone counts at once; the read at 4 s holds it - no double count; then every 20 s': async () => {
        assert.deepEqual(readyCount({ counts: { total: 150, ready: 96 } }), { ready: 96, joined: 96, total: 150 }, 'an answer of before: joined = ready');
        // Without the "I'm ready" step a page still waiting for its camera has joined (ready-step.md)
        assert.deepEqual(readyCount({ counts: { total: 150, ready: 96, joined: 100 } }), { ready: 96, joined: 100, total: 150 });
        assert.deepEqual(readyCount({ counts: { total: 150, ready: 96, joined: 90 } }), { ready: 96, joined: 96, total: 150 }, 'never fewer than the ready');
        assert.equal(readyCount({ counts: { total: 0, ready: 0 } }), null);
        assert.equal(readyCount(null), null);
        assert.deepEqual(shownCount({ ready: 95, joined: 95, total: 150 }, true), { ready: 96, joined: 96, total: 150 });
        assert.deepEqual(shownCount({ ready: 5, joined: 5, total: 5 }, true), { ready: 5, joined: 5, total: 5 }, 'never over the total');
        assert.deepEqual(shownCount({ ready: 95, joined: 99, total: 150 }, false), { ready: 95, joined: 99, total: 150 });
        // Without the step, the page in the lobby has joined: never "Joined: 0 of 1" from a read before its first contact
        assert.deepEqual(shownCount({ ready: 0, joined: 0, total: 1 }, false, true), { ready: 0, joined: 1, total: 1 });
        assert.deepEqual(shownCount({ ready: 0, joined: 3, total: 6 }, false, true), { ready: 0, joined: 3, total: 6 }, 'already among them');
        assert.deepEqual(shownCount({ ready: 0, joined: 0, total: 1 }, false, false), { ready: 0, joined: 0, total: 1 }, 'with the step: as read');

        const timers = fakeTimers();
        // The server: this phone's ready arrives after the first read; somebody else gets ready later
        const readyOnServer = [95, 96, 97];
        let reads = 0;
        const element = mountElement('lobby');
        const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
        const { context } = contextFor('en', 'lobby', {
            api: {
                board: async () => {
                    const ready = readyOnServer[Math.min(reads, readyOnServer.length - 1)];
                    reads++;

                    return { kind: 'ok', data: { counts: { total: 150, ready }, rows: [] } };
                },
            },
            // "I'm ready" tapped on this page just now
            context: { readyTappedAt: () => 0 },
        });
        panel.mount(element, context);
        panel.update({ round: { id: 'r1' } }, { screen: 'waiting' });
        await timers.advance(0);
        assert.equal(reads, 1);
        assert.equal(ready(element), '96 of 150 people are ready', 'right after "I\'m ready" the own phone counts');

        await timers.advance(SELF_SETTLE_MS);
        assert.equal(reads, 2, 'the read that holds the own phone, not 20 s later');
        assert.equal(ready(element), '96 of 150 people are ready', 'not counted twice');

        await timers.advance(19_000);
        assert.equal(reads, 2, 'then never sooner than 20 s without a signal');
        await timers.advance(1_500);
        assert.equal(reads, 3);
        assert.equal(ready(element), '97 of 150 people are ready');

        panel.unmount();
        await timers.advance(60_000);
        assert.equal(reads, 3, 'nothing read once the lobby is gone');
        element.remove();
    },

    'lobby: a pairs round counts pairs, a teams round teams - never "people" for them': async () => {
        assert.equal(readyUnit({ unit: 'pairs' }), 'pairs');
        assert.equal(readyUnit({ unit: 'teams' }), 'teams');
        assert.equal(readyUnit({ unit: 'people' }), 'people');
        assert.equal(readyUnit({ unit: 'nonsense' }), 'people');
        assert.equal(readyUnit({}), 'people', 'an older answer without a unit');

        for (const [unit, said] of [['pairs', 'Ready: 1 of 6 pairs'], ['teams', 'Ready: 1 of 1 team'], [undefined, '1 of 6 people are ready']]) {
            const timers = fakeTimers();
            const element = mountElement('lobby');
            const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
            const total = unit === 'teams' ? 1 : 6;
            const { context } = contextFor('en', 'lobby', { api: { board: async () => ({ kind: 'ok', data: { counts: { total, ready: 1 }, unit, rows: [] } }) } });
            panel.mount(element, context);
            await timers.advance(0);
            assert.equal(ready(element), said);
            panel.unmount();
            element.remove();
        }
    },

    'lobby: without the "I\'m ready" step it says who has joined - every page is ready by itself (ready-step.md)': async () => {
        const off = { asksReady: false };

        for (const [unit, total, said] of [[undefined, 6, '2 of 6 people have joined'], ['pairs', 6, 'Joined: 2 of 6 pairs'], ['teams', 1, 'Joined: 1 of 1 team']]) {
            const timers = fakeTimers();
            const element = mountElement('lobby');
            const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
            // One page more has joined than is ready: it waits for its camera
            const { context } = contextFor('en', 'lobby', { api: { board: async () => ({ kind: 'ok', data: { counts: { total, ready: Math.min(1, total), joined: Math.min(2, total) }, unit, rows: [] } }) } });
            panel.mount(element, context);
            panel.update({ round: { id: 'r1', settings: off } }, { screen: 'waiting' });
            await timers.advance(0);
            assert.equal(ready(element), said);

            // The organiser turns the step on again (the settings push): "ready" at once, no read needed
            panel.update({ round: { id: 'r1', settings: {} } }, { screen: 'waiting' });
            assert.match(ready(element), /ready|Ready/u);
            assert.ok(ready(element).includes(`${Math.min(1, total)} `), `the ready ones: ${ready(element)}`);
            panel.unmount();
            element.remove();
        }

        // In every locale the joined texts render for the counts the lobby shows, with no % left
        for (const locale of LOCALES) {
            const timers = fakeTimers();
            const element = mountElement('lobby');
            const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
            const { context } = contextFor(locale, 'lobby', { api: { board: async () => ({ kind: 'ok', data: { counts: { total: 5, ready: 3 }, rows: [] } }) } });
            panel.mount(element, context);
            panel.update({ round: { id: 'r1', settings: off } }, { screen: 'waiting' });
            await timers.advance(0);
            assert.ok(ready(element).includes('3') && ready(element).includes('5') && !text(element).includes('%'), `${locale}: ${text(element)}`);
            panel.unmount();
            element.remove();
        }
    },

    'lobby: a reload (ready before this page) shows the server\'s count at once - no +1, no extra read': async () => {
        for (const [why, readyTappedAt, at] of [['a reload', () => null, 0], ['no tap getter', undefined, 0], ['a tap long ago, the lobby again', () => 1_000, 60_000]]) {
            const timers = fakeTimers();
            await timers.advance(at);
            let reads = 0;
            const element = mountElement('lobby');
            const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
            const { context } = contextFor('en', 'lobby', {
                api: {
                    board: async () => {
                        reads++;

                        return { kind: 'ok', data: { counts: { total: 3, ready: 2 }, rows: [] } };
                    },
                },
                context: readyTappedAt === undefined ? {} : { readyTappedAt },
            });
            panel.mount(element, context);
            await timers.advance(0);
            // The walk's case: "3 of 3" for 6 s, then "2 of 3" - the server already counted this phone among the 2
            assert.equal(ready(element), '2 of 3 people are ready', why);
            await timers.advance(SELF_SETTLE_MS + 2_000);
            assert.equal(reads, 1, `${why}: the 20 s cadence only`);
            assert.equal(ready(element), '2 of 3 people are ready', why);
            panel.unmount();
            element.remove();
        }

        // The tap's case on a small round: 2 on the server before this phone's ready arrives - 3 at once, 3 after the read
        const timers = fakeTimers();
        const answers = [2, 3];
        let reads = 0;
        const element = mountElement('lobby');
        const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
        const { context } = contextFor('en', 'lobby', {
            api: { board: async () => ({ kind: 'ok', data: { counts: { total: 3, ready: answers[Math.min(reads++, 1)] }, rows: [] } }) },
            context: { readyTappedAt: () => 0 },
        });
        panel.mount(element, context);
        await timers.advance(0);
        assert.equal(ready(element), '3 of 3 people are ready');
        await timers.advance(SELF_SETTLE_MS);
        assert.equal(reads, 2);
        assert.equal(ready(element), '3 of 3 people are ready', 'never 4 of 3, never back to 2');
        panel.unmount();
        element.remove();
    },

    'undo guard: one value; until it passes the undo is visibly not usable (window, practice, compete_flow)': async () => {
        assert.equal(OPEN_GUARD_MS, flow.UNDO_GUARD_MS, 'one guard, from one place');
        const tap = { momentMs: 50_000 };
        assert.equal(flow.undoGuardLeftMs(tap, 50_000), flow.UNDO_GUARD_MS);
        assert.equal(flow.undoGuardLeftMs(tap, 50_000 + flow.UNDO_GUARD_MS), 0);
        assert.equal(flow.undoGuardLeftMs(tap, 50_000 + flow.UNDO_WINDOW_MS + 1), 0, 'none outside the undo window');
        assert.equal(flow.undoGuardLeftMs({ momentMs: null }, 50_000), 0);

        const { dialog, panel, setResult, timers, calls, cleanup } = resultWindow();
        setResult({ seconds: 61, limitMs: null, undoLeftMs: 9_600, undoGuardLeftMs: 1_100, caption: 'undo', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        const undo = dialog().querySelector('.compete-window__undo');
        assert.equal(undo.hidden, false);
        assert.equal(undo.disabled, true, 'shown, not usable yet');
        assert.equal(text(undo), 'I tapped by mistake (10)', 'with its seconds');
        undo.click();
        assert.equal(calls.undo, 0);

        setResult({ seconds: 61, limitMs: null, undoLeftMs: 8_400, undoGuardLeftMs: 0, caption: 'undo', forPictures: false, pictures: false, decided: false });
        await timers.advance(OPEN_GUARD_MS);
        assert.equal(undo.disabled, false);
        undo.click();
        assert.equal(calls.undo, 1);
        cleanup();

        // "My result" opened by a tap of its own: its buttons take a tap at once
        const again = resultWindow();
        again.setResult({ seconds: 61, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        again.panel.update({}, { screen: 'after' });
        again.element.querySelector('.compete-result-entry__open').click();
        assert.equal(again.dialog().open, true);
        again.dialog().querySelector('.compete-window__close').click();
        assert.equal(again.dialog().open, false);
        again.cleanup();
    },

    'practice: the steps - 3-2-1, the robots, Done with "I tapped by mistake", the lounge': async () => {
        const go = 100_000;
        const practice = { startedAtMs: go, finishMs: null, alarmed: false };
        assert.equal(flow.practiceStep(null, go), null);
        assert.equal(flow.practiceStep(practice, go - 5000), 1, 'the countdown');
        assert.equal(flow.practiceStep(practice, go + 3000), 1, 'the clock runs');
        assert.equal(flow.practiceStep(practice, go + 12_000), 2, 'both robots finished');
        assert.equal(flow.practiceStep(practice, go + 60_000), 4, 'time is up without a Done');

        const done = { ...practice, finishMs: go + 20_000 };
        assert.equal(flow.practiceStep(done, go + 21_000), 3);
        assert.equal(flow.practiceStep(done, go + 31_000), 4);

        // "I tapped by mistake": not the Finished tap's own click (UNDO_GUARD_MS), yes within the 10 s, not after
        assert.equal(flow.practiceUndone(done, go + 20_200), done);
        assert.deepEqual(flow.practiceUndone(done, go + 25_000), { ...done, finishMs: null, alarmed: false });
        assert.equal(flow.practiceUndone(done, go + 31_000), done);

        const board = (at, p = practice) => flow.practiceBoard(p, at).rows.map((row) => `${row.place}:${row.ids[0]}:${row.seconds}`);
        assert.deepEqual(board(go + 1000), []);
        assert.deepEqual(board(go + 8000), ['1:practice-robot-1:7']);
        assert.deepEqual(board(go + 13_000), ['1:practice-robot-1:7', '2:practice-robot-2:12']);
        assert.deepEqual(board(go + 21_000, { ...practice, finishMs: go + 10_000 }), ['1:practice-robot-1:7', '2:practice-you:10', '3:practice-robot-2:12']);
    },

    'practice: closes by itself when the real countdown starts, whatever its step': async () => {
        const practice = { startedAtMs: 1, finishMs: null };
        assert.equal(flow.practiceEndsNow(practice, { screen: 'countdown' }), true);
        assert.equal(flow.practiceEndsNow(practice, { screen: 'running' }), true);
        assert.equal(flow.practiceEndsNow(practice, { screen: 'scheduled', countdownMs: 30_000 }), true, 'a start too near for the minute');
        assert.equal(flow.practiceEndsNow(practice, { screen: 'scheduled', countdownMs: 15 * 60_000 }), false);
        assert.equal(flow.practiceEndsNow(practice, { screen: 'waiting' }), false);
        assert.equal(flow.practiceEndsNow(practice, { screen: 'ended' }), false);
        assert.equal(flow.practiceEndsNow(null, { screen: 'countdown' }), false);
    },

    'practice: the panel draws the dots, the robots in its own list, the undo and the lounge - nothing leaves the page': async () => {
        const timers = fakeTimers();
        const media = fakeMedia();
        const share = createBoardShare();
        const before = { fetch: leaks.fetch, writes: leaks.storageWrites.length };
        let practice = { startedAtMs: 10_000, finishMs: null };
        const taps = { undo: 0, end: 0 };
        const element = mountElement('practice');
        const panel = createPracticePanel({
            timers,
            mic: (options) => openMicLevel({ ...options, durationMs: null, getUserMedia: media.getUserMedia, AudioContext: media.AudioContext, timers }),
        });
        const { context, calls } = contextFor('en', 'practice', {
            clock: { serverNow: () => timers.now() },
            context: {
                practice: () => practice,
                undoPractice: () => {
                    taps.undo++;
                    practice = flow.practiceUndone(practice, timers.now());
                },
                endPractice: () => taps.end++,
            },
        });
        panel.mount(element, context);
        panel.update({}, { screen: 'practice' });

        const dots = () => [...element.querySelectorAll('.compete-practice-dots__dot')].map((dot) => (dot.classList.contains('is-current') ? 'x' : (dot.classList.contains('is-done') ? 'v' : 'o'))).join('');
        const rows = () => [...element.querySelectorAll('.compete-board__row')].map((row) => text(row));
        const lounge = element.querySelector('.compete-practice-lounge');
        const undo = element.querySelector('.compete-practice-undo__button');

        assert.equal(dots(), 'xooo');
        assert.equal(element.querySelector('.compete-practice-dots').getAttribute('aria-label'), 'Step 1 of 4');
        assert.match(text(element), /Step 1/);
        assert.deepEqual(rows(), []);
        assert.equal(lounge.hidden, true);
        assert.equal(undo.hidden, true);

        await timers.advance(18_000);
        assert.equal(dots(), 'xooo', 'the first robot came in, still step 1');
        assert.equal(rows().length, 1);
        assert.match(rows()[0], /Practice robot 1/);
        await timers.advance(5_000);
        assert.equal(dots(), 'vxoo');
        assert.equal(rows().length, 2);
        assert.match(rows()[1], /Practice robot 2/);

        practice = { ...practice, finishMs: timers.now() };
        await timers.advance(250);
        assert.equal(dots(), 'vvxo');
        assert.equal(undo.hidden, false);
        assert.equal(undo.disabled, true, 'the Finished tap\'s own click can not undo it - and it shows');
        assert.match(text(undo), /I tapped by mistake \(10\)/);
        assert.equal(rows().length, 3);
        assert.match(rows()[2], /You/);

        await timers.advance(2_000);
        assert.equal(undo.disabled, false);
        undo.click();
        assert.equal(taps.undo, 1);
        assert.equal(practice.finishMs, null);
        await timers.advance(250);
        assert.equal(rows().length, 2, 'the own row went with the undo');

        practice = { ...practice, finishMs: timers.now() };
        await timers.advance(10_500);
        assert.equal(dots(), 'vvvx');
        assert.equal(lounge.hidden, false);
        assert.equal(undo.hidden, true);

        const hand = element.querySelector('.compete-practice-lounge__hand');
        assert.equal(text(hand), 'Raise my hand');
        hand.click();
        assert.equal(text(hand), 'Lower my hand');
        assert.equal(hand.getAttribute('aria-pressed'), 'true');

        const micButton = element.querySelector('.compete-practice-lounge__mic');
        micButton.click();
        await flush();
        await timers.advance(300);
        assert.equal(media.asked, 1);
        assert.equal(element.querySelector('.compete-practice-lounge .compete-level').hidden, false);
        assert.match(text(element), /Only this device hears it - nothing is sent\./);

        element.querySelector('.compete-practice-lounge__ready').click();
        assert.equal(taps.end, 1, '"You are ready" ends the practice');
        assert.equal(media.stopped, 1, 'and closes the microphone');

        // Nothing of it left the page: no read, no request, no storage, no state asked for
        assert.equal(calls.api, 0);
        assert.equal(calls.refresh, 0);
        assert.equal(leaks.fetch, before.fetch);
        assert.equal(leaks.storageWrites.length, before.writes);
        // The robots are no board's: the board's answer the window would show stays empty
        assert.equal(share.latest(), null);

        panel.unmount();
        assert.equal(element.children.length, 0);
        element.remove();
    },

    'practice: leaving the screen (the real countdown) closes the lounge microphone': async () => {
        const timers = fakeTimers();
        const media = fakeMedia();
        const element = mountElement('practice');
        const panel = createPracticePanel({
            timers,
            mic: (options) => openMicLevel({ ...options, durationMs: null, getUserMedia: media.getUserMedia, AudioContext: media.AudioContext, timers }),
        });
        const practice = { startedAtMs: 0, finishMs: null };
        const { context } = contextFor('en', 'practice', { clock: { serverNow: () => timers.now() }, context: { practice: () => practice } });
        panel.mount(element, context);
        await timers.advance(61_000);
        element.querySelector('.compete-practice-lounge__mic').click();
        await flush();
        panel.unmount();
        assert.equal(media.stopped, 1);
        assert.equal(media.closed, 1);
        element.remove();
    },

    'result: the status words come from the page\'s caption only': async () => {
        assert.deepEqual(resultStatus({ caption: 'undo' }), { status: null, detail: null });
        assert.deepEqual(resultStatus({ caption: 'decided' }), { status: 'final', detail: 'decided' });
        assert.deepEqual(resultStatus({ caption: 'recorded' }), { status: 'final', detail: null });
        assert.deepEqual(resultStatus({ caption: 'waiting', forPictures: false }), { status: 'waiting', detail: 'late' });
        assert.deepEqual(resultStatus({ caption: 'waiting', forPictures: true }), { status: 'waiting', detail: 'pictures' });
        assert.deepEqual(resultStatus({ caption: 'waiting', afterRemoval: true }), { status: 'waiting', detail: 'removal' });
        assert.deepEqual(resultStatus({ caption: 'verifying' }), { status: 'waiting', detail: 'verifying' });
        assert.deepEqual(resultStatus({ caption: 'saved', pictures: false }), { status: 'saved', detail: 'saved' });
    },

    'result: opens at Done in its order - time, place so far, the undo; then waits for the host; then final': async () => {
        const { element, panel, dialog, setResult, timers, calls, share, lent, cleanup } = resultWindow();
        share.set({ status: 'running', rows: [
            { ids: ['a'], state: 'just_now', place: 1, seconds: 600 },
            { ids: ['b'], state: 'just_now', place: 2, seconds: 700 },
            { ids: ['p-own'], state: 'just_now', place: 3, seconds: 754 },
        ] });
        setResult({ seconds: 754, limitMs: 3_600_000, undoLeftMs: 9_000, caption: 'undo', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });

        assert.equal(dialog().open, true, 'opens by itself at Done');
        const order = [...dialog().children].map((node) => node.className.split(' ').find((name) => name.startsWith('compete-window__')));
        assert.deepEqual(order, ['compete-window__head', 'compete-window__top', 'compete-window__result', ...LENT.map((name) => 'compete-window__slot'), 'compete-window__foot']);
        assert.deepEqual([...dialog().querySelectorAll('.compete-window__slot > [data-compete-panel]')].map((node) => node.getAttribute('data-compete-panel')), ['profile', 'next_round', 'timelapse_video', 'board'], 'the result on the profile, what comes next after the round, the time-lapse, then the live results');
        assert.equal(text(dialog().querySelector('.compete-window__time')), '12:34');
        assert.equal(text(dialog().querySelector('.compete-window__place')), 'Place 3 so far');
        const undo = dialog().querySelector('.compete-window__undo');
        assert.equal(undo.hidden, false);
        assert.equal(text(undo), 'I tapped by mistake (9)');
        assert.equal(dialog().querySelector('.compete-window__status').hidden, true);

        // The finger that tapped Finished: its click lands on nothing
        undo.click();
        assert.equal(calls.undo, 0);
        await timers.advance(OPEN_GUARD_MS);
        undo.click();
        assert.equal(calls.undo, 1, 'the undo is the page\'s');

        setResult({ seconds: 754, limitMs: 3_600_000, undoLeftMs: 0, caption: 'waiting', forPictures: false, pictures: false, decided: false });
        await timers.advance(250);
        assert.equal(undo.hidden, true);
        assert.match(text(dialog().querySelector('.compete-window__status')), /^Waiting for the organiser/);
        assert.match(text(dialog().querySelector('.compete-window__detail')), new RegExp(escape(texts.en.result.result_waiting_late)));

        setResult({ seconds: 754, limitMs: 3_600_000, undoLeftMs: 0, caption: 'waiting', forPictures: true, pictures: true, decided: false });
        await timers.advance(250);
        assert.match(text(dialog().querySelector('.compete-window__detail')), new RegExp(escape(texts.en.result.result_waiting_pictures)));

        setResult({ seconds: 754, limitMs: 3_600_000, undoLeftMs: 0, caption: 'waiting', forPictures: false, afterRemoval: true, pictures: false, decided: false });
        await timers.advance(250);
        assert.equal(text(dialog().querySelector('.compete-window__detail')), texts.en.result.result_waiting_removal);

        // The extra time runs (extra-time.md): the clock says `ended` from the limit on, yet others are still going - a
        // finish IN the extra time is placed "so far" until it ends ...
        share.set({ status: 'ended', counts: { finished: 2, stillGoing: 2 }, rows: [{ ids: ['p-own'], state: 'just_now', place: 2, seconds: 754, inExtraTime: true }] });
        await timers.advance(250);
        assert.equal(text(dialog().querySelector('.compete-window__place')), 'Place 2 so far');

        // ... a finish within the limit is settled once the limit passed: every extra-time finish ranks after it
        share.set({ status: 'ended', counts: { finished: 2, stillGoing: 2 }, rows: [{ ids: ['p-own'], state: 'just_now', place: 1, seconds: 754 }] });
        await timers.advance(250);
        assert.equal(text(dialog().querySelector('.compete-window__place')), 'Place 1');

        // ... and the extra time over, the extra-time finish is settled too
        share.set({ status: 'ended', counts: { finished: 2 }, rows: [{ ids: ['p-own'], state: 'just_now', place: 2, seconds: 754, inExtraTime: true }] });
        await timers.advance(250);
        assert.equal(text(dialog().querySelector('.compete-window__place')), 'Place 2');

        share.set({ status: 'finished', rows: [{ ids: ['p-own'], state: 'official', place: 2, seconds: 754 }] });
        setResult({ seconds: 754, limitMs: 3_600_000, undoLeftMs: 0, caption: 'decided', forPictures: false, pictures: false, decided: true });
        await timers.advance(250);
        assert.match(text(dialog().querySelector('.compete-window__status')), /^Final/);
        assert.equal(text(dialog().querySelector('.compete-window__place')), 'Place 2');

        assert.equal(lent.board.parentElement.classList.contains('compete-window__slot'), true);
        cleanup();
    },

    'result: a result a host removed closes the window and "My result" goes - the screen under it says so': async () => {
        const { element, panel, dialog, setResult, timers, cleanup } = resultWindow();
        setResult({ seconds: 113, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        assert.equal(dialog().open, true);
        setResult(null);
        await timers.advance(250);
        assert.equal(dialog().open, false);
        assert.equal(element.querySelector('.compete-result-entry').hidden, true);
        setResult({ seconds: 160, limitMs: null, undoLeftMs: 0, caption: 'decided', forPictures: false, pictures: false, decided: true });
        await timers.advance(250);
        assert.equal(dialog().open, false, 'never opens by itself later');
        assert.equal(element.querySelector('.compete-result-entry').hidden, false);
        cleanup();
    },

    'result: no place while live results give none; the time-lapse when it is ready': async () => {
        const { panel, dialog, setResult, lent, timers, cleanup } = resultWindow();
        setResult({ seconds: 61, limitMs: null, undoLeftMs: 0, caption: 'saved', forPictures: false, pictures: true, decided: false });
        panel.update({}, { screen: 'finished' });
        assert.equal(text(dialog().querySelector('.compete-window__place')), '');
        assert.match(text(dialog().querySelector('.compete-window__detail')), new RegExp(escape(texts.en.result.result_saved_pictures)));

        // "Your time-lapse is ready": the time-lapse panel's own element, drawn by it, shown in the window
        lent.timelapse_video.innerHTML = '<section class="compete-timelapse-video"><video class="compete-timelapse-video__player"></video></section>';
        lent.timelapse_video.hidden = false;
        await timers.advance(250);
        assert.equal(dialog().querySelector('.compete-window__slot--timelapse_video video') !== null, true);
        assert.equal(document.querySelectorAll('.compete-timelapse-video__player').length, 1, 'never a second video');
        cleanup();
    },

    'result: a line of the page that must be read stands at the top of the open window, and back on the page after it': async () => {
        const { panel, dialog, setResult, timers, cleanup } = resultWindow();
        const line = document.createElement('div');
        line.setAttribute(TOP_LINE, '');
        document.body.prepend(line);

        try {
            setResult({ seconds: 754, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
            panel.update({}, { screen: 'finished' });
            await timers.advance(250);

            if (!dialog().open) {
                document.querySelector('.compete-result-entry__open').click();
            }

            assert.equal(line.parentElement.className, 'compete-window__top');
            assert.equal(line.parentElement.previousElementSibling.className, 'compete-window__head', 'before the time');
            panel.unmount();
            assert.equal(line.parentElement, document.body);
            assert.equal(document.body.firstElementChild, line);
        } finally {
            line.remove();
            cleanup();
        }
    },

    'result: Back (the dialog\'s close), Escape and Close close it; "My result" opens it again; the lent parts go home': async () => {
        const { element, panel, dialog, setResult, lent, timers, cleanup } = resultWindow();
        const homes = Object.fromEntries(LENT.map((name) => [name, lent[name].previousSibling]));
        setResult({ seconds: 300, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        const entry = element.querySelector('.compete-result-entry');
        const backdrop = element.querySelector('.compete-window-backdrop');
        assert.equal(entry.hidden, true);
        assert.equal(backdrop.hidden, false);

        // Android's Back: native_overlay_controller.js closes the last open dialog
        [...document.querySelectorAll('dialog[open]')].pop().close();
        assert.equal(dialog().open, false);
        assert.equal(backdrop.hidden, true);
        assert.equal(entry.hidden, false);
        assert.equal(text(entry), 'My result');
        for (const name of LENT) {
            assert.equal(lent[name].previousSibling, homes[name], `${name} back where it stood`);
            assert.equal(lent[name].parentElement, PAGE());
        }

        entry.querySelector('button').click();
        assert.equal(dialog().open, true, '"My result" opens it again');
        await timers.advance(OPEN_GUARD_MS);
        dialog().dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        assert.equal(dialog().open, false, 'Escape');

        entry.querySelector('button').click();
        await timers.advance(OPEN_GUARD_MS);
        dialog().querySelector('.compete-window__close').click();
        assert.equal(dialog().open, false, 'Close');

        // After the round: not opened by itself again, "My result" is there
        panel.update({}, { screen: 'after' });
        assert.equal(dialog().open, false);
        assert.equal(entry.hidden, false);

        entry.querySelector('button').click();
        panel.unmount();
        for (const name of LENT) {
            assert.equal(lent[name].parentElement, PAGE(), `${name} given back on unmount`);
        }
        cleanup();
    },

    'result: in the iOS app the back swipe closes the window, never leaves the round': async () => {
        const { element, panel, dialog, setResult, cleanup } = resultWindow({ [GUARD_ATTRIBUTE]: '1' });
        setResult({ seconds: 300, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        const guard = element.querySelector('[data-controller="native-leave-guard"]');
        assert.notEqual(guard, null);
        assert.equal(guard.getAttribute('data-native-leave-guard-held-value'), 'true', 'held while open');
        let left = 0;
        guard.dispatchEvent(new window.CustomEvent('native-leave-guard:back', { detail: { leave: () => left++ } }));
        assert.equal(dialog().open, false);
        assert.equal(left, 0);
        assert.equal(guard.getAttribute('data-native-leave-guard-held-value'), 'false', 'Back is the app\'s again');
        cleanup();

        // On the web and Android: no guard
        const web = resultWindow();
        assert.equal(web.element.querySelector('[data-controller="native-leave-guard"]'), null);
        web.cleanup();
    },

    'result: a result that comes a frame after the screen still opens the window by itself': async () => {
        const { panel, dialog, setResult, timers, cleanup } = resultWindow();
        panel.update({}, { screen: 'finished' });
        assert.equal(dialog().open, false);
        setResult({ seconds: 90, limitMs: null, undoLeftMs: 9_500, caption: 'undo', forPictures: false, pictures: false, decided: false });
        await timers.advance(250);
        assert.equal(dialog().open, true);
        cleanup();
    },

    'result: Close is a ✕ named "Close"; "Go to the lounge" at the bottom only while the lounge shows, it closes and goes there': async () => {
        const { panel, dialog, setResult, timers, cleanup, lent } = resultWindow();
        const lounge = mountElement('lounge');
        const card = document.createElement('section');
        card.className = 'compete-lounge';
        card.hidden = true;
        lounge.append(card);
        let scrolled = 0;
        // Only once the lent parts are back on the page above the lounge - else they push it away again
        card.scrollIntoView = () => {
            scrolled++;
            assert.ok(LENT.every((name) => lent[name].parentElement === PAGE()), 'scrolled after the lent parts went home');
        };

        setResult({ seconds: 90, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        await timers.advance(250);
        assert.equal(dialog().open, true);
        const close = dialog().querySelector('.compete-window__close');
        assert.equal(text(close), '✕');
        assert.equal(close.getAttribute('aria-label'), 'Close');
        const foot = dialog().querySelector('.compete-window__foot');
        assert.equal(foot.hidden, true, 'a closed lounge: no way to it');

        // Shown, but this person may not be in: taken out / banned (or still solving) - no way to it
        card.hidden = false;
        card.setAttribute('data-lounge-out', 'taken_out');
        await timers.advance(250);
        assert.equal(foot.hidden, true, 'taken out or banned: no "Go to the lounge"');
        card.setAttribute('data-lounge-out', 'still_solving');
        await timers.advance(250);
        assert.equal(foot.hidden, true, 'still solving (a partner\'s round): none either');

        card.setAttribute('data-lounge-out', '');
        await timers.advance(250);
        assert.equal(foot.hidden, false);
        const go = foot.querySelector('.compete-window__to-lounge');
        assert.equal(text(go), 'Go to the lounge');
        await timers.advance(OPEN_GUARD_MS);
        go.click();
        assert.equal(dialog().open, false, 'the window closes');
        // A browser fires the dialog's `close` after close() returns
        await new Promise((resolve) => { setTimeout(resolve, 0); });
        assert.equal(scrolled, 1, 'and the lounge comes into view');
        cleanup();
    },

    'result: "Join the talk" only once done, past the guards and while the lounge offers the microphone; else "Go to the lounge" alone as before': async () => {
        const { panel, dialog, setResult, timers, cleanup } = resultWindow();
        const card = loungeCard();
        // Just tapped: the page's undo guard (the Finished tap's own click) still runs
        const tapped = (guardMs) => ({ seconds: 90, limitMs: null, undoLeftMs: 9_000, undoGuardLeftMs: guardMs, caption: 'undo', forPictures: false, pictures: false, decided: false });
        setResult(tapped(1_200));
        panel.update({}, { screen: 'finished' });
        assert.equal(dialog().open, true);
        const foot = dialog().querySelector('.compete-window__foot');
        const join = foot.querySelector('.compete-window__join-talk');
        const go = foot.querySelector('.compete-window__to-lounge');
        assert.deepEqual([...foot.children], [join, go], '"Join the talk" above "Go to the lounge"');
        assert.equal(text(join), 'Join the talk');
        assert.equal(join.querySelector('.bi-mic-fill').getAttribute('aria-hidden'), 'true');

        // The lounge lets them in, the microphone not (yet): the foot exactly as before part F
        await timers.advance(250);
        assert.deepEqual([foot.hidden, join.hidden, go.className], [false, true, 'btn btn-primary btn-lg w-100 compete-window__to-lounge']);

        // The lounge offers it - but a tap now could still be the Finished one: the undo guard and the window's own
        card.setAttribute(TALK_ATTRIBUTE, '1');
        await timers.advance(250);
        assert.equal(join.hidden, true, 'never under the undo guard');
        setResult(tapped(0));
        await timers.advance(250);
        assert.equal(timers.now() < OPEN_GUARD_MS, true);
        assert.equal(join.hidden, true, 'never in the window\'s first moment after it opened by itself');
        await timers.advance(OPEN_GUARD_MS);
        assert.equal(join.hidden, false, 'past both guards: shown, while the undo still runs');
        assert.equal(join.disabled, true, 'it took the place "Go to the lounge" had: no tap yet, and it shows so');
        await timers.advance(OPEN_GUARD_MS);
        assert.equal(join.disabled, false);
        assert.equal(go.className, 'btn btn-outline-primary btn-lg w-100 compete-window__to-lounge', 'one solid button: "Go to the lounge" second');
        assert.equal(text(dialog().querySelector('.compete-window__undo')), 'I tapped by mistake (9)', 'the undo untouched');

        // The lounge says no more (Hands only, a table, video down, speaking already): "Go to the lounge" alone again
        card.setAttribute(TALK_ATTRIBUTE, '');
        await timers.advance(250);
        assert.deepEqual([join.hidden, go.className], [true, 'btn btn-primary btn-lg w-100 compete-window__to-lounge']);

        // Not let in (solving again by a partner, taken out): neither, whatever the microphone said last
        card.setAttribute(TALK_ATTRIBUTE, '1');
        card.setAttribute('data-lounge-out', 'still_solving');
        await timers.advance(250);
        assert.deepEqual([foot.hidden, join.hidden], [true, true]);
        cleanup();

        // Opened again by "My result" while the page's undo guard runs (a reload right after Done): still not
        const again = resultWindow();
        const offered = loungeCard();
        offered.setAttribute(TALK_ATTRIBUTE, '1');
        again.setResult({ seconds: 90, limitMs: null, undoLeftMs: 9_500, undoGuardLeftMs: 900, caption: 'undo', forPictures: false, pictures: false, decided: false });
        again.panel.update({}, { screen: 'after' });
        again.element.querySelector('.compete-result-entry__open').click();
        assert.equal(again.dialog().open, true);
        assert.equal(again.dialog().querySelector('.compete-window__join-talk').hidden, true);
        again.cleanup();

        // Still solving: no result, no window, nothing to tap
        const solving = resultWindow();
        loungeCard().setAttribute(TALK_ATTRIBUTE, '1');
        solving.panel.update({}, { screen: 'finished' });
        await solving.timers.advance(OPEN_GUARD_MS + 250);
        assert.equal(solving.dialog().open, false);
        solving.cleanup();
    },

    'result: "Join the talk" that comes late, where "Go to the lounge" stood, takes no tap at first - a tap aimed at the lounge never opens a microphone': async () => {
        const { panel, dialog, setResult, timers, calls, cleanup } = resultWindow();
        const card = loungeCard();
        const asked = [];
        card.addEventListener(TALK_EVENT, (event) => asked.push(event.type));
        setResult({ seconds: 90, limitMs: null, undoLeftMs: 0, undoGuardLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        await timers.advance(OPEN_GUARD_MS * 3);
        const join = dialog().querySelector('.compete-window__join-talk');
        assert.equal(join.hidden, true, '"Go to the lounge" alone a while (the hall not joined yet)');

        // The lounge's video joins: the row comes now, under a finger on its way to "Go to the lounge"
        card.setAttribute(TALK_ATTRIBUTE, '1');
        await timers.advance(250);
        assert.deepEqual([join.hidden, join.disabled], [false, true]);
        join.disabled = false;
        join.click();
        assert.deepEqual([asked.length, calls.unlockSound, dialog().open], [0, 0, true], 'even a tap that got through does nothing');
        await timers.advance(OPEN_GUARD_MS);
        assert.equal(join.disabled, false);
        join.click();
        assert.deepEqual(asked, [TALK_EVENT]);
        cleanup();
    },

    'result: "Join the talk" asks the lounge for the microphone inside the tap, unlocks the sound and goes to the lounge; "Go to the lounge" asks nothing': async () => {
        const { panel, dialog, setResult, timers, calls, cleanup } = resultWindow();
        const card = loungeCard();
        card.setAttribute(TALK_ATTRIBUTE, '1');
        const asked = [];
        card.addEventListener(TALK_EVENT, (event) => asked.push(event.type));
        let scrolled = 0;
        card.scrollIntoView = () => scrolled++;
        const done = (guardMs) => ({ seconds: 90, limitMs: null, undoLeftMs: 0, undoGuardLeftMs: guardMs, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        setResult(done(0));
        panel.update({}, { screen: 'finished' });
        const join = () => dialog().querySelector('.compete-window__join-talk');

        // The finger of the Finished tap: its click lands on nothing
        join().click();
        assert.deepEqual([asked.length, calls.unlockSound, dialog().open], [0, 0, true]);
        await timers.advance(OPEN_GUARD_MS);
        assert.equal(join().hidden, false);
        await timers.advance(OPEN_GUARD_MS);

        // The page's guard came back between two ticks (a second Done of a partner's device): the tap does nothing
        setResult(done(800));
        join().click();
        assert.deepEqual([asked.length, dialog().open], [0, true], 'never a microphone for a tap the guard holds');
        setResult(done(0));
        await timers.advance(250);

        join().click();
        assert.deepEqual(asked, [TALK_EVENT], 'the lounge asked once, inside the tap');
        assert.equal(calls.unlockSound, 1, 'the sound unlocked in the same tap (iOS)');
        assert.equal(dialog().open, false, 'the window closes');
        await new Promise((resolve) => { setTimeout(resolve, 0); });
        assert.equal(scrolled, 1, 'and the lounge comes into view');

        // "Go to the lounge" beside it: the lounge, no microphone
        document.querySelector('.compete-result-entry__open').click();
        await timers.advance(250);
        dialog().querySelector('.compete-window__to-lounge').click();
        assert.deepEqual([asked.length, calls.unlockSound, dialog().open], [1, 1, false]);
        cleanup();

        // The two names are the lounge's own (lounge_panel.js, a chunk the window does not import)
        const lounge = readFileSync(new URL('../assets/online/lounge_panel.js', import.meta.url), 'utf8');
        assert.match(lounge, new RegExp(`export const TALK_ATTRIBUTE = '${escape(TALK_ATTRIBUTE)}';`));
        assert.match(lounge, new RegExp(`export const TALK_EVENT = '${escape(TALK_EVENT)}';`));
    },

    'result: the window never covers the studio - closed when it comes, not opened by itself, "My result" back after it': async () => {
        const { element, panel, dialog, setResult, setStudio, timers, cleanup } = resultWindow();
        const entry = element.querySelector('.compete-result-entry');
        setResult({ seconds: 90, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        assert.equal(dialog().open, true);

        // The invitation: out of its way once, the person may open the window over it
        setStudio('offer');
        await timers.advance(250);
        assert.deepEqual([dialog().open, entry.hidden], [false, false]);
        entry.querySelector('button').click();
        await timers.advance(250);
        assert.equal(dialog().open, true);

        // On air: nothing over the controls
        setStudio('on');
        await timers.advance(250);
        assert.deepEqual([dialog().open, entry.hidden], [false, true]);
        entry.querySelector('button').click();
        assert.equal(dialog().open, false);

        setStudio(null);
        await timers.advance(500);
        assert.deepEqual([dialog().open, entry.hidden], [false, false], 'not opened by itself afterwards');
        cleanup();

        // The finish while "Go back to the studio" is on screen
        const reloaded = resultWindow();
        reloaded.setStudio('offer');
        reloaded.setResult({ seconds: 90, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        reloaded.panel.update({}, { screen: 'finished' });
        await reloaded.timers.advance(250);
        assert.equal(reloaded.dialog().open, false);
        reloaded.cleanup();
    },

    'result: nothing without a time; the window is not on time-up (the pieces question stays as it is)': async () => {
        const { panel, element, dialog, setResult, cleanup } = resultWindow();
        setResult(null);
        panel.update({}, { screen: 'finished' });
        assert.equal(dialog().open, false);
        assert.equal(element.querySelector('.compete-result-entry').hidden, true);
        cleanup();
        assert.equal(createResultPanel().screens.includes('timeup'), false);
        assert.equal(createResultPanel().screens.includes('running'), false);
    },

    'review 1: no getUserMedia at all - both microphone buttons are back at once, saying why': async () => {
        const timers = fakeTimers();
        const media = fakeMedia();
        let element = mountElement('settings');
        let panel = createSettingsPanel({
            storage: memoryStorage(),
            mic: (options) => openMicLevel({ ...options, getUserMedia: null, AudioContext: media.AudioContext, timers }),
        });
        let { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        element.querySelector('.compete-settings__mic-button').click();
        assert.equal(text(element.querySelector('.compete-settings__mic-button')), 'Test my microphone');
        assert.equal(element.querySelector('.compete-level').hidden, true);
        assert.match(text(element), /could not be opened/);
        panel.unmount();
        element.remove();

        element = mountElement('practice');
        panel = createPracticePanel({
            timers,
            mic: (options) => openMicLevel({ ...options, durationMs: null, getUserMedia: null, AudioContext: media.AudioContext, timers }),
        });
        ({ context } = contextFor('en', 'practice', { clock: { serverNow: () => timers.now() }, context: { practice: () => ({ startedAtMs: 0, finishMs: null }) } }));
        panel.mount(element, context);
        await timers.advance(61_000);
        const micButton = element.querySelector('.compete-practice-lounge__mic');
        micButton.click();
        assert.equal(text(micButton), 'Turn my microphone on');
        assert.equal(micButton.getAttribute('aria-pressed'), 'false');
        assert.match(text(element), /could not be opened/);
        panel.unmount();
        element.remove();
    },

    'review 2: the page hidden or left closes the microphone (the test and the lounge); a tap opens it again': async () => {
        const timers = fakeTimers();
        const setVisibility = (state) => Object.defineProperty(document, 'visibilityState', { value: state, configurable: true });

        try {
            const media = fakeMedia();
            let element = mountElement('settings');
            let panel = createSettingsPanel({
                storage: memoryStorage(),
                mic: (options) => openMicLevel({ ...options, getUserMedia: media.getUserMedia, AudioContext: media.AudioContext, timers }),
            });
            let { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
            panel.mount(element, context);
            panel.update({}, { screen: 'checklist' });
            const button = element.querySelector('.compete-settings__mic-button');
            button.click();
            await flush();
            setVisibility('visible');
            document.dispatchEvent(new window.Event('visibilitychange'));
            assert.equal(media.stopped, 0, 'shown again is no reason');
            setVisibility('hidden');
            document.dispatchEvent(new window.Event('visibilitychange'));
            assert.equal(media.stopped, 1);
            assert.equal(media.closed, 1);
            assert.equal(text(button), 'Test my microphone');
            setVisibility('visible');
            button.click();
            await flush();
            assert.equal(media.asked, 2, 'a tap opens it again');
            panel.unmount();
            element.remove();

            const lounge = fakeMedia();
            element = mountElement('practice');
            panel = createPracticePanel({
                timers,
                mic: (options) => openMicLevel({ ...options, durationMs: null, getUserMedia: lounge.getUserMedia, AudioContext: lounge.AudioContext, timers }),
            });
            ({ context } = contextFor('en', 'practice', { clock: { serverNow: () => timers.now() }, context: { practice: () => ({ startedAtMs: 0, finishMs: null }) } }));
            panel.mount(element, context);
            await timers.advance(61_000);
            const micButton = element.querySelector('.compete-practice-lounge__mic');
            micButton.click();
            await flush();
            window.dispatchEvent(new window.Event('pagehide'));
            assert.equal(lounge.stopped, 1);
            assert.equal(lounge.closed, 1);
            assert.equal(text(micButton), 'Turn my microphone on');
            panel.unmount();
            element.remove();
        } finally {
            setVisibility('visible');
        }
    },

    'review 3: a late close event of a window that went never touches the new one': async () => {
        const { element, panel, dialog, setResult, lent, context, cleanup } = resultWindow();
        setResult({ seconds: 300, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        const old = dialog();
        assert.equal(old.open, true);

        // In one task: gone, back, open again - then the old dialog's close event arrives
        panel.unmount();
        panel.mount(element, context);
        panel.update({}, { screen: 'finished' });
        const fresh = dialog();
        assert.notEqual(fresh, old);
        assert.equal(fresh.open, true);
        old.dispatchEvent(new window.Event('close'));

        assert.equal(fresh.open, true);
        assert.equal(element.querySelector('.compete-window-backdrop').hidden, false);
        assert.equal(element.querySelector('.compete-result-entry').hidden, true);
        for (const name of LENT) {
            assert.equal(lent[name].parentElement.classList.contains('compete-window__slot'), true, `${name} stays in the open window`);
        }
        cleanup();
    },

    'review 4: Escape closes the window with the focus anywhere - only while it is the topmost dialog': async () => {
        const { panel, dialog, setResult, timers, cleanup } = resultWindow();
        setResult({ seconds: 300, limitMs: null, undoLeftMs: 0, caption: 'recorded', forPictures: false, pictures: false, decided: false });
        panel.update({}, { screen: 'finished' });
        await timers.advance(OPEN_GUARD_MS);

        // Another sheet opened over it (the messages): Escape is that one's
        const sheet = document.createElement('dialog');
        sheet.setAttribute('open', '');
        PAGE().append(sheet);
        document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        assert.equal(dialog().open, true);
        sheet.remove();

        document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        assert.equal(dialog().open, true);
        document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        assert.equal(dialog().open, false);
        cleanup();
    },

    'review 5: a browser that throws on reading localStorage breaks no panel': async () => {
        const before = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
        Object.defineProperty(globalThis, 'localStorage', {
            configurable: true,
            get() {
                throw new window.DOMException('The operation is insecure.', 'SecurityError');
            },
        });

        try {
            assert.equal(deviceStorage(), null);
            assert.doesNotThrow(() => createSettingsPanel());
            assert.doesNotThrow(() => createBoardPanel());
            assert.doesNotThrow(() => createMessagesPanel());
            assert.equal(settingOn(deviceStorage(), 'liveResults'), true, 'the default');
        } finally {
            if (before === undefined) {
                delete globalThis.localStorage;
            } else {
                Object.defineProperty(globalThis, 'localStorage', before);
            }
        }
    },

    'review 6: no AudioContext - no bar, and an open microphone is "works", never "we heard nothing"': async () => {
        const timers = fakeTimers();
        const media = fakeMedia();
        const element = mountElement('settings');
        const panel = createSettingsPanel({
            storage: memoryStorage(),
            mic: (options) => openMicLevel({ ...options, getUserMedia: media.getUserMedia, AudioContext: null, timers }),
        });
        const { context } = contextFor('en', 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
        panel.mount(element, context);
        panel.update({}, { screen: 'checklist' });
        element.querySelector('.compete-settings__mic-button').click();
        await flush();
        assert.equal(media.asked, 1);
        await timers.advance(1_000);
        assert.equal(element.querySelector('.compete-level').hidden, true, 'no empty bar');
        await timers.advance(MIC_TEST_MS);
        assert.equal(media.stopped, 1);
        assert.match(text(element), /Your microphone works/);
        assert.doesNotMatch(text(element), /We heard nothing/);
        panel.unmount();
        element.remove();
    },

    'a host\'s notice never covers the window\'s Close and time: it moves to the bottom while the window is open (compete.scss)': async () => {
        const sass = require('sass');
        const css = sass.compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const block = (selector) => {
            const at = css.indexOf(`${selector} {`);
            assert.notEqual(at, -1, `no rule ${selector}`);

            return css.slice(at, css.indexOf('}', at));
        };
        const zIndex = (selector) => Number(/z-index:\s*(\d+)/.exec(block(selector))?.[1]);

        const moved = block('.compete:has(.compete-window[open]) .compete-messages__notice');
        assert.match(moved, /inset:\s*auto 0 0/, 'at the bottom, not over the window\'s top');
        assert.match(block('.compete:has(.compete-messages__notice:not([hidden])) .compete-window[open]'), /padding-bottom:/, 'the window\'s content scrolls clear of it');
        assert.ok(zIndex('.compete-messages__notice') > zIndex('.compete-window'), 'the notice stays above the window - a host\'s word is never covered');

        // "Go to the lounge" stays on a phone's screen however long the board is
        const foot = block('.compete-window__foot');
        assert.match(foot, /position:\s*sticky/);
        assert.match(foot, /bottom:\s*0/);
        assert.match(foot, /background:/, 'never see-through over the rows');
    },

    'live results fold to their line while the stage shows the results (scene Results or Live) - the look only, never in the window (compete.scss)': async () => {
        const sass = require('sass');
        // Sass writes the attribute without quotes
        const css = sass.compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css
            .replaceAll('[data-scene=results]', '[data-scene="results"]')
            .replaceAll('[data-scene=live]', '[data-scene="live"]');

        for (const scene of ['results', 'live']) {
            const scope = `.compete:has(.compete-live-stage[data-scene="${scene}"]:not([hidden])) .compete-board:not(.is-off):not(.compete-window .compete-board)`;
            const at = css.indexOf(`${scope} .compete-board__rows`);
            assert.notEqual(at, -1, `${scene}: the rows fold`);
            const rule = css.slice(at, css.indexOf('}', at));
            assert.ok(rule.includes(`${scope} .compete-board__switch`), `${scene}: and the switch's button goes with them (no switch turned off for good)`);
            assert.match(rule, /display:\s*none/);
            assert.ok(!rule.includes('.compete-board__line'), `${scene}: the line "2 finished" stays`);
        }
        assert.ok(!/data-scene="?(host|break|wall)/.test(css), 'other scenes keep the page\'s board');

        // The host speaking: no pill over the person's own camera while the stage names the speaker
        const pill = '.compete:has(.compete-live-stage:not([hidden]) .compete-live-stage__caption:not([hidden])) .compete-speak > .compete-voice {';
        const pillAt = css.indexOf(pill);
        assert.notEqual(pillAt, -1, 'the speaking pill gives way to the stage caption');
        assert.match(css.slice(pillAt, css.indexOf('}', pillAt)), /display:\s*none/);
    },

    'dark mode: every heading of the page takes a colour token, outline buttons lose the site\'s white background (compete.scss)': async () => {
        const sass = require('sass');
        const css = sass.compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const rulesOf = (selector) => [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)]
            .filter(([, selectors]) => selectors.split(',').map((one) => one.trim()).includes(selector))
            .map(([, , body]) => body)
            .join(';');

        // Bootstrap's headings carry a grey of their own (#373f50: 1.7:1 on the dark page)
        for (const heading of ['.compete-title', '.compete-board__title', '.compete-settings__title', '.compete-practice-lounge__title', '.compete-window__title', '.compete-messages__title', '.compete-timelapse-video__title', '.compete-winner__title']) {
            assert.match(rulesOf(heading), /color:\s*var\(--compete-text\)/, heading);
        }
        assert.match(rulesOf('.compete-timeup-title'), /color:\s*var\(--compete-bad\)/, '.compete-timeup-title');

        // Every heading inside .compete, with or without a class of ours (.h5 / .h6 in the welcome, a bare one), at one class
        const anyHeading = /\.compete :where\(([^)]*)\)\s*\{([^{}]*)\}/.exec(css);
        assert.ok(anyHeading !== null, 'the rule for every heading inside .compete');
        assert.deepEqual(anyHeading[1].split(',').map((one) => one.trim()), ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', '.h1', '.h2', '.h3', '.h4', '.h5', '.h6']);
        assert.match(anyHeading[2], /color:\s*var\(--compete-text\)/);
        assert.ok(css.indexOf(anyHeading[0]) < css.indexOf('.compete-timeup-title'), 'before the headings with a colour of their own');

        // The sweep: every class of ours on a heading of the page (templates, panels) says its colour itself
        const fs = require('fs');
        const path = require('path');
        const root = new URL('..', import.meta.url).pathname;
        const files = (dir, ending) => fs.readdirSync(dir, { withFileTypes: true }).flatMap((entry) => (entry.isDirectory()
            ? files(path.join(dir, entry.name), ending)
            : entry.name.endsWith(ending) ? [path.join(dir, entry.name)] : []));
        const headingClasses = new Set();
        for (const file of files(path.join(root, 'templates/compete'), '.twig')) {
            for (const [, classes] of fs.readFileSync(file, 'utf8').matchAll(/<h[1-6][^>]*\bclass="([^"]*)"/g)) {
                classes.split(/\s+/).filter((one) => one.startsWith('compete-')).forEach((one) => headingClasses.add(one));
            }
        }
        for (const file of [...files(path.join(root, 'assets/online'), '_panel.js'), path.join(root, 'assets/controllers/compete_controller.js')]) {
            for (const [, classes] of fs.readFileSync(file, 'utf8').matchAll(/\(\s*'h[1-6]'\s*,\s*'([^']*)'/g)) {
                classes.split(/\s+/).filter((one) => one.startsWith('compete-')).forEach((one) => headingClasses.add(one));
            }
        }
        assert.ok(headingClasses.size >= 8, [...headingClasses].join(' '));
        for (const name of headingClasses) {
            assert.match(rulesOf(`.${name}`), /(^|;)\s*color:/, `.${name} relies on Bootstrap's heading grey`);
        }

        // app.scss paints .btn-outline-primary white: in the dark it would be pink on white (2.3:1)
        const dark = css.slice(css.indexOf('@media (prefers-color-scheme: dark)'));
        for (const button of ['.compete .btn-outline-primary', '.compete .btn-outline-danger', '.compete .btn-outline-secondary']) {
            const body = [...dark.matchAll(/([^{}]+)\{([^{}]*)\}/g)]
                .filter(([, selectors]) => selectors.split(',').map((one) => one.trim()).includes(button))
                .map(([, , found]) => found)
                .join(';');
            assert.match(body, /background-color:\s*transparent/, button);
        }
        const inDark = (selector) => [...dark.matchAll(/([^{}]+)\{([^{}]*)\}/g)]
            .filter(([, selectors]) => selectors.split(',').map((one) => one.trim()).includes(selector))
            .map(([, , found]) => found)
            .join(';');
        assert.match(inDark('.compete .form-label'), /color:\s*var\(--compete-text\)/, 'the pieces question\'s label (#373f50 was 1.7:1)');
        assert.match(inDark('.compete .form-text'), /color:\s*var\(--compete-muted\)/, 'help text (#7d879c was 4.45:1)');
        assert.match(inDark('.compete .text-danger'), /color:\s*var\(--compete-bad\)/, 'the site\'s red');

        // And the colours that remain pass AA: the dark outline text on the dark surface and page, white on the hover red
        const luminance = (hex) => {
            const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
        for (const [text, background] of [['#ff8a8b', '#1b2130'], ['#ff8a8b', '#11151d'], ['#ff8c80', '#1b2130'], ['#ffffff', '#c0353b'], ['#c0353b', '#ffffff'], ['#eef1f6', '#1b2130'], ['#b4bccb', '#1b2130'], ['#ff8c80', '#1b2130']]) {
            assert.ok(contrast(text, background) >= 4.5, `${text} on ${background}`);
        }
    },

    'the winner\'s card: every colour a --compete-* token, long words wrap, never wider than the phone (compete.scss)': async () => {
        const sass = require('sass');
        const css = sass.compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const rulesOf = (selector) => [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)]
            .filter(([, selectors]) => selectors.split(',').map((one) => one.trim()).includes(selector))
            .map(([, , body]) => body)
            .join(';');
        const card = rulesOf('.compete-winner');
        assert.match(card, /overflow-wrap:\s*anywhere/, 'a long prize or title wraps');
        assert.match(card, /width:\s*calc\(100% - 2rem\)/, 'never wider than the phone');
        assert.match(card, /background:\s*var\(--compete-surface\)/);
        assert.match(rulesOf('.compete-winner__prizes .btn'), /white-space:\s*normal/, 'a long prize name wraps inside its button');
        for (const part of ['.compete-winner', '.compete-winner__title', '.compete-winner__giveaway', '.compete-winner__by', '.compete-winner__wait', '.compete-winner__apple', '.compete-winner__ask', '.compete-winner__chosen', '.compete-winner__note']) {
            const colours = [...rulesOf(part).matchAll(/(?:^|;)\s*color:\s*([^;]+)/g)].map(([, value]) => value.trim());
            assert.ok(colours.length > 0, `${part} says its colour`);
            colours.forEach((value) => assert.match(value, /^var\(--compete-[a-z-]+\)$/, `${part}: ${value}`));
        }
        assert.match(rulesOf('.compete-winner__note'), /background:\s*var\(--compete-info-bg\)/);
        // The note's info pair passes AA in both looks (light #1d5fa8 on #eaf3ff, dark #8cc4ff on #13253d)
        const luminance = (hex) => {
            const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
        for (const [text, background] of [['#1d5fa8', '#eaf3ff'], ['#8cc4ff', '#13253d'], ['#4b566b', '#ffffff'], ['#b4bccb', '#1b2130']]) {
            assert.ok(contrast(text, background) >= 4.5, `${text} on ${background}`);
        }
    },

    'the panels are registered by their modules': async () => {
        const names = registeredPanels().list().map((panel) => panel.name);

        for (const name of ['settings', 'lobby', 'practice', 'result', 'options']) {
            assert.ok(names.includes(name), name);
        }
    },

    'no % left in any text of these screens, in every locale': async () => {
        for (const locale of LOCALES) {
            const seen = [];
            const check = (where, element) => {
                const words = readable(element);
                seen.push(words);
                assert.doesNotMatch(words, /%/, `${locale} ${where}: ${words}`);
            };

            // "While I puzzle", the microphone's every note
            for (const end of ['done', 'denied', 'failed']) {
                const element = mountElement('settings');
                let finish = null;
                const panel = createSettingsPanel({ storage: memoryStorage(), mic: (options) => {
                    finish = options.onEnd;

                    return { stop() {} };
                } });
                const { context } = contextFor(locale, 'settings', { context: { device: () => ({ look: 'both', sound: true }) } });
                panel.mount(element, context);
                panel.update({}, { screen: 'waiting' });
                check('settings', element);
                element.querySelector('.compete-settings__mic-button').click();
                check('settings listening', element);
                finish(end);
                check(`settings ${end}`, element);
                panel.unmount();
                element.remove();
            }

            // "More options" / "Change my settings" and its sheet
            {
                const element = mountElement('options');
                const panel = createOptionsPanel();
                panel.mount(element, contextFor(locale, 'options').context);

                for (const screen of ['checklist', 'waiting']) {
                    panel.update({}, { screen });
                    check(`options ${screen}`, element);
                    assert.notEqual(text(element.querySelector('.compete-options__open')), '', `${locale} options ${screen}`);
                }

                panel.unmount();
                element.remove();
            }

            // The lobby: one, a few, many - of people, pairs and teams
            for (const unit of ['people', 'pairs', 'teams']) {
                for (const [ready, total] of [[1, 1], [2, 3], [5, 5], [96, 150]]) {
                    const element = mountElement('lobby');
                    const timers = fakeTimers();
                    const panel = createLobbyPanel({ readerOptions: { timers, random: () => 0, now: timers.now } });
                    const { context } = contextFor(locale, 'lobby', { api: { board: async () => ({ kind: 'ok', data: { counts: { total, ready }, unit, rows: [] } }) } });
                    panel.mount(element, context);
                    await timers.advance(0);
                    assert.match(text(element), new RegExp(String(total)), `${locale} lobby ${total} ${unit}`);
                    check(`lobby ${ready}/${total} ${unit}`, element);
                    panel.unmount();
                    element.remove();
                }
            }

            // The practice through its steps, and its bar's "Round 1 starts in N minutes"
            {
                const timers = fakeTimers();
                let practice = { startedAtMs: 10_000, finishMs: null };
                const element = mountElement('practice');
                const panel = createPracticePanel({ timers, mic: () => ({ stop() {} }) });
                const { context } = contextFor(locale, 'practice', { clock: { serverNow: () => timers.now() }, context: { practice: () => practice, undoPractice() {}, endPractice() {} } });
                panel.mount(element, context);
                check('practice 1', element);
                await timers.advance(23_000);
                check('practice 2', element);
                practice = { ...practice, finishMs: timers.now() };
                await timers.advance(250);
                check('practice 3', element);
                await timers.advance(11_000);
                element.querySelector('.compete-practice-lounge__hand').click();
                element.querySelector('.compete-practice-lounge__mic').click();
                check('practice 4', element);
                panel.unmount();
                element.remove();

                for (const minutes of [1, 2, 5, 12]) {
                    const page = panelTexts({}, () => texts[locale].page, { fill: flow.fill, choose: chooseTranslation });
                    const line = page.tc('practice_starts_in', minutes, { round: 'Round 1' });
                    assert.match(line, new RegExp(String(minutes)), `${locale} starts in ${minutes}`);
                    assert.doesNotMatch(line, /%/, `${locale} starts in ${minutes}: ${line}`);
                }
            }

            // The window in every state
            for (const [caption, extra] of [['undo', { undoLeftMs: 7000 }], ['waiting', {}], ['waiting', { forPictures: true }], ['verifying', {}], ['saved', {}], ['saved', { pictures: true }], ['recorded', {}], ['decided', { decided: true }]]) {
                const { element, panel, setResult, share, cleanup } = resultWindow({}, locale);
                share.set({ status: 'running', rows: [{ ids: ['p-own'], state: caption === 'decided' ? 'official' : 'just_now', place: 3, seconds: 754 }] });
                setResult({ seconds: 754, limitMs: null, undoLeftMs: 0, forPictures: false, pictures: false, decided: false, caption, ...extra });
                panel.update({}, { screen: 'finished' });
                check(`result ${caption}`, element);
                cleanup();
            }

            assert.ok(seen.length > 20);
        }
    },
};

function escape(value) {
    return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

// The result window with the board's and the time-lapse's elements beside it, as on the page
// The lounge panel's card as the window reads it (lounge_panel.js draw()): shown, this person let in
function loungeCard() {
    const lounge = mountElement('lounge');
    const card = document.createElement('section');
    card.className = 'compete-lounge';
    card.setAttribute('data-lounge-out', '');
    card.setAttribute(TALK_ATTRIBUTE, '');
    lounge.append(card);

    return card;
}

function resultWindow(attributes = {}, locale = 'en') {
    const timers = fakeTimers();
    const share = createBoardShare();
    const lent = {};
    const element = mountElement('result', attributes);

    for (const name of LENT) {
        lent[name] = mountElement(name);
        lent[name].textContent = `${name} content`;
    }

    // An element of the page after them - the lent ones must come back before it
    const after = document.createElement('p');
    after.className = 'after-panels';
    PAGE().append(after);

    let result = null;
    let studio = null;
    const calls = { undo: 0, unlockSound: 0 };
    const panel = createResultPanel({ timers, now: timers.now, share });
    const { context } = contextFor(locale, 'result', {
        context: {
            result: () => result,
            undo: () => calls.undo++,
            unlockSound: () => calls.unlockSound++,
            studio: () => studio,
        },
    });
    panel.mount(element, context);

    return {
        element,
        panel,
        timers,
        share,
        lent,
        calls,
        context,
        dialog: () => element.querySelector('dialog'),
        setStudio: (next) => {
            studio = next;
        },
        setResult: (next) => {
            result = next;
        },
        cleanup: () => {
            try {
                panel.unmount();
            } catch (e) {
                // unmounted already
            }

            PAGE().replaceChildren();
        },
    };
}

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    PAGE().replaceChildren();

    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
