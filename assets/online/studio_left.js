/**
 * "Leave the studio" until the server has it: told at once, again after LEFT_RETRY_MS, when the network is back, and - kept
 * on the device - when a page opens again: the hosts would otherwise see somebody on air who left (venue-parts.md §3 "As
 * built"). Needs no live video: the page tells it without its chunk, also when the server has no media server any more
 * (compete_controller.js makes it; compete_video_page.js of() hands it over). Kept by the link's participant, only the
 * invitations' ids: each request ends its own invitation, never a newer one (LeaveStudio).
 */

// Told again after so long, the last wait for good
export const LEFT_RETRY_MS = [2000, 5000, 10000, 30000];
export const STORAGE_PREFIX = 'msp-compete-studio-left:';
// One is open at a time - the rest only bounds a storage nobody empties
export const KEPT = 5;

/** @returns {string[]} the newest last */
export function storedLeft(storage, participantId) {
    if (typeof participantId !== 'string' || participantId === '') {
        return [];
    }

    try {
        const ids = JSON.parse(storage?.getItem(STORAGE_PREFIX + participantId) ?? '[]');

        return Array.isArray(ids) ? ids.filter((id) => typeof id === 'string' && id !== '').slice(-KEPT) : [];
    } catch (e) {
        return [];
    }
}

export function keepLeft(storage, participantId, inviteId) {
    write(storage, participantId, [...storedLeft(storage, participantId).filter((id) => id !== inviteId), inviteId]);
}

export function forgetLeft(storage, participantId, inviteId) {
    const ids = storedLeft(storage, participantId);

    if (ids.includes(inviteId)) {
        write(storage, participantId, ids.filter((id) => id !== inviteId));
    }
}

function write(storage, participantId, ids) {
    if (typeof participantId !== 'string' || participantId === '') {
        return;
    }

    try {
        if (ids.length === 0) {
            storage?.removeItem(STORAGE_PREFIX + participantId);
        } else {
            storage?.setItem(STORAGE_PREFIX + participantId, JSON.stringify(ids.slice(-KEPT)));
        }
    } catch (e) {
        // Told by this page only, as long as it is open
    }
}

export class LeftStudios {
    /**
     * @param {object} options
     * @param {object} options.api   compete_api.js studioAnswer()
     * @param {Storage|null} [options.storage]
     * @param {string|null} [options.participantId]   whose link it is - null: nothing is kept
     * @param {object} [options.timers]   {set, clear}
     */
    constructor({ api, storage = null, participantId = null, timers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer) } }) {
        this.api = api;
        this.storage = storage;
        this.participantId = participantId;
        this.timers = timers;
        this.closed = false;
        // id -> {tries, timer, asking}
        this.waiting = new Map();
        this.known = new Set();
        storedLeft(storage, participantId).forEach((inviteId) => this.add(inviteId));
    }

    /**
     * The invitations left here, told already too - never offered again ("Go back to the studio"): the video chunk may
     * come after the server has it, with a state from before
     */
    ids() {
        return [...this.known];
    }

    left(inviteId) {
        keepLeft(this.storage, this.participantId, inviteId);
        this.add(inviteId);
    }

    add(inviteId) {
        this.known.add(inviteId);
        this.waiting.set(inviteId, { tries: 0, timer: null, asking: false });
        this.tell(inviteId);
    }

    async tell(inviteId) {
        const left = this.waiting.get(inviteId);

        if (left === undefined || left.asking || this.closed) {
            return;
        }

        left.asking = true;
        this.timers.clear(left.timer);
        left.timer = null;
        const reply = await this.api.studioAnswer({ inviteId, answer: 'leave' });
        left.asking = false;

        // Refused = over already
        if (['ok', 'client', 'forbidden'].includes(reply?.kind)) {
            this.waiting.delete(inviteId);
            forgetLeft(this.storage, this.participantId, inviteId);

            return;
        }

        if (!this.closed) {
            left.timer = this.timers.set(() => this.tell(inviteId), LEFT_RETRY_MS[Math.min(left.tries, LEFT_RETRY_MS.length - 1)]);
            left.tries += 1;
        }
    }

    networkIsBack() {
        [...this.waiting.keys()].forEach((inviteId) => this.tell(inviteId));
    }

    close() {
        this.closed = true;
        this.waiting.forEach((left) => this.timers.clear(left.timer));
    }
}
