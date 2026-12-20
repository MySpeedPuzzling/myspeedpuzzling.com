/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { frameAt, framesOf } from '../online/advance_frames.js';
import { formatClock } from '../online/round_state.js';

const PLAY_EVERY_MS = 100;
// Chunks kept in memory - a host goes there and back around one spot
const MAX_CHUNKS = 12;

/**
 * Going through the pictures of a solve recorded in advance, the clock beside each (templates/online_advance/
 * run.html.twig, venue-parts.md §7): from the stored chunks themselves, so a host can check it while no video is made.
 * A chunk is fetched when its first picture is asked for, and the next one ahead while playing.
 */
export default class extends Controller {
    static targets = ['data', 'frame', 'clock', 'slider', 'play', 'status'];
    static values = { failed: String };

    connect() {
        this.recording = JSON.parse(this.dataTarget.textContent);
        this.frames = framesOf(this.recording);
        this.chunks = new Map();
        this.index = 0;
        this.timer = null;
        this.url = null;
        this.sliderTarget.max = String(Math.max(0, this.frames.length - 1));
        this.show(0);
    }

    disconnect() {
        this.pause();
        this.chunks.clear();

        if (this.url !== null) {
            URL.revokeObjectURL(this.url);
        }
    }

    seek() {
        this.pause();
        this.show(Number(this.sliderTarget.value));
    }

    step({ params }) {
        this.pause();
        this.show(this.index + params.by);
    }

    to({ params }) {
        this.pause();
        this.show(frameAt(this.frames, params.at));
    }

    toggle() {
        if (this.timer !== null) {
            this.pause();

            return;
        }

        if (this.index >= this.frames.length - 1) {
            this.index = -1;
        }

        this.playTarget.setAttribute('aria-pressed', 'true');
        const next = async () => {
            await this.show(this.index + 1);

            if (this.timer !== null && this.index < this.frames.length - 1) {
                this.timer = setTimeout(next, PLAY_EVERY_MS);
            } else {
                this.pause();
            }
        };
        this.timer = setTimeout(next, 0);
    }

    pause() {
        clearTimeout(this.timer);
        this.timer = null;

        if (this.hasPlayTarget) {
            this.playTarget.setAttribute('aria-pressed', 'false');
        }
    }

    async show(index) {
        const frame = this.frames[Math.min(Math.max(0, index), this.frames.length - 1)];

        if (frame === undefined) {
            return;
        }

        this.index = this.frames.indexOf(frame);
        this.sliderTarget.value = String(this.index);
        const clock = formatClock(frame.atMs - this.recording.startedAtMs);
        this.clockTarget.textContent = clock;
        this.sliderTarget.setAttribute('aria-valuetext', clock);

        try {
            const bytes = await this.chunk(frame.chunk);

            // Another picture was asked for while this one was on its way
            if (this.frames[this.index] !== frame) {
                return;
            }

            const url = URL.createObjectURL(new Blob([bytes.slice(frame.offset, frame.offset + frame.length)], { type: 'image/jpeg' }));
            this.frameTarget.src = url;

            if (this.url !== null) {
                URL.revokeObjectURL(this.url);
            }

            this.url = url;
            this.statusTarget.textContent = '';
        } catch (e) {
            this.statusTarget.textContent = this.failedValue;
        }
    }

    /**
     * @return {Promise<ArrayBuffer>}
     */
    chunk(index) {
        const known = this.chunks.get(index);

        if (known !== undefined) {
            return known;
        }

        const loading = fetch(this.recording.chunks[index].url, { credentials: 'omit' }).then((response) => {
            if (!response.ok) {
                throw new Error(`A chunk of pictures answered ${response.status}`);
            }

            return response.arrayBuffer();
        });
        loading.catch(() => this.chunks.delete(index));
        this.chunks.set(index, loading);

        if (this.chunks.size > MAX_CHUNKS) {
            this.chunks.delete(this.chunks.keys().next().value);
        }

        return loading;
    }
}
