/**
 * The hosts' voices on the compete page, as the person sees and steers them (docs/features/online-competitions/
 * venue-parts.md §2 "As built: hearing the hosts"): one row of one height - who talks, "?" (hear_help.js), "Sound off" - in
 * the lobby, the countdown, while puzzling and after Done. Pure, but for the device's storage; compete_video_page.js feeds
 * it and paints view().
 *
 * - **A round with the camera**: everybody hears the hosts and whoever stands on the Stage by themselves, no switch before.
 * - **The simple timer**: its page is in no video (every connection is billed), so "Hear the hosts" asks first; the tap
 *   counts for the round, also after a reload. In the lobby the Stage itself is what one taps ("Watch the stage here",
 *   stage_panel.js) - a draft's Stage is its team's alone, so there the row offers its voices (`offered`).
 * - **"Sound off"** silences the hosts and their guests for this round on this device, also after a reload. The beeps, GO,
 *   the time's-up alarm and the messages stay. Another round begins with the sound on. Never the Lounge's own switch
 *   (round_settings.js `hearTalk`).
 * - **Who talks** is the level of the voices, not the open microphone (voice_activity.js); the words stay for
 *   QUIET_AFTER_MS after the last word, so they do not come and go with every breath - never for a host who is not on the
 *   Stage any more.
 * - **"Nobody is talking"** is a live host who is silent. Nobody live any more: "No host is live right now" - after "lost
 *   the connection", when that is how they went.
 */

export const SILENCED_KEY = 'msp:compete:hosts-silenced';
export const HEARD_KEY = 'msp:compete:hosts-heard';
// "Nobody is talking" only after this long without a word
export const QUIET_AFTER_MS = 10_000;
// The browser holds the sound back this long before the row asks for a tap: right after a tap it is still on its way
export const TAP_AFTER_MS = 600;
// "Ida lost the connection" once the server says nobody is live any more: not for the rest of the round
export const LOST_KEPT_MS = 120_000;
// The screens that have the row (templates/compete/_hosts_row.html.twig)
export const SCREENS = Object.freeze(['waiting', 'countdown', 'running', 'finished', 'timeup', 'after']);
export const SOLVING = Object.freeze(['countdown', 'running']);

export class HostsVoice {
    /**
     * @param {object} options
     * @param {Storage|null} options.storage
     * @param {function(): number} [options.now]
     */
    constructor({ storage = null, now = () => Date.now() } = {}) {
        this.storage = storage;
        this.now = now;
        this.roundId = null;
        this.silenced = false;
        this.asked = false;
        this.forget();
    }

    /** The round shown: what was said about another one does not count */
    round(roundId) {
        const id = typeof roundId === 'string' && roundId !== '' ? roundId : null;

        if (id === this.roundId) {
            return;
        }

        this.roundId = id;
        this.silenced = id !== null && this.read(SILENCED_KEY) === id;
        this.asked = id !== null && this.read(HEARD_KEY) === id;
        this.forget();
    }

    forget() {
        // A host was live in this round: from then on the row stays
        this.seen = false;
        this.last = null;
        this.lost = null;
        this.blockedAtMs = null;
    }

    /** "Sound off" */
    silence() {
        this.silenced = true;
        this.write(SILENCED_KEY, this.roundId);
    }

    /** "Sound on", "Hear the hosts", "Watch the stage here" */
    hear() {
        this.silenced = false;
        this.asked = true;
        this.write(SILENCED_KEY, null);
        this.write(HEARD_KEY, this.roundId);
    }

    /**
     * What this device does about the Stage's voices: 'hear' = plays them, 'ask' = only wants to know whether the hosts are
     * live ("Hear the hosts" waits for a tap), 'none' = silenced, nothing is read or received for them
     *
     * @param {boolean} byTap   the simple timer: only after a tap
     */
    wish(byTap) {
        if (this.silenced) {
            return 'none';
        }

        return byTap && !this.asked ? 'ask' : 'hear';
    }

    /** Whether the row is the place that asks for the tap - silenced or not asked for yet it has nothing to play */
    asksForTap({ screen, may, byTap }) {
        return SCREENS.includes(screen) && may && this.wish(byTap) === 'hear';
    }

    /**
     * What the row says now - called on every frame, remembers what it saw.
     *
     * @param {object} facts
     * @param {string} facts.screen
     * @param {boolean} facts.may          this device can hear the hosts at all (it has the sound, holds the entry)
     * @param {boolean} facts.byTap        the simple timer
     * @param {boolean} facts.live         the server says the hosts are live
     * @param {string[]} facts.talking     whose voice is loud now
     * @param {boolean} facts.calling      a host calls from the control room, whatever the Stage does
     * @param {string[]|null} facts.listed  the names of a live Stage by the server's last answer, null = not known
     * @param {string|null} facts.lost     the host who fell out of the video while live ('' = no name known), null = nobody
     * @param {boolean} facts.present      a host of the Stage is in the video now
     * @param {boolean} facts.offline      no connection: neither voices nor news
     * @param {boolean} facts.blocked      the browser waits for a tap before it plays anything
     * @param {boolean} facts.tapAsked     the page asks for that tap already ("Tap here once")
     * @param {boolean} [facts.offered]    the hosts of a Stage this page may not see wait for a tap here (a draft's)
     * @returns {{state: 'none'|'offline'|'silenced'|'hear'|'tap'|'lost'|'talking'|'quiet'|'not_live', name: string}}
     */
    view({ screen, may, byTap, live, talking, calling, listed = null, lost, present, offline, blocked, tapAsked, offered = false }) {
        const none = { state: 'none', name: '' };

        if (!SCREENS.includes(screen)) {
            return none;
        }

        if (!may) {
            // A pair's phone that only follows is in no video until it taps
            return offered ? { state: 'hear', name: '' } : none;
        }

        this.seen ||= live || calling || talking.length > 0;

        if (lost !== null) {
            this.lost = { name: lost, atMs: this.now() };
        } else if (present || talking.length > 0 || (this.lost !== null && this.now() - this.lost.atMs >= LOST_KEPT_MS)) {
            this.lost = null;
        }

        // Off the Stage: said at once, the ten seconds are for the pauses of somebody who is there
        if (this.last !== null && ((!live && !calling) || (listed !== null && !listed.includes(this.last.name)))) {
            this.last = null;
        }

        if (talking.length > 0) {
            // The one named already stays named while they talk on
            const name = this.last !== null && talking.includes(this.last.name) ? this.last.name : talking[0];
            this.last = { name, atMs: this.now() };
        }

        // Counted from the moment nothing else asks for a tap
        this.blockedAtMs = blocked && !tapAsked ? (this.blockedAtMs ?? this.now()) : null;

        // Elsewhere the page's own banner says it
        if (offline && this.seen && SOLVING.includes(screen)) {
            return { state: 'offline', name: '' };
        }

        if (this.silenced) {
            return { state: 'silenced', name: '' };
        }

        if (byTap && !this.asked) {
            return offered || (live && SOLVING.includes(screen)) ? { state: 'hear', name: '' } : none;
        }

        // One question at a time: the same tap brings the voices too
        if (tapAsked) {
            return none;
        }

        // Also before the first host of the round: whoever waits for the first word must not miss it
        if (this.blockedAtMs !== null && this.now() - this.blockedAtMs >= TAP_AFTER_MS) {
            return { state: 'tap', name: '' };
        }

        if (!this.seen) {
            return none;
        }

        if (this.lost !== null) {
            return { state: 'lost', name: this.lost.name };
        }

        if (this.last !== null && this.now() - this.last.atMs < QUIET_AFTER_MS) {
            return { state: 'talking', name: this.last.name };
        }

        return { state: live || calling ? 'quiet' : 'not_live', name: '' };
    }

    /**
     * Whether this device hears the hosts, for the heartbeat (the hosts' "6 may not hear you"): `on`, `silenced` ("Sound
     * off") or `waiting` for a tap (the browser's, "Hear the hosts") - null: not this device's matter (it has no sound,
     * another screen)
     */
    sound({ screen, may, byTap, blocked }) {
        if (!may || !SCREENS.includes(screen)) {
            return null;
        }

        if (this.silenced) {
            return 'silenced';
        }

        return blocked || this.wish(byTap) === 'ask' ? 'waiting' : 'on';
    }

    read(key) {
        try {
            return this.storage?.getItem?.(key) ?? null;
        } catch (e) {
            return null;
        }
    }

    write(key, value) {
        try {
            if (value === null) {
                this.storage?.removeItem?.(key);
            } else {
                this.storage?.setItem?.(key, value);
            }
        } catch (e) {
            // A private window without storage: it holds for this page
        }
    }
}
