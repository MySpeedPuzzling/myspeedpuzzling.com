/**
 * What a host's page plays of the hall (docs/features/online-competitions/venue-parts.md §4 "Hosts hear the lounge"): the
 * lounge's open microphones on the stage page and on the moderation page, and on the stage page the other hosts too.
 *
 * - **Whom**: the same rule as the lounge's own listening. Our server says who may be heard (`heard`, LoungeVenue - the
 *   list every phone in the lounge gets), the session is told it (setVoices(): a voice taken off is silent at once), and
 *   only a microphone on that list is asked for (host_voices.js mayBeHeardIn()) - while the lounge is open and the switch
 *   is on. A solver, somebody at the microphone test, somebody muted or taken out is not on it.
 * - **How long a list counts** (the phones' rule for cameras, lounge_panel.js: an answer counts from when the server built
 *   it, never from before the hall was joined): LIST_COUNTS_FOR_MS, then nobody is heard and the line says so. A new session,
 *   a connection that broke and switching off forget it; `ask` is called for a new one, and only an answer asked for after
 *   that (reading()) counts.
 * - **What it costs**: a voice is received only while it is on that list (the server opens at most 12 by itself) - the
 *   number of people in the hall changes nothing.
 * - **Once**: one window of a browser plays the lounge (Web Locks, SoundTurn): the one whose switch was tapped last; the
 *   other one waits and takes over when that one goes. The other hosts have a turn of their own (two stage pages of one
 *   host), and a host with the stage and the control room open is played once (hostVoices()). Two computers side by side
 *   cannot know of each other. Nobody hears themselves: the session leaves the page's own person out. A window that cannot
 *   get into the hall (setLink(), NO_HALL) lets its turns go, and waits in line once it is in.
 * - **The browser refuses to play**: `blocked` - the page shows "Tap to hear", startAudio() is that tap.
 *
 * No DOM at import: the box for the elements, the locks, the timers and the analysers are injected
 * (tests/online-lounge-sound-harness.mjs).
 */

import { hostVoices, mayBeHeardIn } from './host_voices.js';
import { levelOf } from './mic_level.js';

const EVERY_HOST = 'h:*';
const AUDIO_PLAYBACK_CHANGED = 'audioPlaybackChanged';
// "Listen to the Lounge" (venue-parts.md §3 "As built: A - Stage"): off until the host turns it on - the key of before
// (`msp:stage:lounge-sound`, on by itself at a join) is not read
const STORAGE_KEY = 'msp:stage:listen-lounge';
// A lock is granted a moment after it is asked for - only what lasts is "in your other window"
export const ELSEWHERE_AFTER_MS = 500;
export const LEVEL_EVERY_MS = 200;
// Marked this long after the last loud moment: words have gaps
export const SPEAKING_FOR_MS = 800;
const LOUD_FROM = 0.06;
// Three polls without a good answer: somebody muted, taken out or solving by now may be on the list
export const LIST_COUNTS_FOR_MS = 15000;
// The link's states (console_room.js RoomLink) in which this window plays nothing, for good or for long
const NO_HALL = ['unavailable', 'forbidden', 'sign_in', 'unreachable'];

export const levelHeard = (level) => level >= LOUD_FROM;

/** This browser's own choice on the stage page: 'on' | 'off' | null (never chosen) */
export function storedChoice(storage) {
    try {
        const kept = storage?.getItem(STORAGE_KEY);

        return kept === 'on' || kept === 'off' ? kept : null;
    } catch (e) {
        return null;
    }
}

export function storeChoice(storage, on) {
    try {
        storage?.setItem(STORAGE_KEY, on ? 'on' : 'off');
    } catch (e) {
        // For this visit only
    }
}

/** The stage page's switch "Listen to the Lounge": off unless this browser turned it on - joining the stage changes nothing */
export function soundWanted({ stored }) {
    return stored === 'on';
}

/** The text beside the switch: what is heard, or why nothing is. `connection`: the link's state */
export function loungeLine({ on, open, elsewhere, playing, stale = false, blocked = false, connection = 'connected' }) {
    // "Tap to hear" stands here for another host only: whatever the lounge does, say what the tap is for
    if (blocked && playing === 0) {
        return 'hosts_blocked';
    }

    if (!on) {
        return 'lounge_off';
    }

    if (elsewhere) {
        return 'lounge_elsewhere';
    }

    if (connection !== 'connected') {
        return connection;
    }

    if (open === null) {
        return stale ? 'lounge_stale' : 'connecting';
    }

    if (open && playing > 0) {
        return blocked ? 'lounge_blocked' : 'lounge_hearing';
    }

    return open ? 'lounge_quiet' : 'lounge_closed';
}

/** The switch, its line, "Tap to hear" and who speaks (templates/online_stage/_lounge_sound.html.twig) */
export function drawLoungeSound({ toggle, line, tap, speaking }, status, t) {
    toggle.checked = status.on;
    const text = t(loungeLine(status));

    // A status line is read out when it is written: only when it says something else
    if (line.textContent !== text) {
        line.textContent = text;
    }

    tap.hidden = !status.blocked;
    const names = status.speaking.map(({ name }) => name).filter((name) => typeof name === 'string' && name !== '');
    speaking.textContent = names.length === 0 ? '' : `${t('lounge_speaking')} ${names.join(', ')}`;
}

/**
 * One window of this browser at a time (Web Locks). ask() waits in line, `steal` takes it now (a tap); whoever lost it
 * waits in line again. A browser without locks: every window has its turn.
 */
export class SoundTurn {
    constructor({ locks, name, onChange = () => {} }) {
        this.locks = locks;
        this.name = name;
        this.onChange = onChange;
        this.mine = false;
        this.wanted = false;
        this.ticket = 0;
        this.waiting = null;
        this.letGo = null;
    }

    ask({ steal = false } = {}) {
        if (this.mine || (this.wanted && !steal)) {
            return;
        }

        this.wanted = true;
        this.request(steal);
    }

    request(steal) {
        const ticket = ++this.ticket;
        this.waiting?.abort();
        this.waiting = steal ? null : new AbortController();
        const held = () => {
            if (ticket !== this.ticket) {
                return undefined;
            }

            this.waiting = null;

            return new Promise((resolve) => {
                this.letGo = resolve;
                this.take();
            });
        };

        try {
            Promise.resolve(this.locks.request(this.name, steal ? { steal: true } : { signal: this.waiting.signal }, held))
                .catch((error) => this.refused(ticket, error));
        } catch (e) {
            this.take();
        }
    }

    refused(ticket, error) {
        if (ticket !== this.ticket) {
            return;
        }

        if (!this.mine) {
            // No locks to be had here at all (a browser's privacy setting): rather twice than silent
            if (error?.name !== 'AbortError') {
                this.take();
            }

            return;
        }

        // Another window took it
        this.mine = false;
        this.letGo = null;
        this.request(false);
        this.onChange({ taken: true });
    }

    take() {
        this.mine = true;
        this.onChange({ taken: false });
    }

    release() {
        this.wanted = false;
        this.ticket += 1;
        this.waiting?.abort();
        this.waiting = null;
        this.mine = false;
        this.letGo?.();
        this.letGo = null;
    }
}

// The age of the list is counted on a clock nobody sets (NTP, the user): one put back would keep a list for too long
const browserTimers = () => ({ now: () => performance.now(), set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) });

export class LoungeSound {
    /**
     * @param {object} options
     * @param {Element} options.box                  where the `<audio>` elements stand
     * @param {string} options.day                   the hall: one window per day's hall plays
     * @param {boolean} [options.playsHosts]         the other hosts' voices too (the stage page) - whatever the switch says
     * @param {function(): void} [options.onChange]  status() may say something else
     * @param {function(): void} [options.ask]       the server's `lounge` is needed now: read it, setLounge()
     * @param {LockManager|null} [options.locks]
     * @param {(function(): {level: function(object): number, forget: function(object): void, close: function(): void})|null} [options.createAnalysers]
     */
    constructor({
        box,
        day,
        playsHosts = false,
        onChange = () => {},
        ask = () => {},
        locks = globalThis.navigator?.locks ?? null,
        timers = browserTimers(),
        createAnalysers = streamAnalysers,
    }) {
        this.box = box;
        this.onChange = onChange;
        this.ask = ask;
        this.timers = timers;
        this.createAnalysers = createAnalysers;
        this.session = null;
        this.list = [];
        this.link = null;
        this.lounge = null;
        // The list was too old, or none came: not "connecting" any more
        this.stale = false;
        this.reads = 0;
        this.countsFrom = 0;
        this.ageTimer = null;
        this.told = null;
        this.on = false;
        this.closed = false;
        this.syncing = false;
        this.syncAgain = false;
        this.voices = new Map();
        this.elsewhere = false;
        this.elsewhereTimer = null;
        this.levelTimer = null;
        this.analysers = null;
        this.loudAt = new Map();
        this.speaking = [];
        this.onPlayback = () => this.onChange();
        // The Stage's voices (its answer's `voices`, the host page's state): played with the other hosts, whatever the
        // Lounge's switch - people on the stage are always heard
        this.stageVoices = [];
        // Last: a browser without locks (Safari before 15.4) gives the turn inside the ask, and it plays at once
        this.turn = new SoundTurn({ locks, name: `msp-lounge-sound:${day}`, onChange: ({ taken }) => this.turned(taken) });
        this.hostsTurn = playsHosts ? new SoundTurn({ locks, name: `msp-hosts-sound:${day}`, onChange: () => this.sync() }) : null;
        this.hostsTurn?.ask();
    }

    /** The Stage's voices now (OnlineStageController's state `voices`) - a guest standing there is heard by this */
    setStageVoices(voices) {
        const next = Array.isArray(voices) ? voices.filter((identity) => typeof identity === 'string') : [];

        if (this.closed || JSON.stringify(next) === JSON.stringify(this.stageVoices)) {
            return;
        }

        this.stageVoices = next;
        this.sync();
    }

    /** `tap`: the host asked for it here and now - the sound comes to this window */
    setOn(on, { tap = false } = {}) {
        if (this.closed) {
            return;
        }

        this.on = on;

        if (on) {
            this.askTurn({ steal: tap });
        } else {
            this.turn.release();
            this.forgetElsewhere();
            this.forgetLounge();
        }

        this.sync();
    }

    /** Whether this window is the one that plays the lounge now */
    playsHere() {
        return this.on && this.turn.mine;
    }

    /** Whether the page's connection to the hall is wanted: to play, to get its turn back, or to say why it is not there */
    needsHall() {
        return this.on && (this.turn.mine || this.hasNoHall() || (this.link === 'connected' && !this.elsewhere));
    }

    hasNoHall() {
        return NO_HALL.includes(this.link);
    }

    /** The state of the page's connection to the hall (RoomLink's onStatus); null = none */
    setLink(status) {
        if (this.closed || status === this.link) {
            return;
        }

        this.link = status;

        if (status !== null) {
            this.forgetLounge();
        }

        if (status === 'connected') {
            this.hostsTurn?.ask();

            if (this.on && !this.turn.wanted) {
                this.askTurn();
            }
        }

        if (this.hasNoHall()) {
            this.turn.release();
            this.hostsTurn?.release();
            this.forgetElsewhere();
        }

        this.sync();
        this.askForLounge();
    }

    /** The host starts speaking from this window: everything plays here */
    takeOver() {
        if (this.hasNoHall()) {
            return;
        }

        this.hostsTurn?.ask({ steal: true });

        if (this.on) {
            this.turn.ask({ steal: true });
        }
    }

    /** Taken before the server is asked, handed to setLounge() with the answer: which one is newer, and how old it is */
    reading() {
        this.reads += 1;

        return { read: this.reads, atMs: this.timers.now() };
    }

    /** The server's `lounge` ({open, heard, ageMs}); anything else = no answer, what is in hand stays as long as it counts */
    setLounge(lounge, { read, atMs } = this.reading()) {
        if (this.closed || lounge === null || typeof lounge !== 'object' || typeof lounge.open !== 'boolean' || !Array.isArray(lounge.heard)) {
            return;
        }

        const asOfMs = atMs - (Number.isFinite(lounge.ageMs) && lounge.ageMs > 0 ? lounge.ageMs : 0);

        if (read <= this.countsFrom || this.timers.now() - asOfMs >= LIST_COUNTS_FOR_MS) {
            return;
        }

        this.countsFrom = read;
        this.lounge = { open: lounge.open, heard: lounge.heard, asOfMs };
        this.stale = false;
        this.watchAge(asOfMs);
        this.sync();
    }

    /** Nobody may be heard by what was read until now */
    forgetLounge() {
        this.lounge = null;
        this.told = null;
        this.stale = false;
        this.countsFrom = this.reads;
        this.timers.clear(this.ageTimer);
        this.ageTimer = null;
    }

    /** This window plays the lounge and has no list: a new one now */
    askForLounge() {
        if (this.playsHere() && this.session !== null && this.lounge === null && (this.link === null || this.link === 'connected')) {
            this.stale = false;
            this.watchAge(this.timers.now());
            this.ask();
        }
    }

    watchAge(asOfMs) {
        this.timers.clear(this.ageTimer);
        this.ageTimer = this.timers.set(() => {
            this.ageTimer = null;
            this.lounge = null;
            this.stale = true;
            this.sync();
        }, asOfMs + LIST_COUNTS_FOR_MS - this.timers.now());
    }

    /** The list that counts now - never one too old, also when the timer was late (a computer that slept) */
    heard() {
        return this.lounge?.open === true && this.timers.now() - this.lounge.asOfMs < LIST_COUNTS_FOR_MS ? this.lounge.heard : [];
    }

    setSession(session) {
        this.session?.room?.off?.(AUDIO_PLAYBACK_CHANGED, this.onPlayback);
        this.session = null;
        this.list = [];
        this.letGoOf([...this.voices.keys()]);
        this.session = this.closed ? null : session;
        this.forgetLounge();
        this.session?.room?.on?.(AUDIO_PLAYBACK_CHANGED, this.onPlayback);
        this.sync();
        this.askForLounge();
    }

    setList(list) {
        this.list = list;
        this.sync();
    }

    async startAudio() {
        try {
            await this.session?.room?.startAudio?.();
        } catch (e) {
            // Still blocked: the button stays
        }

        this.onChange();
    }

    status() {
        return {
            on: this.on,
            connection: this.link !== null && this.link !== 'connected' ? this.link : (this.session === null ? 'connecting' : 'connected'),
            open: this.lounge?.open ?? null,
            stale: this.stale,
            elsewhere: this.on && this.elsewhere,
            // The Lounge's voices only - a guest on the stage is the stage's
            playing: [...this.voices.values()].filter(({ entry }) => entry.kind === 'participant' && !this.stageVoices.includes(entry.identity)).length,
            blocked: this.voices.size > 0 && this.session?.room?.canPlaybackAudio === false,
            speaking: this.speaking,
        };
    }

    close() {
        this.setOn(false);
        this.hostsTurn?.release();
        this.setSession(null);
        this.closed = true;
        this.timers.clear(this.levelTimer);
        this.levelTimer = null;
        this.analysers?.close();
        this.analysers = null;
    }

    // ---------------------------------------------------------------- one window

    turned(taken) {
        if (taken) {
            this.elsewhere = true;
        } else {
            this.forgetElsewhere();
        }

        this.sync();
        this.askForLounge();
    }

    askTurn({ steal = false } = {}) {
        if (this.hasNoHall()) {
            return;
        }

        this.turn.ask({ steal });
        this.watchElsewhere();
    }

    watchElsewhere() {
        this.timers.clear(this.elsewhereTimer);
        this.elsewhereTimer = this.turn.mine ? null : this.timers.set(() => {
            this.elsewhere = !this.turn.mine;
            this.onChange();
        }, ELSEWHERE_AFTER_MS);
    }

    forgetElsewhere() {
        this.timers.clear(this.elsewhereTimer);
        this.elsewhereTimer = null;
        this.elsewhere = false;
    }

    // ---------------------------------------------------------------- the voices

    /** Whom this window plays now: entry → at volume 0? */
    wanted() {
        const stageTurn = this.hostsTurn?.mine === true;
        const hosts = stageTurn ? hostVoices(this.list.filter((entry) => entry.kind === 'moderator'), true) : new Map();
        // A guest on the stage: with the hosts, never by the Lounge's switch
        const guests = stageTurn ? this.list.filter((entry) => entry.kind === 'participant' && entry.microphone && this.stageVoices.includes(entry.identity)) : [];
        const heard = this.heard();
        const lounge = this.playsHere()
            ? this.list.filter((entry) => entry.kind === 'participant' && entry.microphone && mayBeHeardIn(entry.identity, heard) && !this.stageVoices.includes(entry.identity))
            : [];

        return new Map([...hosts, ...[...guests, ...lounge].map((entry) => [entry, { silent: false }])]);
    }

    sync() {
        // The session may tell of a change in the middle of what it is asked here: once more after it, never inside it
        if (this.syncing) {
            this.syncAgain = true;

            return;
        }

        this.syncing = true;

        try {
            do {
                this.syncAgain = false;
                this.apply();
            } while (this.syncAgain);
        } finally {
            this.syncing = false;
        }

        this.watchLevels();
        this.onChange();
    }

    apply() {
        // Before anything else: the session silences a voice taken away at once, RealtimeKit sends it for a while longer
        const heard = this.heard();
        const voices = [...new Set([...(heard.length === 0 ? [EVERY_HOST] : heard), ...this.stageVoices])];

        if (this.session !== null && JSON.stringify(voices) !== this.told) {
            this.told = JSON.stringify(voices);
            this.session.setVoices?.(voices);
        }

        const wanted = this.session === null ? new Map() : this.wanted();
        const identities = new Set([...wanted.keys()].map(({ identity }) => identity));
        this.letGoOf([...this.voices.keys()].filter((identity) => !identities.has(identity)));

        for (const [entry, { silent }] of wanted) {
            this.play(entry);
            entry.microphone.track?.setVolume?.(silent ? 0 : 1);
        }
    }

    play(entry) {
        const known = this.voices.get(entry.identity);

        if (known?.publication === entry.microphone) {
            known.entry = entry;

            return;
        }

        this.letGoOf([entry.identity]);
        const audio = this.box.ownerDocument.createElement('audio');
        audio.autoplay = true;
        this.box.append(audio);

        try {
            entry.microphone.setSubscribed?.(true);
            this.voices.set(entry.identity, { entry, audio, publication: entry.microphone, detach: this.session.attach(entry.microphone, audio) ?? null });
        } catch (e) {
            // Attached again with the next change
            audio.remove();
        }
    }

    letGoOf(identities) {
        for (const identity of identities) {
            const voice = this.voices.get(identity);

            if (voice === undefined) {
                continue;
            }

            this.voices.delete(identity);
            this.loudAt.delete(identity);
            this.analysers?.forget(voice.audio.srcObject);
            voice.detach?.();
            voice.audio.remove();

            try {
                voice.publication.setSubscribed?.(false);
            } catch (e) {
                // Gone with the person
            }
        }

        this.speaking = this.speaking.filter(({ identity }) => this.voices.has(identity));
    }

    // ---------------------------------------------------------------- who speaks

    watchLevels() {
        if (this.createAnalysers === null || this.status().playing === 0) {
            this.timers.clear(this.levelTimer);
            this.levelTimer = null;

            return;
        }

        this.levelTimer ??= this.timers.set(() => {
            this.levelTimer = null;
            this.measure();
            this.watchLevels();
        }, LEVEL_EVERY_MS);
    }

    measure() {
        this.analysers ??= this.createAnalysers();
        const now = this.timers.now();
        const speaking = [];

        for (const [identity, { entry, audio, publication }] of this.voices) {
            if (entry.kind !== 'participant') {
                continue;
            }

            if (publication.isMuted !== true && levelHeard(this.analysers.level(audio.srcObject))) {
                this.loudAt.set(identity, now);
            }

            if (now - (this.loudAt.get(identity) ?? -Infinity) <= SPEAKING_FOR_MS) {
                speaking.push({ identity, id: entry.id, name: entry.name });
            }
        }

        if (speaking.map(({ identity }) => identity).join() !== this.speaking.map(({ identity }) => identity).join()) {
            this.speaking = speaking;
            this.onChange();
        }
    }
}

/**
 * How loud the played streams are, beside their playing: nothing of it goes to the loudspeaker. A browser that lets no
 * context run before a tap measures silence - then nobody is marked. `context`: the page's own (the compete page's, unlocked
 * by a tap), or a function giving it - read at every measure, so the context a later tap made (iOS) is the one measured
 * in; never closed here.
 */
export function streamAnalysers({ AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext ?? null, context: given = null } = {}) {
    const nodes = new Map();
    const samples = new Uint8Array(512);
    const pageContext = () => (typeof given === 'function' ? given() : given) ?? null;
    // A context made here (no page context yet) and the one the nodes live in now
    let own = null;
    let current = null;

    const letGo = () => {
        nodes.forEach(({ source }) => source.disconnect());
        nodes.clear();
    };

    return {
        level(stream) {
            const page = pageContext();

            if ((AudioContext === null && page === null && own === null) || !stream?.getAudioTracks?.().length) {
                return 0;
            }

            try {
                if (page !== null && own !== null) {
                    own.close().catch(() => {});
                    own = null;
                }

                const context = page ?? (own ??= new AudioContext());

                if (context !== current) {
                    letGo();
                    current = context;
                }

                // WebKit's `interrupted` too: the page back from the background resumes at the next measure
                if (context.state === 'suspended' || context.state === 'interrupted') {
                    context.resume().catch(() => {});
                }

                if (!nodes.has(stream)) {
                    const source = context.createMediaStreamSource(stream);
                    const analyser = context.createAnalyser();
                    analyser.fftSize = samples.length;
                    source.connect(analyser);
                    nodes.set(stream, { source, analyser });
                }

                nodes.get(stream).analyser.getByteTimeDomainData(samples);

                return levelOf(samples);
            } catch (e) {
                return 0;
            }
        },
        forget(stream) {
            nodes.get(stream)?.source.disconnect();
            nodes.delete(stream);
        },
        close() {
            letGo();
            own?.close().catch(() => {});
            own = null;
            current = null;
        },
    };
}
