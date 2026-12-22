/**
 * How good this page's own connection to the video room is (docs/features/online-competitions/venue-parts.md §3 "As
 * built: the host stays on air") - from what RealtimeKit tells (realtimekit_session.js), never a constant:
 *
 * - `self` `mediaScoreUpdate` = the score of what this page sends, per kind (audio, video, screen), 0-10; under
 *   POOR_BELOW is poor (RealtimeKit's own docs: "score < 5 = poor"); `meta` `poorConnection` = a poor score at once;
 * - `meta` `socketConnectionUpdate` / `mediaConnectionUpdate`: the signalling socket or the sending transport down or
 *   coming back = `lost`.
 *
 * value(): `good` | `poor` | `lost` | `unknown` (the words of the room facade's `connectionQualityChanged`,
 * compete_video.js videoStatus()). Calm on purpose: poor at once, good again only after RECOVER_MS without a poor
 * score - a line that flickers every two seconds says nothing. A score older than SCORE_FRESH_MS is forgotten (a camera
 * turned off sends none).
 *
 * Pure: the clock comes in (tests/online-on-air-guard-harness.mjs).
 */

export const POOR_BELOW = 5;
export const RECOVER_MS = 10_000;
export const SCORE_FRESH_MS = 20_000;

const DOWN = ['disconnected', 'reconnecting', 'failed', 'closed'];

export class ConnectionQuality {
    constructor({ now = () => Date.now() } = {}) {
        this.now = now;
        this.scores = new Map();
        this.lastPoorMs = null;
        this.socket = null;
        this.send = null;
        this.seen = false;
    }

    /** A score of what this page sends (`kind`: audio, video, screen) */
    score(kind, score) {
        if (!Number.isFinite(score)) {
            return;
        }

        this.seen = true;
        this.scores.set(kind, { score, atMs: this.now() });

        if (score < POOR_BELOW) {
            this.lastPoorMs = this.now();
        }
    }

    /** RealtimeKit says the connection is poor */
    poor() {
        this.seen = true;
        this.lastPoorMs = this.now();
    }

    socketState(state) {
        this.seen = true;
        this.socket = typeof state === 'string' ? state : null;
    }

    transport(direction, state) {
        if (direction === 'send') {
            this.seen = true;
            this.send = typeof state === 'string' ? state : null;
        }
    }

    /** Joined (anew): what was known of the old connection says nothing of this one */
    joined() {
        this.scores.clear();
        this.lastPoorMs = null;
        this.socket = 'connected';
        this.send = null;
        this.seen = true;
    }

    value() {
        if (DOWN.includes(this.socket) || DOWN.includes(this.send)) {
            return 'lost';
        }

        if (!this.seen) {
            return 'unknown';
        }

        const nowMs = this.now();
        const poorNow = [...this.scores.values()].some((one) => nowMs - one.atMs <= SCORE_FRESH_MS && one.score < POOR_BELOW);

        return poorNow || (this.lastPoorMs !== null && nowMs - this.lastPoorMs < RECOVER_MS) ? 'poor' : 'good';
    }
}
