// Runs the pure parts of the moderators' console and the host's studio page (docs/features/online-competitions/
// contracts/phase-1b.md stream VM) under node: the grid's order, paging and which cameras are received at which size
// (assets/online/console_grid.js), push-to-talk (console_talk.js), the studio's invitations (console_invites.js), the
// control room's "Bring to the stage" (console_invites.js stage*, console_room.js StageReader, console_video.js
// renderStage()) and the studio page's audience, stage and lists (console_studio.js). Prints {scenario: "ok" | error} as JSON;
// tests/OnlineConsoleScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    dimensionsFor,
    FRESH_TILE_MS,
    heldOrder,
    HOLD_ORDER_MS,
    isFreshTile,
    LAYER_HIGH,
    LAYER_LOW,
    movedOnPage,
    orderHeld,
    orderTiles,
    PAGE_SIZE,
    pageOf,
    pageWith,
    SPOTLIGHT_DIMENSIONS,
    stepSpotlight,
    subscriptionPlan,
    TILE_DIMENSIONS,
    tileVideoState,
} from '../assets/online/console_grid.js';
import { STUDIO_HINT_MS, StageReader, stageRefusal, StudioInvites } from '../assets/online/console_room.js';
import { ConsoleVideo } from '../assets/online/console_video.js';
import {
    AGAIN_BRINGS_MS,
    ASKS_SPREAD_MS,
    LARGE_AFTER_AT_MOST_MS,
    LARGE_AFTER_MS,
    LARGE_AFTER_LOSS_MS,
    LARGE_LASTS_MS,
    LARGE_SPREAD_MS,
    LOOK_EVERY_MS,
    LOSING,
    LossOfPicture,
    pictureCounter,
    RARELY_AFTER_MS,
    RARELY_EVERY_MS,
    SLEPT_MS,
    SMALL_BRINGS_MS,
    StandingPicture,
    STANDS_AFTER_MS,
    SUBSCRIPTIONS_A_MINUTE,
} from '../assets/online/standing_picture.js';
import {
    formatRemaining,
    hasOpenInvite,
    HIDDEN_BEAT_MS,
    IDLE_POLL_MS,
    inviteStatusAt,
    inviteView,
    mergeInvite,
    mergeInvites,
    OPEN_POLL_MS,
    studioPollDelay,
    newerStage,
    STAGE_IDLE_POLL_MS,
    STAGE_LIVE_POLL_MS,
    STAGE_OPEN_POLL_MS,
    STAGE_STANDING_POLL_MS,
    stageFree,
    stageLinkView,
    stagePollDelay,
    stageSnapshot,
    stageTileView,
} from '../assets/online/console_invites.js';
import { audienceOf, formatOnAir, guestLine, inviteOfGuest, stageOf, studioSections } from '../assets/online/console_studio.js';
import { isUnreachable, UNREACHABLE_AFTER } from '../assets/online/video_reach.js';

const NOW = 1_800_000_000_000;

function item(id, finishMs = null) {
    return {
        participant: { participantId: id, name: id, finish: finishMs === null ? null : { momentMs: finishMs } },
        view: { finished: finishMs !== null },
    };
}

function invite(overrides = {}) {
    return {
        id: '018d0060-0000-7000-8000-000000000001',
        participantId: 'p-olivia',
        status: 'invited',
        invitedAtMs: NOW - 10_000,
        expiresAtMs: NOW + 110_000,
        onAirFromMs: null,
        onAirToMs: null,
        ...overrides,
    };
}

// A look every half second at a picture with `fps(ms)` new ones a second; what was asked for and when
function watched(picture, { from = 0, count = 0 } = {}) {
    let ms = from;
    let pictures = count;
    const asked = [];
    let last = null;

    return {
        asked,
        last: () => last,
        ms: () => ms,
        run(forMs, fps, { watching = true, isLosing = false } = {}) {
            for (const end = ms + forMs; ms < end;) {
                ms += LOOK_EVERY_MS;
                pictures += (fps * LOOK_EVERY_MS) / 1000;
                last = picture.look({ count: Math.floor(pictures), nowMs: ms, watching, isLosing });

                if (last.ask !== null) {
                    asked.push([last.ask, ms]);
                }
            }

            return last;
        },
    };
}

// As much of an element as the spotlight needs
function fakeElement(tag) {
    const listeners = {};
    const element = {
        tag,
        children: [],
        dataset: {},
        hidden: false,
        textContent: '',
        setAttribute() {},
        append: (...nodes) => element.children.push(...nodes),
        before() {},
        after() {},
        replaceChildren: (...nodes) => { element.children = nodes; },
        querySelector: () => null,
        addEventListener: (type, listener) => { listeners[type] = listener; },
        removeEventListener() {},
        fire: (type) => listeners[type]?.(),
        focus() {},
        scrollIntoView() {},
    };

    if (tag === 'video') {
        Object.assign(element, { videoWidth: 0, videoHeight: 0, requestVideoFrameCallback: (next) => { element.next = next; return 1; }, cancelVideoFrameCallback: () => { element.next = null; } });
        element.show = (width, height) => {
            Object.assign(element, { videoWidth: width, videoHeight: height });
            element.next?.();
        };
    }

    if (tag === 'canvas') {
        element.drawn = [];
        element.getContext = () => ({ drawImage: (video) => element.drawn.push(video.videoHeight) });
    }

    return element;
}

const scenarios = {
    async 'a large picture that stands still: the small size first, only then subscribed to again'() {
        const picture = new StandingPicture();
        const view = watched(picture);
        view.run(20_000, 20);
        assert.deepEqual([view.asked, view.last().standsMs, picture.size], [[], null, 'large'], 'a live picture is left alone');

        // One picture in five seconds, as measured: it stands
        view.run(STANDS_AFTER_MS, 0.2);
        assert.deepEqual(view.asked, [['small', 23_000]]);
        assert.equal(view.last().standsMs, STANDS_AFTER_MS, 'counted from the last picture');
        view.run(SMALL_BRINGS_MS - LOOK_EVERY_MS, 0.2);
        assert.equal(view.asked.length, 1, 'the small size gets its time');
        view.run(LOOK_EVERY_MS, 0.2);
        assert.deepEqual(view.asked.at(-1), ['again', 27_000]);
        assert.equal(view.last().standsMs, 7_000, 'one stray picture does not start the seconds over');

        // It moves: the line is gone by itself within a second
        view.run(1_000, 15);
        assert.equal(view.last().standsMs, null);
    },

    async 'a large picture that stands still: the large size comes back after ten good seconds, after every failed try later'() {
        const picture = new StandingPicture();
        const view = watched(picture);
        view.run(5_000, 20);
        const waits = [];

        for (let round = 0; round < 7; round++) {
            view.run(4_000, 0);
            assert.equal(picture.size, 'small');
            const before = view.asked.length;
            const from = view.ms();

            while (view.asked.length === before) {
                view.run(LOOK_EVERY_MS, 20);
            }

            assert.equal(view.asked.at(-1)[0], 'large');
            waits.push(Math.round((view.ms() - from) / 1000));
        }

        assert.deepEqual(waits, [11, 21, 41, 81, 161, 161, 161], 'the wait and the half second until it counts as moving');
        assert.ok(view.asked.every(([ask]) => ask !== 'again'), 'the small size came every time');
        assert.equal(LARGE_AFTER_AT_MOST_MS, 16 * LARGE_AFTER_MS);

        // A large one that lasted was no failure: ten seconds again
        view.run(LARGE_LASTS_MS, 20);
        view.run(4_000, 0);
        const from = view.ms();

        while (picture.size === 'small') {
            view.run(LOOK_EVERY_MS, 20);
        }

        assert.equal(Math.round((view.ms() - from) / 1000), 11);
    },

    async 'a picture that starts small: large once it moved for ten seconds, the first picture has its time before it is asked for again'() {
        const picture = new StandingPicture([], { startsSmall: true });
        const view = watched(picture);
        assert.equal(picture.size, 'small');
        view.run(LARGE_AFTER_MS, 20);
        assert.deepEqual(view.asked, [], 'ten seconds from the first picture on');
        view.run(1_000, 20);
        assert.deepEqual([view.asked.map(([ask]) => ask), picture.size], [['large'], 'large']);
        // The line does not carry it: small, and later than the first time
        view.run(2_000, 20, { isLosing: true });
        view.run(LARGE_AFTER_LOSS_MS - 2_000, 20);
        assert.deepEqual([view.asked.map(([ask]) => ask), picture.size], [['large', 'small'], 'small']);

        const slow = watched(new StandingPicture([], { startsSmall: true }));
        slow.run(STANDS_AFTER_MS + SMALL_BRINGS_MS - LOOK_EVERY_MS, 0);
        assert.deepEqual(slow.asked, [], 'as long as a large one that never came');
        slow.run(2 * LOOK_EVERY_MS, 0);
        assert.deepEqual(slow.asked.map(([ask]) => ask), ['again']);
    },

    async 'one camera on many pages: each asks at its own moment, drawn anew each time; what moves again meanwhile asks nothing'() {
        let chance = 0;
        const view = watched(new StandingPicture([], { onManyPages: true, random: () => chance }));
        // How long after the picture stopped it was asked for
        const askedAfter = (drawn, stopsFor = STANDS_AFTER_MS + ASKS_SPREAD_MS) => {
            view.run(LARGE_AFTER_AT_MOST_MS + LARGE_LASTS_MS, 20);
            chance = drawn;
            const from = view.ms();
            view.asked.length = 0;
            view.run(stopsFor, 0);

            return view.asked.map(([ask, ms]) => [ask, ms - from]);
        };
        const [[first, atOnce]] = askedAfter(0);
        const [[second, half]] = askedAfter(0.5);
        const [[third, late]] = askedAfter(0.99);
        assert.deepEqual([first, second, third], ['small', 'small', 'small']);
        assert.deepEqual([half - atOnce, late - atOnce], [ASKS_SPREAD_MS / 2, ASKS_SPREAD_MS]);
        assert.deepEqual(askedAfter(0.5, STANDS_AFTER_MS + LOOK_EVERY_MS), []);
        view.run(5_000, 20);
        assert.deepEqual(view.asked, []);
    },

    async 'one camera on many pages moves again: the large size at its own moment, five seconds apart at most'() {
        const largeAfter = (chance, onManyPages = true) => {
            const view = watched(new StandingPicture([], { onManyPages, random: () => chance }));
            view.run(5_000, 20);
            view.run(STANDS_AFTER_MS + ASKS_SPREAD_MS, 0);
            const from = view.ms();
            view.run(LARGE_AFTER_MS + LARGE_SPREAD_MS + 1_000, 20);
            const [ask, ms] = view.asked.at(-1);
            assert.equal(ask, 'large');

            return ms - from;
        };
        assert.equal(largeAfter(0.5) - largeAfter(0), LARGE_SPREAD_MS / 2);
        assert.equal(largeAfter(0.99) - largeAfter(0), LARGE_SPREAD_MS);
        assert.equal(largeAfter(0.99, false), largeAfter(0), 'a picture of this page alone waits for nobody');
    },

    async 'one camera on many pages stands still for hours: asked for once a minute, never more than three times in one'() {
        const view = watched(new StandingPicture([], { onManyPages: true, random: () => 0.5 }));
        view.run(5_000, 20);
        const from = view.ms();
        view.run(3 * 3600_000, 0);
        const again = view.asked.filter(([ask]) => ask === 'again').map(([, ms]) => ms - from);
        const late = again.filter((ms) => ms >= RARELY_AFTER_MS);
        assert.ok(late.length > 170, 'it never gives up');
        assert.deepEqual([...new Set(late.slice(1).map((ms, n) => ms - late[n]))], [RARELY_EVERY_MS + ASKS_SPREAD_MS / 2]);
        assert.ok(again.every((ms) => again.filter((other) => other > ms - 60_000 && other <= ms).length <= SUBSCRIPTIONS_A_MINUTE));
    },

    async 'the opened picture loses packets: small although it moves, large again after a clean minute, then later and later'() {
        const picture = new StandingPicture();
        const view = watched(picture);
        view.run(20_000, 20);
        view.run(LOOK_EVERY_MS, 20, { isLosing: true });
        assert.deepEqual([view.asked, view.last().standsMs], [[['small', 20_500]], null], 'nothing is said about it');
        view.run(5 * 60_000, 20, { isLosing: true });
        assert.equal(view.asked.length, 1, 'never large while the small one loses packets, too');
        const waits = [];

        for (let round = 0; round < 6; round++) {
            const from = view.ms();

            while (picture.size === 'small') {
                view.run(LOOK_EVERY_MS, 20);
            }

            waits.push(Math.round((view.ms() - from) / 60_000));
            view.run(5_000, 20);
            view.run(LOOK_EVERY_MS, 20, { isLosing: true });
            assert.equal(picture.size, 'small');
        }

        assert.deepEqual(waits, [1, 2, 4, 8, 10, 10]);

        // One that stood still afterwards does not shorten the wait
        while (picture.size === 'small') {
            view.run(LOOK_EVERY_MS, 20);
        }

        view.run(4_000, 0);
        view.run(LARGE_AFTER_AT_MOST_MS + 5_000, 20);
        assert.equal(picture.size, 'small');
    },

    async 'the opened picture\'s packets: three seconds in a row over the limit, one good one starts over, nothing read says nothing'() {
        const loss = new LossOfPicture();
        const counters = { packetsLost: 0, packetsReceived: 0 };
        let answer = () => [{ id: 'p', kind: 'received', counters: { ...counters } }];
        const camera = { received: async () => answer() };
        let now = 0;
        const second = async (lost, ms = 1000) => {
            counters.packetsLost += lost;
            counters.packetsReceived += 100 - lost;
            now += ms;
            await loss.read(camera, now);

            return loss.isLosing;
        };
        assert.deepEqual([await second(50), await second(50), await second(50), await second(50)], [false, false, false, true], 'the first reading is no second yet');
        assert.equal(await second(LOSING), false, 'so little is no reason');
        assert.deepEqual([await second(9), await second(9), await second(0), await second(9)], [false, false, false, false]);
        await second(9);
        assert.equal(await second(9), true);
        assert.equal(await second(9, 500), true, 'once a second');
        assert.equal(await second(9, 10_000), false, 'the page slept');
        await Promise.all([second(9), second(9)]);
        answer = () => null;
        assert.equal(await second(50), false);
        answer = () => { throw new Error('closed'); };
        assert.equal(await second(50), false);
        await loss.read(null, now + 1000);
        await loss.read({}, now + 2000);
        assert.equal(loss.isLosing, false);
    },

    async 'a large picture that stands still for good: no loop, three subscriptions a minute at most - over all pictures opened'() {
        const subscribed = [];
        const view = watched(new StandingPicture(subscribed));
        view.run(5 * 60_000, 0);
        const again = view.asked.filter(([ask]) => ask === 'again').map(([, ms]) => ms);
        assert.equal(view.asked.filter(([ask]) => ask === 'small').length, 1);
        assert.ok(again.length >= 5, 'it goes on trying');
        again.forEach((ms) => assert.ok(again.filter((other) => other >= ms && other < ms + 60_000).length <= SUBSCRIPTIONS_A_MINUTE));
        assert.equal(again[1] - again[0], AGAIN_BRINGS_MS);
        assert.ok(again[2] - again[1] > AGAIN_BRINGS_MS, 'a growing wait');

        // Closed and opened again and again: the same limit
        const many = [];

        for (let opened = 0, from = view.ms() + 120_000; opened < 10; opened++, from += 8_000) {
            const next = watched(new StandingPicture(subscribed), { from });
            next.run(8_000, 0);
            many.push(...next.asked.filter(([ask]) => ask === 'again').map(([, ms]) => ms));
        }

        many.forEach((ms) => assert.ok(many.filter((other) => other >= ms && other < ms + 60_000).length <= SUBSCRIPTIONS_A_MINUTE, String(many)));

        // Small, and every new subscription moves only for a moment: the limit holds there too
        const flaky = watched(new StandingPicture());

        for (let round = 0; round < 20; round++) {
            flaky.run(4_000, 0);
            flaky.run(1_500, 15);
        }

        const tries = flaky.asked.filter(([ask]) => ask === 'again').map(([, ms]) => ms);
        tries.forEach((ms) => assert.ok(tries.filter((other) => other >= ms && other < ms + 60_000).length <= SUBSCRIPTIONS_A_MINUTE));
    },

    async 'a camera that is off, a hidden page and a slow phone do not stand still'() {
        const view = watched(new StandingPicture());
        view.run(5_000, 20);
        view.run(60_000, 0, { watching: false });
        assert.deepEqual([view.asked, view.last().standsMs], [[], null]);
        // Back: the time away does not count
        view.run(STANDS_AFTER_MS - LOOK_EVERY_MS, 0);
        assert.deepEqual([view.asked, view.last().standsMs], [[], null]);
        view.run(5_000, 20);
        // The browser stopped the page's timers, nobody looked: the first look afterwards claims nothing
        const slept = new StandingPicture();
        slept.look({ count: 0, nowMs: 0, watching: true });
        slept.look({ count: 9, nowMs: 500, watching: true });
        assert.deepEqual(slept.look({ count: 9, nowMs: 500 + SLEPT_MS + 1, watching: true }), { standsMs: null, ask: null });
        view.run(60_000, 2.8);
        assert.deepEqual(view.asked, [], 'the slowest phone measured still moves');
        // The element starts over at 0 with a new stream
        const counted = new StandingPicture();
        counted.look({ count: 900, nowMs: 0, watching: true });
        assert.equal(counted.look({ count: 5, nowMs: 500, watching: true }).standsMs, null);
        assert.equal(pictureCounter({}), null, 'a browser that does not tell them: nothing is claimed');
    },

    async 'the spotlight: a frozen picture is said, the last one stays until a new one is there, the phone is asked for the small size'() {
        const was = globalThis.document;
        globalThis.document = { createElement: fakeElement, activeElement: null };

        try {
            let now = 0;
            let look = () => {};
            let visible = true;
            let drawn = true;
            const asked = [];
            let kept = null;
            const camera = {
                isMuted: false,
                isDesired: true,
                track: { sid: 'one' },
                setSubscribed() {},
                setVideoDimensions: ({ height, keep = false }) => { asked.push(height); kept = keep; },
                resubscribe: async () => { asked.push('again'); },
            };
            const console_ = new ConsoleVideo({
                element: { querySelector: () => null, contains: () => true },
                grid: fakeElement('div'),
                config: {},
                t: (key, params = {}) => [key, ...Object.values(params)].join(' '),
                serverNow: () => NOW,
                render: () => console_.afterGrid(),
                now: () => now,
                timers: { every: (fn) => { look = fn; return 1; }, stop: () => { look = null; } },
                isVisible: () => visible,
                nextDraw: (fn) => drawn && fn(),
            });
            console_.buildSpotlight();
            console_.session = { attach: () => () => {} };
            console_.cameras = new Map([['anna', { camera }]]);
            console_.arrange([item('anna')]);
            const tileVideo = fakeElement('video');
            Object.assign(tileVideo, { videoWidth: 320, videoHeight: 180 });
            console_.openSpotlight('anna');
            const { video, last, badge, section } = console_.spot;
            const said = (element) => [element.textContent, ...element.children.flatMap(said)];
            assert.ok(said(section).includes('video_spotlight_keys'));
            const run = (ms, height) => {
                for (const end = now + ms; now < end;) {
                    now += LOOK_EVERY_MS;

                    for (let index = 0; height !== null && index < 8; index++) {
                        video.show(height * 16 / 9, height);
                    }

                    look();
                }
            };

            video.fire('playing');
            run(10_000, 720);
            assert.deepEqual([badge.textContent, asked.at(-1)], ['video_tile_playing', SPOTLIGHT_DIMENSIONS.height]);

            // Kept large only where the page can read the picture's losses, and steps down itself
            assert.equal(kept, false);
            const packets = { packetsLost: 0, packetsReceived: 0 };
            let lost = 0;
            camera.received = async () => [{ id: 'p', kind: 'received', counters: { packetsLost: packets.packetsLost += lost, packetsReceived: packets.packetsReceived += 100 - lost } }];
            console_.afterGrid();
            assert.deepEqual([asked.at(-1), kept], [SPOTLIGHT_DIMENSIONS.height, true]);
            const seconds = async (count) => {
                for (let index = 0; index < count; index++) {
                    run(1_000, 720);
                    await new Promise((done) => { setImmediate(done); });
                }
            };
            await seconds(3);
            lost = 30;
            await seconds(5);
            assert.deepEqual([asked.at(-1), badge.textContent, last.hidden], [TILE_DIMENSIONS.height, 'video_tile_playing', true], 'small, and nothing is said');
            lost = 0;
            await seconds(50);
            assert.equal(asked.at(-1), TILE_DIMENSIONS.height);
            await seconds(15);
            assert.deepEqual([asked.at(-1), kept], [SPOTLIGHT_DIMENSIONS.height, true]);
            await seconds(LARGE_LASTS_MS / 1000 + 1);

            // The phone's browser stopped the large size
            run(STANDS_AFTER_MS, null);
            assert.deepEqual([section.dataset.video, badge.textContent], ['standing', 'video_spotlight_standing 3'], 'never "Live" under a picture that stands still');
            assert.equal(last.hidden, true, 'the video itself shows its last picture');
            assert.equal(asked.at(-1), TILE_DIMENSIONS.height);
            console_.afterGrid();
            assert.equal(asked.at(-1), TILE_DIMENSIONS.height, 'a new drawing of the grid does not ask for the large one again');

            // A busy page misses a drawing: the line stays, and the wait for the small size does not begin anew
            drawn = false;
            run(LOOK_EVERY_MS, null);
            drawn = true;
            run(LOOK_EVERY_MS, null);
            assert.deepEqual([badge.textContent, asked.at(-1)], ['video_spotlight_standing 4', TILE_DIMENSIONS.height]);

            // Nothing: subscribed to again, the stream changes - the last picture stays over the empty element
            run(SMALL_BRINGS_MS - 2 * LOOK_EVERY_MS, null);
            assert.equal(asked.at(-1), 'again');
            assert.deepEqual([last.hidden, last.drawn], [false, [720]]);
            camera.track = null;
            video.fire('emptied');
            run(500, null);
            assert.deepEqual([last.hidden, badge.textContent], [false, 'video_spotlight_standing 7'], 'no black, no "loading"');
            camera.track = { sid: 'two' };
            run(500, null);
            assert.equal(last.hidden, false);
            video.fire('playing');
            run(1_000, 180);
            assert.deepEqual([last.hidden, badge.textContent], [true, 'video_tile_playing']);
            run(LARGE_AFTER_MS, 180);
            assert.equal(asked.at(-1), SPOTLIGHT_DIMENSIONS.height);

            // The camera paused, the page hidden: no standing picture
            camera.isMuted = true;
            run(20_000, null);
            assert.equal(badge.textContent, 'video_tile_paused');
            camera.isMuted = false;
            visible = false;
            run(20_000, null);
            assert.equal(badge.textContent, 'video_tile_playing');
            visible = true;

            // Another window covers it: the browser draws nothing, so nothing is counted
            drawn = false;
            run(20_000, null);
            assert.equal(badge.textContent, 'video_tile_playing');
            drawn = true;

            // Opened while the large one is stopped: the tile's picture stands in
            console_.closeSpotlight(false);
            assert.equal(look, null, 'nobody looks at a closed one');
            console_.tiles = new Map([['anna', { console: { video: tileVideo, studio: fakeElement('div') }, element: fakeElement('div'), chips: fakeElement('ul'), finish: fakeElement('p') }]]);
            console_.syncTileVideo = () => {};
            console_.renderStage = () => {};
            console_.openSpotlight('anna');
            assert.deepEqual([last.hidden, last.drawn.at(-1)], [false, 180]);
            run(STANDS_AFTER_MS + LOOK_EVERY_MS, null);
            assert.equal(section.dataset.video, 'standing');
            console_.close();
            assert.equal(look, null);

            // A phone has no Esc and no arrows
            globalThis.window = { matchMedia: () => ({ matches: true }) };
            console_.buildSpotlight();
            assert.ok(!said(console_.spot.section).includes('video_spotlight_keys'));
        } finally {
            globalThis.document = was;
            delete globalThis.window;
        }
    },

    async 'grid order: the finished first, the newest tap on top, then everybody else as given (by name)'() {
        const items = [item('anna'), item('bert', NOW - 60_000), item('cecil'), item('dora', NOW - 5_000), item('emil', NOW - 60_000), item('fay')];

        assert.deepEqual(orderTiles(items).map((entry) => entry.participant.participantId), ['dora', 'bert', 'emil', 'anna', 'cecil', 'fay']);
        // A finish without a known moment comes after the known ones; nothing finished: as given
        const unknown = { participant: { participantId: 'gus', finish: null }, view: { finished: true } };
        assert.deepEqual(orderTiles([item('anna'), unknown, item('bert', NOW)]).map((entry) => entry.participant.participantId), ['bert', 'gus', 'anna']);
        assert.deepEqual(orderTiles([item('b'), item('a')]).map((entry) => entry.participant.participantId), ['b', 'a']);
        assert.deepEqual(orderTiles(null), []);
        // A new array - the given one stays
        assert.notEqual(orderTiles(items), items);
        assert.equal(items[0].participant.participantId, 'anna');
    },

    async 'grid order, detection on: raised hands detected count as a finish - by the view\'s finish moment'() {
        // review_control.js participantView(): the finish the tile shows (a tap or, detection on, a candidate)
        const detected = { participant: { participantId: 'hana', finish: null, candidate: { momentMs: NOW - 1_000 } }, view: { finished: true, finishMomentMs: NOW - 1_000 } };
        const later = { participant: { participantId: 'ivan', finish: { momentMs: NOW - 90_000 } }, view: { finished: true, finishMomentMs: NOW - 2_000 } };
        const items = [item('anna'), item('bert', NOW - 60_000), detected, later];

        assert.deepEqual(orderTiles(items).map((entry) => entry.participant.participantId), ['hana', 'ivan', 'bert', 'anna']);
    },

    async 'tiles stand still: held while the host is at the grid, the spotlight is open or a stage act waits; nothing drawn = nothing held'() {
        assert.equal(HOLD_ORDER_MS, 3000);
        assert.equal(orderHeld({ drawn: false, pointerInside: true }), false, 'the first drawing takes the order as it is');
        assert.equal(orderHeld({ drawn: true, pointerInside: true, nowMs: 60_000 }), true, 'the pointer rests over the grid: held however long');
        assert.equal(orderHeld({ drawn: true, touchedAtMs: 10_000, nowMs: 10_000 + HOLD_ORDER_MS - 1 }), true, 'touched a moment ago');
        assert.equal(orderHeld({ drawn: true, touchedAtMs: 10_000, nowMs: 10_000 + HOLD_ORDER_MS }), false, 'away long enough');
        assert.equal(orderHeld({ drawn: true, spotlightOpen: true, nowMs: 60_000 }), true, '← → walk the order the host sees');
        assert.equal(orderHeld({ drawn: true, busy: true, nowMs: 60_000 }), true, 'a Bring waits for its answer');
        assert.equal(orderHeld({ drawn: true, nowMs: 60_000 }), false);
        assert.equal(orderHeld(), false);
    },

    async 'tiles stand still: shown ids keep their places, new ones at the end, somebody filtered away stays while in the round'() {
        // A finisher would go on top (the console's order): held, everybody stays where they stood
        assert.deepEqual(heldOrder(['dora', 'anna', 'bert', 'cecil'], ['anna', 'bert', 'cecil', 'dora']), ['anna', 'bert', 'cecil', 'dora']);
        // Somebody new comes at the end, in the console's order
        assert.deepEqual(heldOrder(['emil', 'anna', 'fay', 'bert'], ['anna', 'bert']), ['anna', 'bert', 'emil', 'fay']);
        // Filtered away but still in the round: keeps the place until the hold ends; gone from the round: gone
        assert.deepEqual(heldOrder(['anna', 'cecil'], ['anna', 'bert', 'cecil', 'dora'], ['anna', 'bert', 'cecil']), ['anna', 'bert', 'cecil']);
        // Not held: the console's order as it is - a new array
        const ordered = ['b', 'a'];
        assert.deepEqual(heldOrder(ordered, null), ['b', 'a']);
        assert.notEqual(heldOrder(ordered, null), ordered);
        assert.deepEqual(heldOrder(null, ['a']), []);
    },

    async 'tiles stand still: what moved on the page the host looks at, and a click on it a moment later'() {
        assert.deepEqual(movedOnPage({ page: 0, ids: ['a', 'b', 'c'] }, { page: 0, ids: ['c', 'a', 'b'] }), ['c', 'a', 'b']);
        assert.deepEqual(movedOnPage({ page: 0, ids: ['a', 'b', 'c'] }, { page: 0, ids: ['a', 'b', 'c', 'd'] }), ['d'], 'new at the end');
        assert.deepEqual(movedOnPage({ page: 0, ids: ['a', 'b'] }, { page: 1, ids: ['c', 'd'] }), [], 'the host turned the page: nothing moved under them');
        assert.deepEqual(movedOnPage(null, { page: 0, ids: ['a'] }), [], 'the first drawing');
        assert.deepEqual(movedOnPage({ page: 0, ids: ['a', 'b'] }, { page: 0, ids: ['a', 'b'] }), []);

        assert.equal(FRESH_TILE_MS, 700);
        assert.equal(isFreshTile(1_000, 1_000 + FRESH_TILE_MS - 1), true);
        assert.equal(isFreshTile(1_000, 1_000 + FRESH_TILE_MS), false);
        assert.equal(isFreshTile(undefined, 1_000), false, 'never moved');
    },

    async 'tiles stand still in the console: a finish under the pointer changes the tile, not the order; pages stay; the order comes once away'() {
        let now = 100_000;
        let hovering = false;
        const console_ = new ConsoleVideo({
            element: { querySelector: () => null, contains: () => true },
            grid: { matches: (selector) => selector === ':hover' && hovering },
            config: { pageSize: 2 },
            t: (key) => key,
            serverNow: () => NOW,
            render: () => {},
            now: () => now,
        });
        // A mouse: its pointer rests over the grid (`:hover`)
        console_.hoverCapable = true;
        const people = { anna: null, bert: null, cecil: null, dora: null, emil: null };
        const shown = () => Object.entries(people).map(([id, finishMs]) => item(id, finishMs));
        const ids = (drawn) => drawn.map((entry) => entry.participant.participantId);

        assert.deepEqual(ids(console_.arrange(shown())), ['anna', 'bert'], 'the first drawing: by name');

        // The host's pointer comes over the grid; Emil finishes - his tile changes, nobody moves
        hovering = true;
        console_.touchedAtMs = now;
        people.emil = NOW - 1_000;
        now += 10_000;
        assert.deepEqual(ids(console_.arrange(shown())), ['anna', 'bert']);
        assert.deepEqual(console_.orderedIds, ['anna', 'bert', 'cecil', 'dora', 'emil'], 'the spotlight\'s ← → and the pages follow what is shown');
        assert.equal(console_.items.get('emil').view.finished, true, 'his tile shows the finish');
        console_.page = 1;
        assert.deepEqual(ids(console_.arrange(shown())), ['cecil', 'dora'], 'the next page is the one the host saw coming');
        assert.deepEqual([console_.pageInfo.from, console_.pageInfo.to, console_.pageInfo.total], [3, 4, 5]);

        // Away from the grid: still held for HOLD_ORDER_MS, then the console's order - on the page the host is on
        hovering = false;
        console_.touchedAtMs = now;
        now += HOLD_ORDER_MS - 1;
        assert.deepEqual(ids(console_.arrange(shown())), ['cecil', 'dora']);
        now += 1;
        assert.deepEqual(ids(console_.arrange(shown())), ['bert', 'cecil'], 'the finisher on top, the page shifted');
        assert.deepEqual(console_.orderedIds, ['emil', 'anna', 'bert', 'cecil', 'dora']);

        // A click on a tile that just moved does nothing; a moment later it goes through; the keyboard's always
        const brought = [];
        console_.bring = (id) => brought.push(id);
        const click = (id, detail = 1) => {
            const tile = { dataset: { participantId: id } };
            const button = { dataset: { consoleAction: 'stage-bring', participantId: id }, closest: (selector) => (selector === '.online-tile' ? tile : null) };
            let stopped = false;
            console_.clicked({ target: { closest: () => button }, detail, preventDefault() {}, stopImmediatePropagation() { stopped = true; } });

            return stopped;
        };
        assert.equal(click('bert'), true, 'swallowed');
        assert.deepEqual(brought, []);
        assert.equal(click('bert', 0), false, 'Enter on the button: nothing moved under a finger');
        now += FRESH_TILE_MS;
        assert.equal(click('cecil'), false);
        assert.deepEqual(brought, ['bert', 'cecil']);
    },

    async 'tiles stand still in the console: a filter\'s leaver keeps the place while held, another filter takes its own order at once, the spotlight and a stage act hold'() {
        let now = 100_000;
        let hovering = false;
        const console_ = new ConsoleVideo({
            element: { querySelector: () => null, contains: () => true },
            grid: { matches: (selector) => selector === ':hover' && hovering },
            config: { pageSize: 3 },
            t: (key) => key,
            serverNow: () => NOW,
            render: () => {},
            now: () => now,
        });
        console_.hoverCapable = true;
        const everybody = [item('anna'), item('bert'), item('cecil'), item('dora')];
        const ids = (drawn) => drawn.map((entry) => entry.participant.participantId);

        assert.deepEqual(ids(console_.arrange(everybody, everybody)), ['anna', 'bert', 'cecil']);
        // "Not ready" shows three; Bert gets ready while the pointer is there: his tile stays (with his new state)
        hovering = true;
        const notReady = everybody.filter((entry) => entry.participant.participantId !== 'bert');
        assert.deepEqual(ids(console_.arrange(notReady, everybody)), ['anna', 'bert', 'cecil']);
        // Away: he goes, the others close up
        hovering = false;
        console_.touchedAtMs = now;
        now += HOLD_ORDER_MS;
        assert.deepEqual(ids(console_.arrange(notReady, everybody)), ['anna', 'cecil', 'dora']);

        // The host picks another filter: its own order at once, even with the pointer there
        hovering = true;
        console_.releaseOrder();
        const finished = [item('dora', NOW - 5_000), item('bert', NOW - 1_000)];
        assert.deepEqual(ids(console_.arrange(finished, everybody)), ['bert', 'dora']);
        assert.deepEqual([...console_.movedAt.keys()].sort(), ['cecil', 'dora'], 'the host\'s own filter moved nothing under them; the closing-up before did');

        // The spotlight open: held without the pointer - ← → walk the order the host sees
        hovering = false;
        now += HOLD_ORDER_MS;
        const all = [item('anna'), item('bert'), item('cecil', NOW - 9_000), item('dora')];
        console_.releaseOrder();
        console_.arrange(all, all);
        assert.deepEqual(console_.orderedIds, ['cecil', 'anna', 'bert', 'dora']);
        console_.spotlightId = 'anna';
        const later = [item('anna'), item('bert'), item('cecil', NOW - 9_000), item('dora', NOW - 100)];
        console_.arrange(later, later);
        assert.deepEqual(console_.orderedIds, ['cecil', 'anna', 'bert', 'dora']);
        assert.equal(stepSpotlight(console_.orderedIds, 'anna', 1), 'bert');
        console_.spotlightId = null;

        // A Bring waits for its answer: held
        console_.busyStage.add('bert');
        console_.arrange(later, later);
        assert.deepEqual(console_.orderedIds, ['cecil', 'anna', 'bert', 'dora']);
        console_.busyStage.clear();
        console_.arrange(later, later);
        assert.deepEqual(console_.orderedIds, ['dora', 'cecil', 'anna', 'bert'], 'nothing holds it: the newest finish on top');

        // A touch screen: its `:hover` sticks after a tap - only the touch's 3 s hold the order there
        console_.hoverCapable = false;
        hovering = true;
        assert.equal(console_.pointerOver(), false);
        console_.hoverCapable = true;
        assert.equal(console_.pointerOver(), true);
    },

    async 'paging: 25 tiles a page, a page out of range is the nearest one, 1-based range for the pager'() {
        const ids = Array.from({ length: 63 }, (_, i) => `p${i}`);
        assert.equal(PAGE_SIZE, 25);

        const first = pageOf(ids);
        assert.deepEqual([first.items.length, first.page, first.pages, first.from, first.to, first.total], [25, 0, 3, 1, 25, 63]);
        const last = pageOf(ids, 2);
        assert.deepEqual([last.items.length, last.page, last.from, last.to], [13, 2, 51, 63]);
        assert.equal(pageOf(ids, 7).page, 2, 'the grid shrank - the last page');
        assert.equal(pageOf(ids, -3).page, 0);
        assert.equal(pageOf(ids, 1.5).page, 0, 'not a page number');

        const empty = pageOf([], 4);
        assert.deepEqual([empty.items, empty.page, empty.pages, empty.from, empty.to], [[], 0, 1, 0, 0]);
        assert.equal(pageOf(ids, 0, 10).pages, 7);

        assert.equal(pageWith(ids, 'p0'), 0);
        assert.equal(pageWith(ids, 'p25'), 1);
        assert.equal(pageWith(ids, 'p62'), 2);
        assert.equal(pageWith(ids, 'nobody'), null);
    },

    async 'layers: the page small, the spotlight large wherever its tile is, nobody else received'() {
        assert.deepEqual([...subscriptionPlan(['a', 'b', 'c'], null)], [['a', LAYER_LOW], ['b', LAYER_LOW], ['c', LAYER_LOW]]);
        assert.deepEqual([...subscriptionPlan(['a', 'b'], 'b')], [['a', LAYER_LOW], ['b', LAYER_HIGH]]);
        // The spotlight of a camera on another page: received large, the page's ones small
        assert.deepEqual([...subscriptionPlan(['a'], 'z')], [['a', LAYER_LOW], ['z', LAYER_HIGH]]);
        assert.deepEqual([...subscriptionPlan([], null)], []);
        assert.deepEqual([...subscriptionPlan([null, '', 'a'], '')], [['a', LAYER_LOW]]);

        assert.deepEqual(dimensionsFor(LAYER_LOW), { width: 320, height: 180 });
        assert.deepEqual(dimensionsFor(LAYER_HIGH), { width: 1280, height: 720 });
        assert.deepEqual(TILE_DIMENSIONS, { width: 320, height: 180 });
        assert.deepEqual(SPOTLIGHT_DIMENSIONS, { width: 1280, height: 720 });
        // A copy - the constants stay
        dimensionsFor(LAYER_LOW).width = 1;
        assert.equal(TILE_DIMENSIONS.width, 320);
    },

    async 'a tile without video says why'() {
        const camera = { isMuted: false };

        assert.equal(tileVideoState({ connected: false, entry: { camera }, playing: true }), 'connecting');
        assert.equal(tileVideoState({ connected: false, entry: { camera }, unreachable: true }), 'unreachable');
        assert.equal(tileVideoState({ connected: true, entry: { camera }, playing: true, unreachable: true }), 'playing');
        assert.equal(isUnreachable(UNREACHABLE_AFTER - 1), false);
        assert.equal(isUnreachable(UNREACHABLE_AFTER), true);
        assert.equal(isUnreachable(Number.NaN), false);
        assert.equal(tileVideoState({ connected: true, entry: null }), 'not_joined');
        assert.equal(tileVideoState({ connected: true, entry: { camera: null } }), 'no_camera');
        assert.equal(tileVideoState({ connected: true, entry: { camera: { isMuted: true } }, playing: true }), 'paused');
        assert.equal(tileVideoState({ connected: true, entry: { camera }, playing: false }), 'loading');
        assert.equal(tileVideoState({ connected: true, entry: { camera }, playing: true }), 'playing');
        assert.equal(tileVideoState(), 'connecting');

        // Not in the hall because the phone is in the studio - and back in the hall, the hall's camera counts
        assert.equal(tileVideoState({ connected: true, entry: null, inStudio: true }), 'in_studio');
        assert.equal(tileVideoState({ connected: true, entry: { camera }, playing: true, inStudio: true }), 'playing');
        assert.equal(tileVideoState({ connected: false, entry: null, inStudio: true }), 'connecting');
    },

    async 'spotlight: the camera before and after in the console\'s order, the same one at either end'() {
        const ids = ['dora', 'bert', 'anna'];

        assert.equal(stepSpotlight(ids, 'bert', 1), 'anna');
        assert.equal(stepSpotlight(ids, 'bert', -1), 'dora');
        assert.equal(stepSpotlight(ids, 'anna', 1), 'anna');
        assert.equal(stepSpotlight(ids, 'dora', -1), 'dora');
        assert.equal(stepSpotlight(ids, 'gone', 1), null);
    },

    async 'the studio: how long somebody is on air'() {
        assert.equal(formatOnAir(7_400), '0:07');
        assert.equal(formatOnAir(65_000), '1:05');
        assert.equal(formatOnAir(-5), '0:00');
    },

    async 'invitations: invited past its expiry is expired, as of the server\'s time'() {
        assert.equal(inviteStatusAt(invite(), NOW), 'invited');
        assert.equal(inviteStatusAt(invite(), NOW + 110_000), 'expired');
        assert.equal(inviteStatusAt(invite({ status: 'joined' }), NOW + 999_000), 'joined', 'answered - never expires');
        assert.equal(inviteStatusAt(null, NOW), null);
        assert.equal(inviteStatusAt({ id: 'x', participantId: 'p', status: 'odd' }, NOW), null);
    },

    async 'invitations: one only moves forward, whichever answer arrives last'() {
        const invited = invite();
        const joined = invite({ status: 'joined', answeredAtMs: NOW - 5_000 });
        const onAir = invite({ status: 'joined', answeredAtMs: NOW - 5_000, onAirFromMs: NOW - 4_000 });
        const ended = invite({ status: 'ended', onAirToMs: NOW });

        assert.equal(mergeInvite(invited, joined).status, 'joined');
        assert.equal(mergeInvite(joined, invited).status, 'joined', 'an older poll never takes the answer back');
        assert.equal(mergeInvite(ended, onAir).status, 'ended', 'never back on air');

        // The moments add up from both
        const merged = mergeInvite(onAir, ended);
        assert.deepEqual([merged.status, merged.onAirFromMs, merged.onAirToMs, merged.answeredAtMs], ['ended', NOW - 4_000, NOW, NOW - 5_000]);
        assert.equal(mergeInvite(null, invited).status, 'invited');
        assert.equal(mergeInvite(invited, null), invited);
        assert.equal(mergeInvite(null, { nonsense: true }), null);
    },

    async 'invitations: a newer invitation of the participant replaces the older one'() {
        const old = invite({ status: 'declined' });
        const fresh = invite({ id: '018d0060-0000-7000-8000-000000000009', invitedAtMs: NOW, expiresAtMs: NOW + 120_000 });

        assert.equal(mergeInvite(old, fresh).id, fresh.id);
        assert.equal(mergeInvite(fresh, old).id, fresh.id, 'the old one arriving late changes nothing');

        // By participant, ids in lower case; a list or one
        let invites = mergeInvites(new Map(), [old, invite({ id: '018d0060-0000-7000-8000-000000000002', participantId: 'P-BERT' })]);
        assert.deepEqual([...invites.keys()], ['p-olivia', 'p-bert']);
        invites = mergeInvites(invites, fresh);
        assert.equal(invites.get('p-olivia').id, fresh.id);
        assert.equal(mergeInvites(invites, [null, 7]).size, 2);
        assert.notEqual(mergeInvites(invites, []), invites, 'a new map');
    },

    async 'invitations: what a tile offers - invite a finisher, withdraw a waiting one, thank a guest'() {
        assert.deepEqual(inviteView(null, NOW, true), { status: null, open: false, onAir: false, canInvite: true, canEnd: false, remainingMs: null });
        assert.equal(inviteView(null, NOW, false).canInvite, false, 'only a finisher');

        const waiting = inviteView(invite(), NOW, true);
        assert.deepEqual([waiting.status, waiting.open, waiting.canInvite, waiting.canEnd, waiting.remainingMs], ['invited', true, false, true, 110_000]);

        const joining = inviteView(invite({ status: 'joined' }), NOW, true);
        assert.deepEqual([joining.status, joining.onAir, joining.canEnd], ['joined', false, true]);
        const onAir = inviteView(invite({ status: 'joined', onAirFromMs: NOW - 1_000 }), NOW, true);
        assert.equal(onAir.onAir, true);

        assert.deepEqual([inviteView(invite({ status: 'declined' }), NOW, true).canInvite, inviteView(invite({ status: 'declined' }), NOW, true).canEnd], [true, false]);
        assert.equal(inviteView(invite(), NOW + 200_000, true).status, 'expired');
        assert.equal(inviteView(invite(), NOW + 200_000, true).canInvite, true);
        assert.equal(inviteView(invite({ status: 'ended', onAirFromMs: NOW - 9_000, onAirToMs: NOW }), NOW, true).status, 'ended');
        assert.equal(inviteView(invite({ status: 'ended' }), NOW, true).status, 'withdrawn', 'ended before anybody was on air');
        // RealtimeKit has no webhook: only the end is known (a guest who left, or was thanked) - and they may be invited again
        const left = inviteView(invite({ status: 'ended', onAirToMs: NOW }), NOW, true);
        assert.deepEqual([left.status, left.canInvite], ['ended', true]);
        assert.equal(studioSections(new Map([['p', invite({ status: 'ended', onAirToMs: NOW })]]), NOW).earlier[0].status, 'ended');

        // Gone (closed page, dead phone): the server ended it - said as that, and invited again at once
        const gone = invite({ status: 'ended', onAirFromMs: NOW - 90_000, onAirToMs: NOW - 70_000, connectionLostAtMs: NOW - 70_000 });
        const lost = inviteView(gone, NOW, true);
        assert.deepEqual([lost.status, lost.open, lost.canInvite, lost.canEnd], ['lost', false, true, false]);
        assert.equal(studioSections(new Map([['p', gone]]), NOW).earlier[0].status, 'lost');
        const merged = mergeInvite(invite({ status: 'joined', onAirFromMs: NOW - 90_000, connectionLostAtMs: null }), gone);
        assert.equal(inviteView(merged, NOW, true).status, 'lost');
        assert.equal(inviteView(mergeInvite(merged, invite({ status: 'ended', onAirToMs: NOW })), NOW, true).status, 'lost', 'an answer without the field');

        assert.equal(formatRemaining(110_000), '1:50');
        assert.equal(formatRemaining(1_200), '0:02');
        assert.equal(formatRemaining(0), '0:00');
    },

    async 'invitations: the studio is polled often only while something is happening'() {
        const quiet = mergeInvites(new Map(), [invite({ status: 'declined' }), invite({ id: 'i-2', participantId: 'p-2', status: 'ended' })]);
        assert.equal(hasOpenInvite(quiet, NOW), false);
        assert.equal(studioPollDelay(quiet, NOW), IDLE_POLL_MS);

        const waiting = mergeInvites(quiet, invite({ id: 'i-3', participantId: 'p-3' }));
        assert.equal(studioPollDelay(waiting, NOW), OPEN_POLL_MS);
        assert.equal(studioPollDelay(waiting, NOW + 200_000), IDLE_POLL_MS, 'it ran out');
        assert.equal(studioPollDelay(mergeInvites(quiet, invite({ id: 'i-4', participantId: 'p-4', status: 'joined' })), NOW + 999_000), OPEN_POLL_MS);
        assert.equal(hasOpenInvite(null, NOW), false);
        assert.equal(OPEN_POLL_MS < IDLE_POLL_MS, true);
    },

    async 'invitations: the host\'s studio page keeps asking in a hidden tab while a guest is on air, the console does not'() {
        const saved = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
        const timers = [];
        let asks = 0;
        let answer = [invite({ status: 'joined', onAirFromMs: NOW - 60_000 })];
        globalThis.document = { visibilityState: 'hidden', addEventListener() {}, removeEventListener() {} };
        globalThis.window = { setTimeout: (callback, ms) => timers.push({ callback, ms }) && timers.length, clearTimeout() {} };
        globalThis.fetch = async () => {
            asks += 1;

            return { ok: true, status: 200, type: 'basic', headers: { get: () => 'application/json' }, json: async () => ({ serverNowMs: NOW, invites: answer }) };
        };
        const due = async () => {
            const timer = timers.shift();
            await timer.callback();

            return timer.ms;
        };

        try {
            // The studio page knows the guest on air (its last ask while shown), then OBS comes in front: it keeps asking
            // every 30 s while the guest is on air
            const studio = new StudioInvites({ url: '/studio?page=studio', serverNow: () => NOW, onChange() {}, asksWhileHidden: true });
            studio.merge(answer);
            await studio.refresh();
            assert.equal(asks, 1);
            assert.equal(timers.at(-1).ms, HIDDEN_BEAT_MS);
            assert.equal(HIDDEN_BEAT_MS * 3 < 180_000, true, 'three asks fit before StudioGuestsLeftAlone ends a guest');
            assert.equal(await due(), HIDDEN_BEAT_MS);
            assert.equal(asks, 2);

            // Nothing happening any more: a hidden page stops asking
            answer = [invite({ status: 'ended', onAirFromMs: NOW - 60_000, onAirToMs: NOW })];
            await due();
            assert.equal(asks, 3);
            assert.equal(timers.at(-1).ms, IDLE_POLL_MS);
            await due();
            assert.equal(asks, 3, 'hidden and quiet: no ask');
            studio.close();

            // The moderators' console in a hidden tab never asks, a guest on air or not
            timers.length = 0;
            answer = [invite({ status: 'joined', onAirFromMs: NOW - 60_000 })];
            const console_ = new StudioInvites({ url: '/studio', serverNow: () => NOW, onChange() {} });
            console_.merge(answer);
            await console_.refresh();
            assert.equal(asks, 3);
            assert.equal(timers.at(-1).ms, OPEN_POLL_MS);
            console_.close();
        } finally {
            Object.assign(globalThis, saved);
        }
    },

    async 'invitations: a studio page hidden from the start, knowing of nothing, asks while it is in the studio room'() {
        const saved = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
        let timers = [];
        let asks = 0;
        let answer = [];
        globalThis.document = { visibilityState: 'hidden', addEventListener() {}, removeEventListener() {} };
        globalThis.window = {
            setTimeout: (callback, ms) => {
                timers.push({ callback, ms });

                return timers.length;
            },
            clearTimeout() {},
        };
        globalThis.fetch = async () => {
            asks += 1;

            return { ok: true, status: 200, type: 'basic', headers: { get: () => 'application/json' }, json: async () => ({ serverNowMs: NOW, invites: answer }) };
        };
        // The latest poll timer (a hint's 700 ms timer is apart: clearTimeout is a stub here, so the last one counts)
        const runPoll = async () => {
            const timer = timers.filter((t) => t.ms !== STUDIO_HINT_MS).at(-1);
            timers = timers.filter((t) => t !== timer);
            await timer.callback();

            return timer.ms;
        };

        try {
            let inRoom = false;
            const studio = new StudioInvites({ url: '/studio?page=studio', serverNow: () => NOW, onChange() {}, asksWhileHidden: true, present: () => inRoom });

            // Not in the room yet, nothing known, hidden: no ask
            studio.start();
            assert.equal(asks, 0);
            assert.equal(await runPoll(), IDLE_POLL_MS);
            assert.equal(asks, 0, 'hidden, not in the room, nothing known');

            // A guest comes into the room (invited from the control room): the hint asks even while hidden
            studio.hint();
            const hint = timers.find((t) => t.ms === STUDIO_HINT_MS);
            timers = timers.filter((t) => t !== hint);
            await hint.callback();
            assert.equal(asks, 1, 'a hint asks while hidden');

            // In the studio room with an empty map: a beat every 30 s, so three minutes are never without an ask
            inRoom = true;
            answer = [];
            studio.invites = new Map();
            studio.schedule();
            let waited = 0;
            const before = asks;

            while (waited < 200_000) {
                waited += await runPoll();
            }

            assert.equal(asks - before >= 6, true, `asks in 200 s: ${asks - before}`);
            assert.equal(timers.filter((t) => t.ms !== STUDIO_HINT_MS).at(-1).ms, HIDDEN_BEAT_MS);

            // Out of the room again and nothing open: it stops asking
            inRoom = false;
            const stopped = asks;
            await runPoll();
            await runPoll();
            assert.equal(asks - stopped <= 1, true, 'at most the beat already due');
            studio.close();
        } finally {
            Object.assign(globalThis, saved);
        }
    },

    async 'studio: the audience is the count of the room less the visible ones and the host'() {
        assert.equal(audienceOf(4, 1), 2, 'the host, a co-host and two spectators');
        assert.equal(audienceOf(1, 0), 0);
        assert.equal(audienceOf(0, 0), 0, 'no count from the server yet');
        assert.equal(audienceOf(2, 3), 0, 'the count lags behind a guest who just joined');
        assert.equal(audienceOf(undefined, 2), 0);
        assert.equal(audienceOf(7.9, null), 6);
    },

    async 'studio: guests, then co-hosts, then every screen shared - spectators never on the stage'() {
        const camera = { trackSid: 'TR_c' };
        const microphone = { trackSid: 'TR_m' };
        const screen = { trackSid: 'TR_s' };
        const stage = stageOf([
            { identity: 'm:host2', kind: 'moderator', id: 'host2', name: 'Co', camera, microphone, screen },
            { identity: 'p:olivia', kind: 'participant', id: 'olivia', name: 'Olivia', camera, microphone, screen: null },
            { identity: 'p:olivia:screen', kind: 'screen', id: 'olivia', name: 'Olivia', camera: null, microphone: null, screen: null },
            { identity: 's:abc', kind: 'spectator', id: 'abc', camera: null, microphone: null, screen: null },
        ]);

        assert.deepEqual(stage.map((tile) => [tile.kind, tile.identity]), [['guest', 'p:olivia'], ['cohost', 'm:host2'], ['screen', 'm:host2']]);
        assert.equal(stage[0].video, camera);
        assert.equal(stage[0].audio, microphone);
        assert.equal(stage[2].video, screen);
        assert.equal(stage[2].audio, null);
        assert.deepEqual(new Set(stage.map((tile) => tile.key)).size, 3, 'keys are unique');
        assert.deepEqual(stageOf(null), []);
    },

    async 'studio: the side lists - waiting, on air, earlier (newest first, a few)'() {
        const invites = mergeInvites(new Map(), [
            invite({ id: 'i-1', participantId: 'p-1', invitedAtMs: NOW - 30_000, expiresAtMs: NOW + 90_000 }),
            invite({ id: 'i-2', participantId: 'p-2', invitedAtMs: NOW - 50_000, expiresAtMs: NOW + 70_000 }),
            invite({ id: 'i-3', participantId: 'p-3', status: 'joined', invitedAtMs: NOW - 90_000 }),
            invite({ id: 'i-4', participantId: 'p-4', status: 'ended', invitedAtMs: NOW - 400_000, onAirFromMs: NOW - 390_000, onAirToMs: NOW - 300_000 }),
            invite({ id: 'i-5', participantId: 'p-5', status: 'invited', invitedAtMs: NOW - 300_000, expiresAtMs: NOW - 180_000 }),
            invite({ id: 'i-6', participantId: 'p-6', status: 'ended', invitedAtMs: NOW - 200_000 }),
        ]);

        const sections = studioSections(invites, NOW);
        assert.deepEqual(sections.waiting.map((entry) => entry.id), ['i-2', 'i-1'], 'the one running out first on top');
        assert.deepEqual(sections.onAir.map((entry) => entry.id), ['i-3']);
        assert.deepEqual(sections.earlier.map((entry) => [entry.id, entry.status]), [['i-6', 'withdrawn'], ['i-5', 'expired'], ['i-4', 'ended']]);
        assert.equal(studioSections(invites, NOW, 1).earlier.length, 1);
        assert.deepEqual(studioSections(null, NOW), { waiting: [], onAir: [], earlier: [] });

        // The invitation "Thank you" ends: the guest's open one
        assert.equal(inviteOfGuest(invites, 'P-3', NOW).id, 'i-3');
        assert.equal(inviteOfGuest(invites, 'p-1', NOW).id, 'i-1', 'joined, the JSON did not see the answer yet');
        assert.equal(inviteOfGuest(invites, 'p-4', NOW), null);
        assert.equal(inviteOfGuest(invites, 'nobody', NOW), null);
    },

    'the studio\'s list: somebody who was on air and is not there lost the connection - never "joining"'() {
        const guest = { status: 'joined', answeredAtMs: NOW, onAirFromMs: NOW + 1000 };
        const line = (facts, after = 5000) => guestLine(guest, { connected: true, inRoom: false, seen: false, serverNowMs: NOW + after, ...facts });

        assert.equal(line({}), 'joining');
        assert.equal(line({ inRoom: true }), 'on_air');
        assert.equal(line({ seen: true }), 'lost');
        // This page was opened (or loaded again) after they went: nobody takes a minute to join
        assert.equal(line({}, 60_000), 'joining');
        assert.equal(line({}, 60_001), 'lost');
        assert.equal(line({ inRoom: true, seen: true }, 600_000), 'on_air');
        // In the room before the server told us of their key
        assert.equal(guestLine({ ...guest, onAirFromMs: null }, { connected: true, inRoom: true, seen: true, serverNowMs: NOW }), 'joining');
        // Our own page is out of the studio: it knows nothing of them
        assert.equal(line({ connected: false, seen: true }, 600_000), null);
    },

    async '"also talking" names other hosts, never this one\'s stage page'() {
        const ME = 'h:0a1b';
        const part = () => ({ hidden: true, textContent: '' });
        const console_ = new ConsoleVideo({
            element: { querySelector: part },
            grid: null,
            config: {},
            t: (key, params = {}) => `${key}${params.name ? `:${params.name}` : ''}`,
            serverNow: () => NOW,
            render: () => {},
        });
        console_.panel = { othersTalking: part() };
        console_.connection = 'connected';
        console_.session = { identity: `${ME}call` };
        const { othersTalking } = console_.panel;
        const host = (identity, name, isMuted = false) => ({ kind: 'moderator', identity, name, microphone: { isMuted } });

        console_.roomChanged([host(ME, 'Me'), host('h:1b2c', 'Anna Host'), host('h:1b2ccall', 'Anna Host')]);
        assert.equal(othersTalking.textContent, 'video_talk_others:Anna Host', 'once, with two pages open');
        console_.roomChanged([host(ME, 'Me'), host('h:1b2c', 'Anna Host', true)]);
        assert.equal(othersTalking.hidden, true, 'a muted host does not talk');
    },

    async 'the control room has no microphone: nothing of it asks the browser for one'() {
        const source = readFileSync(new URL('../assets/online/console_video.js', import.meta.url), 'utf8');
        for (const word of ['getUserMedia', 'publish(', 'HostPublisher', 'console_talk']) {
            assert.ok(!source.includes(word), word);
        }
    },

    async 'stage: a snapshot of the state replaces the older one whole, an older answer never takes back a newer one'() {
        const state = (serverNowMs, guests, extra = {}) => ({ serverNowMs, live: true, maxGuests: 4, stage: { scene: 'host' }, lounge: { open: true }, guests, ...extra });
        const asked = { inviteId: 'i-1', participantId: 'P-OLIVIA', name: 'Olivia', onStage: false, expiresAtMs: NOW + 100_000 };
        const first = stageSnapshot(state(NOW, [asked, { inviteId: 'x' }, null]));
        assert.deepEqual([...first.guests.keys()], ['p-olivia'], 'by participant, lower case; broken rows left out');
        assert.equal(first.live, true);
        assert.equal(first.shown, true);
        assert.equal(first.max, 4);
        assert.equal(first.open, true);
        assert.equal(stageSnapshot(state(NOW, [], { lounge: { open: false } })).open, false, 'a closed lounge: nobody can be asked');
        assert.equal(stageSnapshot(state(NOW, [], { lounge: undefined })).open, false, 'not said: closed');
        assert.equal(stageSnapshot({ guests: [] }), null, 'no server time: no snapshot');
        assert.equal(stageSnapshot({ error: 'forbidden' }), null);
        assert.equal(stageSnapshot(null), null);
        // The stage shows its people only in a scene that has them - nobody in the break, nobody with no scene
        assert.equal(stageSnapshot(state(NOW, [], { stage: { scene: 'break' } })).shown, false);
        assert.equal(stageSnapshot(state(NOW, [], { stage: null })).shown, false);
        assert.equal(stageSnapshot(state(NOW, [], { stage: { scene: 'live' } })).shown, true);

        const later = stageSnapshot(state(NOW + 3_000, []));
        assert.equal(newerStage(first, later), true, 'the answer of a Withdraw: nobody asked any more');
        assert.equal(newerStage(later, first), false, 'a slow poll of before never brings the asked one back');
        assert.equal(newerStage(null, first), true);
        assert.equal(newerStage(first, null), false);
    },

    async 'stage: what a tile offers - bring a finisher, withdraw an asked one, thank one on the stage, never while solving'() {
        const snapshot = (guests, shown = true, max = 4, open = true) => ({ serverNowMs: NOW, live: shown, shown, max, open, guests: new Map(guests.map((g) => [g.participantId, g])) });
        const guest = (participantId, onStage, expiresAtMs = null) => ({ inviteId: `i-${participantId}`, participantId, onStage, expiresAtMs });

        // Not answered yet: nothing offered (never a button that may be wrong)
        assert.deepEqual(stageTileView(null, 'p', true, NOW), { status: null, remainingMs: null, late: false, canBring: false, full: false, noCamera: false, canWithdraw: false, canThank: false, unknown: true });

        const quiet = snapshot([]);
        assert.equal(stageTileView(quiet, 'p', true, NOW).canBring, true, 'a finisher');
        assert.equal(stageTileView(quiet, 'p', false, NOW).canBring, false, 'still solving: the stage refuses, so nothing to click');
        // The lounge closed (before the day's first start, a host's "Close the lounge", 2 h after the end): the server answers
        // `closed`, so nothing is offered - a finisher neither
        assert.equal(stageTileView(snapshot([], true, 4, false), 'p', true, NOW).canBring, false);
        assert.equal(stageTileView(snapshot([], true, 4, false), 'p', true, NOW).full, false);
        // Somebody on the stage when it closed keeps Thank you
        assert.equal(stageTileView(snapshot([guest('p', true)], true, 4, false), 'p', true, NOW).canThank, true);

        // Not solving now as the server has it (LoungeAccess + the extra time, StageGuestRules): a finisher, or anybody of a
        // round that waits without a start or has ended with its extra time over
        assert.equal(stageFree(true, { screen: 'running' }), true);
        assert.equal(stageFree(false, { screen: 'running' }), false);
        assert.equal(stageFree(false, { screen: 'scheduled' }), false, 'the stage refuses shortly before GO');
        assert.equal(stageFree(false, { screen: 'countdown' }), false);
        assert.equal(stageFree(false, { screen: 'ended' }), true, 'time is up: everybody may come');
        assert.equal(stageFree(false, { screen: 'waiting' }), true);
        assert.equal(stageFree(false, null), false, 'unknown: only a finisher');
        // Extra time (extra-time.md): "ended" is the limit, who is not done keeps going until its end
        assert.equal(stageFree(false, { screen: 'ended', inExtraTime: true }), false, 'still puzzling in the extra time');
        assert.equal(stageFree(true, { screen: 'ended', inExtraTime: true }), true, 'finished in the extra time');
        assert.equal(stageFree(false, { screen: 'ended', inExtraTime: false }), true, 'the extra time over');

        const asked = stageTileView(snapshot([guest('p', false, NOW + 90_000)]), 'P', true, NOW);
        assert.deepEqual([asked.status, asked.remainingMs, asked.canWithdraw, asked.canBring, asked.canThank], ['asked', 90_000, true, false, false]);
        // Two minutes over before the next read: they may be brought again
        assert.deepEqual([stageTileView(snapshot([guest('p', false, NOW - 1)]), 'p', true, NOW).status, stageTileView(snapshot([guest('p', false, NOW - 1)]), 'p', true, NOW).canBring], [null, true]);

        const standing = stageTileView(snapshot([guest('p', true)]), 'p', true, NOW);
        assert.deepEqual([standing.status, standing.canThank, standing.canWithdraw, standing.canBring], ['on_stage', true, false, false]);
        // On the stage while it shows nobody (off air, a break): said as that, Thank you still there
        assert.deepEqual([stageTileView(snapshot([guest('p', true)], false), 'p', true, NOW).status, stageTileView(snapshot([guest('p', true)], false), 'p', true, NOW).canThank], ['on_stage_hidden', true]);

        // Full: 4 standing or asked - bring is there but disabled, with the reason
        const full = snapshot([guest('a', true), guest('b', true), guest('c', false, NOW + 1_000), guest('d', true)]);
        assert.deepEqual([stageTileView(full, 'p', true, NOW).canBring, stageTileView(full, 'p', true, NOW).full], [true, true]);
        assert.equal(stageTileView(full, 'a', true, NOW).full, false, 'one of them: Thank you, never "full"');
        assert.equal(stageTileView(full, 'p', true, NOW + 2_000).full, false, 'the asked one ran out: a place again');
        assert.equal(stageTileView(full, 'p', false, NOW).full, false, 'nothing to say to somebody solving');
    },

    async 'stage: read often only while somebody is asked or on it; the top bar says live and how many'() {
        const snapshot = (guests, live = false) => ({ serverNowMs: NOW, live, shown: live, max: 4, guests: new Map(guests.map((g) => [g.participantId, g])) });
        assert.equal(stagePollDelay(snapshot([]), NOW), STAGE_IDLE_POLL_MS);
        assert.equal(stagePollDelay(null, NOW), STAGE_IDLE_POLL_MS);
        assert.equal(stagePollDelay(snapshot([{ participantId: 'p', onStage: false, expiresAtMs: NOW + 5_000 }]), NOW), STAGE_OPEN_POLL_MS);
        assert.equal(stagePollDelay(snapshot([{ participantId: 'p', onStage: false, expiresAtMs: NOW - 5_000 }]), NOW), STAGE_IDLE_POLL_MS);
        assert.equal(stagePollDelay(snapshot([{ participantId: 'p', onStage: true, expiresAtMs: null }]), NOW), STAGE_STANDING_POLL_MS, 'standing: only their leaving changes the tile');
        assert.equal(stagePollDelay(snapshot([{ participantId: 'p', onStage: true, expiresAtMs: null }, { participantId: 'q', onStage: false, expiresAtMs: NOW + 5_000 }]), NOW), STAGE_OPEN_POLL_MS);

        for (const [sign, ms] of [['live', STAGE_LIVE_POLL_MS], ['muted', STAGE_LIVE_POLL_MS], ['away', STAGE_LIVE_POLL_MS], ['off', STAGE_IDLE_POLL_MS]]) {
            assert.equal(stagePollDelay({ ...snapshot([], true), sign }, NOW), ms, `this host is ${sign}`);
        }

        assert.equal(stagePollDelay({ ...snapshot([{ participantId: 'p', onStage: false, expiresAtMs: NOW + 5_000 }]), sign: 'live' }, NOW), STAGE_OPEN_POLL_MS);
        assert.equal(STAGE_OPEN_POLL_MS < STAGE_STANDING_POLL_MS && STAGE_STANDING_POLL_MS < STAGE_IDLE_POLL_MS, true);

        assert.deepEqual(stageLinkView(null, NOW), { known: false, live: false, muted: false, onStage: 0, asked: 0 });
        assert.deepEqual(stageLinkView(snapshot([
            { participantId: 'a', onStage: true, expiresAtMs: null },
            { participantId: 'b', onStage: true, expiresAtMs: null },
            { participantId: 'c', onStage: false, expiresAtMs: NOW + 9_000 },
            { participantId: 'd', onStage: false, expiresAtMs: NOW - 9_000 },
        ], true), NOW), { known: true, live: true, muted: false, onStage: 2, asked: 1 });
        assert.equal(stageLinkView({ ...snapshot([], true), sign: 'away' }, NOW).live, false, 'this host\'s page loads again: never "Live" above a sign that says "Not live"');
        assert.equal(stageLinkView({ ...snapshot([], true), sign: 'muted' }, NOW).muted, true, 'this host stands there muted: the head says it too');
        assert.deepEqual([stageLinkView({ ...snapshot([], true), sign: 'off' }, NOW).live, stageLinkView({ ...snapshot([], true), sign: 'off' }, NOW).muted], [true, false], 'only another host is live');
    },

    async 'stage: the reader keeps the newest snapshot - its polls, an act\'s answer and a refusal\'s alike'() {
        const saved = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
        const timers = [];
        const seen = [];
        let answer = { serverNowMs: NOW, live: false, guests: [] };
        globalThis.document = { visibilityState: 'visible', addEventListener() {}, removeEventListener() {} };
        globalThis.window = { setTimeout: (callback, ms) => timers.push({ callback, ms }), clearTimeout() {} };
        globalThis.fetch = async () => ({ ok: true, status: 200, type: 'basic', headers: { get: () => 'application/json' }, json: async () => answer });

        try {
            const reader = new StageReader({ url: '/stage/state?day=hall:e:2027-02-24', onChange: (stage) => seen.push(stage) });
            await reader.refresh();
            assert.equal(seen.length, 1);
            assert.equal(timers.at(-1).ms, STAGE_IDLE_POLL_MS);

            // "Bring to the stage" answered: the asked one at once, and the reads become frequent
            assert.equal(reader.apply({ serverNowMs: NOW + 2_000, guests: [{ inviteId: 'i', participantId: 'p', onStage: false, expiresAtMs: NOW + 122_000 }] }), true);
            assert.equal(reader.stage.guests.has('p'), true);
            reader.schedule();
            assert.equal(timers.at(-1).ms, STAGE_OPEN_POLL_MS);

            // A poll sent before the click answers after it: dropped
            await reader.refresh();
            assert.equal(reader.stage.guests.has('p'), true, 'the older read never takes the asked one back');
            assert.equal(seen.length, 2);
            // Not the stage's answer (an error without the state): nothing changes
            assert.equal(reader.apply({ error: 'forbidden' }), false);
            reader.close();
            assert.equal(reader.apply({ serverNowMs: NOW + 9_000, guests: [] }), false, 'closed');
        } finally {
            Object.assign(globalThis, saved);
        }
    },

    async 'stage: a refused act says the server\'s own words, else the console\'s'() {
        assert.deepEqual(stageRefusal({ kind: 'client', status: 409, data: { error: 'still_solving', message: 'They are still solving. Ask them after their Done.' } }), { message: 'They are still solving. Ask them after their Done.' });
        assert.deepEqual(stageRefusal({ kind: 'client', status: 404, data: { error: 'no_day' } }), { key: 'failed' });
        assert.deepEqual(stageRefusal({ kind: 'auth' }), { key: 'sign_in' });
        assert.deepEqual(stageRefusal({ kind: 'forbidden', data: { error: 'forbidden' } }), { key: 'forbidden' });
        assert.deepEqual(stageRefusal({ kind: 'offline' }), { key: 'offline' });
        assert.deepEqual(stageRefusal({ kind: 'server', status: 503 }), { key: 'failed' });
    },

    async 'stage: the tile\'s Bring posts ask_guest on the round\'s day, Thank you thank_guest with the invitation; a refusal stands on the tile'() {
        const saved = { document: globalThis.document, window: globalThis.window, fetch: globalThis.fetch };
        const node = (tag) => ({
            tag, children: [], dataset: {}, attributes: {}, hidden: false, disabled: false, className: '', textContent: '',
            append(...nodes) { this.children.push(...nodes); },
            replaceChildren(...nodes) { this.children = nodes; },
            setAttribute(name, value) { this.attributes[name] = value; },
        });
        const text = (n) => (n.textContent || '') + n.children.map((c) => (typeof c === 'string' ? c : (c.text ?? text(c)))).join('');
        const posts = [];
        let answer = { status: 200, body: {} };
        globalThis.document = {
            visibilityState: 'visible', addEventListener() {}, removeEventListener() {},
            createElement: node,
            createTextNode: (value) => ({ text: value, children: [] }),
        };
        globalThis.window = { setTimeout: () => 1, clearTimeout() {}, setInterval: () => 1, clearInterval() {} };
        globalThis.fetch = async (url, init) => {
            posts.push({ url, body: JSON.parse(init.body) });

            return { ok: answer.status < 300, status: answer.status, type: 'basic', headers: { get: () => 'application/json' }, json: async () => answer.body };
        };

        try {
            const console_ = new ConsoleVideo({
                element: { querySelector: () => null },
                grid: null,
                config: { urls: { stageAct: '/stage/act', stageState: '/stage/state' }, stageDay: 'hall:e:2027-02-24', csrfToken: 't' },
                t: (key, params = {}) => key + (params.time ? ` ${params.time}` : '') + (params.count !== undefined ? ` ${params.count}` : ''),
                serverNow: () => NOW,
                render: () => {},
            });
            console_.stageReader = new StageReader({ url: '/stage/state', onChange: (stage) => { console_.stage = stage; } });
            const container = node('div');
            const holder = {};
            const draw = () => console_.renderStage(container, 'p-olivia', { finished: true }, holder);

            // Before the stage answered: nothing
            draw();
            assert.equal(container.hidden, true);

            console_.stageReader.apply({ serverNowMs: NOW, live: true, stage: { scene: 'host' }, maxGuests: 4, lounge: { open: true }, guests: [] });
            draw();
            assert.equal(container.children.length, 1);
            assert.equal(container.children[0].dataset.consoleAction, 'stage-bring');
            assert.equal(text(container.children[0]), 'video_stage_bring');

            // Bring: the stage's own act on the round's day, its answer (the state) shows them asked with the time left
            answer = { status: 200, body: { serverNowMs: NOW + 1, live: true, stage: { scene: 'host' }, maxGuests: 4, lounge: { open: true }, guests: [{ inviteId: 'inv-1', participantId: 'p-olivia', onStage: false, expiresAtMs: NOW + 120_000 }] } };
            await console_.bring('p-olivia');
            assert.deepEqual(posts.at(-1), { url: '/stage/act', body: { act: 'ask_guest', day: 'hall:e:2027-02-24', participantId: 'p-olivia' } });
            draw();
            assert.equal(container.children[0].dataset.stage, 'asked');
            assert.equal(container.children[0].textContent, 'video_stage_asked 2:00');
            assert.equal(container.children[1].dataset.consoleAction, 'stage-end');
            assert.equal(text(container.children[1]), 'video_stage_withdraw');

            // Joined: on the stage, Thank you sends the invitation's id
            console_.stageReader.apply({ serverNowMs: NOW + 5_000, live: true, stage: { scene: 'host' }, maxGuests: 4, lounge: { open: true }, guests: [{ inviteId: 'inv-1', participantId: 'p-olivia', onStage: true, expiresAtMs: null }] });
            draw();
            assert.equal(container.children[0].dataset.stage, 'on_stage');
            assert.equal(text(container.children[1]), 'video_stage_thank_you');
            answer = { status: 200, body: { serverNowMs: NOW + 6_000, live: true, stage: { scene: 'host' }, maxGuests: 4, lounge: { open: true }, guests: [] } };
            await console_.endGuest('p-olivia');
            assert.deepEqual(posts.at(-1).body, { act: 'thank_guest', day: 'hall:e:2027-02-24', inviteId: 'inv-1' });
            draw();
            assert.equal(container.children[0].dataset.consoleAction, 'stage-bring', 'thanked: may be brought again');

            // Refused by the stage's rules: the server's words on the tile, the state it carried kept
            answer = { status: 409, body: { serverNowMs: NOW + 7_000, live: true, stage: { scene: 'host' }, maxGuests: 4, lounge: { open: true }, guests: [], error: 'not_in_room', message: 'They are not in the venue\'s video now - nobody could see or hear them.' } };
            await console_.bring('p-olivia');
            draw();
            assert.equal(container.children.at(-1).textContent, 'They are not in the venue\'s video now - nobody could see or hear them.');
            assert.equal(console_.stage.serverNowMs, NOW + 7_000);

            // Their phone never got ready in this round, or it is offline (participantView()): Bring shown disabled, the
            // reason below and on hover - the host knows why (the server refuses `camera_not_ready` anyway)
            console_.stageErrors.clear();

            for (const view of [{ finished: true, readiness: 'waiting', online: true }, { finished: true, readiness: 'ready', online: false }]) {
                const tile = node('div');
                console_.renderStage(tile, 'p-olivia', view, {});
                assert.equal(tile.children[0].dataset.consoleAction, 'stage-bring');
                assert.equal(tile.children[0].disabled, true, 'Bring disabled');
                assert.equal(tile.children[0].title, 'video_stage_no_camera');
                assert.equal(tile.children[1].textContent, 'video_stage_no_camera');
            }

            // Ready here (online, or staying - unknown): Bring as ever
            for (const view of [{ finished: true, readiness: 'ready', online: true }, { finished: true, readiness: 'ready', online: null }]) {
                const tile = node('div');
                console_.renderStage(tile, 'p-olivia', view, {});
                assert.equal(tile.children[0].disabled, false);
                assert.equal(tile.children.length, 1);
            }
        } finally {
            Object.assign(globalThis, saved);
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
