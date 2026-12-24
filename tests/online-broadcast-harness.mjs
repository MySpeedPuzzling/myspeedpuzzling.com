// Runs the Broadcast's pure parts (venue-parts.md §3 "As built: B") through their scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineBroadcastScriptTest.php asserts every one is "ok": the overlays
// (assets/online/broadcast_overlays.js: which are on, the clock's words, the strip, the layer drawing only what changed)
// and the program's picture rules (assets/online/broadcast_program.js: a commentator seat placed like a host's camera,
// the speaker's name). No DOM, no waits.

import assert from 'node:assert/strict';
import { clockText, inExtraTime, offAirFrame, OverlayLayer, overlaysOn, STRIP_ROWS, stripRows } from '../assets/online/broadcast_overlays.js';
import { pendingUntilLoaded, programStage, speakerName } from '../assets/online/broadcast_program.js';
import { stageLayout } from '../assets/online/stage_layout.js';
import { seatNames, withSeatNames } from '../assets/online/seat_names.js';
import { SeatPage } from '../assets/online/seat_page.js';
import { parseIdentity } from '../assets/online/realtimekit_session.js';
import { withPeople } from '../assets/online/live_session.js';
import { hostVoices } from '../assets/online/host_voices.js';

function fakeDocument() {
    const doc = {
        createElement(tag) {
            const element = {
                tagName: tag,
                ownerDocument: doc,
                children: [],
                hidden: false,
                dataset: {},
                className: '',
                _text: '',
                fills: 0,
                get textContent() {
                    return this._text + this.children.map((child) => child.textContent).join('');
                },
                set textContent(value) {
                    this._text = String(value);
                    this.children = [];
                    this.fills++;
                },
                append(...nodes) {
                    this.children.push(...nodes);
                },
                replaceChildren(...nodes) {
                    this._text = '';
                    this.children = [...nodes];
                    this.fills++;
                },
            };

            return element;
        },
    };

    return doc;
}

const t = (key) => ({ soon: 'Starting soon', results: 'Results' }[key] ?? key);

const scenarios = {
    'only the overlays switched on, in their order'() {
        assert.deepEqual(overlaysOn(null), []);
        assert.deepEqual(overlaysOn({ soon: true, name: true, clock: false, logo: 'yes' }), ['name', 'soon']);
    },

    'the clock counts down to a start, up while it runs, stays at the end'() {
        assert.equal(clockText(null, 0), null);
        assert.equal(clockText({ status: 'waiting', startedAtMs: null }, 0), null);
        assert.equal(clockText({ status: 'scheduled', startedAtMs: 10_500 }, 0), '-00:00:11');
        assert.equal(clockText({ status: 'running', startedAtMs: 0 }, 75_000), '00:01:15');
        assert.equal(clockText({ status: 'ended', startedAtMs: 0, stoppedAtMs: 3_600_000, endsAtMs: 5_400_000 }, 9_000_000), '01:00:00');
        assert.equal(clockText({ status: 'ended', startedAtMs: 0, stoppedAtMs: null, endsAtMs: 5_400_000 }, 9_000_000), '01:30:00');
    },

    'through the extra time the clock counts on and says so; after it, it stays at its end'() {
        const clock = { status: 'ended', startedAtMs: 0, stoppedAtMs: null, endsAtMs: 3_600_000, extraEndsAtMs: 4_200_000 };
        assert.equal(clockText(clock, 3_900_000), '01:05:00', 'past the limit, people still puzzle');
        assert.equal(inExtraTime(clock, 3_900_000), true);
        assert.equal(clockText(clock, 5_000_000), '01:10:00', 'the extra time over: its end');
        assert.equal(inExtraTime(clock, 5_000_000), false);
        assert.equal(inExtraTime({ ...clock, stoppedAtMs: 3_700_000 }, 3_900_000), false, 'a host ended it');
        assert.equal(clockText({ ...clock, stoppedAtMs: 3_700_000 }, 3_900_000), '01:01:40');
        assert.equal(inExtraTime({ status: 'running', startedAtMs: 0 }, 10), false);
        assert.equal(inExtraTime(null, 10), false);

        const doc = fakeDocument();
        const layer = new OverlayLayer(doc.createElement('div'), (key) => ({ extra_time: 'Extra time' }[key] ?? key));
        layer.draw({ on: ['clock'], live: true, clock: '01:05:00', extraTime: true });
        assert.equal(layer.layer.children.find((part) => part.dataset.overlay === 'clock').textContent, 'Extra time · 01:05:00');
    },

    'the program off air: one calm frame - "Starting soon", or the event\'s name and logo - never what the director left on'() {
        const doc = fakeDocument();
        const layer = doc.createElement('div');
        const overlays = new OverlayLayer(layer, t);
        const rows = [{ place: '1', who: 'Anna', time: '00:41:02' }];
        const offAir = { name: 'Online Test Cup', logo: '/logo.png' };
        const shown = () => layer.children.filter((part) => !part.hidden).map((part) => part.dataset.overlay);
        const frame = () => layer.children.find((part) => part.dataset.overlay === 'off_air');

        // "Starting soon" on: the frame says it (with the event's name), nothing else - not the corner logo either
        overlays.draw({ on: ['name', 'clock', 'results', 'logo', 'soon'], live: false, speaker: 'Anna', clock: '00:00:01', rows, logo: '/logo.png', offAir });
        assert.deepEqual(shown(), ['off_air']);
        assert.deepEqual(frame().children.map((child) => child.className), ['online-broadcast-off-air-soon', 'online-broadcast-off-air-name']);
        assert.equal(frame().children[1].textContent, 'Online Test Cup');

        // "Starting soon" off: the event's logo and name
        overlays.draw({ on: ['logo'], live: false, logo: '/logo.png', offAir });
        assert.deepEqual(shown(), ['off_air']);
        assert.deepEqual(frame().children.map((child) => child.tagName.toLowerCase()), ['img', 'span']);
        assert.equal(frame().children[0].src, '/logo.png');
        overlays.draw({ on: [], live: false, offAir: { name: 'Online Test Cup', logo: null } });
        assert.deepEqual(frame().children.map((child) => child.className), ['online-broadcast-off-air-name']);

        // On air again: the frame goes, the overlays come back
        overlays.draw({ on: ['clock', 'soon'], live: true, clock: '00:00:02', offAir });
        assert.deepEqual(shown().sort(), ['clock', 'soon']);

        // The director's preview passes no facts: off air stays as it was (the logo alone)
        assert.equal(offAirFrame({ live: false, wanted: ['soon'], offAir: null, soon: 'Soon' }), null);
        assert.equal(offAirFrame({ live: true, wanted: ['soon'], offAir, soon: 'Soon' }), null);
        assert.deepEqual(offAirFrame({ live: false, wanted: ['soon', 'logo'], offAir, soon: 'Soon' }), { soon: 'Soon', name: 'Online Test Cup', logo: null });
    },

    'a slide on the program: an empty alt, hidden until its picture loaded - never a broken picture or its words'() {
        const listeners = {};
        const loading = { alt: 'Slide', complete: false, naturalWidth: 0, dataset: {}, addEventListener: (name, fn) => { listeners[name] = fn; } };
        pendingUntilLoaded(loading);
        assert.equal(loading.alt, '');
        assert.equal(loading.dataset.pending, '', 'hidden while it loads');
        listeners.load();
        assert.equal('pending' in loading.dataset, false, 'shown once loaded');

        // Already loaded (from the cache): shown at once; a failed one stays hidden (no load event)
        const cached = { alt: '', complete: true, naturalWidth: 1920, dataset: {}, addEventListener: () => {} };
        assert.equal('pending' in pendingUntilLoaded(cached).dataset, false);
        const failed = { alt: '', complete: true, naturalWidth: 0, dataset: {}, addEventListener: () => {} };
        assert.equal(pendingUntilLoaded(failed).dataset.pending, '');
    },

    'the strip has the first places only'() {
        const rows = Array.from({ length: 9 }, (_, index) => ({ place: String(index + 1), who: `P${index}`, time: '00:10:00' }));
        assert.equal(stripRows(rows).length, STRIP_ROWS);
        assert.deepEqual(stripRows(null), []);
    },

    'off air only the logo; on air what is on, filled once'() {
        const doc = fakeDocument();
        const layer = doc.createElement('div');
        const overlays = new OverlayLayer(layer, t);
        const on = ['name', 'clock', 'results', 'logo', 'soon'];
        const rows = [{ place: '1', who: 'Anna', time: '00:41:02' }];

        overlays.draw({ on, live: false, speaker: 'Anna', clock: '00:00:01', rows, logo: '/logo.png' });
        const shown = () => layer.children.filter((part) => !part.hidden).map((part) => part.dataset.overlay);
        assert.deepEqual(shown(), ['logo']);

        overlays.draw({ on, live: true, speaker: 'Anna', clock: '00:00:01', rows, logo: '/logo.png' });
        assert.deepEqual(shown().sort(), ['clock', 'logo', 'name', 'results', 'soon']);
        assert.equal(layer.dataset.named, '', 'the tiles\' own names step back while the pill names the speaker');
        const clock = layer.children.find((part) => part.dataset.overlay === 'clock');
        const results = layer.children.find((part) => part.dataset.overlay === 'results');
        assert.equal(clock.textContent, '00:00:01');
        const fills = [clock.fills, results.fills];

        // The same words: nothing filled again (no flicker every second); a new second: the clock alone
        overlays.draw({ on, live: true, speaker: 'Anna', clock: '00:00:01', rows, logo: '/logo.png' });
        assert.deepEqual([clock.fills, results.fills], fills);
        overlays.draw({ on, live: true, speaker: 'Anna', clock: '00:00:02', rows, logo: '/logo.png' });
        assert.deepEqual([clock.fills, results.fills], [fills[0] + 1, fills[1]]);

        // Nobody named speaks, nothing switched on: no pill, nothing made for overlays never shown
        overlays.draw({ on: ['clock'], live: true, speaker: null, clock: '00:00:03', rows: [], logo: null });
        assert.deepEqual(shown(), ['clock']);
        assert.equal(layer.dataset.named, undefined);
        const fresh = new OverlayLayer(doc.createElement('div'), t);
        fresh.draw({ on: [], live: true });
        assert.equal(fresh.layer.children.length, 0);
    },

    'a commentator seat is placed like a host camera, the answer unchanged'() {
        const stage = {
            scene: 'host',
            layout: 'call',
            live: true,
            speaker: { kind: 'host', video: 'h:host1' },
            cameras: [{ kind: 'host', video: 'h:host1' }, { kind: 'seat', id: 'seat-1', video: 'k:seat1' }],
            screen: null,
            slide: null,
        };
        const program = programStage(stage);
        assert.deepEqual(program.cameras.map((ref) => ref.kind), ['host', 'host']);
        assert.equal(stage.cameras[1].kind, 'seat', 'the answer itself is never changed');
        assert.equal(programStage(null), null);

        const video = { inHall: true, unreachable: false };
        const tilesOf = (layout) => [layout.main?.video ?? null, ...(layout.main?.hosts ?? []).map((host) => host.video), ...layout.tiles.map((tile) => tile.video)].filter((id) => id !== null);
        assert.ok(tilesOf(stageLayout({ stage: program, video })).includes('k:seat1'), 'the seat is on the program');
        assert.ok(!tilesOf(stageLayout({ stage, video })).includes('k:seat1'), 'without programStage() the layout leaves a seat out');

        const seatSpeaks = programStage({ ...stage, speaker: { kind: 'seat', video: 'k:seat1' } });
        assert.equal(seatSpeaks.speaker.kind, 'host');
    },

    'the name pill: a host or a guest by the page\'s people, else nobody'() {
        const people = {
            host: (identity) => (identity === 'h:host1' ? { name: 'Hana Host' } : null),
            person: (identity) => (identity === 'p:guest1' ? { name: 'Gina Guest' } : null),
        };
        assert.equal(speakerName({ speaker: { video: 'h:host1' } }, people), 'Hana Host');
        assert.equal(speakerName({ speaker: { video: 'p:guest1' } }, people), 'Gina Guest');
        assert.equal(speakerName({ speaker: { video: 'h:unknown' } }, people), null);
        assert.equal(speakerName({ speaker: null }, people), null);
        assert.equal(speakerName(null, people), null);
    },

    'a commentator seat is named by its label, everybody else by the page\'s people'() {
        const directory = {
            hosts: new Map([['h:host1', { video: 'h:host1', name: 'Hana Host' }]]),
            host(identity) {
                return this.hosts.get(identity) ?? null;
            },
            person: () => null,
        };
        const people = withSeatNames(directory);
        assert.equal(people.host('k:0a1b2c3d4e5f6071')?.name ?? null, null, 'no state yet: nobody');
        people.setSeats([{ video: 'k:0a1b2c3d4e5f6071', name: '<b>Anna</b>' }, { video: 'h:host1', name: 'Not a seat' }, { video: 'k:x' }]);
        assert.equal(people.host('k:0a1b2c3d4e5f6071').name, '<b>Anna</b>');
        assert.equal(people.host('h:host1').name, 'Hana Host', 'a host stays the directory\'s');
        assert.equal(speakerName({ speaker: { video: 'k:0a1b2c3d4e5f6071' } }, people), '<b>Anna</b>');
        // The director's shape ({video, label}) the same
        assert.deepEqual([...seatNames([{ video: 'k:aa', label: 'Bo' }]).entries()], [['k:aa', 'Bo']]);
        people.setSeats(null);
        assert.equal(people.host('k:0a1b2c3d4e5f6071'), null, 'off the program: no name');
    },

    'a commentator seat is nobody of the hall\'s other pages: no host, no participant, never asked about, never played'() {
        const seat = 'k:0a1b2c3d4e5f6071';
        assert.equal(parseIdentity(seat).kind, 'unknown');
        const entry = { identity: seat, ...parseIdentity(seat), name: '', camera: { id: 'cam' }, microphone: { id: 'mic' }, screen: null };
        const missed = [];
        const people = { person: () => null, host: () => null, self: null };
        // A phone and a host's page (showUnnamed) alike: passed through as it is, nobody asked who it is
        for (const showUnnamed of [false, true]) {
            const shown = withPeople([entry], people, (one) => missed.push(one.identity), { showUnnamed });
            assert.deepEqual(shown.map((one) => one.kind), ['unknown']);
        }
        assert.deepEqual(missed, []);
        // The pages play hosts (kind moderator) and participants by kind - a seat's microphone is neither
        assert.equal(hostVoices([entry].filter((one) => one.kind === 'moderator'), true).size, 0);
    },

    'off air nothing leaves a seat (microphone muted, camera held); on air it follows its own Mute; removed, everything stops'() {
        const root = { getAttribute: () => null, querySelector: () => null, querySelectorAll: () => [] };
        let hooks = null;
        const page = new SeatPage(root, {
            media: null,
            createProgram: (element, options) => {
                hooks = options;

                return { start() {} };
            },
        });
        page.start();
        assert.equal(hooks.credentials, 'omit', 'a link\'s page sends no cookie');
        const calls = [];
        page.publisher = {
            start: async (options) => {
                calls.push(['start', options.muted]);

                return { ok: true };
            },
            setMuted: (muted) => calls.push(['muted', muted]),
            hold: async (held) => calls.push(['held', held]),
            close: () => calls.push(['close']),
            cameraIsOn: () => true,
        };

        hooks.onState({ live: true, me: { onAir: false } });
        return page.join().then(() => {
            assert.deepEqual(calls.shift(), ['held', true], 'joined off air: the camera held before anything starts');
            assert.deepEqual(calls.shift(), ['start', true], 'joined off air: muted from the first moment');
            hooks.onState({ live: true, me: { onAir: true } });
            assert.deepEqual(calls.splice(0), [['muted', false], ['held', false]], 'on air: heard and seen');
            page.toggleMute();
            assert.deepEqual(calls.splice(0), [['muted', true], ['held', false]], 'its own Mute: the camera stays');
            page.toggleMute();
            assert.deepEqual(calls.splice(0), [['muted', false], ['held', false]]);
            hooks.onState({ live: false, me: { onAir: false } });
            assert.deepEqual(calls.splice(0), [['muted', true], ['held', true]], 'off air again: muted and the camera held');
            hooks.onGone();
            assert.deepEqual(calls.shift(), ['close']);
            assert.equal(page.gone, true);
        });
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results, null, 2));
