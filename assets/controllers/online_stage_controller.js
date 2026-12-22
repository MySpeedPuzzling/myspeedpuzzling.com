/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { RoomLink } from '../online/console_room.js';
import { PeopleDirectory, readPeople } from '../online/people.js';
import { HostPublisher } from '../online/host_publisher.js';
import { drawLoungeSound, LoungeSound, soundWanted, storeChoice, storedChoice } from '../online/lounge_sound.js';
import { LIVE_PUZZLES_COMPUTER, stageLayout } from '../online/stage_layout.js';
import { keepFresh, nextStep, patchChildren, patchMain, patchSlideList, shareScreen, slidePicture } from '../online/stage_host_draw.js';
import { drawStageResults, stageResults } from '../online/stage_results.js';
import { STRIP_LAYER } from '../online/compete_video.js';
import { deviceStorage } from '../online/round_settings.js';
import { VenueLive } from '../online_venue_live.js';
import { createHostPuzzle } from '../online/host_puzzle.js';
import { uuidv7 } from '../uuid_v7.js';

/**
 * The hosts' stage page (docs/features/online-competitions/venue-parts.md §3, templates/online_stage/page.html.twig).
 *
 * - **State**: `online_stage_state` at once, on the hosts' signal `stage.signal` (VenueLive) and every POLL_MS; every
 *   click answers the new state. A click carries `version` (the number it was made on): another host's click in
 *   between = refused `outdated`, the page shows the stage as it is now - nobody's scene is overwritten unseen.
 * - **Preview** = stageLayout() (the pure layout of every compete page), drawn with this page's own room: the hosts'
 *   cameras and screens of the hall, the host's own camera from its track. Live: the puzzle cameras of the state's `wall`
 *   (LoungeWall, video ids from `people`) at the small layer, as a computer shows them, let go when they leave the grid.
 * - **The suggested scene** (`suggested`: Host before the start, Live while a round runs, Results after) is one solid
 *   button above the scenes while another scene is on - a tap, never switched by itself.
 * - **The host's own camera, microphone and screen** (host_publisher.js, the studio's too) in the day's hall
 *   (RoomLink, `online_video_token` of the day's first round, room `hall`) - RealtimeKit only. "Off air" (the stage's
 *   `live` false) mutes this page's microphone at once; every compete page stops playing the stage's hosts too
 *   (host_voices.js). A host who is not on the stage ("Join" not pressed, left it) is muted the same way. A beat every BEAT_MS says this host is here, with camera / screen - a host who goes falls back on the
 *   pages within a beat (StagePresence, StageOnAir).
 * - **What the host hears** (lounge_sound.js, venue-parts.md §4 "Hosts hear the lounge"): the other hosts, and the lounge's
 *   open microphones - by itself once the host started their camera and microphone here, with the switch "Lounge sound".
 *   Who may be heard comes with the state (`lounge`), which is read again on the lounge's signal too.
 * - **Sharing a screen** needs a computer: a phone (no getDisplayMedia) gets the line why. "Everybody sees this, also
 *   what is secret" stands next to Share.
 * - **The puzzle** of the day's round now, as its puzzlers see it (with live video): painted from every state's `puzzle`
 *   (../online/host_puzzle.js; StageHostView, the public rule - a shared screen shows nothing secret).
 * - **Slides**: one picture per upload post (a version 7 id - a resend adds nothing twice), Show, Up / Down, "Not before
 *   the start", Remove.
 */

const POLL_MS = 5000;
// A read on a connection that broke never ends by itself, and no poll starts before it
const READ_FAILS_AFTER_MS = 2 * POLL_MS;
const BEAT_MS = 10_000;
const DEVICE_KEY = 'msp:stage:device';

/**
 * This page's own id for the stage's presence (StagePresence): one per browser tab, kept across a reload - a host's
 * laptop and phone are two pages, never one field overwritten by turns
 */
function pageDevice() {
    try {
        const kept = window.sessionStorage.getItem(DEVICE_KEY);

        if (kept !== null && /^[a-z0-9-]{1,64}$/.test(kept)) {
            return kept;
        }

        const made = uuidv7();
        window.sessionStorage.setItem(DEVICE_KEY, made);

        return made;
    } catch (e) {
        return uuidv7();
    }
}

export default class extends Controller {
    static targets = ['liveBadge', 'connection', 'preview', 'previewLine', 'suggest', 'goLive', 'offAir', 'back', 'next', 'selfVideo', 'start', 'join', 'leave', 'mute', 'camera', 'share', 'stopShare', 'shareNote', 'noShare', 'screenTaken', 'room', 'error', 'upload', 'uploading', 'slides', 'slidesEmpty', 'slidesError', 'loungeSwitch', 'loungeLine', 'loungeTap', 'loungeSpeaking', 'guests', 'guestsEmpty', 'counts'];

    static values = {
        urls: Object,
        day: String,
        video: Boolean,
        topic: String,
        loungeTopic: String,
        hub: String,
        csrfToken: String,
        texts: Object,
    };

    connect() {
        this.state = null;
        this.session = null;
        this.list = [];
        this.offs = [];
        this.busy = false;
        this.previewTiles = new Map();
        this.lastBeat = null;
        this.device = pageDevice();
        this.publisher = new HostPublisher({
            media: navigator.mediaDevices ?? null,
            session: () => this.session,
            onChange: () => this.afterMedia(),
            onError: (key) => this.showError(`error_${key}`),
        });
        this.people = new PeopleDirectory({ load: () => readPeople(this.urlsValue.people) });
        this.puzzle = createHostPuzzle(this.element);

        if (this.hasLoungeSwitchTarget) {
            this.sound = new LoungeSound({ box: this.roomTarget, day: this.dayValue, playsHosts: true, onChange: () => this.renderSound(), ask: () => this.read() });
            // What this browser was told last time - without a tap it never takes the sound from another window
            this.sound.setOn(soundWanted({ stored: storedChoice(deviceStorage()), joined: false }));
        }

        this.live = new VenueLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            // A microphone opened, muted, somebody taken out: whom the host hears changes now, not with the next poll
            moreTopics: this.loungeTopicValue === '' ? [] : [this.loungeTopicValue],
            pollMs: POLL_MS,
            ask: async () => {
                await this.read();

                return false;
            },
            // Behind another window the sound goes on: whom the host hears must not wait until this one is looked at
            isVisible: () => document.visibilityState !== 'hidden' || this.sound?.playsHere() === true,
        });
        this.live.start();
        this.beatTimer = window.setInterval(() => this.beat(), BEAT_MS);
        this.onLeave = () => this.left();
        window.addEventListener('pagehide', this.onLeave);
        this.read();
    }

    disconnect() {
        this.live?.stop();
        window.clearInterval(this.beatTimer);
        window.removeEventListener('pagehide', this.onLeave);
        this.left();
        this.link?.close();
        this.sound?.close();
        this.offPeople?.();
        this.publisher.close();
        this.offs.splice(0).forEach((off) => off());
    }

    t(key) {
        const text = this.textsValue[key];

        return typeof text === 'string' ? text : key;
    }

    // ---------------------------------------------------------------- the server

    async read() {
        const reading = this.sound?.reading();

        try {
            const response = await fetch(this.urlsValue.state, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout?.(READ_FAILS_AFTER_MS) });

            if (response.ok) {
                this.took(await response.json(), reading);
            }
        } catch (e) {
            // The next poll
        }
    }

    /** `of`: which part of the page says what went wrong - the stage's buttons, or the slides */
    async post(body, of = 'stage') {
        const reading = this.sound?.reading();

        try {
            const response = await fetch(this.urlsValue.act, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                body: JSON.stringify({ day: this.dayValue, ...body }),
            });
            const data = await response.json().catch(() => null);

            if (data !== null && typeof data === 'object' && 'stage' in data) {
                this.took(data, reading);
            }

            if (!response.ok) {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'), of);

                return false;
            }

            this.showError(null, of);

            return true;
        } catch (e) {
            this.showError('error_failed', of);

            return false;
        }
    }

    act(act, extra = {}, of = 'stage') {
        if (this.state === null) {
            return Promise.resolve(false);
        }

        return this.post({ act, version: this.state.version, ...extra }, of);
    }

    took(state, reading) {
        const wasMuted = this.micShouldBeMuted();
        this.state = state;
        this.sound?.setLounge(state.lounge, reading);
        // The day's round now: its puzzle as its puzzlers see it (StageHostView `puzzle`, the public rule)
        this.puzzle?.took(state);

        // The tokens are per day's first round: the hall is joined once the page knows it
        if (this.videoValue && this.link === undefined && typeof state.tokenUrl === 'string') {
            this.joinHall(state.tokenUrl);
        }

        // Off air, or off the stage: this host's microphone closes at once; on air again: open unless they muted themselves
        if (wasMuted !== this.micShouldBeMuted()) {
            this.syncMicrophone();
        }

        this.render();
    }

    beat() {
        if (!this.videoValue || this.state === null) {
            return;
        }

        const camera = this.publisher.published('camera');
        const screen = this.publisher.published('screen');

        if (!camera && !screen && this.lastBeat === null) {
            return;
        }

        this.lastBeat = { camera, screen };

        return this.post({ act: 'beat', camera, screen, device: this.device });
    }

    left() {
        if (this.lastBeat === null || !this.videoValue) {
            return;
        }

        this.lastBeat = null;
        const body = JSON.stringify({ day: this.dayValue, act: 'left', device: this.device });

        // Beacons can not carry the CSRF header: a plain keepalive fetch
        try {
            fetch(this.urlsValue.act, {
                method: 'POST',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                body,
            }).catch(() => {});
        } catch (e) {
            // The beat's age says it after GONE_AFTER
        }
    }

    // ---------------------------------------------------------------- the hall

    joinHall(tokenUrl) {
        this.link = new RoomLink({
            tokenUrl,
            room: 'hall',
            csrfToken: this.csrfTokenValue,
            joinOptions: {
                people: this.people,
                showUnnamed: true,
                // The host's voice reaches every page of the day
                // Only what the preview shows and the voices the host hears are received - never 150 cameras
                connectOptions: { autoSubscribe: false },
            },
            onSession: (session) => this.joined(session),
            onLost: () => this.lost(),
            onStatus: (status) => {
                this.sound?.setLink(status);
                this.connectionTarget.textContent = this.t(status) === status ? '' : this.t(status);
            },
        });
        this.link.connect();
    }

    async joined(session) {
        this.session = session;
        this.sound?.setSession(session);
        this.offs.push(session.onParticipants((list) => {
            this.list = list;
            this.sound?.setList(list);
            this.renderPreview();
        }));
        await this.publisher.publish();
        this.syncMicrophone();
        // Published again after a drop: the other pages hear of it now, not with the next beat
        this.beat();
        this.render();
    }

    lost() {
        this.sound?.setSession(null);
        this.previewTiles.forEach((tile) => tile.detach?.());
        this.previewTiles.clear();
        this.offs.splice(0).forEach((off) => off());
        this.publisher.lost();
        this.session = null;
        this.list = [];
        this.render();
    }

    async start() {
        if (this.session === null) {
            this.showError('error_not_connected');

            return;
        }

        const started = await this.publisher.start({ muted: this.micShouldBeMuted() });

        if (!started.ok) {
            this.showError(`error_${started.error}`);
        } else {
            this.showError(null);
            this.syncMicrophone();
            this.joinedWithSound();
            this.beat();
            // The first camera: on the stage at once when nobody is on it
            if ((this.state?.hostsOnAir ?? 0) === 0) {
                await this.act('join');
            }
        }

        this.render();
    }

    /** The host talks with people from here: the lounge is heard, unless this browser was told otherwise */
    joinedWithSound() {
        if (soundWanted({ stored: storedChoice(deviceStorage()), joined: true })) {
            this.sound?.setOn(true, { tap: true });
        }

        this.sound?.takeOver();
    }

    toggleLoungeSound() {
        const on = this.loungeSwitchTarget.checked;
        storeChoice(deviceStorage(), on);
        this.sound?.setOn(on, { tap: true });
    }

    startLoungeSound() {
        this.sound?.startAudio();
    }

    renderSound() {
        if (this.sound !== undefined) {
            drawLoungeSound({ toggle: this.loungeSwitchTarget, line: this.loungeLineTarget, tap: this.loungeTapTarget, speaking: this.loungeSpeakingTarget }, this.sound.status(), (key) => this.t(key));
        }
    }

    afterMedia() {
        this.beat();
        this.render();
    }

    micShouldBeMuted() {
        return this.selfMuted === true || this.state?.live !== true || this.state?.me?.onAir !== true;
    }

    syncMicrophone() {
        this.publisher.setMuted(this.micShouldBeMuted());
    }

    toggleMute() {
        this.selfMuted = !(this.selfMuted === true);
        this.syncMicrophone();
        this.render();
    }

    async toggleCamera() {
        await this.publisher.camera(!this.publisher.has('camera'));
        this.beat();
        this.render();
    }

    async share() {
        if (!this.publisher.canShare()) {
            this.render();

            return;
        }

        if (this.state?.screenTaken === true) {
            this.screenTakenTarget.hidden = false;

            return;
        }

        await this.shareNow(false);
    }

    async shareInstead() {
        await this.shareNow(true);
    }

    async shareNow(replace) {
        // The picker first (it needs this click), the beat, then the stage's share; refused = the screen goes down at once
        const outcome = await shareScreen(this.publisher, () => this.act('share', { replace }), () => this.beat());

        if (outcome === 'refused' && this.state?.screenTaken === true) {
            this.screenTakenTarget.hidden = false;
        }

        this.render();
    }

    async stopShare() {
        await this.publisher.stop('screen');
        this.beat();
        await this.act('stop_share');
        this.render();
    }

    // ---------------------------------------------------------------- the stage's buttons

    scene(event) {
        this.act('scene', { scene: event.currentTarget.dataset.onlineStageScene });
    }

    suggestedScene(event) {
        const scene = event.currentTarget.dataset.suggested;

        if (typeof scene === 'string' && scene !== '') {
            this.act('scene', { scene });
        }
    }

    goLive() {
        this.act('go_live');
    }

    offAir() {
        this.act('off_air');
    }

    next() {
        this.act('next');
    }

    back() {
        this.act('back');
    }

    join() {
        this.act('join');
    }

    leave() {
        this.act('leave');
    }

    // ---------------------------------------------------------------- slides

    async upload() {
        const files = [...(this.uploadTarget.files ?? [])];
        this.uploadTarget.value = '';

        if (files.length === 0) {
            return;
        }

        this.uploadingTarget.hidden = false;
        this.showError(null, 'slides');

        for (const file of files) {
            const body = new FormData();
            body.append('file', file);
            body.append('slideId', uuidv7());

            try {
                const response = await fetch(this.urlsValue.slides, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                    credentials: 'same-origin',
                    body,
                });

                if (!response.ok) {
                    const data = await response.json().catch(() => null);
                    this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'), 'slides');
                    break;
                }
            } catch (e) {
                this.showError('error_failed', 'slides');
                break;
            }
        }

        this.uploadingTarget.hidden = true;
        await this.read();
    }

    slideClicked(button) {
        const id = button.dataset.slideId;
        const what = button.dataset.slideAct;
        const slides = this.state?.slides ?? [];
        const order = slides.map((slide) => slide.id);
        const at = order.indexOf(id);

        if (what === 'show') {
            this.act('slide', { slideId: id }, 'slides');
        } else if (what === 'remove') {
            if (window.confirm(this.t('slide_remove_confirm'))) {
                this.post({ act: 'remove', slideId: id }, 'slides');
            }
        } else if (what === 'hold') {
            // One slide and the state the host sees it should get - never a list from a snapshot that may be old
            // (another host's hold just now must stay)
            const slide = slides.find((one) => one.id === id);
            if (slide !== undefined) {
                this.post({ act: 'hold', slideId: id, held: !slide.notBeforeStart }, 'slides');
            }
        } else if ((what === 'up' && at > 0) || (what === 'down' && at >= 0 && at < order.length - 1)) {
            const to = what === 'up' ? at - 1 : at + 1;
            [order[at], order[to]] = [order[to], order[at]];
            this.post({ act: 'arrange', order }, 'slides');
        }
    }

    // ---------------------------------------------------------------- drawing

    showError(key, of = 'stage') {
        this.showErrorText(key === null ? null : this.t(key), of);
    }

    showErrorText(text, of = 'stage') {
        const line = of === 'slides' ? this.slidesErrorTarget : this.errorTarget;
        line.hidden = text === null || text === '';
        line.textContent = text ?? '';
    }

    render() {
        const state = this.state;

        if (state === null) {
            return;
        }

        this.liveBadgeTarget.textContent = this.t(state.live ? 'on_air_badge' : 'off_air_badge');
        this.liveBadgeTarget.classList.toggle('is-live', state.live === true);
        this.goLiveTarget.hidden = state.live === true;
        this.offAirTarget.hidden = state.live !== true;
        // Back / Next step through the slides - nothing to step through without one
        const hasSlides = (state.slides ?? []).length > 0;
        this.backTarget.hidden = !hasSlides;
        this.nextTarget.hidden = !hasSlides;

        for (const button of this.element.querySelectorAll('[data-online-stage-scene]')) {
            button.setAttribute('aria-pressed', button.dataset.onlineStageScene === state.scene ? 'true' : 'false');
        }

        // One obvious button for what fits now - hidden while it is on already
        if (this.hasSuggestTarget) {
            const suggested = typeof state.suggested === 'string' ? state.suggested : null;
            this.suggestTarget.hidden = suggested === null || suggested === (state.scene ?? 'host');
            this.suggestTarget.dataset.suggested = suggested ?? '';
            this.suggestTarget.textContent = suggested === null ? '' : this.t(`suggest_${suggested}`);
        }

        // One solid button: the next step - the own camera and microphone, then Go live, then the suggested scene
        const step = nextStep({
            cameraStarted: !this.videoValue || !this.hasStartTarget || this.publisher.has('camera') || this.publisher.has('microphone'),
            live: state.live === true,
            suggesting: this.hasSuggestTarget && !this.suggestTarget.hidden,
        });
        const solid = { start: this.hasStartTarget ? this.startTarget : null, goLive: this.goLiveTarget, suggest: this.hasSuggestTarget ? this.suggestTarget : null };

        for (const [name, button] of Object.entries(solid)) {
            button?.classList.toggle('btn-primary', name === step);
            button?.classList.toggle('btn-outline-primary', name !== step);
        }

        if (this.videoValue && this.hasStartTarget) {
            const started = this.publisher.has('camera') || this.publisher.has('microphone');
            this.startTarget.hidden = started;
            this.joinTarget.hidden = !started || state.me?.onAir === true;
            this.leaveTarget.hidden = state.me?.onAir !== true;
            this.muteTarget.hidden = !started;
            this.muteTarget.textContent = this.t(this.selfMuted === true ? 'unmute' : 'mute');
            this.muteTarget.setAttribute('aria-pressed', this.selfMuted === true ? 'true' : 'false');
            this.cameraTarget.hidden = !started;
            this.cameraTarget.textContent = this.t(this.publisher.has('camera') ? 'camera_off' : 'camera_on');
            const canShare = this.publisher.canShare();
            const sharing = this.publisher.has('screen');
            this.shareTarget.hidden = !canShare || sharing;
            this.stopShareTarget.hidden = !sharing;
            this.shareNoteTarget.hidden = !canShare;
            this.noShareTarget.hidden = canShare;

            if (state.screenTaken !== true) {
                this.screenTakenTarget.hidden = true;
            }

            const track = this.publisher.track('camera');

            if (this.selfVideoTarget.srcObject?.getVideoTracks?.()[0] !== track) {
                this.selfVideoTarget.srcObject = track === null ? null : new MediaStream([track]);
            }

            this.selfVideoTarget.hidden = track === null;
        }

        this.renderSlides();
        this.renderPreview();
        this.renderGuests();

        // Counts of the round now (ready, solving, finished) - worded by the server (StageHostView::countsOf())
        if (this.hasCountsTarget && this.state) {
            this.countsTarget.textContent = typeof this.state?.counts === 'string' ? this.state.counts : '';
        }
    }

    /**
     * People on the stage (venue-parts.md §3): asked (waiting for their answer) and on the stage, each with "Take back" /
     * "Thank you" (act `thank_guest`). Names are the organiser's, set as text only.
     */
    renderGuests() {
        if (!this.hasGuestsTarget) {
            return;
        }

        const guests = Array.isArray(this.state?.guests) ? this.state.guests : [];
        const key = JSON.stringify(guests.map((guest) => [guest.inviteId, guest.onStage, guest.name]));

        if (key === this.guestsKey) {
            return;
        }

        this.guestsKey = key;
        this.guestsEmptyTarget.hidden = guests.length > 0;
        this.guestsTarget.replaceChildren(...guests.map((guest) => {
            const item = document.createElement('li');
            item.className = 'd-flex align-items-center gap-2 mb-1';
            item.dataset.stageGuest = guest.participantId;
            const name = document.createElement('span');
            name.textContent = guest.name;
            const status = document.createElement('span');
            status.className = 'small text-body-secondary';
            status.textContent = this.t(guest.onStage ? 'guest_on_stage' : 'guest_waiting');
            const thank = document.createElement('button');
            thank.type = 'button';
            thank.className = 'btn btn-sm btn-outline-secondary ms-auto';
            thank.textContent = this.t(guest.onStage ? 'guest_thank' : 'guest_withdraw');
            thank.addEventListener('click', () => this.post({ act: 'thank_guest', inviteId: guest.inviteId }));
            item.append(name, status, thank);

            return item;
        }));
    }

    renderSlides() {
        const slides = this.state?.slides ?? [];
        const shownId = this.state?.stage?.slide?.id ?? null;
        this.slidesEmptyTarget.hidden = slides.length > 0;
        // Keyed by the slide's id: a fresh presigned URL of the same slide never re-downloads its picture
        patchSlideList(this.slidesTarget, slides, (body, slide, index, item) => {
            item.className = 'online-stage-slide';
            item.classList.toggle('is-shown', slide.id === shownId);
            const actions = document.createElement('div');
            actions.className = 'online-stage-slide-actions';
            const button = (what, text, pressed = null) => {
                const one = document.createElement('button');
                one.type = 'button';
                one.className = 'btn btn-sm btn-outline-secondary';
                one.dataset.slideId = slide.id;
                one.dataset.slideAct = what;
                one.textContent = text;

                if (pressed !== null) {
                    one.setAttribute('aria-pressed', pressed ? 'true' : 'false');
                }

                one.addEventListener('click', () => this.slideClicked(one));

                return one;
            };
            actions.append(
                button('show', this.t(slide.id === shownId ? 'slide_shown' : 'slide_show')),
                button('hold', this.t('slide_hold'), slide.notBeforeStart),
                ...(index > 0 ? [button('up', this.t('slide_up'))] : []),
                ...(index < slides.length - 1 ? [button('down', this.t('slide_down'))] : []),
                button('remove', this.t('slide_remove')),
            );
            const parts = [actions];

            if (slide.notBeforeStart && this.state?.started !== true) {
                const held = document.createElement('p');
                held.className = 'small mb-0';
                held.textContent = this.t('held');
                parts.push(held);
            }

            body.replaceChildren(...parts);
        });
    }

    /** The preview: the same layout the compete pages draw, with this page's own room - only what changed is redrawn */
    renderPreview() {
        const state = this.state;

        if (state === null) {
            return;
        }

        const isLive = state.stage?.scene === 'live';
        const layout = stageLayout({
            stage: state.stage,
            video: this.videoValue ? { inHall: this.session !== null, unreachable: false, ...(isLive ? { cameras: this.list.filter((one) => one.camera).map((one) => one.identity) } : {}) } : null,
            wall: isLive ? this.wallRefs() : [],
            puzzleSlots: LIVE_PUZZLES_COMPUTER,
        });
        this.previewLineTarget.textContent = !layout.show
            ? this.t(state.live ? 'preview_empty' : 'preview_off_air')
            : (state.stage?.fallback === true ? this.t('fallback') : (layout.line !== null ? this.t('video_down')
                // Several rounds a day: the preview names the one it shows, a phone shows the one of its own link
                : ((state.stage?.scene === 'results' || isLive) && typeof state.results?.round === 'string' ? this.t('results_own_round') : '')));

        if (!layout.show) {
            this.previewTarget.replaceChildren();
            this.releasePuzzles([]);

            return;
        }

        if (layout.main.kind === 'live') {
            this.renderLivePreview(layout);

            return;
        }

        this.releasePuzzles([]);
        this.previewTarget.classList.remove('is-live');

        if (this.previewBox === undefined) {
            this.previewBox = document.createElement('div');
            this.previewBox.className = 'online-stage-preview-main';
            this.previewTilesBox = document.createElement('div');
            this.previewTilesBox.className = 'online-stage-preview-tiles';
        }

        const main = layout.main;
        const kind = main.kind === 'video' ? (main.screen ? 'screen' : 'camera') : null;
        const results = main.kind === 'results' ? this.resultRows() : null;
        const key = results !== null ? `results|${JSON.stringify([this.state.results?.round ?? null, results])}` : main.kind === 'slide' ? `slide|${main.slide.id}` : (main.kind === 'video' ? `video|${main.video}|${kind}` : `words|${main.kind}`);
        patchMain(this.previewBox, key, () => {
            if (main.kind === 'slide') {
                const img = slidePicture(document, main.slide.url);
                img.alt = this.t('slide');

                return [img];
            }

            if (main.kind === 'video') {
                return [this.videoOf(main.video, kind)];
            }

            if (results !== null) {
                const title = document.createElement('p');
                title.className = 'online-stage-results-title';
                title.textContent = [this.t('results'), this.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');

                return [title, drawStageResults(document, results, { block: 'online-stage', empty: this.t('no_results') })];
            }

            const words = document.createElement('p');
            words.className = 'online-stage-preview-words';
            words.textContent = this.t(main.kind === 'break' ? 'break' : 'on_air');

            return [words];
        });

        this.previewBox.classList.toggle('is-results', results !== null);

        if (main.kind === 'video') {
            // Its track may have changed (a host joined again): videoOf attaches it to the same element
            this.videoOf(main.video, kind);
        } else if (main.kind === 'slide') {
            keepFresh(this.previewBox.children[0], main.slide.url);
        }

        patchChildren(this.previewTilesBox, layout.tiles.map((tile) => this.videoOf(tile.video, 'camera')));
        patchChildren(this.previewTarget, [this.previewBox, this.previewTilesBox]);
    }

    /**
     * The Live scene as a computer shows it: the hosts' cameras, the puzzle cameras, the results - the same boxes every
     * time, only their children change
     */
    renderLivePreview(layout) {
        if (this.liveBox === undefined) {
            this.liveBox = document.createElement('div');
            this.liveBox.className = 'online-stage-live';
            this.liveHosts = document.createElement('div');
            this.liveHosts.className = 'online-stage-live-hosts';
            this.livePuzzles = document.createElement('div');
            this.livePuzzles.className = 'online-stage-live-puzzles';
            this.liveResults = document.createElement('div');
            this.liveResults.className = 'online-stage-live-results';
            this.liveBox.append(this.liveHosts, this.livePuzzles, this.liveResults);
        }

        patchChildren(this.liveHosts, layout.tiles.map((tile) => this.videoOf(tile.video, 'camera')));
        patchChildren(this.livePuzzles, layout.puzzles.map((tile) => this.videoOf(tile.video, 'puzzle')));
        this.liveHosts.hidden = layout.tiles.length === 0;
        this.livePuzzles.hidden = layout.puzzles.length === 0;
        this.liveBox.dataset.puzzles = String(layout.puzzles.length);
        this.releasePuzzles(layout.puzzles.map((tile) => tile.video));

        const rows = this.resultRows();
        const key = JSON.stringify([this.state.results?.round ?? null, rows]);

        if (this.liveResults.dataset.key !== key) {
            this.liveResults.dataset.key = key;
            const title = document.createElement('p');
            title.className = 'online-stage-results-title';
            title.textContent = [this.t('results'), this.state.results?.round ?? ''].filter((part) => part !== '').join(' - ');
            this.liveResults.replaceChildren(title, drawStageResults(document, rows, { block: 'online-stage', empty: this.t('no_results') }));
        }

        this.previewTarget.classList.add('is-live');
        patchChildren(this.previewTarget, [this.liveBox]);
    }

    /** The state's wall with the video ids this page's `people` has for them (an id not known yet is asked for) */
    wallRefs() {
        this.offPeople ??= this.people.onChange(() => this.renderPreview());

        return (Array.isArray(this.state?.wall) ? this.state.wall : [])
            .filter((ref) => ref?.kind === 'participant' && typeof ref.id === 'string')
            .map((ref) => {
                const person = this.people.personById(ref.id.toLowerCase());

                if (person === null) {
                    this.people.missedId(ref.id.toLowerCase());
                }

                return { kind: 'participant', video: person?.video ?? null };
            });
    }

    /** Puzzle cameras no longer in the grid: unsubscribed, never kept for later (a rotating grid would pile them up) */
    releasePuzzles(shown) {
        for (const [key, tile] of this.previewTiles) {
            if (!key.endsWith('|puzzle') || shown.includes(key.slice(0, -'|puzzle'.length))) {
                continue;
            }

            try {
                tile.detach?.();
                tile.publication?.setSubscribed?.(false);
            } catch (e) {
                // Gone already
            }

            tile.video.remove();
            this.previewTiles.delete(key);
        }
    }

    /** The rows the phones show, by the organiser's names (theirs: each viewer's `people`) */
    resultRows() {
        this.offPeople ??= this.people.onChange(() => this.renderPreview());

        return stageResults(this.state?.results?.board ?? null, (id) => {
            const person = this.people.personById(id);

            if (person === null) {
                this.people.missedId(id);
            }

            return person;
        });
    }

    /** A camera or screen of the hall - the host's own camera from its track */
    videoOf(identity, kind) {
        const key = `${identity}|${kind}`;
        let tile = this.previewTiles.get(key);

        if (tile === undefined) {
            const video = document.createElement('video');
            video.autoplay = true;
            video.muted = true;
            video.playsInline = true;
            tile = { video, detach: null, publication: null };
            this.previewTiles.set(key, tile);
        }

        const own = identity === this.state?.me?.video;
        const track = own ? this.publisher.track(kind) : null;

        if (own) {
            if (tile.video.srcObject?.getVideoTracks?.()[0] !== track) {
                tile.video.srcObject = track === null ? null : new MediaStream([track]);
            }
        } else if (this.session !== null) {
            const entry = this.list.find((one) => one.identity === identity);
            const publication = kind === 'screen' ? entry?.screen : entry?.camera;

            if (publication && publication !== tile.publication) {
                try {
                    tile.detach?.();
                    publication.setSubscribed?.(true);
                    tile.detach = this.session.attach(publication, tile.video) ?? null;
                    tile.publication = publication;
                } catch (e) {
                    // The next change attaches it again
                }
            }

            // A puzzle camera of the Live scene: the small layer, like the control room's grid
            if (kind === 'puzzle' && publication) {
                try {
                    publication.setVideoDimensions?.(STRIP_LAYER);
                } catch (e) {
                    // Said again with the next change
                }
            }
        }

        return tile.video;
    }
}
