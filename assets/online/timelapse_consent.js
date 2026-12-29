/**
 * The person's answer to "A time-lapse of your puzzle?" (docs/features/online-competitions/venue.md §5) - one owner for
 * the question on Get ready and in the lobby (ready_todos.js) and for the switch in "Change my settings"
 * (timelapse_panel.js), so they never disagree. It is a consent: nothing is chosen in advance and it never holds
 * "I'm ready".
 *
 * - **Yes** lives on the server (`POST …/timelapse`, the state's `participant.timelapse`).
 * - **No** is the server's `false`, which it also says before anybody answered - so that it was *said* is kept on the
 *   device, for this person's link: the question does not come back with the next round.
 */

import { CAMERA_NONE, cameraModeOf } from './compete_flow.js';

// How long an answer of the server wins over a state that says otherwise (one fetched before the answer)
const ANSWER_HOLD_MS = 15_000;
export const NO_KEY = 'msp:compete:timelapse-no:';

export class TimelapseConsent {
    constructor({ api, storage = null, participantId, preview = false, refresh = () => {}, now = () => Date.now() }) {
        this.api = api;
        this.storage = storage;
        this.key = `${NO_KEY}${participantId}`;
        this.preview = preview;
        this.refresh = refresh;
        this.now = now;
        this.state = null;
        // What was asked and is waited for (true / false), else null
        this.asking = null;
        // What the server answered, held until a state agrees (a state fetched before the answer would flip it back)
        this.answered = null;
        this.answeredAt = 0;
        this.saidNo = this.readNo();
        // 'failed' | 'not_possible' after an answer that did not stand
        this.problem = null;
    }

    /** The page's state, on every render */
    update(state) {
        this.state = state;

        if (this.answered !== null && this.asking === null
            && (this.onInState() === this.answered || this.now() - this.answeredAt >= ANSWER_HOLD_MS)) {
            this.answered = null;
        }
    }

    /**
     * Asked at all: the server offers it (ONLINE_TIMELAPSE), a round with a camera, not an organiser's preview
     */
    offered() {
        return !this.preview
            && this.state?.participant?.timelapseOffered === true
            && cameraModeOf(this.state) !== CAMERA_NONE;
    }

    on() {
        return this.answered ?? this.onInState();
    }

    /** @returns {'yes'|'no'|null} null: not answered yet */
    answer() {
        if (this.on()) {
            return 'yes';
        }

        return this.saidNo ? 'no' : null;
    }

    /** @returns {Promise<boolean>} the answer stands */
    async ask(on) {
        if (this.asking !== null) {
            return false;
        }

        this.problem = null;

        // Nothing to change on the server: only that it was said
        if (!on && !this.on()) {
            this.keepNo(true);

            return true;
        }

        this.asking = on;
        let answer = null;

        try {
            answer = await this.api.timelapse({ consent: on });
        } catch (e) {
            answer = null;
        }

        this.asking = null;

        if (answer?.kind !== 'ok' || typeof answer.data?.timelapse !== 'boolean') {
            this.problem = 'failed';

            return false;
        }

        this.answered = answer.data.timelapse;
        this.answeredAt = this.now();

        if (on && !this.answered) {
            // The consent to the photos is withdrawn: no pictures of any kind
            this.problem = 'not_possible';
        } else {
            this.keepNo(!on);
        }

        // The capture reads the state - asked again at once, not at the next beat
        this.refresh();

        return this.problem === null;
    }

    // ---- internals

    onInState() {
        return this.state?.participant?.timelapse === true;
    }

    readNo() {
        try {
            return this.storage?.getItem?.(this.key) === '1';
        } catch (e) {
            return false;
        }
    }

    keepNo(said) {
        this.saidNo = said;

        try {
            if (said) {
                this.storage?.setItem?.(this.key, '1');
            } else {
                this.storage?.removeItem?.(this.key);
            }
        } catch (e) {
            // A private window without storage: it holds for this page
        }
    }
}
