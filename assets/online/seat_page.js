/**
 * A commentator seat's page (templates/online_broadcast_seat/page.html.twig, venue-parts.md §3 "As built: B" B3): the
 * program as OBS shows it (program_page.js ProgramPage, the seat's own answers: the program's public state + `me`) and
 * the seat's camera and microphone (host_publisher.js) in the day's hall as `k:{publicId}`.
 *
 * - **Nothing leaves the seat while it is off air** (`me.onAir` - the director's "On air" and the Broadcast live): the
 *   microphone muted, the camera held - not even published (HostPublisher.hold(), the own preview keeps it); on air the
 *   camera goes out and the microphone follows the seat's own Mute. The program plays a seat only while it is in the
 *   state's `voices` anyway.
 * - **Hears** the program's voices but its own (the server leaves it out); off air, like the program, nobody.
 * - Removed, or "Broadcast" turned off: the camera and microphone stop, the page says so (`data-seat-gone`).
 * - The picture is the program's own 960×540 layout scaled to the page (scaleToBox()): the same composition as OBS.
 */

import { ProgramPage } from './program_page.js';
import { HostPublisher } from './host_publisher.js';

// The width the program's picture is laid out at (online_program.scss .online-program-scaler)
const PROGRAM_WIDTH = 960;

export class SeatPage {
    /**
     * @param {HTMLElement} root  #msp-broadcast-seat
     */
    constructor(root, { media = globalThis.navigator?.mediaDevices ?? null, createProgram = (element, options) => new ProgramPage(element, options) } = {}) {
        this.root = root;
        this.media = media;
        this.createProgram = createProgram;
        this.session = null;
        this.state = null;
        this.joined = false;
        this.selfMuted = false;
        this.gone = false;
        this.texts = readJson(root, 'data-texts') ?? {};
    }

    t(key) {
        return typeof this.texts[key] === 'string' ? this.texts[key] : '';
    }

    start() {
        const csrf = this.root.getAttribute('data-csrf-token');
        this.publisher = new HostPublisher({
            media: this.media,
            session: () => this.session,
            onChange: () => {
                this.render();
                this.program?.picture?.renderPreview();
            },
            onError: (key) => this.showError(key),
        });
        this.program = this.createProgram(this.root, {
            credentials: csrf === null ? 'omit' : 'same-origin',
            csrfToken: csrf ?? '',
            onState: (state) => this.took(state),
            onSession: (session) => this.connected(session),
            onLost: () => this.lost(),
            onGone: () => this.ended(),
            // Its own camera on its own page from the track itself (the room never sends a page its own)
            ownTrack: (identity, kind) => (kind === 'camera' && identity === this.state?.me?.video && this.publisher.cameraIsOn() ? this.publisher.track('camera') : null),
        });
        this.scaleToBox();
        this.on('[data-seat-join]', () => this.join());
        this.on('[data-seat-mute]', () => this.toggleMute());
        this.on('[data-seat-camera]', () => this.toggleCamera());
        this.on('[data-seat-leave]', () => this.leave());
        this.program.start();
        this.render();
    }

    /** The program's 960×540 picture scaled to its box (online_program.scss): the stream's composition at every width */
    scaleToBox() {
        const box = this.root.querySelector('[data-seat-picture]');

        if (box === null || typeof globalThis.ResizeObserver !== 'function') {
            return;
        }

        const apply = () => box.style.setProperty('--online-seat-scale', String(box.clientWidth / PROGRAM_WIDTH));
        this.resizing = new globalThis.ResizeObserver(apply);
        this.resizing.observe(box);
        apply();
    }

    on(selector, handler) {
        this.root.querySelector(selector)?.addEventListener('click', handler);
    }

    onAir() {
        return this.state?.me?.onAir === true;
    }

    /** Muted unless on air and not muted by the commentator */
    micMuted() {
        return !this.onAir() || this.selfMuted;
    }

    took(state) {
        this.state = state;
        this.syncSending();
        this.render();
    }

    async connected(session) {
        this.session = session;
        // A drop and back: what was sent goes out again
        await this.publisher.publish();
        this.syncSending();
    }

    lost() {
        this.session = null;
        this.publisher?.lost();
    }

    async join() {
        if (this.joined || this.gone) {
            return;
        }

        this.showError(null);
        // Off air the camera is never published, not for a moment (the microphone: start()'s `muted`)
        await this.publisher.hold(!this.onAir());
        let started = await this.publisher.start({ muted: this.micMuted(), camera: true });

        // No camera here: a voice only
        if (!started.ok && started.error === 'camera_missing') {
            started = await this.publisher.start({ muted: this.micMuted(), camera: false });
        }

        if (!started.ok) {
            this.showError(started.error === 'camera_denied' ? 'camera_denied' : 'failed');
            this.render();

            return;
        }

        this.joined = true;
        this.program.picture?.renderPreview();
        // The click allows sound: the voices that already wait play now
        this.root.querySelectorAll('[data-program-sounds] audio').forEach((audio) => audio.play?.()?.catch?.(() => {}));
        this.render();
    }

    syncSending() {
        if (this.joined) {
            this.publisher.setMuted(this.micMuted());
            this.publisher.hold(!this.onAir());
        }
    }

    toggleMute() {
        this.selfMuted = !this.selfMuted;
        this.syncSending();
        this.render();
    }

    async toggleCamera() {
        await this.publisher.camera(!this.publisher.cameraIsOn());
        this.render();
        this.program.picture?.renderPreview();
    }

    async leave() {
        this.joined = false;
        this.selfMuted = false;
        await this.publisher.stopAll();
        this.render();
    }

    ended() {
        this.gone = true;
        this.joined = false;
        this.publisher?.close();
        this.render();
    }

    showError(key) {
        const box = this.root.querySelector('[data-seat-error]');

        if (box === null) {
            return;
        }

        box.textContent = key === null ? '' : this.t(`error_${key}`);
        box.hidden = key === null;
    }

    render() {
        const badge = this.root.querySelector('[data-seat-badge]');
        const button = (name) => this.root.querySelector(`[data-seat-${name}]`);
        const live = this.state?.live === true;

        if (badge !== null) {
            badge.textContent = this.onAir() ? this.t('status_on') : (live ? this.t('status_off') : this.t('status_off_air'));
            badge.classList.toggle('is-live', this.onAir());
        }

        const joinButton = button('join');

        if (joinButton !== null) {
            joinButton.hidden = this.joined || this.gone;
        }

        for (const name of ['mute', 'camera', 'leave']) {
            const element = button(name);

            if (element !== null) {
                element.hidden = !this.joined || this.gone;
            }
        }

        const mute = button('mute');

        if (mute !== null) {
            mute.textContent = this.selfMuted ? this.t('unmute') : this.t('mute');
            mute.setAttribute('aria-pressed', this.selfMuted ? 'true' : 'false');
        }

        const camera = button('camera');

        if (camera !== null) {
            camera.textContent = this.publisher?.cameraIsOn() ? this.t('camera_off') : this.t('camera_on');
        }

        const gone = this.root.querySelector('[data-seat-gone]');

        if (gone !== null) {
            gone.hidden = !this.gone;
        }

        // Closed: only the words that say so - no picture, no status, no advice for a seat that is gone
        for (const selector of ['[data-seat-help]', '[data-seat-picture]', '[data-seat-headphones]', '[data-seat-badge]']) {
            const element = this.root.querySelector(selector);

            if (element !== null) {
                element.hidden = this.gone;
            }
        }
    }
}

function readJson(root, name) {
    try {
        return JSON.parse(root.getAttribute(name) ?? 'null');
    } catch {
        return null;
    }
}
