// "The host stays on air" (docs/features/online-competitions/venue-parts.md §3 "As built: the host stays on air"), for
// tests/OnlineOnAirGuardScriptTest.php: the real Turbo and assets/online/on_air_guard.js in jsdom - a link, a form, Back,
// a closing tab, the page's own tools in a new tab, the apps' Back and `_blank` links - plus the pure parts around it:
// the "Go back on air" memory, the connection's quality, the call's keys and the page's own question.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const page = (title) => `<!DOCTYPE html><html><head><title>${title}</title></head><body>
    <nav data-on-air-new-tab><a id="self" href="/stage?day=1" aria-current="page">Stage</a><a id="crumb" href="/event">Event</a><a id="tab" href="/studio" target="_self">Studio</a><a id="jump" href="#slides">Slides</a></nav>
    <a id="link" href="/elsewhere">Elsewhere</a>
    <a id="blank" href="/stage" target="_blank">Stage</a>
    <a id="away" href="https://other.test/x" target="_blank">Other site</a>
    <form id="form" action="/save" method="post"><button>Save</button></form>
    <div id="guard" data-native-leave-guard-held-value="false"></div></body></html>`;
const { window } = new JSDOM(page('Stage'), { url: 'https://msp.test/stage', pretendToBeVisual: true });

for (const key of Object.getOwnPropertyNames(window)) {
    if (!(key in globalThis)) {
        globalThis[key] = window[key];
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData', 'AbortController', 'AbortSignal', 'URL']) {
    globalThis[key] = window[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
    globalThis[key] = window[key].bind(window);
}
window.scrollTo = () => {};
globalThis.scrollTo = () => {};
globalThis.window = window;
globalThis.document = window.document;

process.on('unhandledRejection', (error) => {
    if (error?.message !== 'Failed to fetch') {
        throw error;
    }
});

// The server: every page it was asked for, the title of the last answer
const server = { visited: [], posted: [], answered: null, offline: false };
globalThis.fetch = window.fetch = async (url, options = {}) => {
    const to = new URL(String(url.url ?? url));
    await new Promise((resolve) => { setTimeout(resolve, 10); });

    // Offline: no answer at all
    if (server.offline) {
        throw new TypeError('Failed to fetch');
    }

    const post = (options.method ?? 'GET').toUpperCase() === 'POST';
    (post ? server.posted : server.visited).push(to.pathname);
    server.answered = post ? 'Saved' : 'Elsewhere';
    const response = new Response(page(server.answered), { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });

    if (post) {
        Object.defineProperties(response, { redirected: { value: true }, url: { value: 'https://msp.test/saved' } });
    }

    return response;
};

const { OnAirGuard } = await import('../assets/online/on_air_guard.js');
await import(pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/turbo/package.json')), 'dist/turbo.es2017-esm.js')).href);
const { comeBack, forget, KEPT_MS, MEMORY_KEY, recall, remember } = await import('../assets/online/stage_memory.js');
const { ConnectionQuality, RECOVER_MS, SCORE_FRESH_MS } = await import('../assets/online/connection_quality.js');
const { callShortcut, shortcutLabel, typesText } = await import('../assets/online/call_keys.js');
const { askInDialog } = await import('../assets/online/leave_question.js');
const { AUTO_BACK_MS, HostAway, RECHECK_MS } = await import('../assets/online/host_away.js');
const { isMobileDevice } = await import('../assets/online/mobile_device.js');
const { keepRoomForBar, ROOM_PROPERTY } = await import('../assets/online/bar_room.js');

// HostAway around a publisher that only says what the platform does; timers by hand, no real wait
function awayHost({ onAir = true, stopped = true, refuse = null, phone = true, cameraOn = true } = {}) {
    const log = [];
    const clock = { now: 1_000_000, hidden: false, timers: new Map(), next: 1 };
    const publisher = {
        stopped,
        paused: false,
        cameraStoppedByPlatform() { return this.stopped; },
        cameraIsOn() { return cameraOn; },
        // Synchronous: the microphone is dead in the hiding task itself
        pause() { this.paused = true; log.push('pause'); return true; },
        letCameraGo() { log.push('camera gone'); },
        async cameraBack({ fresh }) { log.push(`camera back:${fresh}`); },
        async resume({ freshCamera }) {
            log.push(`resume:${freshCamera}`);

            if (refuse !== null) {
                return { ok: false, error: refuse };
            }

            this.paused = false;

            return { ok: true };
        },
    };
    const away = new HostAway({
        publisher,
        isOnAir: () => onAir,
        isHidden: () => clock.hidden,
        isPhone: () => phone,
        now: () => clock.now,
        setTimer: (fn, ms) => { const id = clock.next++; clock.timers.set(id, { fn, at: clock.now + ms }); return id; },
        clearTimer: (id) => clock.timers.delete(id),
        onAway: () => log.push('away'),
        onBack: () => log.push('back'),
        onNeedsTap: (error) => log.push(`tap:${error}`),
        onCamera: () => log.push('said'),
    });
    const advance = async (ms) => {
        clock.now += ms;

        for (const [id, timer] of [...clock.timers]) {
            if (timer.at <= clock.now) {
                clock.timers.delete(id);
                await timer.fn();
            }
        }
        await pause(0);
    };

    return { away, publisher, clock, log, advance };
}

const pause = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });
// `visit`: a visit is expected - waited for until the server is asked (a loaded CI machine takes more than 60 ms)
const settle = async ({ visit = false } = {}) => {
    await pause(60);

    for (let waited = 0; visit && server.answered === null && waited < 5000; waited += 10) {
        await pause(10);
    }

    for (let waited = 0; server.answered !== null && document.title !== server.answered && waited < 5000; waited += 10) {
        await pause(10);
    }
    await pause(5);
};
const $ = (id) => document.getElementById(id);
const closing = () => !window.dispatchEvent(new window.Event('beforeunload', { cancelable: true }));

let guard = null;
const live = { onAir: true, answer: false, asked: 0, left: 0, stayed: 0 };

// A fresh stage page; `native` = inside the apps. After a Leave the guard holds again when the page is still here: a minute, so
// that a slow machine's answer is never "still here" - a scenario about that wait gives its own short one
async function open({ onAir = true, native = false, leaveWaitMs = 60_000, returnWaitMs = 40 } = {}) {
    await settle();
    guard?.stop();
    document.documentElement.innerHTML = new window.DOMParser().parseFromString(page('Stage'), 'text/html').documentElement.innerHTML;
    window.history.replaceState(window.history.state, '', '/stage');
    Object.assign(server, { visited: [], posted: [], answered: null, offline: false });
    Object.assign(live, { onAir, answer: false, asked: 0, left: 0, stayed: 0 });
    guard = new OnAirGuard({
        win: window,
        isOnAir: () => live.onAir,
        ask: async () => {
            live.asked += 1;

            return live.answer;
        },
        onLeave: () => { live.left += 1; },
        onStay: () => { live.stayed += 1; },
        native,
        nativeGuard: $('guard'),
        newTabLinks: '[data-on-air-new-tab] a[href]',
        leaveWaitMs,
        returnWaitMs,
    });
    await pause(5);
}

// Until `done()` (a loaded machine is slow), at most 5 s
const until = async (done) => {
    for (let waited = 0; !done() && waited < 5000; waited += 10) {
        await pause(10);
    }
    await pause(5);
};

const scenarios = {
    async 'off air: a link goes without a word, nothing held, the links stay as they are'() {
        await open({ onAir: false });
        $('link').click();
        await settle({ visit: true });
        assert.deepEqual([live.asked, document.title, server.visited], [0, 'Elsewhere', ['/elsewhere']]);
        await open({ onAir: false });
        assert.deepEqual([closing(), $('guard').getAttribute('data-native-leave-guard-held-value'), $('crumb').getAttribute('target')], [false, 'false', null]);
    },
    async 'on air, a link: asked; Stay keeps the page and asks nothing of the server; Leave goes off air first, then there'() {
        await open();
        $('link').click();
        await settle();
        assert.deepEqual([live.asked, live.left, document.title, server.visited], [1, 0, 'Stage', []]);
        live.answer = true;
        $('link').click();
        await settle({ visit: true });
        assert.deepEqual([live.asked, live.left, document.title, server.visited], [2, 1, 'Elsewhere', ['/elsewhere']]);
    },
    async 'on air, the page\'s own links open in a new tab on the web, a jump within the page stays; off air again: given back'() {
        await open();
        assert.deepEqual([$('crumb').target, $('tab').target, $('jump').getAttribute('target')], ['_blank', '_blank', null]);
        assert.equal($('self').getAttribute('target'), null, 'the open tab itself never opens a second stage page');
        // Turbo never takes a `_blank` link: no question, nothing asked of the server here
        $('crumb').addEventListener('click', (event) => event.preventDefault(), { once: true });
        $('crumb').click();
        await settle();
        assert.deepEqual([live.asked, server.visited], [0, []]);
        live.onAir = false;
        guard.sync();
        assert.deepEqual([$('crumb').getAttribute('target'), $('tab').getAttribute('target'), $('crumb').hasAttribute('data-on-air-own-target')], [null, '_self', false]);
    },
    async 'on air, a form that would replace the page asks first; Leave sends it'() {
        await open();
        $('form').requestSubmit();
        await settle();
        assert.deepEqual([live.asked, server.posted, document.title], [1, [], 'Stage']);
        live.answer = true;
        $('form').requestSubmit();
        await settle({ visit: true });
        assert.deepEqual([live.asked, live.left, server.posted], [2, 1, ['/save']]);
    },
    async 'closing the tab, a reload: the browser\'s own question while on air only, never after Leave'() {
        await open();
        assert.equal(closing(), true);
        guard.leave();
        assert.deepEqual([closing(), live.left], [false, 1]);
        await open({ onAir: false });
        assert.equal(closing(), false);
    },
    async 'one question at a time: a second click while it is open asks nothing more'() {
        await open();
        let answer = null;
        guard.ask = () => {
            live.asked += 1;

            return new Promise((resolve) => { answer = resolve; });
        };
        $('link').click();
        await pause(5);
        $('link').click();
        await pause(5);
        assert.equal(live.asked, 1);
        answer(false);
        await settle();
        assert.equal(document.title, 'Stage');
    },
    async 'the apps: Back is held while on air; Stay keeps the screen, Leave goes back - off air it goes at once'() {
        await open({ native: true });
        assert.equal($('guard').getAttribute('data-native-leave-guard-held-value'), 'true');
        let went = 0;
        const back = () => $('guard').dispatchEvent(new window.CustomEvent('native-leave-guard:back', { detail: { leave: () => { went += 1; } } }));
        back();
        await pause(5);
        assert.deepEqual([live.asked, went], [1, 0]);
        live.answer = true;
        back();
        await pause(5);
        assert.deepEqual([live.asked, went, live.left], [2, 1, 1]);
        await open({ native: true, onAir: false });
        went = 0;
        back();
        await pause(5);
        assert.deepEqual([live.asked, went], [0, 1]);
    },
    async 'the apps: the own links keep their place (a new tab is the same web view there); a `_blank` link to our site asks, another site does not'() {
        await open({ native: true });
        assert.equal($('crumb').getAttribute('target'), null);
        $('blank').click();
        await settle();
        assert.deepEqual([live.asked, server.visited], [1, []]);
        live.answer = true;
        $('blank').click();
        await settle({ visit: true });
        assert.deepEqual([live.asked, live.left, server.visited], [2, 1, ['/stage']]);
        await open({ native: true });
        $('away').addEventListener('click', (event) => event.preventDefault(), { once: true });
        $('away').click();
        await pause(5);
        assert.equal(live.asked, 0);
    },
    async 'the web\'s Back while on air: the page comes back first, then asks; Stay stays, Leave goes back after all'() {
        await open();
        guard.stop();
        window.history.replaceState({ turbo: { restorationIndex: 3 } }, '', '/stage');
        // The return's wait far away: a stalled runner never turns the return into a second question
        guard = new OnAirGuard({ win: window, isOnAir: () => live.onAir, ask: async () => { live.asked += 1; return live.answer; }, onLeave: () => { live.left += 1; }, native: false, returnWaitMs: 60_000 });
        const went = [];
        const go = window.history.go;
        window.history.go = (delta) => went.push(delta);
        const back = () => window.dispatchEvent(new window.PopStateEvent('popstate', { state: { turbo: { restorationIndex: 2 } } }));

        try {
            back();
            await until(() => live.asked === 1);
            assert.deepEqual([went, live.asked, live.left], [[1], 1, 0], 'forward again to this page, then the question; Stay');
            // The return itself is no new question
            back();
            await pause(20);
            assert.equal(live.asked, 1);
            live.answer = true;
            back();
            await until(() => live.left === 1 && went.length === 3);
            assert.deepEqual([went, live.asked, live.left], [[1, 1, -1], 2, 1]);
        } finally {
            window.history.go = go;
        }
    },
    async 'the web\'s Back: a return the browser never makes does not swallow the next real Back'() {
        await open();
        guard.stop();
        window.history.replaceState({ turbo: { restorationIndex: 3 } }, '', '/stage');
        guard = new OnAirGuard({ win: window, isOnAir: () => live.onAir, ask: async () => { live.asked += 1; return false; }, native: false, returnWaitMs: 30 });
        const go = window.history.go;
        // The browser refuses the step: no popstate of the return ever comes
        window.history.go = () => {};
        const back = () => window.dispatchEvent(new window.PopStateEvent('popstate', { state: { turbo: { restorationIndex: 2 } } }));

        try {
            back();
            await until(() => live.asked === 1);
            await pause(50);
            back();
            await until(() => live.asked === 2);
            assert.equal(live.asked, 2, 'the second Back asks again');
        } finally {
            window.history.go = go;
        }
    },
    async 'a Leave that does not take the page away: a form sent offline holds again at once, a cancelled visit after the wait - asked again, the page told'() {
        // The wait far away: only the form's own failure can hold again here
        await open({ leaveWaitMs: 60_000 });
        live.answer = true;
        server.offline = true;
        $('form').requestSubmit();
        await until(() => live.stayed === 1);
        assert.deepEqual([live.left, live.stayed, guard.leaving, closing(), document.title], [1, 1, false, true, 'Stage']);
        assert.equal($('crumb').target, '_blank', 'the tools in a new tab again');
        assert.equal($('guard').getAttribute('data-native-leave-guard-held-value'), 'true');

        // Turbo cancelled the visit (or never ran it): the page is still here after the wait
        await open({ leaveWaitMs: 30 });
        guard.leave();
        assert.equal(closing(), false, 'on its way: no second question');
        await until(() => live.stayed === 1);
        assert.deepEqual([live.stayed, closing()], [1, true]);

        // A page that went took the wait with it; Rejoin's rearm() ends it too
        await open({ leaveWaitMs: 30 });
        guard.leave();
        guard.rearm();
        await pause(60);
        assert.deepEqual([live.stayed, closing()], [0, true]);
        guard.leave();
        guard.stop();
        await pause(60);
        assert.equal(live.stayed, 0);
        guard = null;
    },
    async 'stop(): every listener gone, Back let go, the links given back'() {
        await open();
        guard.stop();
        assert.deepEqual([closing(), $('guard').getAttribute('data-native-leave-guard-held-value'), $('crumb').getAttribute('target')], [false, 'false', null]);
        $('link').click();
        await settle({ visit: true });
        assert.deepEqual([live.asked, document.title], [0, 'Elsewhere']);
        guard = null;
    },

    async 'a phone hides the page: away when the platform took the camera; a computer behind another tab stays on air, a host off air is never touched'() {
        const computer = awayHost({ stopped: false, phone: false });
        computer.clock.hidden = true;
        assert.equal(computer.away.check(), false);
        assert.deepEqual([computer.log, computer.away.away, computer.away.cameraGone], [[], false, false]);

        const phone = awayHost({ stopped: false });
        phone.clock.hidden = true;
        assert.equal(phone.away.check(), false);
        // The camera mutes a moment later (Android: ~25 frames): the track's mute asks again
        phone.publisher.stopped = true;
        assert.equal(phone.away.check(), true);
        assert.deepEqual([phone.log, phone.away.away], [['pause', 'away'], true]);

        const offAir = awayHost({ onAir: false });
        offAir.clock.hidden = true;
        await offAir.away.check();
        assert.deepEqual(offAir.log, []);

        const shown = awayHost();
        await shown.away.check();
        assert.deepEqual(shown.log, [], 'a muted camera on a page in front is no away');

        // In the hiding task itself: pause and the beat before check() returns, nothing awaited
        const now = awayHost();
        now.clock.hidden = true;
        assert.equal(now.away.check(), true);
        assert.deepEqual(now.log, ['pause', 'away']);

        // A phone whose host has the camera off: nothing tells the page, so a hidden page is away anyway; a computer stays
        for (const [phone, expected] of [[true, ['pause', 'away']], [false, []]]) {
            const voiceOnly = awayHost({ stopped: false, cameraOn: false, phone });
            voiceOnly.clock.hidden = true;
            voiceOnly.away.check();
            assert.deepEqual(voiceOnly.log, expected, phone ? 'phone' : 'computer');
        }
    },

    async 'a tablet hides the page: the microphone goes on, the camera alone is gone - said once, back by itself'() {
        const hides = async (hiddenMs, { givenBack }) => {
            const tablet = awayHost({ phone: false });
            tablet.clock.hidden = true;
            // In the hiding task itself, and once: the camera's mute comes beside the page's own hiding
            assert.equal(tablet.away.check(), true);
            assert.equal(tablet.away.check(), false);
            assert.deepEqual([tablet.log, tablet.away.away, tablet.away.cameraGone], [['camera gone', 'said'], false, true]);
            await tablet.advance(hiddenMs);
            tablet.clock.hidden = false;
            tablet.publisher.stopped = !givenBack;
            tablet.away.shown();
            await tablet.advance(RECHECK_MS);
            assert.deepEqual([tablet.away.cameraGone, tablet.away.needsTap], [false, false], 'never "Go live again": the host was live all the time');

            return tablet.log.slice(2);
        };
        assert.deepEqual(await hides(20_000, { givenBack: true }), ['camera back:true', 'said']);
        assert.deepEqual(await hides(AUTO_BACK_MS, { givenBack: false }), ['camera back:true', 'said']);
        // After the minute the browser would ask the host, and no tap is there to answer
        assert.deepEqual(await hides(AUTO_BACK_MS + 1, { givenBack: false }), ['camera back:false', 'said']);

        // Hidden again before the recheck: still gone, nothing taken
        const flicker = awayHost({ phone: false });
        flicker.clock.hidden = true;
        flicker.away.check();
        flicker.clock.hidden = false;
        flicker.away.shown();
        flicker.clock.hidden = true;
        await flicker.advance(RECHECK_MS);
        assert.deepEqual([flicker.log, flicker.away.cameraGone], [['camera gone', 'said'], true]);
        // "Stop live" meanwhile
        flicker.away.stop();
        assert.equal(flicker.away.cameraGone, false);
    },

    async 'back within the minute: by itself after the recheck, the camera taken again only if still held; hidden again before it - nothing'() {
        const host = awayHost();
        host.clock.hidden = true;
        await host.away.check();
        await host.advance(20_000);
        host.clock.hidden = false;
        host.publisher.stopped = false;
        await host.away.shown();
        await host.advance(RECHECK_MS - 1);
        assert.deepEqual(host.log, ['pause', 'away'], 'never before the recheck');
        await host.advance(1);
        assert.deepEqual([host.log, host.away.away, host.away.needsTap], [['pause', 'away', 'resume:false', 'back'], false, false]);

        const held = awayHost();
        held.clock.hidden = true;
        await held.away.check();
        held.clock.hidden = false;
        await held.away.shown();
        await held.advance(RECHECK_MS);
        assert.deepEqual(held.log.slice(2), ['resume:true', 'back'], 'still muted after the recheck: a new camera');

        const flicker = awayHost();
        flicker.clock.hidden = true;
        await flicker.away.check();
        flicker.clock.hidden = false;
        await flicker.away.shown();
        flicker.clock.hidden = true;
        await flicker.advance(RECHECK_MS);
        assert.deepEqual([flicker.log, flicker.away.away], [['pause', 'away'], true]);
    },

    async 'back after the minute (the iPhone would ask again) or refused: the one "Go back on air" tap, which brings it back'() {
        const late = awayHost();
        late.clock.hidden = true;
        await late.away.check();
        await late.advance(AUTO_BACK_MS + 1);
        late.clock.hidden = false;
        await late.away.shown();
        await late.advance(RECHECK_MS);
        assert.deepEqual([late.log, late.away.needsTap], [['pause', 'away', 'tap:null'], true]);
        assert.equal(await late.away.tap(), true);
        assert.deepEqual([late.log.slice(3), late.away.away, late.away.needsTap], [['resume:true', 'back'], false, false]);

        const refused = awayHost({ refuse: 'camera_denied' });
        refused.clock.hidden = true;
        await refused.away.check();
        refused.clock.hidden = false;
        await refused.away.shown();
        await refused.advance(RECHECK_MS);
        assert.deepEqual([refused.log.slice(2), refused.away.needsTap, refused.away.error], [['resume:true', 'tap:camera_denied'], true, 'camera_denied']);

        refused.away.stop();
        assert.deepEqual([refused.away.away, refused.away.needsTap], [false, false], 'after Leave nothing comes back');
    },

    'room for the bar: its real height from the bottom of the screen, again when it grows or the window turns; none while hidden or after'() {
        const props = new Map();
        const listeners = new Map();
        let resized = null;
        let mutated = null;
        // The iOS bar floats 42 px above the bottom: 120 px high = 162 px of room
        const bar = { hidden: false, isConnected: true, offsetHeight: 120, bottom: '42px' };
        const fake = {
            document: { documentElement: { style: { setProperty: (k, v) => props.set(k, v), removeProperty: (k) => props.delete(k) } } },
            getComputedStyle: (element) => ({ bottom: element.bottom }),
            ResizeObserver: class { constructor(fn) { resized = fn; } observe(element, options) { assert.equal(options?.box, 'border-box', 'its padding over the home indicator counts'); } disconnect() { resized = null; } },
            MutationObserver: class { constructor(fn) { mutated = fn; } observe() {} disconnect() { mutated = null; } },
            addEventListener: (type, fn) => listeners.set(type, fn),
            removeEventListener: (type) => listeners.delete(type),
        };
        const stop = keepRoomForBar(bar, fake);
        assert.equal(props.get(ROOM_PROPERTY), '162px');
        // A weak connection's hint on two lines
        bar.offsetHeight += 18;
        resized();
        assert.equal(props.get(ROOM_PROPERTY), '180px');
        // The web's and Android's bar sit at the bottom (their padding holds the safe area): their height alone
        Object.assign(bar, { offsetHeight: 150.4, bottom: '0px' });
        listeners.get('resize')();
        assert.equal(props.get(ROOM_PROPERTY), '151px');
        bar.bottom = 'auto';
        listeners.get('resize')();
        assert.equal(props.get(ROOM_PROPERTY), '151px');
        bar.hidden = true;
        mutated();
        assert.equal(props.has(ROOM_PROPERTY), false);
        stop();
        assert.deepEqual([props.size, listeners.size, resized, mutated], [0, 0, null, null]);
        assert.equal(typeof keepRoomForBar(null, fake), 'function', 'no bar (no video): nothing to do');
    },

    'a phone, not a touch screen: an iPhone and an Android phone are, an iPad, an Android tablet and a touch laptop are not'() {
        const agents = {
            'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1': true,
            'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36': true,
            // An iPad says it is a Mac (touch or not)
            'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Safari/605.1.15': false,
            'Mozilla/5.0 (Linux; Android 14; SM-X710) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36': false,
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36': false,
        };

        for (const [userAgent, phone] of Object.entries(agents)) {
            assert.equal(isMobileDevice({ userAgent }), phone, userAgent);
        }

        // The browser's own answer wins where it has one (a touch laptop's Chrome: not mobile)
        assert.equal(isMobileDevice({ userAgentData: { mobile: false }, userAgent: 'Android Mobile' }), false);
        assert.equal(isMobileDevice({ userAgentData: { mobile: true }, userAgent: '' }), true);
        assert.equal(isMobileDevice(undefined), false);
    },

    'the memory: this day only, 12 hours at most, forgotten on purpose; blocked storage keeps nothing and breaks nothing'() {
        const store = new Map();
        const storage = { getItem: (key) => store.get(key) ?? null, setItem: (key, value) => store.set(key, value), removeItem: (key) => store.delete(key) };
        assert.equal(recall(storage, 'day-1', 1000), null);
        remember(storage, { day: 'day-1', camera: false, muted: true, hidden: true }, 1000);
        assert.ok(store.has(MEMORY_KEY));
        assert.deepEqual(recall(storage, 'day-1', 2000), { camera: false, muted: true, hidden: true, known: true });
        assert.equal(recall(storage, 'day-2', 2000), null, 'another day');
        assert.equal(recall(storage, 'day-1', 1000 + KEPT_MS + 1), null, 'too old');
        store.set(MEMORY_KEY, '{not json');
        assert.equal(recall(storage, 'day-1', 2000), null);
        remember(storage, { day: 'day-1', camera: true, muted: false, hidden: false }, 1000);
        forget(storage);
        assert.equal(recall(storage, 'day-1', 2000), null);

        const blocked = { getItem: () => { throw new Error('blocked'); }, setItem: () => { throw new Error('blocked'); }, removeItem: () => { throw new Error('blocked'); } };
        remember(blocked, { day: 'day-1', camera: true, muted: false, hidden: false }, 1);
        forget(blocked);
        assert.equal(recall(blocked, 'day-1', 1), null);
    },

    '"Go back on air": as remembered; without a memory but still listed on air the microphone comes back muted; else nothing'() {
        assert.deepEqual(comeBack({ memory: { camera: false, muted: false, hidden: false, known: true }, listedOnAir: true }), { camera: false, muted: false, hidden: false, known: true });
        assert.deepEqual(comeBack({ memory: null, listedOnAir: true }), { camera: true, muted: true, hidden: false, known: false });
        assert.equal(comeBack({ memory: null, listedOnAir: false }), null);
        assert.equal(comeBack(), null);
    },

    'the connection: unknown before anything, poor at once, good again only after a calm while, lost while the socket or the sending is down'() {
        let now = 0;
        const quality = new ConnectionQuality({ now: () => now });
        assert.equal(quality.value(), 'unknown');
        quality.joined();
        assert.equal(quality.value(), 'good');
        quality.score('video', 3);
        assert.equal(quality.value(), 'poor');
        now += 2000;
        quality.score('video', 9);
        assert.equal(quality.value(), 'poor', 'never flickers back at the next good score');
        now += RECOVER_MS;
        quality.score('video', 9);
        assert.equal(quality.value(), 'good');
        quality.score('audio', 2);
        now += SCORE_FRESH_MS + RECOVER_MS + 1;
        assert.equal(quality.value(), 'good', 'an old score is forgotten (a camera turned off sends none)');
        quality.poor();
        assert.equal(quality.value(), 'poor');
        quality.socketState('reconnecting');
        assert.equal(quality.value(), 'lost');
        quality.socketState('connected');
        quality.transport('recv', 'failed');
        assert.notEqual(quality.value(), 'lost', 'receiving is the others\' video, not this page\'s');
        quality.transport('send', 'disconnected');
        assert.equal(quality.value(), 'lost');
        quality.joined();
        assert.equal(quality.value(), 'good', 'a new join starts clean');
        quality.score('video', Number.NaN);
        assert.equal(quality.value(), 'good');
    },

    'the keys: Cmd/Ctrl+D the microphone, Cmd/Ctrl+E the camera - never while typing, never with Alt or Shift, never held'() {
        const button = { tagName: 'BUTTON' };
        assert.equal(callShortcut({ metaKey: true, key: 'd', target: button }), 'microphone');
        assert.equal(callShortcut({ ctrlKey: true, key: 'E', target: button }), 'camera');
        assert.equal(callShortcut({ ctrlKey: true, code: 'KeyD', key: 'ď', target: button }), 'microphone', 'a Czech keyboard');
        assert.equal(callShortcut({ key: 'd', target: button }), null);
        assert.equal(callShortcut({ ctrlKey: true, shiftKey: true, key: 'd', target: button }), null);
        assert.equal(callShortcut({ ctrlKey: true, altKey: true, key: 'e', target: button }), null);
        assert.equal(callShortcut({ ctrlKey: true, key: 'd', repeat: true, target: button }), null);
        assert.equal(callShortcut({ ctrlKey: true, key: 'k', target: button }), null);

        for (const target of [{ tagName: 'INPUT', type: 'text' }, { tagName: 'INPUT' }, { tagName: 'TEXTAREA' }, { tagName: 'SELECT' }, { tagName: 'DIV', isContentEditable: true }]) {
            assert.equal(typesText(target), true);
            assert.equal(callShortcut({ ctrlKey: true, key: 'd', target }), null);
        }

        assert.equal(typesText({ tagName: 'INPUT', type: 'checkbox' }), false);
        assert.equal(shortcutLabel('D', 'MacIntel'), '⌘D');
        assert.equal(shortcutLabel('E', 'Win32'), 'Ctrl+E');
    },

    async 'the page\'s own question: the words set, Escape = Stay, a link\'s question puts the focus on Stay, the bar\'s Leave on Leave'() {
        const focused = [];
        const button = (name) => ({ className: '', onclick: null, focus() { focused.push(name); } });
        const parts = { title: { textContent: '' }, body: { textContent: '' }, stay: button('stay'), leave: button('leave') };
        const dialog = {
            open: false,
            oncancel: null,
            querySelector: (selector) => ({ '[data-leave-title]': parts.title, '[data-leave-body]': parts.body, '[data-leave-stay]': parts.stay, '[data-leave-go]': parts.leave })[selector],
            showModal() { this.open = true; },
            close() { this.open = false; },
        };

        let answer = askInDialog(dialog, { title: 'You\'re on air.', body: 'Leaving this page takes you off air.' });
        assert.deepEqual([parts.title.textContent, parts.body.textContent, parts.stay.className, focused], ['You\'re on air.', 'Leaving this page takes you off air.', 'btn btn-primary', ['stay']]);
        parts.leave.onclick();
        assert.deepEqual([await answer, dialog.open], [true, false]);

        answer = askInDialog(dialog, { title: 'Leave?', body: 'You\'ll go off air.', danger: true });
        assert.deepEqual([parts.leave.className, focused.at(-1)], ['btn btn-danger', 'leave']);
        let prevented = false;
        dialog.oncancel({ preventDefault: () => { prevented = true; } });
        assert.deepEqual([await answer, prevented], [false, true]);

        assert.equal(await askInDialog(null, { title: 'a', body: 'b' }, { confirm: (text) => text === 'a b' }), true, 'no dialog: the browser\'s own');
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error?.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
