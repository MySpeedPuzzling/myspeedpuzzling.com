// The voice's holes (voice.mjs): `node --test tools/online-load/browsers/voice.test.mjs`
import assert from 'node:assert/strict';
import { test } from 'node:test';
import { summarise } from './stats.mjs';
import { beatOf, holesOf, voiceHtml, voiceOf, voiceReport, VOICE_WATCH } from './voice.mjs';

const T0 = Date.UTC(2027, 0, 4, 4, 0, 0);

/**
 * A page's readings once a second, 50 packets a second but for the silences (seconds from T0): `late` = they come after it
 */
function reads({ seconds = 60, holes = [], late = false, perS = 50, dropEvery = null, lost = 0, nack = null, pictures = 0, picturesStop = false, service = null, own = null, offset = 0.3, id = 'heard:1:77:0' } = {}) {
    const quiet = (t) => holes.some(([from, length]) => t >= from && t < from + length);
    const rows = [];

    for (let i = 0; i < seconds; i++) {
        const now = i + offset;
        let packets = 0;
        let sent = 0;
        let way = 0;

        for (let n = 0; n / perS < now; n++) {
            const t = n / perS;
            const came = late ? holes.every(([from, length]) => !(t >= from && t < from + length && now < from + length)) : !quiet(t);
            packets += came && (dropEvery === null || n % dropEvery !== 0) ? 1 : 0;
            sent += service === 'not sent' && quiet(t) ? 0 : 1;
        }

        for (let n = 0; n / Math.max(1, pictures) < now && pictures > 0; n++) {
            way += picturesStop && quiet(n / pictures) ? 0 : 1;
        }

        // The service tells its count every 5 s only
        const told = i - (i % 5) + offset;
        const toldRow = i % 5 === 0 ? sent : rows[i - (i % 5)]?.serviceSent;
        rows.push({ at: T0 + now * 1000, id, packets, lost, way: way + packets, own: own === null ? null : Math.round(own(i)), nack, serviceSent: service === null ? null : toldRow, serviceAt: service === null ? null : T0 + told * 1000 });
    }

    return rows;
}

const page = (label, options, { role = 'camera', agreed = [] } = {}) => ({ label, role, voice: voiceOf([{ voice: { reads: reads(options), agreed: agreed.map((at) => ({ at: T0 + at * 1000, peer: 1 })), tookMs: [2, 3] } }]) });

test('an unbroken voice has no hole', () => {
    const found = holesOf(reads());

    assert.equal(found.steady, true);
    assert.equal(Math.round(found.perS), 50);
    assert.deepEqual(found.holes, []);
    assert.equal(found.brokenS, 0);
});

test('a hole is found at any place in its seconds, with its length and moment', () => {
    for (const [from, length] of [[20, 1.6], [20.5, 1.6], [20.3, 2], [20.9, 0.8], [21.2, 2.5]]) {
        const { holes } = holesOf(reads({ holes: [[from, length]] }));

        assert.equal(holes.length, 1, `${from} + ${length}`);
        assert.ok(Math.abs(holes[0].ms - length * 1000) <= 150, `${from} + ${length}: ${holes[0].ms}`);
        assert.ok(holes[0].from - T0 <= from * 1000 + 150 && holes[0].to - T0 >= (from + length) * 1000 - 150, `${from} + ${length}: where`);
        assert.equal(holes[0].cameLate, false);
    }
});

test('short gaps, a muted microphone and the time before and after the talk are no holes', () => {
    assert.deepEqual(holesOf(reads({ holes: [[20, 0.4]] })).holes, []);
    assert.deepEqual(holesOf(reads({ holes: [[20, 15]] })).holes, []);
    assert.deepEqual(holesOf(reads({ holes: [[0, 8], [50, 10]] })).holes, []);
});

test('two holes near each other stay two', () => {
    assert.equal(holesOf(reads({ holes: [[20, 1.6], [25, 2]] })).holes.length, 2);
});

test('packets that come after all are told from missing ones', () => {
    const { holes } = holesOf(reads({ holes: [[20, 2]], late: true }));

    assert.equal(holes.length, 1);
    assert.equal(holes[0].cameLate, true);
});

test('a line that loses a fifth all along is broken seconds, not holes', () => {
    const healthy = reads({ seconds: 40 });
    const losing = reads({ seconds: 60, dropEvery: 5 });
    // Healthy for 40 s, then a fifth missing in each second
    const both = losing.map((row, i) => (i < 40 ? healthy[i] : { ...row, packets: healthy[39].packets + row.packets - losing[39].packets }));
    const found = holesOf(both);

    assert.deepEqual(found.holes, []);
    assert.equal(found.brokenS, 19);
});

test('no steady voice: nothing is judged', () => {
    assert.equal(holesOf(reads({ perS: 5 })).steady, false);
    assert.equal(holesOf([]).steady, false);
    assert.equal(voiceOf([{ voice: null }, {}]).heard, null);
});

test('the service\'s own count and the pictures on the same connection', () => {
    const of = (options) => holesOf(reads({ holes: [[22, 2.5]], ...options })).holes[0];

    assert.equal(of({}).service, null);
    assert.equal(of({ service: 'sent' }).service, 'sent');
    assert.equal(of({ service: 'not sent' }).service, 'not sent');
    assert.equal(of({}).rest, null);
    assert.equal(of({ pictures: 100 }).rest, 'went on');
    assert.equal(of({ pictures: 100, picturesStop: true }).rest, 'quiet');
});

test('a page: nackCount only when Chrome gives it, and a connection agreed anew just before the hole', () => {
    const quiet = page('Camera 1', { holes: [[20, 2]] }, { agreed: [5, 19] }).voice.heard;

    assert.equal(quiet.nackCount, null);
    assert.ok(Math.abs(quiet.holes[0].agreedBeforeMs - 1000) <= 200);
    assert.equal(page('Camera 1', { nack: 0 }).voice.heard.nackCount, 0);
    assert.equal(page('Camera 1', { holes: [[20, 2]] }, { agreed: [5] }).voice.heard.holes[0].agreedBeforeMs, null);
});

test('two hosts quiet at the same time are one hole of the page', () => {
    const both = voiceOf([{ voice: { reads: [...reads({ holes: [[20, 2]] }), ...reads({ holes: [[20, 1.5]], id: 'heard:1:78:0' })], agreed: [], tookMs: [] } }]);

    assert.equal(both.heard.holes.length, 1);
    assert.ok(both.heard.minutes < 1.1);
});

test('the line: the same moment on all pages', () => {
    const report = voiceReport([1, 2, 3, 4].map((n) => page(`Camera ${n}`, { holes: [[20 + n / 20, 1.8]], offset: n / 5 })));

    assert.equal(report.together.verdict, 'same');
    assert.match(report.line, /^The voice: 4 of 4 pages had holes over 0\.5 s, 4 in all = 1\.0\d per page and minute, the longest 1\.\d s/);
    assert.match(report.line, /nearly all pages at the same moment/);
});

test('the line: each page at its own moment', () => {
    const report = voiceReport([1, 2, 3, 4, 5].map((n) => page(`Camera ${n}`, { holes: [[n * 9, 1.8]] })));

    assert.equal(report.together.verdict, 'different');
    assert.match(report.line, /different moments on each page/);
});

test('the line: a part of the pages, one page alone, none', () => {
    assert.equal(voiceReport([1, 2, 3, 4, 5, 6].map((n) => page(`Camera ${n}`, n <= 3 ? { holes: [[20, 1.8]] } : {}))).together.verdict, 'part');
    assert.equal(voiceReport([page('Camera 1', { holes: [[20, 2]] })]).together.verdict, 'alone');
    assert.match(voiceReport([page('Camera 1', {}), page('Camera 2', {})]).line, /^The voice: no hole over 0\.5 s\. 2 pages heard a voice for 2 minutes together\. How often the pages sent themselves was not told\.$/);
    assert.match(voiceReport([{ label: 'Camera 1', role: 'camera', voice: voiceOf([]) }]).line, /no page heard a steady voice/);
});

test('a clean run counts only for pages that send seldom themselves', () => {
    // A receipt every 2 s all along; the other page receives pictures (20 packets a second of its own) until second 120
    const alone = page('Camera 1', { seconds: 240, own: (i) => i / 2 });
    const pictures = page('Camera 2', { seconds: 240, own: (i) => Math.min(i, 120) * 20 + i / 2 });
    const report = voiceReport([alone, pictures]);

    assert.ok(Math.abs(alone.voice.heard.seldomMinutes - 4) <= 0.1, String(alone.voice.heard.seldomMinutes));
    assert.ok(Math.abs(pictures.voice.heard.seldomMinutes - 2) <= 0.1, String(pictures.voice.heard.seldomMinutes));
    assert.equal(report.couldShow, 1);
    assert.match(report.line, /no hole over .* 1 of 2 pages sent seldom themselves for 3 minutes or more: only they could show a way that closes every 30 s\./);
});

test('a beat: seen on one page, also when a beat passes without a hole', () => {
    // 32 s apart, the third one left out
    const report = voiceReport([page('Camera 1', { seconds: 240, holes: [[20, 1.9], [52, 1.6], [116, 2.2], [147.5, 1.8], [180, 2]] })]);

    assert.equal(report.beat.distances, 4);
    assert.ok(Math.abs(report.beat.beatMs - 32000) <= 1000, String(report.beat.beatMs));
    assert.match(report.line, /From one hole to the next on a page: 3\d\.\d s to 6\d\.\d s, .* they keep a beat of about 3[12]\.\d s\./);
    assert.match(voiceHtml(report), /<td>3\d\.\d s, 6\d\.\d s, 3\d\.\d s, 3\d\.\d s<\/td>/);
});

test('a beat at each page\'s own moments does not clear the service', () => {
    const report = voiceReport([0, 6, 12, 18, 24].map((n) => page(`Camera ${n}`, { seconds: 120, holes: [[10 + n, 1.8], [42 + n, 1.8], [74 + n, 1.8]] })));

    assert.equal(report.together.verdict, 'different');
    assert.ok(Math.abs(report.beat.beatMs - 32000) <= 500);
    assert.match(report.line, /in one beat: something each connection has for itself/);
});

test('no beat: uneven distances, too few, the same pair of holes on many pages, one hole', () => {
    const at = (...starts) => ({ holes: starts.map((from) => ({ from: from * 1000 })) });

    assert.equal(beatOf([at(10, 21, 58, 75, 128, 133)]).beatMs, null);
    assert.equal(beatOf([at(10, 42, 74)]).beatMs, null);
    const same = beatOf(Array.from({ length: 20 }, (_, n) => at(10 + n / 50, 42 + n / 50)));
    assert.equal(same.distances, 1);
    assert.equal(same.beatMs, null);
    assert.equal(beatOf([at(10), at()]), null);
    assert.match(voiceReport([page('Camera 1', { holes: [[20, 2]] })]).line, /No page had two, so a beat cannot be seen\./);
});

test('the host\'s own page: whether it sent without a break', () => {
    const host = (holes) => page('Stage host 1', { holes, id: 'sent:0:5:0' }, { role: 'stage' });

    assert.match(voiceReport([page('Camera 1', {}), host([])]).line, /host's own page sent without a break/);
    assert.match(voiceReport([page('Camera 1', {}), host([[20, 2]])]).line, /stopped sending 1 times itself/);
});

test('the report goes through JSON (voice-together.mjs reads it back) and its table escapes', () => {
    const summary = summarise({ role: 'camera', label: 'Camera <1>', startedAtMs: T0, samples: [{ atMs: T0, rows: [], voice: { reads: reads({ holes: [[20, 2]] }), agreed: [], tookMs: [1] } }], errors: [], codes: {} });
    const report = voiceReport(JSON.parse(JSON.stringify([summary])));

    assert.equal(report.pages[0].holes.length, 1);
    const html = voiceHtml(report);
    assert.match(html, /Camera &lt;1&gt;/);
    assert.match(html, /04:00:\d\d\.\d 2\.0 s, \d+ packets missing/);
    assert.equal(voiceHtml(null), '');
});

test('VOICE_WATCH in a page: only voices, received and sent, one look at a time', async () => {
    const asked = [];
    const source = (name, rows) => ({ track: { kind: name.startsWith('audio') ? 'audio' : 'video' }, getStats: async () => {
        asked.push(name);

        return new Map(rows.map((row, i) => [String(i), row]));
    } });
    const listeners = [];
    const pc = {
        connectionState: 'connected', signalingState: 'stable', addEventListener: (name, listener) => listeners.push(listener),
        getTransceivers: () => [
            { currentDirection: 'recvonly', receiver: source('audio in', [{ type: 'inbound-rtp', kind: 'audio', ssrc: 7, timestamp: 1, packetsReceived: 50, packetsLost: 0, nackCount: 2 }, { type: 'remote-outbound-rtp', kind: 'audio', packetsSent: 51, timestamp: 1 }, { type: 'transport', packetsReceived: 90, packetsSent: 4 }]), sender: {} },
            { currentDirection: 'recvonly', receiver: source('video in', []), sender: {} },
            { currentDirection: 'inactive', receiver: source('audio closed', []), sender: {} },
            { currentDirection: 'sendonly', receiver: source('audio unused', []), sender: source('audio out', [{ type: 'outbound-rtp', kind: 'audio', ssrc: 8, timestamp: 1, packetsSent: 40 }]) },
        ],
    };
    const real = { window: globalThis.window, setInterval: globalThis.setInterval };
    let tick = null;
    globalThis.window = { __mspPeers: [pc, { connectionState: 'closed' }] };
    globalThis.setInterval = (callback, ms) => {
        assert.equal(ms, 1000);
        tick = callback;
    };

    try {
        VOICE_WATCH({ everyMs: 1000 });
        tick();
        tick();
        await new Promise((done) => setTimeout(done, 5));

        assert.deepEqual(asked, ['audio in', 'audio out']);
        const voice = globalThis.window.__mspVoice;
        assert.deepEqual(voice.reads.map(({ id, packets, lost, nack, serviceSent, way, own }) => [id.replace(/:\d+$/, ''), packets, lost, nack, serviceSent, way, own]), [['heard:0:7', 50, 0, 2, 51, 90, 4], ['sent:0:8', 40, null, null, null, null, null]]);
        listeners[0]();
        assert.equal(voice.agreed.length, 1);
        assert.equal(voice.tookMs.length, 1);
    } finally {
        globalThis.window = real.window;
        globalThis.setInterval = real.setInterval;
    }
});
