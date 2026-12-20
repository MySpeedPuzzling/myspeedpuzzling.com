// Runs the "Your time-lapse is ready" panel (assets/online/timelapse_video_panel.js, venue.md §5 "As built: G, pull
// request 2") through its scenarios and prints {scenario: "ok" | error} as JSON - tests/OnlineTimelapseVideoPanelScriptTest.php
// asserts every one is "ok": what an answer looks like, who gets the panel (not a preview, not without the time-lapse),
// the reads (at once, every POLL_MS while it is being made, never after ready or failed, never past POLL_FOR_MS, nothing
// after the screen went), the player with fresh links once on an error, the owner's download and the share switch (its
// answer decides, a failure turns it back and says so). Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import { createTimelapseVideoPanel, POLL_FOR_MS, POLL_MS, videoLook } from '../assets/online/timelapse_video_panel.js';
import { registeredPanels } from '../assets/online/panels.js';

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
        pending: () => tasks.size,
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

function fakeElement(tag) {
    const listeners = {};
    const attributes = {};

    return {
        tagName: tag,
        children: [],
        dataset: {},
        className: '',
        textContent: '',
        checked: false,
        disabled: false,
        setAttribute: (name, value) => { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        fire: (type) => listeners[type]?.(),
        append(...nodes) {
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this.children = [...nodes];
        },
        find(predicate) {
            if (predicate(this)) {
                return this;
            }

            for (const child of this.children) {
                const found = child.find?.(predicate);

                if (found) {
                    return found;
                }
            }

            return null;
        },
    };
}

globalThis.document = { createElement: (tag) => fakeElement(tag) };

const TEXTS = {
    timelapse_video_rendering: 'Your time-lapse is being made',
    timelapse_video_rendering_help: 'It takes a few minutes.',
    timelapse_video_ready: 'Your time-lapse is ready',
    timelapse_video_failed: 'Your time-lapse could not be made.',
    timelapse_video_download: 'Download',
    timelapse_video_share: 'Others can watch it',
    timelapse_video_share_help: 'Shown on the results page.',
    timelapse_video_share_failed: 'Could not save, try again.',
};

const READY = { video: { status: 'ready', watchUrl: 'https://r2.example/v.mp4?sig=1', downloadUrl: 'https://r2.example/v.mp4?sig=2&attachment', shared: false, pageUrl: '/en/time-lapse/1', durationMs: 4_000 } };
const RENDERING = { video: { status: 'rendering', watchUrl: null, downloadUrl: null, shared: false, pageUrl: null, durationMs: null } };
const FAILED = { video: { status: 'failed', watchUrl: null, downloadUrl: null, shared: false, pageUrl: null, durationMs: null } };
const STATE = { participant: { timelapseOffered: true, timelapse: true } };

function setUp({ answers = [READY], preview = false, timers = fakeTimers() } = {}) {
    const element = fakeElement('div');
    const reads = [];
    const notes = [];
    const queue = [...answers];
    const panel = createTimelapseVideoPanel({ schedule: timers.set, cancel: timers.clear, now: timers.now });
    const api = {
        timelapseVideo: async (body = null) => {
            reads.push(body);
            const next = queue.length > 1 ? queue.shift() : queue[0];

            if (next instanceof Error) {
                throw next;
            }

            return typeof next === 'function' ? next(body) : { kind: 'ok', data: next };
        },
    };
    panel.mount(element, { api, preview, t: (key) => TEXTS[key] ?? key, notify: (message, level) => notes.push([message, level]) });

    return { panel, element, reads, notes, timers };
}

const title = (element) => element.find((node) => node.className === 'compete-timelapse-video__title')?.textContent ?? null;
const videoOf = (element) => element.find((node) => node.tagName === 'video');
const switchOf = (element) => element.find((node) => node.tagName === 'input');

// ---- scenarios

const scenarios = {
    'an answer is nothing, being made, ready (with a link) or failed': () => {
        assert.equal(videoLook(null).look, 'none');
        assert.equal(videoLook({ video: null }).look, 'none');
        assert.equal(videoLook(RENDERING).look, 'rendering');
        assert.equal(videoLook({ video: { ...READY.video, watchUrl: '' } }).look, 'rendering', 'ready without a link is not playable yet');
        assert.equal(videoLook(READY).look, 'ready');
        assert.equal(videoLook(FAILED).look, 'failed');
    },

    'registered with the panels seam on the screens after Done': () => {
        const panel = registeredPanels().list().find((p) => p.name === 'timelapse_video');
        assert.ok(panel);
        assert.deepEqual([...panel.screens], ['finished', 'timeup', 'after']);
    },

    'nobody without the time-lapse and no organiser preview asks for anything': async () => {
        for (const [state, preview] of [
            [{ participant: { timelapseOffered: false, timelapse: true } }, false],
            [{ participant: { timelapseOffered: true, timelapse: false } }, false],
            [STATE, true],
            [{}, false],
        ]) {
            const { panel, element, reads, timers } = setUp({ preview });
            panel.update(state);
            await timers.advance(POLL_MS * 3);
            assert.equal(reads.length, 0);
            assert.equal(element.children.length, 0);
        }
    },

    'being made: asked again every POLL_MS until ready, then never again': async () => {
        const { panel, element, reads, timers } = setUp({ answers: [RENDERING, RENDERING, READY] });
        panel.update(STATE);
        await flush();
        assert.equal(reads.length, 1);
        assert.equal(title(element), TEXTS.timelapse_video_rendering);
        const drawn = element.children[0];

        // A state push meanwhile asks nothing more
        panel.update(STATE);
        await timers.advance(POLL_MS - 1);
        assert.equal(reads.length, 1);
        await timers.advance(1);
        assert.equal(reads.length, 2);
        assert.equal(element.children[0], drawn, 'the same look is not drawn again');

        await timers.advance(POLL_MS);
        assert.equal(reads.length, 3);
        assert.equal(title(element), TEXTS.timelapse_video_ready);
        assert.equal(videoOf(element).src, READY.video.watchUrl);
        assert.equal(videoOf(element).playsInline, true);
        const download = element.find((node) => node.tagName === 'a');
        assert.equal(download.href, READY.video.downloadUrl);
        assert.equal(download.textContent, TEXTS.timelapse_video_download);
        assert.equal(switchOf(element).checked, false, 'others may watch only once the owner says so');

        await timers.advance(POLL_MS * 10);
        assert.equal(reads.length, 3);
        assert.equal(timers.pending(), 0);
    },

    'a failed video is said once and not asked again': async () => {
        const { panel, element, reads, timers } = setUp({ answers: [FAILED] });
        panel.update(STATE);
        await timers.advance(POLL_MS * 5);
        assert.equal(reads.length, 1);
        assert.equal(title(element), TEXTS.timelapse_video_failed);
        assert.equal(videoOf(element), null);
    },

    'nothing yet or no answer: asked for at most POLL_FOR_MS': async () => {
        const { panel, element, reads, timers } = setUp({ answers: [{ video: null }] });
        panel.update(STATE);
        await flush();
        await timers.advance(POLL_FOR_MS + POLL_MS * 3);
        assert.equal(reads.length, Math.floor(POLL_FOR_MS / POLL_MS) + 1);
        assert.equal(element.children.length, 0);
        assert.equal(timers.pending(), 0);

        const offline = setUp({ answers: [new Error('offline'), READY] });
        offline.panel.update(STATE);
        await flush();
        await offline.timers.advance(POLL_MS);
        assert.equal(offline.reads.length, 2, 'a failed read is tried again');
        assert.equal(title(offline.element), TEXTS.timelapse_video_ready);
    },

    'a video whose link ran out asks for fresh links once': async () => {
        const fresh = { video: { ...READY.video, watchUrl: 'https://r2.example/v.mp4?sig=fresh' } };
        const { panel, element, reads } = setUp({ answers: [READY, fresh] });
        panel.update(STATE);
        await flush();
        videoOf(element).fire('error');
        await flush();
        assert.equal(reads.length, 2);
        assert.equal(videoOf(element).src, fresh.video.watchUrl);

        videoOf(element).fire('error');
        await flush();
        assert.equal(reads.length, 2, 'only once');
    },

    'the share switch: the answer decides, a failure turns it back and says so': async () => {
        const { panel, element, reads, notes } = setUp({
            answers: [READY, (body) => ({ kind: 'ok', data: { video: { ...READY.video, shared: body.shared } } }), new Error('offline')],
        });
        panel.update(STATE);
        await flush();
        const input = switchOf(element);
        input.checked = true;
        input.fire('change');
        assert.equal(input.disabled, true);
        await flush();
        assert.deepEqual(reads[1], { shared: true });
        assert.equal(input.checked, true);
        assert.equal(input.disabled, false);
        assert.equal(notes.length, 0);

        input.checked = false;
        input.fire('change');
        await flush();
        assert.deepEqual(reads[2], { shared: false });
        assert.equal(input.checked, true, 'not saved = as it was');
        assert.deepEqual(notes, [[TEXTS.timelapse_video_share_failed, 'warning']]);
    },

    'a screen that went keeps no timer and draws nothing late': async () => {
        let release;
        const late = new Promise((resolve) => { release = resolve; });
        const { panel, element, timers } = setUp({ answers: [RENDERING] });
        panel.update(STATE);
        await flush();
        assert.equal(timers.pending(), 1);
        panel.unmount();
        assert.equal(timers.pending(), 0);
        assert.equal(element.children.length, 0);

        const slow = setUp({ answers: [() => late.then(() => ({ kind: 'ok', data: READY }))] });
        slow.panel.update(STATE);
        slow.panel.unmount();
        release();
        await flush();
        assert.equal(slow.element.children.length, 0);
        assert.equal(slow.timers.pending(), 0);
    },
};

scenarios['beside the page\'s own video: a shorter poll, its own switch id'] = async () => {
    const timers = fakeTimers();
    const element = fakeElement('div');
    const reads = [];
    const panel = createTimelapseVideoPanel({ schedule: timers.set, cancel: timers.clear, now: timers.now, pollForMs: 0, shareId: 'share-solo' });
    const answers = [RENDERING, READY];
    panel.mount(element, { preview: false, t: (key) => key, notify: () => {}, api: { timelapseVideo: async () => ({ kind: 'ok', data: answers[reads.push(1) - 1] }) } });
    panel.update(STATE);
    await flush();
    assert.equal(timers.pending(), 0, 'a round over for long: asked once');
    panel.look = null;
    panel.update(STATE);
    await flush();
    assert.equal(switchOf(element).id, 'share-solo');
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results));
