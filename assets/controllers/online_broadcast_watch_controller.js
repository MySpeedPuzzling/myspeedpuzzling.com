/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { deriveView, formatClock, newer } from '../online/round_state.js';
import { drawStageResults } from '../online/stage_results.js';
import { clockLine } from '../online/watch_view.js';

const POLL_MS = 15000;
const TICK_MS = 1000;
const READ_SOON_MS = 400;
const YOUTUBE_ID = /^[A-Za-z0-9_-]{11}$/;

/**
 * "Watch the broadcast" (templates/online_broadcast_watch/page.html.twig, venue-parts.md §3 "As built: B", design §6.4):
 * the organiser's YouTube stream behind a facade, beside our live results.
 *
 * - **Nothing of YouTube before a tap**: the page shows the video's still (a plain <img>), the tap puts the
 *   privacy-enhanced player in its place (`youtube-nocookie.com`, autoplay, `playsinline` - inline in the apps). The id is
 *   checked again here; every address is built from it alone.
 * - The state (`urls.state`: the stream's id, the round's clock, the results already named) is read on the day's public
 *   stopwatch topics (`online.board`, a clock), every POLL_MS while shown and when shown again. A 404 = the Broadcast is
 *   off or has no stream any more: the player goes, the page says so, nothing is read again.
 * - The organiser changed the stream: a page not playing yet shows the new still; a playing one keeps its video until a
 *   tap on the new still (never a video swapped under somebody watching).
 * - **"Allow embedding" off on YouTube** (`embeddable` false, YouTube's oEmbed when the link was saved): the still is a
 *   link out to the stream on YouTube (`out`), the player is never built - it could only say "Video unavailable". The
 *   state says when that changes (the organiser saved the link again); a page not playing follows it at once.
 */
export default class extends Controller {
    static targets = ['box', 'facade', 'out', 'still', 'gone', 'side', 'results', 'clockRound', 'clockLabel'];

    static values = { urls: Object, topics: Array, mercureUrl: String, video: String, embeddable: { type: Boolean, default: true }, clock: Object, texts: Object };

    connect() {
        this.closed = false;
        this.gone = false;
        this.reading = false;
        this.readTimer = null;
        this.offsetMs = 0;
        this.video = YOUTUBE_ID.test(this.videoValue) ? this.videoValue : null;
        this.embeddable = this.embeddableValue !== false;
        this.playing = null;
        this.clockState = this.hasClockValue && typeof this.clockValue?.status === 'string' ? this.clockValue : null;
        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.read();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);

        this.startStream();
        this.poll = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                this.read();
            }
        }, POLL_MS);
        this.ticker = window.setInterval(() => this.renderClock(), TICK_MS);
        this.renderClock();
        this.read();
    }

    disconnect() {
        this.closed = true;
        window.clearInterval(this.poll);
        window.clearInterval(this.ticker);
        window.clearTimeout(this.readTimer);
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.eventSource?.close();
        this.eventSource = null;
    }

    /** The tap on the still: YouTube's player in its place, playing */
    play(event) {
        event?.preventDefault();

        if (this.video === null || this.gone || !this.embeddable) {
            return;
        }

        const frame = document.createElement('iframe');
        frame.className = 'broadcast-watch-player';
        frame.src = `https://www.youtube-nocookie.com/embed/${this.video}?autoplay=1&playsinline=1&rel=0`;
        frame.title = this.t('player_title');
        frame.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        frame.allowFullscreen = true;
        frame.referrerPolicy = 'strict-origin-when-cross-origin';
        // As tight as YouTube's player still plays in: its own scripts and origin, fullscreen - no popups, no forms, no
        // navigating our page
        frame.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation');
        this.boxTarget.querySelector('.broadcast-watch-player')?.remove();
        this.facadeTarget.hidden = true;
        this.boxTarget.append(frame);
        this.playing = this.video;
        frame.focus?.();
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

            this.took(await response.json());
        } catch (e) {
            // The next read
        } finally {
            this.reading = false;
        }
    }

    readSoon() {
        window.clearTimeout(this.readTimer);
        this.readTimer = window.setTimeout(() => this.read(), READ_SOON_MS);
    }

    took(data) {
        if (data === null || typeof data !== 'object') {
            return;
        }

        if (Number.isFinite(data.serverNowMs)) {
            this.offsetMs = data.serverNowMs - Date.now();
        }

        const clock = data.round?.clock ?? null;
        this.clockState = clock !== null && clock.roundId !== this.clockState?.roundId ? clock : newer(this.clockState, clock);
        this.clockRoundTarget.textContent = String(data.round?.name ?? '');
        this.renderClock();
        this.drawResults(Array.isArray(data.results) ? data.results : []);
        this.videoChanged(typeof data.video === 'string' && YOUTUBE_ID.test(data.video) ? data.video : null);
        this.embeddableChanged(data.embeddable !== false);
    }

    /** "Allow embedding" turned on or off on YouTube (the organiser saved the link again): a page not playing follows */
    embeddableChanged(embeddable) {
        if (embeddable === this.embeddable) {
            return;
        }

        this.embeddable = embeddable;

        if (this.playing === null) {
            this.showFacade();
        }
    }

    /** The Play button while the stream plays here, else the link out to YouTube */
    showFacade() {
        this.facadeTarget.hidden = !this.embeddable;

        if (this.hasOutTarget) {
            this.outTarget.hidden = this.embeddable;
        }
    }

    videoChanged(video) {
        if (video === null || video === this.video) {
            return;
        }

        this.video = video;
        this.stillTarget.src = `https://i.ytimg.com/vi/${video}/hqdefault.jpg`;

        if (this.hasOutTarget) {
            this.outTarget.href = `https://www.youtube.com/watch?v=${video}`;
        }

        // Playing: the video keeps playing (the new stream comes with the next visit); not playing: the new still to tap
        if (this.playing === null) {
            this.showFacade();
        }
    }

    /** The Broadcast is off or has no stream any more */
    close() {
        this.gone = true;
        window.clearInterval(this.poll);
        window.clearInterval(this.ticker);
        this.eventSource?.close();
        this.eventSource = null;
        this.boxTarget.querySelector('.broadcast-watch-player')?.remove();
        this.facadeTarget.hidden = true;

        if (this.hasOutTarget) {
            this.outTarget.hidden = true;
        }

        this.stillTarget.hidden = true;
        this.goneTarget.hidden = false;
        this.sideTarget.hidden = true;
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

            // A clock of this round: taken as it is; anything else (another round, `online.board`): read again
            if (data !== null && typeof data === 'object' && 'status' in data && typeof data.type !== 'string' && data.roundId === this.clockState?.roundId) {
                this.clockState = newer(this.clockState, data);
                this.renderClock();

                return;
            }

            this.readSoon();
        });
    }

    drawResults(results) {
        const rows = results.map((row) => ({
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
        if (this.clockState === null) {
            return;
        }

        const line = clockLine(deriveView(this.clockState, this.serverNow()));
        const label = {
            starts_in: this.t('clock_starts', { time: line.time ?? '' }),
            running: this.t('clock_running', { time: line.time ?? '' }),
            ended: this.t('clock_ended'),
        }[line.state] ?? this.t('clock_waiting');

        if (this.clockLabelTarget.textContent !== label) {
            this.clockLabelTarget.textContent = label;
        }
    }

    t(key, replacements = {}) {
        let text = String(this.textsValue?.[key] ?? key);
        Object.entries(replacements).forEach(([name, value]) => {
            text = text.replaceAll(`%${name}%`, String(value));
        });

        return text;
    }
}
