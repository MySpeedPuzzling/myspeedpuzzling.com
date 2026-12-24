/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { joinRoom, keyOptions } from '../online/live_session.js';
import { PeopleDirectory, readPeople } from '../online/people.js';
import { deriveView, formatClock, newer } from '../online/round_state.js';
import { initialsOf, stageLayout } from '../online/stage_layout.js';
import { drawStageResults } from '../online/stage_results.js';
import { keepFresh, slidePicture } from '../online/stage_host_draw.js';
import { attemptsAfterLoss, clockLine, CONNECTED, CONNECTING, FULL, GONE, retryDelayMs, RETRYING, tokenRefusal } from '../online/watch_view.js';
import { isUnreachable } from '../online/video_reach.js';

// The state is read this often whatever the stream says (a missed push is caught), and soon after a signal - spread, so
// 200 pages do not ask in the same instant
const POLL_MS = 15000;
const SIGNAL_SPREAD_MS = 2000;
// Hidden this long: out of the meeting (nothing is received for a page nobody looks at); shown again = back in
const HIDDEN_LEAVE_MS = 60000;
const TICK_MS = 500;

/**
 * "Watch the stage" (templates/online_stage_watch/page.html.twig, venue-parts.md §3 "As built: S"): the event day's
 * Stage for spectators - the cameras of the hosts on the Stage and the guests standing, Meet-like, beside the live
 * results; nothing to say, nothing to send.
 *
 * - **State**: `online_stage_watch_state` - the public stage (OnlineStageView::forPublic(), the viewer's blocks applied
 *   on the server), the round's clock, the results already named and `people` (video id → name). Read at once, on the
 *   day's public stopwatch topics (`online.stage`, `online.board`, a clock of another round), every POLL_MS and at the
 *   stage's `changesAtMs`. A 404 = the page closed (spectators turned off, the event a draft again): the curtain says so,
 *   the meeting is left and nothing is asked any more.
 * - **Video**: a hidden key of the day's public stage meeting (`online_stage_watch_token`), joined only while the page is
 *   shown - after HIDDEN_LEAVE_MS hidden it is left, shown again it joins anew. Refused or cut off: watch_view.js's
 *   waits (`stage_full` = "the stage is full", again in about a minute). Only the Stage's people publish there.
 * - **Drawing**: stageLayout() (the pure layout every stage page shares) on the state's stage - who is shown and where;
 *   the meeting only delivers their pictures. A name comes from our server's answer only, never from the meeting.
 * - **Sound**: browsers play nothing before a tap: "Tap to hear"; a mute button after it.
 * - `obs` (?obs=1): the video alone on a transparent page - no bar, no results, no curtain.
 *
 * The video box keeps its 16:9 size from the first paint (no jump when the key comes).
 */
export default class extends Controller {
    static targets = ['box', 'main', 'strip', 'sounds', 'curtain', 'curtainTitle', 'curtainText', 'retryButton', 'soundButton', 'muteButton', 'live', 'results', 'clockLabel', 'clockTime'];

    static values = { urls: Object, topics: Array, mercureUrl: String, texts: Object, obs: Boolean };

    connect() {
        this.closed = false;
        this.gone = false;
        this.texts = this.textsValue ?? {};
        this.stateAnswer = null;
        this.clockState = null;
        this.offsetMs = 0;
        this.session = null;
        this.sessionOffs = [];
        this.joining = false;
        this.joinState = CONNECTING;
        this.attempts = 0;
        this.joinFailures = 0;
        this.connectedAt = null;
        this.reconnecting = false;
        this.retryTimer = null;
        this.hiddenTimer = null;
        this.readTimer = null;
        this.changesTimer = null;
        this.entries = [];
        this.tileViews = new Map();
        this.soundViews = new Map();
        this.canPlaybackAudio = true;
        this.userMuted = false;
        this.reading = false;

        this.people = new PeopleDirectory({ load: () => readPeople(this.urlsValue.people) });
        this.onVisibility = () => this.visibilityChanged();
        this.onOnline = () => this.retryNow();
        this.onPageHide = () => this.dropSession();
        this.onAudioPlayback = () => {
            this.canPlaybackAudio = this.session?.room?.canPlaybackAudio !== false;
            this.render();
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        window.addEventListener('online', this.onOnline);
        window.addEventListener('pagehide', this.onPageHide);

        this.startStream();
        this.poll = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                this.read();
            }
        }, POLL_MS);
        this.ticker = window.setInterval(() => this.renderClock(), TICK_MS);
        this.read();
        this.render();

        if (document.visibilityState === 'visible') {
            this.join();
        }
    }

    disconnect() {
        this.closed = true;
        window.clearInterval(this.poll);
        window.clearInterval(this.ticker);
        window.clearTimeout(this.retryTimer);
        window.clearTimeout(this.hiddenTimer);
        window.clearTimeout(this.readTimer);
        window.clearTimeout(this.changesTimer);
        document.removeEventListener('visibilitychange', this.onVisibility);
        window.removeEventListener('online', this.onOnline);
        window.removeEventListener('pagehide', this.onPageHide);
        this.eventSource?.close();
        this.eventSource = null;
        this.dropSession();
    }

    // ---------------------------------------------------------------- the state

    async read() {
        if (this.closed || this.gone || this.reading) {
            return;
        }

        this.reading = true;

        try {
            const response = await fetch(this.urlsValue.state, { cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' } });

            if (response.status === 404) {
                this.close();

                return;
            }

            if (!response.ok) {
                return;
            }

            const data = await response.json();

            if (Number.isFinite(data?.serverNowMs)) {
                this.offsetMs = data.serverNowMs - Date.now();
            }

            this.stateAnswer = data;
            const clock = data?.round?.clock ?? null;
            // Another round of the day now: its clock as it is; the same round: the newer of the read and a push
            this.clockState = clock !== null && clock.roundId !== this.clockState?.roundId ? clock : newer(this.clockState, clock);
            this.scheduleChanges(data?.stage?.changesAtMs ?? null);
            this.render();
        } catch (e) {
            // The next signal, poll or return to the page asks again
        } finally {
            this.reading = false;
        }
    }

    /** A signal: read soon, spread over SIGNAL_SPREAD_MS */
    readSoon() {
        if (this.readTimer !== null) {
            return;
        }

        this.readTimer = window.setTimeout(() => {
            this.readTimer = null;
            this.read();
        }, Math.round(Math.random() * SIGNAL_SPREAD_MS));
    }

    /** Nobody signals a host who went quiet: the stage says when that counts, the page reads then */
    scheduleChanges(atMs) {
        window.clearTimeout(this.changesTimer);
        this.changesTimer = null;

        if (!Number.isFinite(atMs)) {
            return;
        }

        const inMs = atMs - this.serverNow() + 250;
        this.changesTimer = window.setTimeout(() => this.readSoon(), Math.max(0, Math.min(inMs, 2 ** 31 - 1)));
    }

    serverNow() {
        return Date.now() + this.offsetMs;
    }

    startStream() {
        if (!this.mercureUrlValue || this.topicsValue.length === 0 || typeof EventSource !== 'function') {
            return;
        }

        try {
            const url = new URL(this.mercureUrlValue, window.location.href);
            this.topicsValue.forEach((topic) => url.searchParams.append('match', topic));
            this.eventSource = new EventSource(url);
        } catch (e) {
            return;
        }

        this.eventSource.addEventListener('open', () => this.readSoon());
        this.eventSource.addEventListener('message', (event) => {
            let data = null;

            try {
                data = JSON.parse(event.data);
            } catch (e) {
                data = null;
            }

            if (data !== null && typeof data === 'object' && 'status' in data && typeof data.type !== 'string') {
                // A clock: this round's is taken as it is, another round's start or end changes the round shown
                if (data.roundId === this.clockState?.roundId) {
                    this.clockState = newer(this.clockState, data);
                    this.renderClock();
                } else {
                    this.readSoon();
                }

                return;
            }

            // `online.stage`, `online.board`, `online.people` and the rest: read the state again
            this.readSoon();

            if (data?.type === 'online.people') {
                this.people.changed?.();
            }
        });
    }

    close() {
        this.gone = true;
        window.clearTimeout(this.retryTimer);
        // Nothing is read any more: no clock ticking on, no results of a moment ago under "The stage is closed"
        window.clearInterval(this.poll);
        window.clearInterval(this.ticker);
        const side = this.element.querySelector('.stage-watch-side');

        if (side !== null) {
            side.hidden = true;
        }

        this.eventSource?.close();
        this.eventSource = null;
        this.dropSession();
        this.joinState = GONE;
        this.render();
    }

    // ---------------------------------------------------------------- the meeting

    async join() {
        if (this.closed || this.gone || this.joining || this.session !== null) {
            return;
        }

        this.joining = true;
        window.clearTimeout(this.retryTimer);
        this.retryTimer = null;
        this.joinState = CONNECTING;
        this.render();

        try {
            let answer;

            try {
                const response = await fetch(this.urlsValue.token, { method: 'POST', cache: 'no-store', credentials: 'same-origin', headers: { Accept: 'application/json' } });
                let data = null;

                try {
                    data = await response.json();
                } catch (e) {
                    data = null;
                }

                answer = { status: response.status, data, retryAfter: response.headers.get('Retry-After') };
            } catch (e) {
                answer = { status: 0, data: null, retryAfter: null };
            }

            // Closed meanwhile (the state's 404 came first): no key, no retry
            if (this.closed || this.gone) {
                return;
            }

            const key = answer.status === 200 ? keyOptions(answer.data) : null;

            if (key === null) {
                const error = answer.data?.error === 'stage_full' ? 'studio_full' : (answer.data?.error ?? null);
                this.refused(tokenRefusal({ status: answer.status, error, retryAfter: answer.retryAfter }, this.attempts));

                return;
            }

            const session = await joinRoom({ ...key, people: this.people });

            if (this.closed || this.gone) {
                session.leave().catch(() => {});

                return;
            }

            this.session = session;
            this.connectedAt = performance.now();
            this.reconnecting = false;
            this.joinFailures = 0;
            this.sessionOffs = [
                session.onParticipants((list) => {
                    this.entries = Array.isArray(list) ? list : [];
                    this.render();
                }),
                session.onConnectionState(({ state }) => this.connectionChanged(state)),
            ];
            const room = session.room;
            room?.on?.('audioPlaybackChanged', this.onAudioPlayback);
            this.sessionOffs.push(() => room?.off?.('audioPlaybackChanged', this.onAudioPlayback));
            this.canPlaybackAudio = room?.canPlaybackAudio !== false;
            this.joinState = CONNECTED;
            this.render();
        } catch (e) {
            console.warn('The stage could not be joined - trying again after a wait', e);
            this.dropSession();
            this.joinFailures += 1;

            if (!this.closed) {
                this.refused(tokenRefusal({ status: 0 }, this.attempts));
            }
        } finally {
            this.joining = false;
        }
    }

    refused(outcome) {
        if (outcome.state === GONE) {
            this.close();

            return;
        }

        if (outcome.state === RETRYING) {
            this.attempts += 1;
        }

        this.joinState = outcome.state;

        if (outcome.retryInMs !== null) {
            this.retryTimer = window.setTimeout(() => {
                this.retryTimer = null;
                this.join();
            }, outcome.retryInMs);
        }

        this.render();
    }

    connectionChanged(state) {
        if (this.closed || this.session === null) {
            return;
        }

        if (state !== 'disconnected') {
            this.reconnecting = state !== 'connected';
            this.render();

            return;
        }

        // Removed (spectators off), the SDK gave up: a new key after a wait - the state's 404 closes the page first
        const heldMs = this.connectedAt === null ? 0 : performance.now() - this.connectedAt;
        this.attempts = attemptsAfterLoss(this.attempts, heldMs);
        this.dropSession();
        this.readSoon();
        this.refused({ state: RETRYING, retryInMs: retryDelayMs(this.attempts) });
    }

    retryNow() {
        if (this.retryTimer !== null && this.joinState === RETRYING) {
            window.clearTimeout(this.retryTimer);
            this.retryTimer = null;
            this.join();
        }
    }

    dropSession() {
        const session = this.session;
        this.session = null;
        this.connectedAt = null;
        this.reconnecting = false;
        this.sessionOffs.splice(0).forEach((off) => off());

        for (const view of [...this.tileViews.values(), ...this.soundViews.values()]) {
            view.detach?.();
            view.element.remove();
        }

        this.tileViews.clear();
        this.soundViews.clear();
        this.entries = [];
        session?.leave().catch(() => {});
    }

    visibilityChanged() {
        if (this.closed || this.gone) {
            return;
        }

        if (document.visibilityState === 'hidden') {
            window.clearTimeout(this.hiddenTimer);
            this.hiddenTimer = window.setTimeout(() => {
                this.hiddenTimer = null;
                window.clearTimeout(this.retryTimer);
                this.retryTimer = null;
                this.dropSession();
                this.joinState = CONNECTING;
            }, HIDDEN_LEAVE_MS);

            return;
        }

        window.clearTimeout(this.hiddenTimer);
        this.hiddenTimer = null;
        this.read();
        this.join();
        this.render();
    }

    // ---------------------------------------------------------------- the sound

    startSound() {
        this.userMuted = false;
        const started = this.session?.room?.startAudio?.();
        Promise.resolve(started).catch(() => {}).finally(() => this.onAudioPlayback());
        this.render();
    }

    toggleMute() {
        if (!this.userMuted && !this.canPlaybackAudio) {
            this.startSound();

            return;
        }

        this.userMuted = !this.userMuted;
        this.render();
    }

    // ---------------------------------------------------------------- drawing

    t(key, params = {}) {
        return Object.entries(params).reduce((text, [name, value]) => text.replaceAll(`%${name}%`, String(value)), this.texts[key] ?? '');
    }

    byIdentity() {
        const entries = new Map();

        for (const entry of this.entries) {
            if (typeof entry?.identity === 'string') {
                entries.set(entry.identity.toLowerCase(), entry);
            }
        }

        return entries;
    }

    nameOf(video) {
        const key = String(video ?? '').toLowerCase();
        const people = this.stateAnswer?.people ?? {};
        const person = (people.people ?? []).find((entry) => String(entry?.video ?? '').toLowerCase() === key)
            ?? (people.hosts ?? []).find((entry) => String(entry?.video ?? '').toLowerCase() === key);

        return typeof person?.name === 'string' ? person.name : '';
    }

    render() {
        if (this.closed) {
            return;
        }

        const entries = this.byIdentity();
        const cameras = [...entries.values()].filter((entry) => entry.camera || entry.screen).map((entry) => entry.identity);
        const stage = this.gone ? null : (this.stateAnswer?.stage ?? null);
        const layout = stageLayout({
            stage,
            video: { inHall: this.session !== null, unreachable: isUnreachable(this.joinFailures), cameras },
            wall: [],
            puzzleSlots: 0,
        });

        this.drawStage(layout, entries);
        this.drawSounds(entries);
        this.drawCurtain(layout);
        this.drawSoundButtons();
        this.drawResults();
        this.renderClock();

        if (this.hasLiveTarget) {
            this.liveTarget.hidden = !(this.stateAnswer?.live === true && layout.show && !layout.empty && !this.gone);
        }
    }

    /**
     * What stageLayout() shows: one main part (a camera, two hosts, a slide, somebody without a picture, the logo) and the
     * smaller cameras - in a call (no slide, no screen) all cameras are equal tiles, as in a meeting
     */
    drawStage(layout, entries) {
        const parts = [];
        const main = layout.show && !layout.empty ? layout.main : null;
        const presentation = main?.kind === 'slide' || (main?.kind === 'video' && main.video !== null && main.video === layout.videos?.screen);

        if (main?.kind === 'video') {
            parts.push({ key: `v:${main.video}`, video: main.video, screen: presentation });
        } else if (main?.kind === 'pair') {
            main.hosts.forEach((host) => parts.push({ key: `v:${host.video}`, video: host.video }));
        } else if (main?.kind === 'person') {
            parts.push({ key: `p:${main.video}`, video: main.video, person: true, away: main.away === true });
        }

        const tiles = (layout.show && !layout.empty ? layout.tiles : []).map((tile) => ({ key: `v:${tile.video}`, video: tile.video }));
        const grid = !presentation && main?.kind !== 'slide' && main?.kind !== 'logo';
        this.boxTarget.dataset.layout = grid ? 'grid' : 'presentation';

        // The main part: a slide or the presentation's camera/screen
        if (!grid) {
            this.drawMain(main, parts[0] ?? null, entries);
        } else {
            this.drawMain(null, null, entries);
        }

        const stripParts = grid ? [...parts, ...tiles] : tiles;
        const wanted = new Map();

        for (const part of stripParts) {
            if (!wanted.has(part.key)) {
                wanted.set(part.key, part);
            }
        }

        for (const [key, view] of this.tileViews) {
            if (key !== 'main' && !wanted.has(key)) {
                view.detach?.();
                view.element.remove();
                this.tileViews.delete(key);
            }
        }

        const nodes = [...wanted.values()].map((part) => this.tile(part.key, part, entries).element);
        const children = Array.from(this.stripTarget.children);

        if (children.length !== nodes.length || children.some((child, index) => child !== nodes[index])) {
            this.stripTarget.replaceChildren(...nodes);
        }

        this.stripTarget.dataset.count = String(nodes.length);
    }

    drawMain(main, part, entries) {
        const box = this.mainTarget;

        if (main === null) {
            box.hidden = true;
            this.dropMainTile();
            box.dataset.mainKey = '';
            box.replaceChildren();

            return;
        }

        box.hidden = false;

        if (main.kind === 'slide') {
            this.dropMainTile();

            if (box.dataset.mainKey !== `s:${main.slide.id}`) {
                box.dataset.mainKey = `s:${main.slide.id}`;
                const img = slidePicture(document, main.slide.url);
                img.className = 'stage-watch-slide';
                img.alt = this.t('slide');
                box.replaceChildren(img);
            } else {
                const img = box.querySelector('img');

                if (img !== null) {
                    keepFresh(img, main.slide.url);
                }
            }

            return;
        }

        if (main.kind === 'logo') {
            this.dropMainTile();

            if (box.dataset.mainKey !== `l:${main.logo ?? ''}`) {
                box.dataset.mainKey = `l:${main.logo ?? ''}`;
                box.replaceChildren();
            }

            return;
        }

        if (part === null) {
            box.hidden = true;

            return;
        }

        const view = this.tile('main', part, entries);

        if (box.dataset.mainKey !== 'main' || box.firstElementChild !== view.element) {
            box.dataset.mainKey = 'main';
            box.replaceChildren(view.element);
        }
    }

    dropMainTile() {
        const view = this.tileViews.get('main');
        view?.detach?.();
        view?.element.remove();
        this.tileViews.delete('main');
    }

    /** A camera tile (made once per key - a playing video is never rebuilt), its picture attached when it changed */
    tile(key, part, entries) {
        let view = this.tileViews.get(key);

        if (view === undefined) {
            const element = document.createElement('div');
            element.className = 'online-watch-tile';
            const video = document.createElement('video');
            video.className = 'online-watch-video';
            video.autoplay = true;
            video.muted = true;
            video.playsInline = true;
            video.setAttribute('playsinline', '');
            video.disablePictureInPicture = true;
            const placeholder = document.createElement('div');
            placeholder.className = 'online-watch-placeholder';
            placeholder.setAttribute('aria-hidden', 'true');
            const name = document.createElement('span');
            name.className = 'online-watch-name';
            element.append(video, placeholder, name);
            view = { element, video, placeholder, name, publication: null, detach: null };
            this.tileViews.set(key, view);
        }

        const entry = part.video === null ? null : entries.get(String(part.video).toLowerCase()) ?? null;
        const publication = part.person ? null : (part.screen ? entry?.screen : entry?.camera) ?? null;

        if (publication !== view.publication) {
            view.detach?.();
            view.detach = publication === null ? null : (this.session?.attach(publication, view.video) ?? null);
            view.publication = publication;
        }

        const name = this.nameOf(part.video);
        const pictureless = publication === null || publication.isMuted === true;
        view.element.classList.toggle('is-muted', pictureless);
        view.element.dataset.source = part.screen ? 'screen' : 'camera';
        const initials = part.away ? '' : initialsOf(name);
        const placeholderText = part.away ? this.t('away') : initials;

        if (view.placeholder.textContent !== placeholderText) {
            view.placeholder.textContent = placeholderText;
        }

        if (view.name.textContent !== name) {
            view.name.textContent = name;
        }

        view.name.hidden = this.obsValue || name === '';

        return view;
    }

    /** A sound per microphone the meeting gives this page (the session plays only who our server names) */
    drawSounds(entries) {
        const wanted = new Map();

        for (const entry of entries.values()) {
            if (entry.microphone) {
                wanted.set(entry.identity.toLowerCase(), entry.microphone);
            }
        }

        for (const [key, view] of this.soundViews) {
            if (!wanted.has(key)) {
                view.detach?.();
                view.element.remove();
                this.soundViews.delete(key);
            }
        }

        for (const [key, publication] of wanted) {
            let view = this.soundViews.get(key);

            if (view === undefined) {
                const element = document.createElement('audio');
                element.autoplay = true;
                this.soundsTarget.append(element);
                view = { element, publication: null, detach: null };
                this.soundViews.set(key, view);
            }

            if (view.publication !== publication) {
                view.detach?.();
                view.detach = this.session?.attach(publication, view.element) ?? null;
                view.publication = publication;
            }

            publication?.track?.setVolume?.(this.userMuted ? 0 : 1);
            view.element.muted = this.userMuted;
        }
    }

    curtainKey(layout) {
        if (this.gone || this.joinState === GONE) {
            return 'closed';
        }

        if (isUnreachable(this.joinFailures) && this.session === null) {
            return 'unreachable';
        }

        if (this.joinState === FULL) {
            return 'full';
        }

        if (this.joinState === RETRYING) {
            return 'lost';
        }

        if (this.session === null) {
            return 'connecting';
        }

        if (this.reconnecting) {
            return 'reconnecting';
        }

        if (!layout.show || layout.empty || layout.main?.kind === 'logo') {
            return 'empty';
        }

        return null;
    }

    drawCurtain(layout) {
        if (!this.hasCurtainTarget) {
            return;
        }

        const key = this.curtainKey(layout);
        this.element.dataset.curtain = key ?? '';
        this.curtainTarget.hidden = key === null;

        if (key === null) {
            return;
        }

        const title = this.t(`${key}_title`) || this.t(key);
        const text = this.t(`${key}_text`);

        if (this.curtainTitleTarget.textContent !== title) {
            this.curtainTitleTarget.textContent = title;
        }

        if (this.curtainTextTarget.textContent !== text) {
            this.curtainTextTarget.textContent = text;
        }

        this.curtainTextTarget.hidden = text === '';

        if (this.hasRetryButtonTarget) {
            this.retryButtonTarget.hidden = key !== 'lost' && key !== 'unreachable';
        }
    }

    drawSoundButtons() {
        const sounds = this.soundViews.size;

        if (this.hasSoundButtonTarget) {
            this.soundButtonTarget.hidden = this.obsValue || this.canPlaybackAudio || sounds === 0;
        }

        if (this.hasMuteButtonTarget) {
            this.muteButtonTarget.hidden = this.obsValue || !this.canPlaybackAudio || sounds === 0;
            this.muteButtonTarget.classList.toggle('is-muted', this.userMuted);
            this.muteButtonTarget.setAttribute('aria-pressed', this.userMuted ? 'true' : 'false');
            const label = this.userMuted ? this.t('unmute') : this.t('mute');
            this.muteButtonTarget.setAttribute('aria-label', label);
            this.muteButtonTarget.title = label;
        }
    }

    drawResults() {
        if (!this.hasResultsTarget || this.stateAnswer === null) {
            return;
        }

        const rows = (this.stateAnswer.results ?? []).map((row) => ({
            place: Number.isFinite(row?.place) ? String(row.place) : '',
            who: String(row?.who ?? ''),
            time: Number.isFinite(row?.seconds) ? formatClock(row.seconds * 1000) : '',
        }));
        const key = JSON.stringify(rows);

        if (this.resultsTarget.dataset.drawn === key) {
            return;
        }

        this.resultsTarget.dataset.drawn = key;
        this.resultsTarget.replaceChildren(drawStageResults(document, rows, { block: 'stage-watch', empty: this.t('results_empty') }));
    }

    renderClock() {
        if (!this.hasClockLabelTarget || this.clockState === null) {
            return;
        }

        const line = clockLine(deriveView(this.clockState, this.serverNow()));
        const label = {
            starts_in: this.t('clock_starts', { time: line.time ?? '' }),
            running: this.t('clock_running', { time: line.time ?? '' }),
            ended: this.t('clock_ended'),
        }[line.state] ?? this.t('clock_waiting');
        const round = this.stateAnswer?.round?.name ?? '';

        if (this.clockTimeTarget.textContent !== round) {
            this.clockTimeTarget.textContent = round;
        }

        if (this.clockLabelTarget.textContent !== label) {
            this.clockLabelTarget.textContent = label;
        }
    }
}
