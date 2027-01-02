/**
 * Does a host's voice reach every page without a break? (load-test.md §5.5 "The voice") Pure but for VOICE_WATCH, which
 * runs in the page; pinned by voice.test.mjs.
 *
 * VOICE_WATCH reads the packets of every voice once a second while one is received (or sent: the stage host's page) -
 * only the voice's own statistics, never the whole connection's. COLLECT (stats.mjs) takes the readings along every 5 s.
 *
 * Why packets and not "lost": Chrome does not count a jump of more than 50 packets (1 s of voice) as loss unless it may
 * ask for lost voice packets again (NACK) - a silence of 2 s then shows "0 lost".
 */

/** A hole shorter than this is not reported */
export const HOLE_MS = 500;
/** No packets for longer than this is a muted or stopped microphone, not a hole */
export const MUTED_MS = 10000;
/** Fewer packets a second than this is no steady voice (Opus sends 50) - nothing to judge */
export const STEADY_PER_S = 25;
// The share of a second's packets that is missing: from here on part of a hole / the whole second is one
const PART = 0.15;
const EMPTY = 0.8;
// Two pages' holes this far apart are still the same moment: one reading a second leaves the edges unsharp
const SAME_MOMENT_MS = 500;
// A beat: this many different distances at least, nearly all of them one, two or three beats long (give or take 8 %)
const BEAT_DISTANCES = 4;
const BEAT_SHARE = 0.8;
const BEAT_OFF = 0.08;
const BEAT_TIMES = 3;
/**
 * A way that closes until the page itself sends again shows only where the page sends seldom: pictures it receives make it
 * send many times a second. Up to this many own packets a second = seldom (the browser's life checks are not in the count)
 */
const SELDOM_PER_S = 2;
/** So many minutes of it, and a page would have shown a way that closes every 30 s */
export const SELDOM_MINUTES = 3;

/**
 * Runs in the page before its scripts, after PEER_HOOK. Changes nothing of the page: it reads, and listens to
 * `signalingstatechange` (a connection agreed anew)
 */
export function VOICE_WATCH({ everyMs }) {
    const voice = { reads: [], agreed: [], tookMs: [] };
    const known = new WeakSet();
    let busy = false;
    window.__mspVoice = voice;

    const readOne = async (source, type, peer) => {
        const report = await source.getStats();
        let row = null;
        let service = null;
        let way = null;

        report.forEach((s) => {
            if (s.type === type && s.kind === 'audio') {
                row = s;
            } else if (s.type === 'remote-outbound-rtp' && s.kind === 'audio') {
                service = s;
            } else if (s.type === 'transport') {
                way = s;
            }
        });

        if (row !== null) {
            voice.reads.push({
                at: row.timestamp,
                id: `${type === 'outbound-rtp' ? 'sent' : 'heard'}:${peer}:${row.ssrc}:${Math.round(performance.timeOrigin)}`,
                packets: (type === 'outbound-rtp' ? row.packetsSent : row.packetsReceived) ?? 0,
                lost: row.packetsLost ?? null,
                // Everything that came on this connection, pictures too
                way: type === 'outbound-rtp' ? null : way?.packetsReceived ?? null,
                // What the page itself sent on it
                own: type === 'outbound-rtp' ? null : way?.packetsSent ?? null,
                nack: row.nackCount ?? null,
                serviceSent: service === null ? null : service.packetsSent ?? null,
                serviceAt: service === null ? null : service.timestamp ?? null,
            });
        }
    };

    const look = async () => {
        const peers = window.__mspPeers ?? [];
        const started = performance.now();
        const reads = [];

        peers.forEach((pc, peer) => {
            if (pc.connectionState === 'closed') {
                return;
            }

            if (!known.has(pc)) {
                known.add(pc);
                pc.addEventListener('signalingstatechange', () => {
                    if (pc.signalingState === 'stable') {
                        voice.agreed.push({ at: Date.now(), peer });
                    }
                });
            }

            for (const { currentDirection, receiver, sender } of pc.getTransceivers()) {
                if (/recv/.test(currentDirection ?? '') && receiver?.track?.kind === 'audio') {
                    reads.push(readOne(receiver, 'inbound-rtp', peer));
                }

                if (/send/.test(currentDirection ?? '') && sender?.track?.kind === 'audio') {
                    reads.push(readOne(sender, 'outbound-rtp', peer));
                }
            }
        });

        if (reads.length > 0) {
            await Promise.allSettled(reads);
            voice.tookMs.push(performance.now() - started);
        }
    };

    setInterval(() => {
        // A page too busy to answer is not asked a second time
        if (!busy) {
            busy = true;
            look().catch(() => {}).finally(() => {
                busy = false;
            });
        }
    }, everyMs);
}

const median = (values) => {
    const sorted = [...values].sort((a, b) => a - b);

    return sorted.length === 0 ? null : sorted[Math.floor(sorted.length / 2)];
};

/** The seconds between two readings of one stream; a counter that started again begins a new piece */
function secondsOf(reads) {
    const sorted = [...reads].sort((a, b) => a.at - b.at);
    const seconds = [];

    for (let i = 1; i < sorted.length; i++) {
        const [before, now] = [sorted[i - 1], sorted[i]];

        if (now.at > before.at && now.packets >= before.packets) {
            seconds.push({ from: before.at, to: now.at, got: now.packets - before.packets, own: now.own == null || before.own == null ? null : now.own - before.own, lost: now.lost === null || before.lost === null ? null : now.lost - before.lost });
        }
    }

    return seconds;
}

/**
 * Did the service send what the page missed? Its own count (remote-outbound-rtp, told every few seconds) against the
 * page's, before and after the hole. Some services hand on the sender's count, so this is a hint, never the proof
 *
 * @returns {'sent'|'not sent'|null}
 */
function serviceOf(reads, hole) {
    const receivedAt = (at) => {
        const after = reads.find((read) => read.at >= at);
        const before = reads.findLast((read) => read.at <= at);

        if (!after || !before) {
            return null;
        }

        return after.at === before.at ? after.packets : before.packets + ((after.packets - before.packets) * (at - before.at)) / (after.at - before.at);
    };
    const told = reads.filter((read) => read.serviceSent !== null && read.serviceAt !== null);
    const before = told.findLast((read) => read.serviceAt <= hole.from);
    const after = told.find((read) => read.serviceAt >= hole.to);
    const [had, has] = [before && receivedAt(before.serviceAt), after && receivedAt(after.serviceAt)];

    if (!Number.isFinite(had) || !Number.isFinite(has)) {
        return null;
    }

    const share = ((after.serviceSent - has) - (before.serviceSent - had)) / hole.missing;

    return share >= 0.6 ? 'sent' : share <= 0.3 ? 'not sent' : null;
}

/**
 * Did the rest of the voice's connection (pictures) go on during the hole? 'quiet' = the way to this page or the whole
 * connection, 'went on' = the voice alone stopped; null = nothing else came on it anyway
 */
function restOf(reads, hole) {
    const rest = (from, to) => {
        const inside = reads.filter((read) => read.at >= from && read.at <= to && read.way !== null);
        const [a, b] = [inside[0], inside[inside.length - 1]];

        return inside.length < 2 ? null : ((b.way - a.way - (b.packets - a.packets)) * 1000) / (b.at - a.at);
    };
    const usual = rest(hole.from - 6000, hole.from);
    // The readings wholly inside the hole; a short hole has none
    const during = rest(hole.from, hole.to);

    if (usual === null || during === null || usual < 10) {
        return null;
    }

    return during >= usual / 2 ? 'went on' : during <= usual / 5 ? 'quiet' : null;
}

/**
 * The holes of one stream. One reading a second: a hole = the whole seconds without packets and the two part-seconds at
 * its edges, its length = the packets missing at the stream's own rate. Three or more part-seconds in a row are a bad
 * line that loses some packets all the time - counted apart (`brokenS`), not a hole
 */
export function holesOf(reads) {
    const all = secondsOf(reads);
    const first = all.findIndex((second) => second.got > 0);
    const last = all.findLastIndex((second) => second.got > 0);
    // Before the first packet and after the last one nobody talked; the seconds they fall into are part-seconds anyway
    const seconds = first === -1 ? [] : all.slice(first + 1, last);
    const perMs = median(seconds.filter((second) => second.got > 0).map((second) => second.got / (second.to - second.from)));

    if (perMs === null || perMs * 1000 < STEADY_PER_S || seconds.length < 5) {
        return { steady: false, perS: perMs === null ? null : perMs * 1000, from: null, to: null, holes: [], brokenS: 0, seldomMinutes: null };
    }

    const sorted = [...reads].sort((a, b) => a.at - b.at);
    const missing = seconds.map((second) => (second.to - second.from) * perMs - second.got);
    const kind = seconds.map((second, i) => {
        const share = missing[i] / ((second.to - second.from) * perMs);

        return share >= EMPTY ? 'empty' : share >= PART ? 'part' : 'full';
    });
    const used = new Set();
    const holes = [];
    let brokenS = 0;

    const add = (a, b) => {
        for (let i = a; i <= b; i++) {
            used.add(i);
        }

        const lacking = missing.slice(a, b + 1).reduce((x, y) => x + y, 0);
        const ms = lacking / perMs;

        if (ms <= HOLE_MS || ms > MUTED_MS) {
            return;
        }

        // Whole seconds between the edges: it runs to the end of the first one and from the start of the last one
        const from = a === b ? seconds[a].from : seconds[a].to - missing[a] / perMs;
        const to = a === b ? seconds[b].to : seconds[b].from + missing[b] / perMs;
        const next = seconds.slice(b + 1, b + 3);
        const extra = next.reduce((sum, second) => sum + Math.max(0, second.got - (second.to - second.from) * perMs), 0);
        const losses = seconds.slice(a, b + 2).map((second) => second.lost);
        const hole = { from, to, ms, missing: Math.round(lacking), cameLate: extra >= lacking / 2, countedLost: losses.every((lost) => lost === null) ? null : losses.reduce((sum, lost) => sum + (lost ?? 0), 0) };
        holes.push({ ...hole, service: serviceOf(sorted, hole), rest: restOf(sorted, hole) });
    };

    for (let i = 0; i < kind.length; i++) {
        if (kind[i] !== 'empty') {
            continue;
        }

        let end = i;

        while (kind[end + 1] === 'empty') {
            end += 1;
        }

        add(kind[i - 1] === 'part' && !used.has(i - 1) ? i - 1 : i, kind[end + 1] === 'part' ? end + 1 : end);
        i = end;
    }

    for (let i = 0; i < kind.length; i++) {
        if (kind[i] !== 'part' || used.has(i)) {
            continue;
        }

        let end = i;

        while (kind[end + 1] === 'part' && !used.has(end + 1)) {
            end += 1;
        }

        if (end - i >= 2) {
            brokenS += end - i + 1;
        } else {
            add(i, end);
        }

        i = end;
    }

    const told = seconds.filter((second) => second.own !== null);
    const seldomMinutes = told.length === 0 ? null : told.filter((second) => second.own * 1000 <= SELDOM_PER_S * (second.to - second.from)).reduce((sum, second) => sum + second.to - second.from, 0) / 60000;

    return { steady: true, seldomMinutes, perS: perMs * 1000, from: seconds[0].from, to: seconds[seconds.length - 1].to, holes: holes.sort((a, b) => a.from - b.from), brokenS };
}

/**
 * One page: its voices' holes, two voices quiet at once = one hole
 *
 * @param {Array<{voice?: {reads: object[], agreed: object[], tookMs: number[]}}>} samples
 * @returns {{heard: object|null, sent: object|null, tookMs: number[]}} null = no steady voice
 */
export function voiceOf(samples) {
    const taken = samples.map((sample) => sample.voice).filter(Boolean);
    const reads = taken.flatMap((voice) => voice.reads);
    const agreed = taken.flatMap((voice) => voice.agreed).sort((a, b) => a.at - b.at);

    const side = (prefix) => {
        const streams = [...Map.groupBy(reads.filter((read) => read.id.startsWith(prefix)), (read) => read.id).entries()]
            .map(([id, own]) => ({ id, own, ...holesOf(own) })).filter((stream) => stream.steady);

        if (streams.length === 0) {
            return null;
        }

        const holes = [];

        for (const hole of streams.flatMap((stream) => stream.holes.map((one) => ({ ...one, peer: Number(stream.id.split(':')[1]) }))).sort((a, b) => a.from - b.from)) {
            const before = holes[holes.length - 1];

            if (before && hole.from < before.to) {
                if (hole.ms > before.ms) {
                    holes[holes.length - 1] = hole;
                }

                continue;
            }

            holes.push(hole);
        }

        const minutes = union(streams).reduce((sum, [from, to]) => sum + to - from, 0) / 60000;
        const nacks = reads.filter((read) => read.id.startsWith(prefix) && read.nack !== null).map((read) => read.nack);

        return {
            perS: median(streams.map((stream) => stream.perS)),
            minutes,
            // The longest-heard voice speaks for the page: two voices on one connection are not twice the time
            seldomMinutes: streams.reduce((most, stream) => (stream.seldomMinutes === null ? most : Math.max(most ?? 0, stream.seldomMinutes)), null),
            spans: union(streams),
            // `agreedBeforeMs`: how long before the hole this connection was agreed anew (null: not in the 3 s before)
            holes: holes.map(({ peer, ...hole }) => {
                const last = agreed.findLast((one) => one.peer === peer && one.at <= hole.from + SAME_MOMENT_MS);

                return { ...hole, agreedBeforeMs: last && hole.from - last.at <= 3000 ? Math.max(0, Math.round(hole.from - last.at)) : null };
            }),
            longestMs: holes.length === 0 ? null : Math.max(...holes.map((hole) => hole.ms)),
            brokenS: streams.reduce((sum, stream) => sum + stream.brokenS, 0),
            // Chrome gives nackCount only when it may ask for lost voice packets again
            nackCount: nacks.length === 0 ? null : Math.max(...nacks),
            serviceCounts: reads.some((read) => read.id.startsWith(prefix) && read.serviceSent !== null),
        };
    };

    return { heard: side('heard:'), sent: side('sent:'), tookMs: taken.flatMap((voice) => voice.tookMs) };
}

function union(streams) {
    const spans = [];

    for (const { from, to } of [...streams].sort((a, b) => a.from - b.from)) {
        const before = spans[spans.length - 1];

        if (before && from <= before[1]) {
            before[1] = Math.max(before[1], to);
        } else {
            spans.push([from, to]);
        }
    }

    return spans;
}

/** From the start of one hole to the start of the next on the same page, in ms */
const distancesOf = (holes) => holes.slice(1).map((hole, i) => hole.from - holes[i].from);

/**
 * Do the holes keep a beat? A beat may pass without a hole, so a distance counts as one, two or three beats. Pages with
 * the same two holes give one distance, not one each: twenty pages that saw one pair prove no beat
 *
 * @param {Array<{holes: Array<{from: number}>}>} pages
 * @returns {{distances: number, medianMs: number, shortestMs: number, longestMs: number, beatMs: number|null}|null} null = no page had two
 */
export function beatOf(pages) {
    const pairs = [];

    for (const { holes } of pages) {
        distancesOf(holes).forEach((ms, i) => {
            const from = holes[i].from;

            if (!pairs.some((pair) => Math.abs(pair.from - from) <= 2 * SAME_MOMENT_MS && Math.abs(pair.from + pair.ms - from - ms) <= 2 * SAME_MOMENT_MS)) {
                pairs.push({ from, ms });
            }
        });
    }

    if (pairs.length === 0) {
        return null;
    }

    const all = pairs.map(({ ms }) => ms);
    const timesOf = (ms, beat) => {
        const times = Math.round(ms / beat);

        return times >= 1 && times <= BEAT_TIMES && Math.abs(ms - times * beat) <= beat * BEAT_OFF ? times : null;
    };
    let best = [];

    for (const beat of all) {
        const fitting = all.filter((ms) => timesOf(ms, beat) !== null).map((ms) => ms / timesOf(ms, beat));
        best = fitting.length > best.length ? fitting : best;
    }

    const keeps = all.length >= BEAT_DISTANCES && best.length / all.length >= BEAT_SHARE;

    return {
        distances: all.length,
        medianMs: median(all),
        shortestMs: all.reduce((a, b) => Math.min(a, b)),
        longestMs: all.reduce((a, b) => Math.max(a, b)),
        beatMs: keeps ? median(best) : null,
    };
}

const s = (value) => `${(value / 1000).toFixed(1)} s`;

/**
 * All pages of a run - or of several runs at once (voice-together.mjs: one report a server)
 *
 * @param {Array<{label: string, role: string, voice: object|null}>} devices
 */
export function voiceReport(devices) {
    const pages = devices.filter((device) => device.voice?.heard).map(({ label, role, voice }) => ({ label, role, ...voice.heard }));
    const hosts = devices.filter((device) => device.voice?.sent).map(({ label, voice }) => ({ label, ...voice.sent }));
    const took = devices.flatMap((device) => device.voice?.tookMs ?? []);
    const cost = { readings: took.length, tookMedianMs: median(took), tookLongestMs: took.length === 0 ? null : took.reduce((a, b) => Math.max(a, b), 0) };
    const hostHoles = hosts.reduce((sum, host) => sum + host.holes.length, 0);
    const hostLine = hosts.length === 0 ? '' : hostHoles === 0 ? ' The host\'s own page sent without a break.' : ` The host's own page stopped sending ${hostHoles} times itself.`;

    if (pages.length === 0) {
        return { line: `The voice: no page heard a steady voice, so nothing is judged.${hostLine}`, together: null, beat: null, couldShow: 0, pages, hosts, cost };
    }

    const minutes = pages.reduce((sum, page) => sum + page.minutes, 0);
    const holes = pages.flatMap((page) => page.holes.map((hole) => ({ ...hole, label: page.label })));
    const withHoles = pages.filter((page) => page.holes.length > 0);
    const broken = pages.reduce((sum, page) => sum + page.brokenS, 0);
    const brokenLine = broken === 0 ? '' : ` Besides, ${broken} seconds in which a voice lost some packets all along.`;
    const seldom = pages.filter((page) => page.seldomMinutes !== null);
    const couldShow = seldom.filter((page) => page.seldomMinutes >= SELDOM_MINUTES).length;
    const showLine = seldom.length === 0 ? ' How often the pages sent themselves was not told.' : ` ${couldShow} of ${pages.length} pages sent seldom themselves for ${SELDOM_MINUTES} minutes or more: only they could show a way that closes every 30 s.`;
    const heard = `${pages.length} ${pages.length === 1 ? 'page' : 'pages'} heard a voice for ${minutes.toFixed(0)} minutes together`;

    if (holes.length === 0) {
        return { line: `The voice: no hole over ${HOLE_MS / 1000} s. ${heard}.${showLine}${brokenLine}${hostLine}`, together: null, beat: null, couldShow, pages, hosts, cost };
    }

    // For every hole: how many of the other pages listening at that moment had one, too
    const shares = holes.map((hole) => {
        const middle = (hole.from + hole.to) / 2;
        const others = pages.filter((page) => page.label !== hole.label && page.spans.some(([from, to]) => from <= middle && middle <= to));

        return others.length === 0 ? null : others.filter((page) => page.holes.some((one) => one.from - SAME_MOMENT_MS <= middle && middle <= one.to + SAME_MOMENT_MS)).length / others.length;
    }).filter((share) => share !== null);
    const average = shares.length === 0 ? null : shares.reduce((a, b) => a + b, 0) / shares.length;
    // What chance alone gives: the part of the time a page spends within reach of one of its holes
    const chance = holes.reduce((sum, hole) => sum + hole.to - hole.from + 2 * SAME_MOMENT_MS, 0) / (minutes * 60000);
    const verdict = average === null ? 'alone' : average >= 0.7 ? 'same' : average <= Math.max(0.15, chance * 2) ? 'different' : 'part';
    const beat = beatOf(pages);
    const words = {
        alone: 'No other page listened then, so nothing can be said about the same moment.',
        same: 'They come on nearly all pages at the same moment: that is the host\'s line, the service, or this server\'s own line.',
        different: beat?.beatMs ? 'They come at different moments on each page, but in one beat: something each connection has for itself - its line, the browser, or the service\'s side of it.' : 'They come at different moments on each page: that is the single lines or pages, not the host and not the service as a whole.',
        part: 'They come on a part of the pages at the same moment: read the table.',
    }[verdict];
    const between = beat === null ? ' No page had two, so a beat cannot be seen.'
        : ` From one hole to the next on a page: ${beat.distances === 1 ? s(beat.medianMs) : `${s(beat.shortestMs)} to ${s(beat.longestMs)}`}${beat.distances < 3 ? '' : `, ${s(beat.medianMs)} in the middle`}; ${beat.beatMs !== null ? `they keep a beat of about ${s(beat.beatMs)}` : beat.distances < BEAT_DISTANCES ? 'too few to tell a beat' : 'no beat'}.`;
    const longest = holes.reduce((a, b) => (b.ms > a.ms ? b : a));
    const line = `The voice: ${withHoles.length} of ${pages.length} pages had holes over ${HOLE_MS / 1000} s, ${holes.length} in all = ${(holes.length / minutes).toFixed(2)} per page and minute, the longest ${s(longest.ms)} (${longest.label}). ${words}${between}${showLine}${brokenLine}${hostLine}`;

    return { line, together: { verdict, share: average, chance }, beat, couldShow, pages, hosts, cost };
}

const escape = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

export function voiceHtml(voice) {
    if (!voice) {
        return '';
    }

    const clock = (at) => new Date(at).toISOString().slice(11, 21);
    const row = (page, role) => `<tr class="${page.holes.length === 0 ? 'ok' : 'bad'}"><td>${escape(page.label)}</td><td>${escape(role)}</td><td>${page.minutes.toFixed(1)}</td><td>${page.seldomMinutes == null ? 'not told' : page.seldomMinutes.toFixed(1)}</td><td>${page.perS.toFixed(0)}</td><td>${page.holes.length}</td><td>${(page.holes.length / page.minutes).toFixed(2)}</td><td>${page.longestMs === null ? '-' : s(page.longestMs)}</td><td>${distancesOf(page.holes).map(s).join(', ') || '-'}</td><td>${page.brokenS}</td><td>${page.nackCount ?? 'not given'}</td><td>${page.holes.map((hole) => escape([
        `${clock(hole.from)} ${s(hole.ms)}, ${hole.missing} packets missing`,
        hole.countedLost === null ? null : `${hole.countedLost} counted as lost`,
        hole.cameLate ? 'came late' : null,
        hole.service === null ? null : `service says: ${hole.service}`,
        hole.rest === null ? null : hole.rest === 'quiet' ? 'the pictures on this connection stopped, too' : 'the pictures on this connection went on',
        hole.agreedBeforeMs === null ? null : `connection agreed anew ${s(hole.agreedBeforeMs)} before`,
    ].filter(Boolean).join(', '))).join('<br>') || '-'}</td></tr>`;

    return `<h2>The voice</h2><p><strong>${escape(voice.line)}</strong></p>
<table><tr><th>Page</th><th>Role</th><th>Minutes heard</th><th>Of them sending seldom itself</th><th>Packets a second</th><th>Holes over ${HOLE_MS / 1000} s</th><th>Per minute</th><th>Longest</th><th>From one hole to the next</th><th>Broken seconds</th><th>nackCount</th><th>Each hole (UTC)</th></tr>${voice.hosts.map((host) => row(host, 'sends')).join('')}${voice.pages.map((page) => row(page, page.role)).join('')}</table>
<p>Packets read once a second: the edges of a hole are right to some tenths of a second, one inside a single second only to that second. A hole's length = the packets missing at the voice's own rate. "Counted as lost" can be 0 although packets are missing: without nackCount Chrome does not count a hole of over 1 s. "Service says" = its own count of sent packets; it may be handed on from the host's, so a hint only. ${voice.together?.share == null ? '' : `When a page had a hole, ${Math.round(voice.together.share * 100)} % of the other pages had one, too (by chance: ${Math.round(Math.min(1, voice.together.chance) * 100)} %). `}Reading it: ${voice.cost.readings} readings, ${voice.cost.tookMedianMs === null ? '-' : voice.cost.tookMedianMs.toFixed(1)} ms each in the middle, ${voice.cost.tookLongestMs === null ? '-' : voice.cost.tookLongestMs.toFixed(0)} ms at most (waiting included).</p>`;
}
