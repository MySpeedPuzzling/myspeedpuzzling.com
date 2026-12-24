/**
 * The Broadcast's program page for OBS (docs/features/online-competitions/venue-parts.md §3 "As built: B"): the director's
 * picture (broadcast_program.js) and overlays (broadcast_overlays.js) in a fixed 1920×1080 box, drawn from the program's
 * own answers - `…/state` (every POLL_MS and at a signal, never closer than MIN_BETWEEN_READS_MS), `…/people` (people.js),
 * `…/key` (a hidden viewer in the day's hall, console_room.js RoomLink). DOM adapter only; the rules live in the modules
 * it draws with.
 *
 * - **Sound**: only the state's `voices`, by exact id (the session's list and this page's check both) - never a call of
 *   the control room, never the Lounge. OBS plays sound without a tap.
 * - **Nothing of ours in a stream**: no connection words, no "video down" line, no error - a lost video is an empty
 *   picture until it is back; a link that stops opening (404: regenerated, "Broadcast" off) leaves the video, stops the
 *   sound and draws nothing more.
 * - Every read carries the page's own random id (`page`): the director sees "Program pages connected: N".
 */

import { PeopleDirectory, readPeople } from './people.js';
import { ProgramPicture, speakerName } from './broadcast_program.js';
import { clockText, inExtraTime, OverlayLayer, overlaysOn, stripRows } from './broadcast_overlays.js';
import { RoomLink } from './console_room.js';
import { OfficialResultsEvents } from '../official_results_events.js';
import { uuidv7 } from '../uuid_v7.js';
import { withSeatNames } from './seat_names.js';

export const POLL_MS = 10_000;
export const MIN_BETWEEN_READS_MS = 2000;
export const SIGNAL_JITTER_MS = 800;

/** The voices the page plays: exact ids of the state's list - `*` or a pattern never counts */
export function heardVoices(state) {
    const voices = Array.isArray(state?.voices) ? state.voices : [];

    return voices.filter((voice) => typeof voice === 'string' && voice !== '' && !voice.includes('*'));
}

/** The microphones of the room to play now: listed by the session and named in the voices */
export function soundsToPlay(list, voices) {
    return (Array.isArray(list) ? list : [])
        .filter((entry) => entry?.microphone !== null && entry?.microphone !== undefined && voices.includes(entry.identity))
        .map((entry) => ({ key: `${entry.identity}#microphone`, publication: entry.microphone }));
}

export class ProgramPage {
    /**
     * @param {HTMLElement} root  #msp-program
     */
    constructor(root, {
        fetch: request = (...args) => globalThis.fetch(...args),
        now = () => Date.now(),
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
        random = () => Math.random(),
        pageId = uuidv7(),
        createEvents = (options) => new OfficialResultsEvents(options),
        createLink = (options) => new RoomLink(options),
        // A commentator seat's page (online_broadcast_seat_controller.js) draws the same picture: a host's seat reads with
        // its session and the CSRF header, and hears of the state, the session and the end
        credentials = 'omit',
        csrfToken = '',
        onState = () => {},
        onSession = () => {},
        onLost = () => {},
        onGone = () => {},
        ownTrack = () => null,
    } = {}) {
        this.root = root;
        this.request = request;
        this.now = now;
        this.schedule = schedule;
        this.cancel = cancel;
        this.random = random;
        this.pageId = pageId;
        this.createEvents = createEvents;
        this.createLink = createLink;
        this.credentials = credentials;
        this.csrfToken = csrfToken;
        this.hooks = { onState, onSession, onLost, onGone };
        this.ownTrack = ownTrack;
        this.urls = readJson(root, 'data-urls') ?? {};
        this.topics = readJson(root, 'data-topics') ?? [];
        this.hub = root.getAttribute('data-hub') ?? '';
        this.texts = readJson(root, 'data-texts') ?? {};
        this.video = root.getAttribute('data-video') === 'true';
        this.state = null;
        this.session = null;
        this.link = null;
        this.serverOffsetMs = 0;
        this.reading = false;
        this.readAgain = false;
        this.lastReadAt = -Infinity;
        this.readTimer = null;
        this.pollTimer = null;
        this.clockTimer = null;
        this.gone = false;
        this.sounds = new Map();
        this.list = [];
        this.offs = [];
    }

    t(key) {
        return typeof this.texts[key] === 'string' ? this.texts[key] : '';
    }

    start() {
        const preview = this.root.querySelector('[data-program-picture]');
        const overlays = this.root.querySelector('[data-program-overlays]');
        this.soundsBox = this.root.querySelector('[data-program-sounds]');
        // The commentator seats on air are named by their labels (the state's `seats`)
        this.people = withSeatNames(new PeopleDirectory({ load: () => readPeople(this.urls.people) }));
        this.picture = new ProgramPicture({ box: preview, t: (key) => this.t(key), people: this.people, onDrawn: () => this.drawOverlays(), onAir: true, ownTrack: this.ownTrack });
        this.overlayLayer = new OverlayLayer(overlays, (key) => this.t(key));
        this.offPeople = this.people.onChange(() => {
            this.picture.renderPreview();
            this.drawOverlays();
        });

        if (this.hub !== '' && this.topics.length > 0) {
            this.events = this.createEvents({
                subscription: { url: this.hub, topics: this.topics, public: true },
                refresh: () => {
                    this.ask(SIGNAL_JITTER_MS);

                    return Promise.resolve('ok');
                },
                // Every message on these data-free topics means "read again"
                onMessage: () => this.ask(SIGNAL_JITTER_MS),
            });
            this.events.start();
        }

        // The clock overlay counts every second, on the server's time
        this.clockTimer = setInterval(() => this.drawOverlays(), 1000);
        this.read();
    }

    /** A read soon - spaced MIN_BETWEEN_READS_MS from the last one, a little apart from other pages */
    ask(maxJitterMs = 0) {
        if (this.gone || this.readTimer !== null) {
            return;
        }

        const wait = Math.max(0, this.lastReadAt + MIN_BETWEEN_READS_MS - this.now()) + Math.round(this.random() * maxJitterMs);
        this.readTimer = this.schedule(() => {
            this.readTimer = null;
            this.read();
        }, wait);
    }

    async read() {
        if (this.gone) {
            return;
        }

        if (this.reading) {
            this.readAgain = true;

            return;
        }

        this.reading = true;
        this.lastReadAt = this.now();
        this.cancel(this.pollTimer);
        let next = POLL_MS;

        try {
            const response = await this.request(withPage(this.urls.state, this.pageId), {
                cache: 'no-store',
                credentials: this.credentials,
                headers: { Accept: 'application/json' },
            });

            if (response.status === 404) {
                this.leave();

                return;
            }

            if (response.status === 429) {
                next = Math.max(POLL_MS, (Number.parseInt(response.headers.get('Retry-After') ?? '', 10) || 10) * 1000);
            } else if (response.ok) {
                this.took(await response.json());
            }
        } catch (e) {
            // The next poll
        } finally {
            this.reading = false;
        }

        if (this.gone) {
            return;
        }

        if (this.readAgain) {
            this.readAgain = false;
            this.ask(0);
        }

        this.pollTimer = this.schedule(() => this.read(), next);
    }

    took(state) {
        if (state === null || typeof state !== 'object') {
            return;
        }

        this.state = state;

        if (Number.isFinite(state.serverNowMs)) {
            this.serverOffsetMs = state.serverNowMs - this.now();
        }

        this.people.setSeats(state.seats);
        this.session?.setVoices?.(heardVoices(state));
        this.picture.draw(state);
        this.syncSounds();
        this.drawOverlays();
        this.hooks.onState(state);

        if (this.video && this.link === null && typeof this.urls.key === 'string') {
            this.joinHall();
        }
    }

    joinHall() {
        this.link = this.createLink({
            tokenUrl: this.urls.key,
            room: 'hall',
            csrfToken: this.csrfToken,
            joinOptions: {
                people: this.people,
                showUnnamed: true,
                // Only what the picture shows is received - never every camera of the hall
                connectOptions: { autoSubscribe: false },
            },
            onSession: (session) => this.joined(session),
            onLost: () => this.lost(),
            // Never a word in the picture: the stream shows nothing until the video is back
            onStatus: () => {},
        });
        this.link.connect();
    }

    joined(session) {
        this.session = session;
        session.setVoices?.(heardVoices(this.state));
        this.picture.setSession(session);
        this.offs.push(session.onParticipants((list) => {
            this.list = Array.isArray(list) ? list : [];
            this.picture.setList(this.list);
            this.syncSounds();
        }));
        this.hooks.onSession(session);
    }

    lost() {
        this.offs.splice(0).forEach((off) => off());
        this.picture.lost();
        this.session = null;
        this.list = [];
        this.syncSounds();
        this.hooks.onLost();
    }

    syncSounds() {
        const wanted = new Map(soundsToPlay(this.list, heardVoices(this.state)).map((sound) => [sound.key, sound]));

        for (const [key, view] of this.sounds) {
            if (!wanted.has(key)) {
                view.detach?.();
                view.publication?.setSubscribed?.(false);
                view.element.remove();
                this.sounds.delete(key);
            }
        }

        for (const sound of wanted.values()) {
            let view = this.sounds.get(sound.key);

            if (view === undefined) {
                const element = this.root.ownerDocument.createElement('audio');
                element.autoplay = true;
                view = { element, publication: null, detach: null };
                this.soundsBox?.append(element);
                this.sounds.set(sound.key, view);
            }

            if (view.publication !== sound.publication) {
                view.detach?.();
                view.publication?.setSubscribed?.(false);
                // The page receives only what it asks for (autoSubscribe off): a voice is asked for, then played
                sound.publication?.setSubscribed?.(true);
                view.detach = this.session?.attach?.(sound.publication, view.element) ?? null;
                view.publication = sound.publication;
            }
        }
    }

    drawOverlays() {
        const state = this.state;

        if (state === null || this.gone) {
            return;
        }

        const on = overlaysOn(state.overlays);
        const nowMs = this.now() + this.serverOffsetMs;
        this.overlayLayer.draw({
            on,
            live: state.live === true,
            speaker: on.includes('name') ? speakerName(state.stage, this.people) : null,
            clock: on.includes('clock') ? clockText(state.clock?.clock ?? null, nowMs) : null,
            extraTime: inExtraTime(state.clock?.clock ?? null, nowMs),
            rows: on.includes('results') ? stripRows(this.picture.resultRows()) : [],
            logo: state.stage?.logo ?? null,
            // Off air: the neutral frame, never what the director left on (ProgramState sends no stage then)
            offAir: state.live === true ? null : (state.offAir ?? null),
        });
        // The speaker's tile steps back its own name while the pill names them - a class, not the shared `:has()` rule
        // (an OBS browser source may run a Chromium without it)
        this.overlayLayer.layer.parentElement?.classList.toggle('is-named', this.overlayLayer.layer.dataset.named !== undefined);
    }

    /** The link stopped opening: out of the video, no sound, nothing drawn, nothing asked any more */
    leave() {
        this.gone = true;
        this.cancel(this.readTimer);
        this.cancel(this.pollTimer);
        clearInterval(this.clockTimer);
        this.events?.close?.();
        this.link?.close();
        this.lost();
        this.offPeople?.();
        this.state = null;
        this.root.querySelector('[data-program-picture]')?.replaceChildren();
        this.root.querySelector('[data-program-overlays]')?.replaceChildren();
        this.root.dataset.gone = 'true';
        this.hooks.onGone();
    }

    /** The page goes (a seat's page left by Turbo): the same as a link that stops opening, without telling anybody */
    close() {
        this.hooks.onGone = () => {};
        this.leave();
    }
}

function readJson(root, name) {
    try {
        return JSON.parse(root.getAttribute(name) ?? 'null');
    } catch {
        return null;
    }
}

function withPage(url, pageId) {
    return `${url}${url.includes('?') ? '&' : '?'}page=${encodeURIComponent(pageId)}`;
}
