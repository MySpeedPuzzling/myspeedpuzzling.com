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
 */

const SPREAD_MS = 2000;
const LOBBY_BOARD_MS = 20000;
const ENDED_BOARD_MS = 10000;
const START_WINDOW_MS = 3000;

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
     * @param {object} options.metrics          metrics.js
     */
    constructor({ boardRunningMs = 3000, metrics }) {
        this.boardRunningMs = Math.max(3000, boardRunningMs);
        this.metrics = metrics;
        this.next = {};
        this.boardAtGoFor = null;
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

        for (const name of reads) {
            if ((this.next[name] ?? 0) <= now) {
                this.read(phone, name);
                this.next[name] = Date.now() + this.gapOf(name, view) + Math.random() * SPREAD_MS;
            }
        }
    }

    nextDue() {
        const times = Object.values(this.next);

        return times.length === 0 ? Date.now() + 1000 : Math.min(...times);
    }

    read(phone, name) {
        return phone.call(name, 'GET', `${phone.api}/${name}`);
    }
}
