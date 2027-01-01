/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { hasMiddleSize } from '../online/call_measurement.js';
import { SPOTLIGHT_DIMENSIONS, TILE_DIMENSIONS } from '../online/console_grid.js';
import { LOOK_EVERY_MS as STANDING_EVERY_MS, StandingPicture } from '../online/standing_picture.js';
import { hookPeers, limitSending, readPeers } from '../online/call_measurement_peers.js';
import { madeUpPicture, madeUpVoice } from '../online/call_measurement_pictures.js';
import { MeasurementApi, joinMeasurement } from '../online/call_measurement_room.js';
import { SOURCE_CAMERA, SOURCE_MICROPHONE } from '../online/live_session.js';

const LOOK_EVERY_MS = 5000;
// Every connected person costs: without the phone everybody leaves
const PHONE_GONE_MS = 180000;
const AT_MOST_MS = 110 * 60000;
// Told with every beat, the newest ones
const STANDING_SAID_AT_MOST = 20;

/**
 * The computer of the call's measuring page (/admin/call/pictures): waits for a phone's run, joins it as one host with a
 * voice and nine puzzlers with made-up pictures, and watches the phone's camera as a host would. Leaves by itself.
 *
 * Loaded again in the middle of a run it joins at once, without the voice: a browser lets a page make sound only after a
 * click on it. Until then the page says so and offers "Start the voice".
 */
export default class extends Controller {
    static targets = ['line', 'judge', 'result', 'silent'];

    static values = { url: String, csrfToken: String, pictures: Number };

    connect() {
        this.api = new MeasurementApi({ url: this.urlValue, csrfToken: this.csrfTokenValue, from: 'pictures' });
        this.people = [];
        this.over = new Set();
        this.readBefore = new Map();
        this.forgetStanding();
        this.timer = setInterval(() => this.look(), LOOK_EVERY_MS);
        this.standingTimer = setInterval(() => this.lookAtPicture(), STANDING_EVERY_MS);
        this.look();
    }

    disconnect() {
        clearInterval(this.timer);
        clearInterval(this.standingTimer);
        this.leave();
        this.audioContext?.close().catch(() => {});
        this.audioContext = null;
    }

    async look() {
        if (this.busy) {
            return;
        }

        this.busy = true;

        try {
            await (this.run ? this.goOn() : this.waitForRun());
        } catch (e) {
            this.say(`Trouble: ${e.message}`);
        } finally {
            this.busy = false;
        }
    }

    async waitForRun() {
        const { run } = await this.api.ask({ do: 'look' });

        if (run === null || this.over.has(run.id)) {
            this.say('Waiting for a phone at /admin/call');

            return;
        }

        this.run = run;
        this.joinedAt = Date.now();
        this.phoneSeenAt = Date.now();
        this.hook = hookPeers();
        // Never waited for: on a page nobody clicked yet the answer does not come, and the pictures need no sound
        this.startVoice();

        // One after another: each one's connections are told apart by when they were made
        for (let index = 0; index <= this.picturesValue; index += 1) {
            this.say(`Joining as ${index + 1} of ${this.picturesValue + 1}`);
            await this.joinAs(index);
        }
    }

    /** Also the button's: a click is what the browser asks for. The made-up voice runs already and is heard from then on */
    startVoice() {
        if (!this.audioContext) {
            this.audioContext = new AudioContext();
            this.audioContext.addEventListener('statechange', () => this.showVoice());
        }

        this.audioContext.resume().catch(() => {});
        this.showVoice();
    }

    hasVoice() {
        return this.audioContext?.state === 'running';
    }

    showVoice() {
        this.silentTarget.hidden = !this.run || this.hasVoice();
    }

    async joinAs(index) {
        const isHost = index === 0;
        const { key } = await this.api.ask({ do: 'key', run: this.run.id, as: isHost ? 'host' : 'picture' });
        const before = this.hook.peers.length;
        const session = await joinMeasurement({ key, run: this.run, puzzleCamera: !isHost, audioContext: this.audioContext, large: isHost });
        const picture = isHost
            ? madeUpPicture({ width: 1280, height: 720, fps: 24, seed: 1 })
            : madeUpPicture({ width: 640, height: 360, fps: 20, seed: index + 1 });
        const person = { identity: key.identity, session, picture, isHost, voice: null };
        this.people.push(person);
        await session.publish(picture.track, { source: SOURCE_CAMERA });
        person.peers = this.hook.peers.slice(before);

        if (isHost) {
            person.voice = madeUpVoice(this.audioContext);
            await session.publish(person.voice.track, { source: SOURCE_MICROPHONE });
            session.onParticipants((list) => {
                this.participants = list;
                this.watchPhone();
            });
        } else {
            // Only the small size is ever asked of them - the computer is spared the other
            await limitSending(person.peers, { smallLayerOnly: true });
        }
    }

    async goOn() {
        const { judge, source } = await this.readHost();
        const { run, other } = await this.api.ask({
            do: 'beat',
            run: this.run.id,
            says: { identities: this.people.map((person) => person.identity), judge, source, voice: this.hasVoice(), standing: this.standingSaid },
        });

        if (other !== null) {
            this.phoneSeenAt = Date.now();
            this.phone = other.identity ?? null;
            this.watchPhone();
        }

        const connected = ((Date.now() - this.joinedAt) / 60000) * (this.people.length + 1);
        this.say(`Step of the phone: ${other?.step ?? 'not there'}. Minutes used, all people together: about ${Math.ceil(connected)}`);
        this.judgeTarget.textContent = judge === null ? '' : `The phone's camera here: ${judge.fps.toFixed(1)} a second, ${judge.size}`;

        if (typeof other?.result === 'string') {
            this.resultTarget.textContent = other.result;
        }

        if (run === null || other?.step === 'finished' || Date.now() - this.phoneSeenAt > PHONE_GONE_MS || Date.now() - this.joinedAt > AT_MOST_MS) {
            this.over.add(this.run.id);
            this.leave();
            this.say(`Left the run. Minutes used, all people together: about ${Math.ceil(connected)}`);
        }
    }

    watchPhone() {
        const camera = this.phoneCamera();

        if (camera !== null) {
            camera.setSubscribed(true);
            camera.setVideoDimensions(this.standing?.size === 'small' ? TILE_DIMENSIONS : SPOTLIGHT_DIMENSIONS);
        }
    }

    phoneCamera() {
        return (this.participants ?? []).find((entry) => entry.identity === this.phone)?.camera ?? null;
    }

    /** The phone's camera is this host's one large picture: looked after as in the control room, every step written down */
    async lookAtPicture() {
        const host = this.people.find((person) => person.isHost);
        const camera = this.phoneCamera();

        if (!host?.peers || camera === null || this.looksAtPicture) {
            return;
        }

        this.looksAtPicture = true;

        try {
            const { groups } = await readPeers(host.peers);
            const received = groups.find(({ kind }) => kind === 'received');

            if (received === undefined || !this.run) {
                return;
            }

            this.standing ??= new StandingPicture();
            const { standsMs, ask } = this.standing.look({ count: received.counters.framesDecoded ?? 0, nowMs: Date.now(), watching: camera.isMuted !== true });

            if (this.stoodMs !== null && standsMs === null) {
                this.noteStanding(`moves again after ${(this.stoodMs / 1000).toFixed(1)} s`);
            }

            this.stoodMs = standsMs;

            if (ask === null) {
                return;
            }

            this.noteStanding(standsMs === null ? `moved for a while, asked for: ${ask}` : `stands for ${(standsMs / 1000).toFixed(1)} s, asked for: ${ask}`);

            if (ask === 'again') {
                camera.resubscribe().catch(() => {});
            } else {
                this.watchPhone();
            }
        } finally {
            this.looksAtPicture = false;
        }
    }

    noteStanding(what) {
        this.standingSaid = [...this.standingSaid, { at: Date.now(), what }].slice(-STANDING_SAID_AT_MOST);
    }

    /**
     * How the phone's camera arrives at a host (only the host's connections receive a picture, and only that one), and what
     * this computer really sends as the big picture
     */
    async readHost() {
        const host = this.people.find((person) => person.isHost);

        if (!host?.peers) {
            return { judge: null, source: null };
        }

        const { groups } = await readPeers(host.peers, { middleSize: hasMiddleSize(this.run.mode) });
        const at = Date.now();
        const read = (group, counter) => {
            if (group === undefined) {
                return null;
            }

            const before = this.readBefore.get(group.id);
            const frames = group.counters[counter];
            this.readBefore.set(group.id, { frames, at });

            return before === undefined ? null : { fps: Math.max(0, (frames - before.frames) / ((at - before.at) / 1000)), size: group.values.size };
        };

        return {
            judge: read(groups.find(({ kind }) => kind === 'received'), 'framesDecoded'),
            // The SDK keeps spare senders that never sent anything
            source: read(groups.find(({ kind, counters }) => kind === 'camera' && counters.framesLarge > 0), 'framesLarge'),
        };
    }

    leave() {
        for (const person of this.people.splice(0)) {
            person.picture.stop();
            person.voice?.stop();
            person.session.leave().catch(() => {});
        }

        this.hook?.restore();
        this.hook = null;
        this.run = null;
        this.participants = [];
        this.phone = null;
        this.readBefore = new Map();
        this.forgetStanding();
        this.showVoice();
    }

    forgetStanding() {
        this.standing = null;
        this.stoodMs = null;
        this.standingSaid = [];
    }

    say(text) {
        this.lineTarget.textContent = text;
    }
}
