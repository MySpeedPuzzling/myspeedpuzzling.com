/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { RoomLink } from '../online/console_room.js';
import { PeopleDirectory, readPeople } from '../online/people.js';
import { HostPublisher } from '../online/host_publisher.js';
import { VenueLive } from '../online_venue_live.js';
import { uuidv7 } from '../uuid_v7.js';
import { ask } from '../question.js';
import { patchSlideList, shareScreen } from '../online/stage_host_draw.js';
import { goLiveAct, offAirAct, renderScenes, sceneAct, suggestedSceneAct } from '../online/stage_scenes_host.js';
import { ProgramPicture, speakerName } from '../online/broadcast_program.js';
import { clockText, inExtraTime, OverlayLayer, overlaysOn, stripRows } from '../online/broadcast_overlays.js';
import { withSeatNames } from '../online/seat_names.js';

/**
 * The Broadcast's director page (templates/online_broadcast/page.html.twig, venue-parts.md §3 "As built: B"): the program
 * preview drawn from the hall (broadcast_program.js) with its overlays (broadcast_overlays.js), the scenes and "Put the
 * broadcast on air" (stage_scenes_host.js, the buttons A0 took off the Stage page), Next / Back over the day's slides,
 * the overlays' switches, "Hide from the broadcast" for the Stage's hosts and guests, and a shared screen.
 *
 * State: `online_broadcast_state` on the hosts' stage topic + every POLL_MS; every click a POST to
 * `online_broadcast_act` with the broadcast row's number (a stale click = 409 with the fresh state). The page joins the
 * hall with the host's key and receives only what the preview shows (`autoSubscribe: false`), muted; it publishes a
 * screen only, and only while the director shares one - its beat (StagePresence: screen on) goes to the Stage's act
 * with this page's own device id, `left` when the sharing stops or the page goes.
 */

const POLL_MS = 5000;
const READ_FAILS_AFTER_MS = 2 * POLL_MS;
const BEAT_MS = 10_000;
const DEVICE_KEY = 'msp:broadcast:device';

/** This page's own id for the stage's presence: one per browser tab, kept across a reload - never the Stage page's field */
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
    static targets = ['liveBadge', 'connection', 'preview', 'overlays', 'previewLine', 'suggest', 'goLive', 'offAir', 'back', 'next', 'share', 'stopShare', 'screenTaken', 'noShare', 'overlay', 'lineUp', 'lineUpEmpty', 'slides', 'slidesEmpty', 'error', 'programStatus', 'programLinkBox', 'programLink', 'programCopy', 'programMake', 'programConnected', 'programCameras', 'youtubeInput', 'youtubeStatus', 'youtubeEmbeddingOff', 'youtubeLinks', 'youtubeWatch', 'seats', 'seatsEmpty', 'mySeat', 'seatAdd', 'seatHostForm', 'seatHost', 'seatLabel', 'seatsFull', 'seatLinkBox', 'seatLink', 'seatCopy'];

    static values = {
        urls: Object,
        day: String,
        video: Boolean,
        topic: String,
        hub: String,
        csrfToken: String,
        texts: Object,
    };

    connect() {
        this.state = null;
        this.youtubeCheck = null;
        this.youtubeUrl = '';
        this.session = null;
        this.offs = [];
        this.tabId = uuidv7();
        this.device = pageDevice();
        this.serverOffsetMs = 0;
        // The commentator seats (`k:`) are nobody of the event's people: named by their labels (state.seats.list)
        this.people = withSeatNames(new PeopleDirectory({ load: () => readPeople(this.urlsValue.people) }));
        this.picture = new ProgramPicture({
            box: this.previewTarget,
            t: (key) => this.t(key),
            people: this.people,
            onDrawn: () => this.drawOverlays(),
        });
        this.overlayLayer = new OverlayLayer(this.overlaysTarget, (key) => this.t(key));
        this.offPeople = this.people.onChange(() => {
            this.picture.renderPreview();
            this.drawOverlays();
        });
        this.publisher = new HostPublisher({
            media: navigator.mediaDevices ?? null,
            session: () => this.session,
            onChange: (what) => {
                // The browser's own "Stop sharing"
                if (what === 'screen_ended') {
                    this.stopShare();
                }
            },
            onError: (key) => this.showError(`error_${key}`),
        });
        this.live = new VenueLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            pollMs: POLL_MS,
            ask: async () => {
                await this.read();

                return false;
            },
            isVisible: () => document.visibilityState !== 'hidden',
        });
        this.live.start();
        // The clock overlay counts every second, on the server's time
        this.clockTimer = window.setInterval(() => this.drawOverlays(), 1000);
        this.beatTimer = window.setInterval(() => this.beat(), BEAT_MS);
        this.onLeave = () => this.leaveAsPageGoes();
        window.addEventListener('pagehide', this.onLeave);
        this.read();
    }

    disconnect() {
        this.live?.stop();
        window.clearInterval(this.clockTimer);
        window.clearInterval(this.beatTimer);
        window.removeEventListener('pagehide', this.onLeave);
        this.offPeople?.();
        this.offs.splice(0).forEach((off) => off());
        this.picture.stop();
        this.leaveAsPageGoes();
        this.publisher.close();
        this.link?.close();
        this.link = undefined;
    }

    t(key) {
        const text = this.textsValue[key];

        return typeof text === 'string' ? text : key;
    }

    // ---------------------------------------------------------------- the server

    async read() {
        try {
            const response = await fetch(this.urlsValue.state, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout?.(READ_FAILS_AFTER_MS) });

            if (response.ok) {
                this.took(await response.json());
            }
        } catch (e) {
            // The next poll
        }
    }

    async post(url, body) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                body: JSON.stringify({ day: this.dayValue, ...body }),
            });
            const data = await response.json().catch(() => null);

            if (url === this.urlsValue.act && data !== null && typeof data === 'object' && 'stage' in data) {
                this.took(data);
            }

            if (!response.ok) {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'));

                return false;
            }

            this.showError(null);

            return true;
        } catch (e) {
            this.showError('error_failed');

            return false;
        }
    }

    /** A click on the Broadcast: the broadcast row's number with it (a stale one = 409 + the fresh state) */
    act(act, extra = {}) {
        if (this.state === null) {
            return Promise.resolve(false);
        }

        return this.post(this.urlsValue.act, { act, version: this.state.version, ...extra });
    }

    /** An overlay or a person's place in the broadcast: one switch each, no number */
    change(act, extra) {
        return this.post(this.urlsValue.act, { act, ...extra });
    }

    took(state) {
        this.state = state;
        this.people.setSeats(state?.seats?.list);

        if (Number.isFinite(state?.serverNowMs)) {
            this.serverOffsetMs = state.serverNowMs - Date.now();
        }

        // The hall once the page knows its key - the preview receives, nothing is published before a shared screen
        if (this.videoValue && typeof state.tokenUrl === 'string') {
            if (this.link === undefined) {
                this.joinHall(state.tokenUrl);
            } else {
                // The day's round now may be another one by the time a new key is needed
                this.link.tokenUrl = state.tokenUrl;
            }
        }

        this.render();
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
                // Only what the preview shows is received - never 150 cameras
                connectOptions: { autoSubscribe: false },
            },
            onSession: (session) => this.joined(session),
            onLost: () => this.lost(),
            onStatus: (status) => {
                this.connectionTarget.textContent = this.t(status) === status ? '' : this.t(status);
            },
        });
        this.link.connect();
    }

    async joined(session) {
        this.session = session;
        this.picture.setSession(session);
        this.offs.push(session.onParticipants((list) => this.picture.setList(list)));
        // A screen shared before a drop goes out again
        await this.publisher.publish();
        this.render();
    }

    lost() {
        this.offs.splice(0).forEach((off) => off());
        this.picture.lost();
        this.publisher.lost();
        this.session = null;
        this.render();
    }

    // ---------------------------------------------------------------- the shared screen

    /** The page's presence on the stage: only while it shares a screen (StagePresence, this page's device) */
    beat() {
        if (!this.publisher.has('screen')) {
            return Promise.resolve(false);
        }

        return this.post(this.urlsValue.presence, { act: 'beat', tab: this.tabId, device: this.device, camera: false, microphone: false, screen: true });
    }

    /** This page's presence gone at once (the sharing stopped, the page goes) */
    left() {
        return this.post(this.urlsValue.presence, { act: 'left', tab: this.tabId, device: this.device });
    }

    leaveAsPageGoes() {
        if (!this.publisher.has('screen') || this.wentAway === true) {
            return;
        }

        this.wentAway = true;

        try {
            fetch(this.urlsValue.presence, {
                method: 'POST',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                body: JSON.stringify({ day: this.dayValue, act: 'left', tab: this.tabId, device: this.device }),
            }).catch(() => {});
        } catch (e) {
            // The presence ends by itself (StagePresence::GONE_AFTER_MS)
        }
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
        // The picker first (it needs this click), the beat, then the broadcast's share; refused = the screen goes down
        this.wentAway = false;
        this.link?.retryNow();
        const outcome = await shareScreen(this.publisher, () => this.act('share', { replace }), async () => {
            if (this.publisher.has('screen')) {
                await this.beat();
            } else {
                await this.left();
            }
        });

        if (outcome === 'refused' && this.state?.screenTaken === true) {
            this.screenTakenTarget.hidden = false;
        }

        this.render();
    }

    async stopShare() {
        const had = this.publisher.has('screen');
        await this.publisher.stop('screen');

        if (had) {
            await this.left();
        }

        if (this.state?.me?.sharing === true) {
            await this.act('stop_share');
        }

        this.render();
    }

    // ---------------------------------------------------------------- the buttons

    scene(event) {
        sceneAct(this, event);
    }

    suggestedScene(event) {
        suggestedSceneAct(this, event);
    }

    goLive() {
        // The broadcast itself needs no video of this page; its preview and a shared screen do - asked again with the tap
        this.link?.retryNow();
        goLiveAct(this);
    }

    offAir() {
        offAirAct(this);
    }

    next() {
        this.act('next');
    }

    back() {
        this.act('back');
    }

    toggleOverlay(event) {
        const input = event.currentTarget;
        this.change('overlay', { name: input.dataset.overlayName, on: input.checked });
    }

    lineUpClicked(event) {
        const button = event.target.closest('button[data-line-up-act]');

        if (button === null) {
            return;
        }

        this.change(button.dataset.lineUpAct, { kind: button.dataset.kind, id: button.dataset.id });
    }

    slideClicked(event) {
        const button = event.target.closest('button[data-slide-act]');

        if (button === null) {
            return;
        }

        if (button.dataset.slideAct === 'off') {
            this.act('slide_off');
        } else {
            this.act('slide', { slideId: button.dataset.slideId });
        }
    }

    showError(key) {
        this.showErrorText(key === null ? null : this.t(key));
    }

    showErrorText(text) {
        this.errorTarget.hidden = text === null;
        this.errorTarget.textContent = text ?? '';
    }

    // ---------------------------------------------------------------- drawing

    render() {
        const state = this.state;

        if (state === null) {
            return;
        }

        this.liveBadgeTarget.textContent = this.t(state.live ? 'on_air_badge' : 'off_air_badge');
        this.liveBadgeTarget.classList.toggle('is-live', state.live === true);
        renderScenes(this, state);

        const presentation = state.scene === 'presentation';
        const slides = Array.isArray(state.slides) ? state.slides : [];
        this.backTarget.hidden = !presentation || slides.length === 0;
        this.nextTarget.hidden = !presentation || slides.length === 0;

        // Without live video the page has no screen sharing (no targets): the rest of the page is drawn all the same
        if (this.hasShareTarget) {
            const sharing = this.publisher.has('screen');
            const canShare = this.publisher.canShare();
            this.shareTarget.hidden = !canShare || sharing;
            this.stopShareTarget.hidden = !sharing;
            this.noShareTarget.hidden = canShare || sharing;

            if (state.screenTaken !== true || sharing) {
                this.screenTakenTarget.hidden = true;
            }
        }

        for (const input of this.overlayTargets) {
            const on = state.overlays?.[input.dataset.overlayName] === true;

            if (document.activeElement !== input || input.checked !== on) {
                input.checked = on;
            }
        }

        this.renderLineUp(state);
        this.renderSlides(state);
        this.renderProgram(state);
        this.renderYoutube(state.youtube ?? null);
        this.renderSeats(state.seats ?? null);
        this.picture.draw(state);
        this.previewLineTarget.textContent = this.picture.layout?.show === true ? this.picture.line : this.t(state.live ? 'preview_empty' : 'preview_off_air');
    }

    /** The program page's card: never the link itself (shown once, in the answer of its making) */
    renderProgram(state) {
        const program = state.program ?? null;

        if (program === null) {
            return;
        }

        this.programStatusTarget.textContent = this.programLinkBoxTarget.hidden ? this.t(program.hasLink ? 'program_made' : 'program_none') : '';
        this.programMakeTarget.textContent = this.t(program.hasLink ? 'program_make_new' : 'program_make');
        this.programConnectedTarget.textContent = program.hasLink ? this.t('program_connected').replace('%count%', String(program.connected ?? 0)) : '';
        const cameras = program.cameras ?? null;
        this.programCamerasTarget.textContent = cameras === null ? '' : this.t('program_cameras').replace('%count%', String(cameras.count)).replace('%total%', String(cameras.total));
    }

    /** "Make a new link": the old one stops at once - asked first when there is one */
    async newProgramLink(event) {
        if (this.state?.program?.hasLink === true && !(await ask(this.t('program_confirm_new'), { yes: this.t('program_make_new'), danger: true, opener: event.currentTarget }))) {
            return;
        }

        try {
            const response = await fetch(this.urlsValue.programLink, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                cache: 'no-store',
                body: JSON.stringify({ lang: document.documentElement.lang }),
            });
            const data = await response.json().catch(() => null);

            if (!response.ok || typeof data?.programUrl !== 'string') {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'));

                return;
            }

            this.showError(null);
            this.programLinkTarget.value = data.programUrl;
            this.programLinkBoxTarget.hidden = false;
            this.programCopyTarget.textContent = this.t('program_copy');
            await this.read();
        } catch (e) {
            this.showError('error_failed');
        }
    }

    /**
     * The YouTube stream's card: the link (the field keeps what is being typed), and "Watch the broadcast" while it exists.
     * `embeddable` false (YouTube's oEmbed when it was saved: "Allow embedding" is off) = the steps to turn it on and
     * "Check again"; what the last save of this page heard (`check`: private, not known, YouTube not reached) stays said while the
     * link is the same
     */
    renderYoutube(youtube) {
        if (youtube === null || typeof youtube !== 'object') {
            return;
        }

        const url = typeof youtube.url === 'string' ? youtube.url : '';
        const embeddingOff = url !== '' && youtube.embeddable === false;
        const check = this.youtubeCheck?.url === url ? this.youtubeCheck.check : null;
        this.youtubeUrl = url;

        if (document.activeElement !== this.youtubeInputTarget && this.youtubeInputTarget.dataset.shown !== url) {
            this.youtubeInputTarget.value = url;
            this.youtubeInputTarget.dataset.shown = url;
        }

        let status = 'youtube_set';

        if (url === '') {
            status = 'youtube_none';
        } else if (embeddingOff) {
            status = 'youtube_set_link_out';
        } else if (check === 'private') {
            status = 'youtube_check_private';
        } else if (check === 'unchecked') {
            status = 'youtube_check_unchecked';
        } else if (check === 'not_found') {
            status = 'youtube_check_not_found';
        }

        this.youtubeStatusTarget.textContent = this.t(status);
        this.youtubeEmbeddingOffTarget.hidden = !embeddingOff;
        this.youtubeLinksTarget.hidden = url === '';
        this.youtubeWatchTarget.hidden = typeof youtube.watchUrl !== 'string';

        if (typeof youtube.watchUrl === 'string') {
            this.youtubeWatchTarget.href = youtube.watchUrl;
        }
    }

    async saveYoutube(event) {
        event?.preventDefault();
        await this.sendYoutube(this.youtubeInputTarget.value.trim());
    }

    /** "Check again" after "Allow embedding" was turned on: the same link saved again is checked again */
    async recheckYoutube(event) {
        event?.preventDefault();

        if (typeof this.youtubeUrl === 'string' && this.youtubeUrl !== '') {
            await this.sendYoutube(this.youtubeUrl);
        }
    }

    /** "Remove": "Watch the broadcast" goes at once - asked first */
    async removeYoutube(event) {
        if (!(await ask(this.t('youtube_confirm_remove'), { yes: this.t('youtube_remove'), danger: true, opener: event.currentTarget }))) {
            return;
        }

        await this.sendYoutube('');
    }

    async sendYoutube(url) {
        try {
            const response = await fetch(this.urlsValue.youtube, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                cache: 'no-store',
                body: JSON.stringify({ url }),
            });
            const data = await response.json().catch(() => null);

            if (!response.ok || data?.youtube === undefined) {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'));

                return;
            }

            this.showError(null);
            this.youtubeCheck = typeof data.check === 'string' ? { url: data.youtube?.url ?? '', check: data.check } : null;
            this.youtubeInputTarget.dataset.shown = '';
            this.youtubeInputTarget.blur();
            this.renderYoutube(data.youtube);
        } catch (e) {
            this.showError('error_failed');
        }
    }

    async copyProgramLink() {
        try {
            await navigator.clipboard.writeText(this.programLinkTarget.value);
            this.programCopyTarget.textContent = this.t('program_copied');
        } catch (e) {
            this.programLinkTarget.select();
        }
    }

    renderLineUp(state) {
        const lineUp = Array.isArray(state.lineUp) ? state.lineUp : [];
        const key = JSON.stringify(lineUp.map((one) => [one.kind, one.id, one.name, one.hidden]));
        this.lineUpEmptyTarget.hidden = lineUp.length > 0;

        if (this.lineUpTarget.dataset.key === key) {
            return;
        }

        this.lineUpTarget.dataset.key = key;
        this.lineUpTarget.replaceChildren(...lineUp.map((one) => {
            const item = document.createElement('li');
            item.className = 'online-broadcast-person';
            item.classList.toggle('is-hidden', one.hidden === true);
            const words = document.createElement('div');
            const name = document.createElement('span');
            name.className = 'fw-semibold';
            name.textContent = one.name;
            const what = document.createElement('span');
            what.className = 'small text-body-secondary d-block';
            what.textContent = [this.t(one.kind === 'host' ? 'line_up_host' : 'line_up_guest'), one.hidden ? this.t('line_up_hidden') : ''].filter((part) => part !== '').join(' · ');
            words.append(name, what);
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-sm btn-outline-secondary';
            button.dataset.lineUpAct = one.hidden ? 'show' : 'hide';
            button.dataset.kind = one.kind;
            button.dataset.id = one.id;
            button.textContent = this.t(one.hidden ? 'line_up_show' : 'line_up_hide');
            item.append(words, button);

            return item;
        }));
    }

    renderSlides(state) {
        const slides = Array.isArray(state.slides) ? state.slides : [];
        const shown = state.scene === 'presentation' ? (state.slideId ?? null) : null;
        this.slidesEmptyTarget.hidden = slides.length > 0;
        patchSlideList(this.slidesTarget, slides, (body, slide, index, item) => {
            const on = slide.id === shown;
            item.className = `online-stage-slide${on ? ' is-shown' : ''}`;
            const key = `${on}|${slide.notBeforeStart && !state.started}`;

            if (body.dataset.key === key) {
                return;
            }

            body.dataset.key = key;
            body.className = 'online-stage-slide-actions';
            const button = document.createElement('button');
            button.type = 'button';
            button.className = on ? 'btn btn-sm btn-primary' : 'btn btn-sm btn-outline-primary';
            button.dataset.slideAct = on ? 'off' : 'show';
            button.dataset.slideId = slide.id;
            button.setAttribute('aria-pressed', on ? 'true' : 'false');
            button.textContent = this.t(on ? 'slide_shown' : 'slide_show');
            const parts = [button];

            if (slide.notBeforeStart && !state.started) {
                const held = document.createElement('span');
                held.className = 'small text-body-secondary align-self-center';
                held.textContent = this.t('slide_hold');
                parts.push(held);
            }

            body.replaceChildren(...parts);
        });
    }

    drawOverlays() {
        const state = this.state;

        if (state === null) {
            return;
        }

        const on = overlaysOn(state.overlays);
        this.overlayLayer.draw({
            on,
            live: state.live === true,
            speaker: on.includes('name') ? speakerName(state.stage, this.people) : null,
            clock: on.includes('clock') ? clockText(state.clock?.clock ?? null, Date.now() + this.serverOffsetMs) : null,
            extraTime: inExtraTime(state.clock?.clock ?? null, Date.now() + this.serverOffsetMs),
            rows: on.includes('results') ? stripRows(this.picture.resultRows()) : [],
            logo: state.stage?.logo ?? null,
        });
    }

    /** The Commentators card (B3): the day's seats, the hosts who may get one, the day's limit */
    renderSeats(seats) {
        const list = Array.isArray(seats?.list) ? seats.list : [];
        const hosts = Array.isArray(seats?.hosts) ? seats.hosts : [];
        const full = list.length >= (Number.isFinite(seats?.max) ? seats.max : 4);
        this.seatsEmptyTarget.hidden = list.length > 0;
        this.seatAddTarget.hidden = full;
        this.seatsFullTarget.hidden = !full;
        this.seatsFullTarget.textContent = full ? this.t('seat_full') : '';
        this.seatHostFormTarget.hidden = hosts.length === 0;
        this.mySeatTarget.hidden = typeof seats?.mySeatUrl !== 'string';

        if (typeof seats?.mySeatUrl === 'string') {
            this.mySeatTarget.href = seats.mySeatUrl;
        }

        const hostsKey = JSON.stringify(hosts.map((host) => [host.id, host.name, host.isPrivate]));

        if (this.seatHostTarget.dataset.key !== hostsKey) {
            this.seatHostTarget.dataset.key = hostsKey;
            this.seatHostTarget.replaceChildren(...hosts.map((host) => {
                const option = document.createElement('option');
                option.value = host.id;
                option.textContent = host.isPrivate === true ? `${host.name} (${this.t('seat_private')})` : host.name;

                return option;
            }));
        }

        const key = JSON.stringify(list.map((seat) => [seat.id, seat.label, seat.kind, seat.onAir]));

        if (this.seatsTarget.dataset.key === key) {
            return;
        }

        this.seatsTarget.dataset.key = key;
        this.seatsTarget.replaceChildren(...list.map((seat) => {
            const item = document.createElement('li');
            item.className = 'online-broadcast-person';
            const words = document.createElement('div');
            const name = document.createElement('span');
            name.className = 'fw-semibold';
            name.textContent = seat.label;
            const what = document.createElement('span');
            what.className = 'small text-body-secondary d-block';
            what.textContent = [this.t(seat.kind === 'host' ? 'seat_kind_host' : 'seat_kind_link'), this.t(seat.onAir ? 'seat_on_air' : 'seat_off_air')].join(' · ');
            words.append(name, what);
            const buttons = document.createElement('div');
            buttons.className = 'd-flex gap-1 flex-wrap justify-content-end';
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = seat.onAir ? 'btn btn-sm btn-outline-secondary' : 'btn btn-sm btn-primary';
            toggle.dataset.seatAct = seat.onAir ? 'seat_off' : 'seat_on';
            toggle.dataset.seatId = seat.id;
            toggle.textContent = this.t(seat.onAir ? 'seat_take_off' : 'seat_put_on');
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'btn btn-sm btn-link text-danger';
            remove.dataset.seatAct = 'remove';
            remove.dataset.seatId = seat.id;
            remove.textContent = this.t('seat_remove');
            buttons.append(toggle, remove);
            item.append(words, buttons);

            return item;
        }));
    }

    async seatClicked(event) {
        const button = event.target.closest('[data-seat-act]');

        if (button === null) {
            return;
        }

        const seatId = button.dataset.seatId;

        if (button.dataset.seatAct === 'remove') {
            if (!(await ask(this.t('seat_confirm_remove'), { yes: this.t('seat_remove'), danger: true, opener: button }))) {
                return;
            }

            await this.seatRequest(this.urlsValue.seatRemove, { seatId }, false);

            return;
        }

        button.disabled = true;
        await this.act(button.dataset.seatAct, { seatId });
        button.disabled = false;
    }

    addHostSeat(event) {
        event.preventDefault();

        if (this.seatHostTarget.value === '') {
            return;
        }

        // The name on the broadcast, when typed (a private profile's host needs one): the same field as a link seat's
        const label = this.seatLabelTarget.value.trim();
        this.seatRequest(this.urlsValue.seatAdd, { host: this.seatHostTarget.value, ...(label !== '' ? { label } : {}) }, true).then((ok) => {
            if (ok) {
                this.seatLabelTarget.value = '';
            }
        });
    }

    async addLinkSeat(event) {
        event.preventDefault();
        const label = this.seatLabelTarget.value.trim();

        if (label === '') {
            this.seatLabelTarget.focus();

            return;
        }

        if (await this.seatRequest(this.urlsValue.seatAdd, { label, lang: document.documentElement.lang }, true)) {
            this.seatLabelTarget.value = '';
        }
    }

    /** Add (its answer: {state, seatUrl}) or remove (the state) - a link's address shown once, here */
    async seatRequest(url, body, adding) {
        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': this.csrfTokenValue },
                credentials: 'same-origin',
                cache: 'no-store',
                body: JSON.stringify({ day: this.dayValue, ...body }),
            });
            const data = await response.json().catch(() => null);

            if (!response.ok) {
                this.showErrorText(typeof data?.message === 'string' ? data.message : this.t('error_failed'));

                return false;
            }

            this.showError(null);
            const state = adding ? data?.state : data;

            if (state !== null && typeof state === 'object' && 'stage' in state) {
                this.took(state);
            }

            if (adding && typeof data?.seatUrl === 'string') {
                this.seatLinkTarget.value = data.seatUrl;
                this.seatLinkBoxTarget.hidden = false;
                this.seatCopyTarget.textContent = this.t('program_copy');
            } else if (adding) {
                this.seatLinkBoxTarget.hidden = true;
            }

            return true;
        } catch (e) {
            this.showError('error_failed');

            return false;
        }
    }

    async copySeatLink() {
        try {
            await navigator.clipboard.writeText(this.seatLinkTarget.value);
            this.seatCopyTarget.textContent = this.t('program_copied');
        } catch (e) {
            this.seatLinkTarget.select();
        }
    }
}
