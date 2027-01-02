/**
 * The venue's reads of a participant page (venue-parts.md §0-§3; load-test.md §1.2), added to a phone's loop by
 * evening.js. Every panel that reads goes through paced_reader.js: spread 0-2 s, at least 3 s apart, every 20 s without
 * a stream; a k6 phone hears no push (its stream is another VU), so the pushes' reads are modelled by their cadence:
 *
 * - board (board_panel.js + lobby_panel.js): the lobby's ready count every 20 s before GO; at GO the panel mounts and
 *   reads at once - not spread (`board_at_go`); while the round runs every `online.board` push makes a read, at most one
 *   per 3 s - BOARD_RUNNING (3 s) + the spread is that worst case; after the end every 10 s while results come in;
 * - people (people.js) every 60 s, stage (stage_panel.js) every 30 s, messages (messages_panel.js) every 20 s, venue
 *   (the lounge's `…/venue`) every 60 s - and each once when the page opens.
 *
 * The filming phone of a pairing reads only what its video needs (people, stage); the Done button and a single phone
 * read everything.
 *
 * Two more moments of `people` for the puzzlers' call, both off by default (then nothing here changes):
 * - callAfterGo: every device once, 10-15 s after GO (people.js UNSEEN_DELAY_MS + its spread: cameras nobody has a name for);
 * - showEveryMs: "Show to everybody" so often after GO - one live message, every device reads within the same 0-2 s. The
 *   moments come from the server's clock, so the phones of every generator read together.
 * Each of them takes the place of the next read of the 60 s cadence; its time goes to the trend `people_shown`.
 */

const SPREAD_MS = 2000;
const LOBBY_BOARD_MS = 20000;
const ENDED_BOARD_MS = 10000;
const START_WINDOW_MS = 3000;
const AFTER_GO_MS = 10000;
const AFTER_GO_SPREAD_MS = 5000;

const CADENCES = {
    people: 60000,
    stage: 30000,
    messages: 20000,
    venue: 60000,
};

export class VenueReader {
    /**
     * @param {object} options
     * @param {number} options.boardRunningMs   the board's cadence while the round runs (3000)
     * @param {boolean} [options.callAfterGo]   `people` once more 10-15 s after GO (false)
     * @param {number} [options.showEveryMs]    "Show to everybody" so often after GO (0 = never)
     * @param {object} options.metrics          metrics.js
     */
    constructor({ boardRunningMs = 3000, callAfterGo = false, showEveryMs = 0, metrics }) {
        this.boardRunningMs = Math.max(3000, boardRunningMs);
        this.callAfterGo = callAfterGo;
        this.showEveryMs = showEveryMs;
        this.metrics = metrics;
        this.next = {};
        this.boardAtGoFor = null;
        // The call's own reads of this start: {startedAtMs, at: [epoch ms on this machine's clock], shows}
        this.call = null;
    }

    reads(phone) {
        return phone.role === 'camera' ? ['people', 'stage'] : ['board', 'people', 'stage', 'messages', 'venue'];
    }

    joined(phone) {
        if (!phone.state?.round || !phone.state?.entry) {
            return;
        }

        for (const name of this.reads(phone)) {
            this.read(phone, name);
            this.next[name] = Date.now() + this.gapOf(name, null) + Math.random() * SPREAD_MS;
        }
    }

    gapOf(name, view) {
        if (name !== 'board') {
            return CADENCES[name];
        }

        switch (view?.screen) {
            case 'running':
                return this.boardRunningMs;
            case 'ended':
                return ENDED_BOARD_MS;
            default:
                return LOBBY_BOARD_MS;
        }
    }

    tick(phone, view) {
        if (!phone.state?.round || !phone.state?.entry) {
            return;
        }

        const now = Date.now();
        const reads = this.reads(phone);

        // The board panel mounts at GO and reads at once (not spread): every phone within the same second
        if (reads.includes('board') && view.screen === 'running' && view.startedAtMs !== null && this.boardAtGoFor !== view.startedAtMs) {
            this.boardAtGoFor = view.startedAtMs;

            if (view.elapsedMs <= START_WINDOW_MS) {
                const answer = this.read(phone, 'board');
                this.metrics.boardAtGo.add(answer.res.timings.duration);
                this.next.board = now + this.boardRunningMs + Math.random() * SPREAD_MS;
            }
        }

        this.readForCall(phone, view);

        for (const name of reads) {
            if ((this.next[name] ?? 0) <= now) {
                this.read(phone, name);
                this.next[name] = Date.now() + this.gapOf(name, view) + Math.random() * SPREAD_MS;
            }
        }
    }

    readForCall(phone, view) {
        // Only while the round runs: a read left over from it would be due for ever
        if (view.screen !== 'running' || view.startedAtMs === null || (!this.callAfterGo && this.showEveryMs <= 0)) {
            this.call = null;

            return;
        }

        const now = Date.now();

        if (this.call?.startedAtMs !== view.startedAtMs) {
            this.call = { startedAtMs: view.startedAtMs, at: [], shows: 0 };

            if (this.callAfterGo && view.elapsedMs < AFTER_GO_MS) {
                this.call.at.push(now - view.elapsedMs + AFTER_GO_MS + Math.random() * AFTER_GO_SPREAD_MS);
            }
        }

        // The next "show" is planned before it comes: noticed only by a tick it would be up to a second late
        const passed = this.showEveryMs > 0 ? Math.floor(view.elapsedMs / this.showEveryMs) : 0;

        if (this.showEveryMs > 0 && this.call.shows <= passed) {
            this.call.shows = passed + 1;
            this.call.at.push(now - view.elapsedMs + this.call.shows * this.showEveryMs + Math.random() * SPREAD_MS);
        }

        if (this.call.at.some((at) => at <= now)) {
            this.call.at = this.call.at.filter((at) => at > now);
            const answer = this.read(phone, 'people');
            this.metrics.peopleShown.add(answer.res.timings.duration);
            this.next.people = Date.now() + CADENCES.people + Math.random() * SPREAD_MS;
        }
    }

    nextDue() {
        const times = [...Object.values(this.next), ...(this.call?.at ?? [])];

        return times.length === 0 ? Date.now() + 1000 : Math.min(...times);
    }

    read(phone, name) {
        return phone.call(name, 'GET', `${phone.api}/${name}`);
    }
}
