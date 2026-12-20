/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { RoomLink } from '../online/console_room.js';
import { drawLoungeSound, LoungeSound } from '../online/lounge_sound.js';
import { PeopleDirectory, readPeople } from '../online/people.js';
import { VenueLive } from '../online_venue_live.js';

/**
 * "Listen to the lounge" on the moderation page (templates/online_moderation/page.html.twig, docs/features/online-competitions/
 * venue-parts.md §4 "Hosts hear the lounge") - off at every load: a browser plays nothing before a tap.
 *
 * On = this window joins the day's hall (RoomLink, listening only - no camera, no microphone) and plays the lounge's open
 * microphones by the server's list (lounge_sound.js), read from the stage page's state (`online_stage_state`): once the hall
 * is joined, on the lounge's signal and every POLL_MS. The sound is in one window of the browser: another one (the stage page)
 * that takes it = this one leaves the hall and comes back by itself when that one goes. Off = out of the hall, nothing is read.
 * Only the lounge, never a host: the stage page plays those.
 *
 * Who speaks is marked in the list of open microphones (`[data-moderation-speaking]` in `[data-moderation-voice]`,
 * _lists.html.twig): the place of the mark is there all the time, so no button moves; a list drawn anew is marked again.
 */

const POLL_MS = 5000;
// A read on a connection that broke never ends by itself, and no other one starts before it
const READ_FAILS_AFTER_MS = 2 * POLL_MS;

export default class extends Controller {
    static targets = ['room', 'loungeSwitch', 'loungeLine', 'loungeTap', 'loungeSpeaking'];

    static values = {
        urls: Object,
        day: String,
        topic: String,
        hub: String,
        csrfToken: String,
        texts: Object,
    };

    connect() {
        this.people = new PeopleDirectory({ load: () => readPeople(this.urlsValue.people) });
        this.sound = new LoungeSound({ box: this.roomTarget, day: this.dayValue, onChange: () => this.changed(), ask: () => this.read() });
        this.page = this.element.closest('[data-online-moderation]') ?? this.element;
        this.marks = new MutationObserver(() => this.mark());
        this.changed();
    }

    disconnect() {
        this.leave();
        this.marks.disconnect();
        this.sound?.close();
        this.sound = null;
        this.mark();
    }

    toggleLoungeSound() {
        this.sound.setOn(this.loungeSwitchTarget.checked, { tap: true });
    }

    startLoungeSound() {
        this.sound.startAudio();
    }

    // ---------------------------------------------------------------- the hall, while the sound is on and in this window

    changed() {
        if (!this.sound) {
            return;
        }

        if (this.sound.needsHall()) {
            this.join();
        } else {
            this.leave();
        }

        drawLoungeSound({ toggle: this.loungeSwitchTarget, line: this.loungeLineTarget, tap: this.loungeTapTarget, speaking: this.loungeSpeakingTarget }, this.sound.status(), (key) => this.textsValue[key] ?? this.textsValue.failed);
        this.mark();
    }

    join() {
        if (this.link) {
            return;
        }

        const link = new RoomLink({
            tokenUrl: this.urlsValue.token,
            room: 'hall',
            csrfToken: this.csrfTokenValue,
            joinOptions: { people: this.people, showUnnamed: true, connectOptions: { autoSubscribe: false } },
            onSession: (session) => {
                this.sound?.setSession(session);
                this.off = session.onParticipants((list) => this.sound?.setList(list));
            },
            onLost: () => this.lost(),
            onStatus: (status) => this.sound?.setLink(status),
        });
        this.link = link;
        this.live = new VenueLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            pollMs: POLL_MS,
            ask: async () => {
                await this.read();

                return false;
            },
            // Listening goes on behind other windows: whom the host hears must not wait until this one is looked at
            isVisible: () => true,
        });
        this.live.start();
        link.connect();
        this.marks.observe(this.page, { childList: true, subtree: true });
    }

    leave() {
        if (!this.link) {
            return;
        }

        const link = this.link;
        this.link = null;
        this.live.stop();
        this.marks.disconnect();
        this.lost();
        link.close();
        // A switch turned on again tries anew
        this.sound?.setLink(null);
    }

    lost() {
        this.off?.();
        this.off = null;
        this.sound?.setSession(null);
    }

    async read() {
        const reading = this.sound?.reading();

        try {
            const response = await fetch(this.urlsValue.state, { headers: { Accept: 'application/json' }, cache: 'no-store', credentials: 'same-origin', signal: AbortSignal.timeout?.(READ_FAILS_AFTER_MS) });

            if (response.ok) {
                this.sound?.setLounge((await response.json()).lounge, reading);
            }
        } catch (e) {
            // What was playing stays for as long as its list counts (LIST_COUNTS_FOR_MS)
        }
    }

    // ---------------------------------------------------------------- who speaks, in the list of open microphones

    mark() {
        const speaking = new Set((this.sound?.status().speaking ?? []).map(({ id }) => String(id).toLowerCase()));

        for (const row of this.page.querySelectorAll('[data-moderation-voice]')) {
            row.querySelector('[data-moderation-speaking]')?.classList.toggle('is-speaking', speaking.has(row.dataset.moderationVoice.toLowerCase()));
        }
    }
}
