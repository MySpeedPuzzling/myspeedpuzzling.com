/**
 * "Your time-lapse is ready" on the compete page (docs/features/online-competitions/venue.md §5 "As built: G, pull
 * request 2") - after Done, at time-up and after the round, only for somebody whose time-lapse pictures are taken
 * (the state's participant.timelapse) or whose video is known, never in an organiser's preview.
 *
 * - **What it reads**: `GET /api/compete/{token}/timelapse/video` (compete_api.js timelapseVideo()) → `{video: null |
 *   {status: rendering|ready|failed, watchUrl, downloadUrl, shared, pageUrl, durationMs}}`. The personal link is the
 *   owner: a guest watches and downloads here too. The links are presigned for minutes - a video that fails to load asks
 *   once for fresh ones.
 * - **When**: at once when it mounts, then every POLL_MS while nothing is ready (the worker renders within minutes of
 *   Done) and for at most POLL_FOR_MS (a busy worker after a big round); nothing after a ready or failed answer.
 * - **The switch** "Others can watch it" (off by default - venue.md §7) = `POST` of the same URL with `{shared}`: others
 *   see it on the round's results page once the results are published, until the video is deleted after 30 days.
 *   Downloading stays the owner's.
 * - No DOM at import; the timers are injected (tests/online-timelapse-video-harness.mjs).
 */

import { register } from './panels.js';

export const SCREENS = Object.freeze(['finished', 'timeup', 'after']);
export const POLL_MS = 20_000;
// 150 two-hour videos on one worker take about an hour (venue.md §5 measured numbers)
export const POLL_FOR_MS = 90 * 60_000;

export const READY = 'ready';
export const RENDERING = 'rendering';
export const FAILED = 'failed';

/**
 * What the panel shows for an answer: nothing, "being made", the video, or "could not be made"
 *
 * @param {object|null} answer   the API's `data`
 * @returns {{look: 'none'|'rendering'|'ready'|'failed', video: object|null}}
 */
export function videoLook(answer) {
    const video = answer !== null && typeof answer === 'object' ? answer.video ?? null : null;

    if (video === null || typeof video !== 'object') {
        return { look: 'none', video: null };
    }

    if (video.status === READY && typeof video.watchUrl === 'string' && video.watchUrl !== '') {
        return { look: 'ready', video };
    }

    if (video.status === FAILED) {
        return { look: 'failed', video };
    }

    return { look: 'rendering', video };
}

/**
 * `pollForMs` / `shareId`: the same for a round that is over already (earlier_rounds_panel.js) - beside this page's own
 */
export function createTimelapseVideoPanel({
    schedule = (fn, ms) => setTimeout(fn, ms),
    cancel = (id) => clearTimeout(id),
    now = () => Date.now(),
    pollForMs = POLL_FOR_MS,
    shareId = 'compete-timelapse-share',
} = {}) {
    return {
        name: 'timelapse_video',
        screens: SCREENS,
        element: null,
        context: null,
        round: undefined,
        timer: null,
        since: 0,
        look: null,
        reloaded: false,
        busy: false,
        box: null,

        mount(element, context) {
            this.element = element;
            this.context = context;
            this.since = now();
            this.look = null;
            this.reloaded = false;
        },

        update(state) {
            if (this.element === null) {
                return;
            }

            // A page that stays with a round that is over asks for that one by name: the link may be at the next already
            this.round = state?.nextRound ? { roundId: state.round?.id ?? null } : undefined;

            const applies = !this.context.preview
                && state?.participant?.timelapseOffered === true
                && (state?.participant?.timelapse === true || this.look !== null);

            if (!applies) {
                this.stop();
                this.element.replaceChildren();
                this.look = null;

                return;
            }

            if (this.look === null && this.timer === null && !this.busy) {
                this.read();
            }
        },

        unmount() {
            this.stop();

            if (this.element !== null) {
                this.element.replaceChildren();
            }

            this.element = null;
            this.context = null;
            this.look = null;
            this.box = null;
        },

        // ---- internals

        async read() {
            this.busy = true;
            let answer = null;

            try {
                answer = await this.context.api.timelapseVideo(null, this.round);
            } catch (e) {
                answer = null;
            }

            this.busy = false;

            // The page or the screen went meanwhile
            if (this.element === null) {
                return;
            }

            const view = answer?.kind === 'ok' ? videoLook(answer.data) : null;

            if (view !== null) {
                this.draw(view);
            }

            if ((view === null || view.look === 'none' || view.look === 'rendering') && now() - this.since < pollForMs) {
                this.timer = schedule(() => {
                    this.timer = null;

                    if (this.element !== null) {
                        this.read();
                    }
                }, POLL_MS);
            }
        },

        stop() {
            if (this.timer !== null) {
                cancel(this.timer);
                this.timer = null;
            }
        },

        draw(view) {
            if (view.look === this.look && view.look !== 'ready') {
                return;
            }

            this.look = view.look;
            const { t } = this.context;

            if (view.look === 'none') {
                this.element.replaceChildren();

                return;
            }

            const box = document.createElement('div');
            box.className = 'compete-timelapse-video';
            box.dataset.look = view.look;
            const title = document.createElement('div');
            title.className = 'compete-timelapse-video__title';
            box.append(title);

            if (view.look === 'rendering') {
                title.textContent = t('timelapse_video_rendering');
                const line = document.createElement('div');
                line.className = 'compete-timelapse-video__line';
                line.textContent = t('timelapse_video_rendering_help');
                box.append(line);
            } else if (view.look === 'failed') {
                title.textContent = t('timelapse_video_failed');
            } else {
                title.textContent = t('timelapse_video_ready');
                box.append(this.player(view.video), this.actions(view.video), this.shareSwitch(view.video));
            }

            this.element.replaceChildren(box);
            this.box = box;
        },

        player(video) {
            const player = document.createElement('video');
            player.className = 'compete-timelapse-video__player';
            player.controls = true;
            player.playsInline = true;
            player.preload = 'metadata';
            player.src = video.watchUrl;
            // The link ran out (minutes): fresh links once
            player.addEventListener('error', () => {
                if (!this.reloaded && this.element !== null) {
                    this.reloaded = true;
                    this.look = null;
                    this.read();
                }
            });

            return player;
        },

        actions(video) {
            const actions = document.createElement('div');
            actions.className = 'compete-timelapse-video__actions';

            if (typeof video.downloadUrl === 'string' && video.downloadUrl !== '') {
                const download = document.createElement('a');
                download.className = 'btn btn-outline-primary btn-sm';
                download.href = video.downloadUrl;
                download.rel = 'noreferrer';
                download.textContent = this.context.t('timelapse_video_download');
                actions.append(download);
            }

            return actions;
        },

        shareSwitch(video) {
            const box = document.createElement('div');
            box.className = 'form-check form-switch';
            const input = document.createElement('input');
            input.type = 'checkbox';
            input.className = 'form-check-input';
            input.id = shareId;
            input.setAttribute('role', 'switch');
            input.checked = video.shared === true;
            const label = document.createElement('label');
            label.className = 'form-check-label';
            label.htmlFor = input.id;
            label.textContent = this.context.t('timelapse_video_share');
            const help = document.createElement('div');
            help.className = 'form-text';
            help.textContent = this.context.t('timelapse_video_share_help');
            input.addEventListener('change', () => this.share(input));
            box.append(input, label, help);

            return box;
        },

        async share(input) {
            const wanted = input.checked;
            input.disabled = true;
            let answer = null;

            try {
                answer = await this.context.api.timelapseVideo({ shared: wanted }, this.round);
            } catch (e) {
                answer = null;
            }

            if (this.element === null) {
                return;
            }

            input.disabled = false;
            const shared = answer?.kind === 'ok' ? answer.data?.video?.shared : undefined;
            input.checked = typeof shared === 'boolean' ? shared : !wanted;

            if (typeof shared !== 'boolean') {
                this.context.notify?.(this.context.t('timelapse_video_share_failed'), 'warning');
            }
        },
    };
}

export default register(createTimelapseVideoPanel());
